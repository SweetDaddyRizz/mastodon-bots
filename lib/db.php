<?php
declare(strict_types=1);

function db(): PDO {
    static $pdo = null;
    if ($pdo !== null) return $pdo;

    $path = BASE_PATH . '/data/activitypub.sqlite';
    $dir  = dirname($path);

    if (!is_dir($dir)) {
        mkdir($dir, 0750, true);
    }

    $pdo = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);

    $pdo->exec("PRAGMA journal_mode = WAL");
    // bin/queue.php writes concurrently with web requests; without a busy
    // timeout either side throws SQLITE_BUSY instead of waiting its turn.
    $pdo->exec("PRAGMA busy_timeout = 5000");
    $pdo->exec("PRAGMA foreign_keys = ON");
    $pdo->exec("PRAGMA synchronous = NORMAL");

    db_migrate($pdo);

    return $pdo;
}

function db_migrate(PDO $pdo): void {
    $migDir = BASE_PATH . '/migrations';
    $files  = glob($migDir . '/*.sql') ?: [];
    sort($files);
    if (!$files) return;

    // Every request opens the database, so the common case — nothing pending —
    // must cost one lookup, not one per migration file.
    $latest = basename(end($files), '.sql');
    try {
        $stmt = $pdo->prepare("SELECT value FROM settings WHERE key = 'schema_latest'");
        $stmt->execute();
        if ($stmt->fetchColumn() === $latest) return;
    } catch (PDOException) {
        // No settings table yet: a brand-new database.
    }

    foreach ($files as $file) {
        $name = basename($file, '.sql');
        $key  = 'migration_' . $name;

        // One transaction per migration: a crash or error mid-file leaves the
        // database as it was, never half-upgraded. IMMEDIATE takes the write
        // lock up front, so two processes starting together cannot both apply
        // the same migration — the second waits, then sees it recorded.
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            if (!db_migration_applied($pdo, $key)) {
                foreach (db_sql_statements((string) file_get_contents($file)) as $sql) {
                    db_migration_statement($pdo, $sql);
                }
                $pdo->prepare("INSERT OR IGNORE INTO settings(key,value) VALUES(?,?)")
                    ->execute([$key, date('Y-m-d H:i:s')]);
            }
            $pdo->exec('COMMIT');
        } catch (Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    $pdo->prepare(
        "INSERT INTO settings(key,value) VALUES('schema_latest', ?)
         ON CONFLICT(key) DO UPDATE SET value=excluded.value"
    )->execute([$latest]);
}

function db_migration_applied(PDO $pdo, string $key): bool {
    try {
        $stmt = $pdo->prepare("SELECT 1 FROM settings WHERE key = ?");
        $stmt->execute([$key]);
        return (bool) $stmt->fetchColumn();
    } catch (PDOException) {
        return false; // settings table not created yet
    }
}

/**
 * Run one migration statement, tolerating the errors a consolidated schema
 * produces.
 *
 * 0000 is the full current schema, so on a fresh database the later
 * incremental migrations legitimately find their columns already present (and
 * 0005 finds nothing to drop). Statements run one at a time so such an error
 * skips only that statement, never the rest of the file. Anything else is a
 * real failure and aborts the migration.
 */
function db_migration_statement(PDO $pdo, string $sql): void {
    // Connection settings: db() applies them, and journal_mode cannot change
    // inside the migration's transaction.
    if (stripos($sql, 'PRAGMA') === 0) return;

    try {
        $pdo->exec($sql);
    } catch (PDOException $e) {
        $msg = strtolower($e->getMessage());
        $benign = str_contains($msg, 'duplicate column')
            || str_contains($msg, 'already exists')
            || str_contains($msg, 'no such column')
            || str_contains($msg, 'no such table');
        if (!$benign) {
            throw $e;
        }
    }
}

/**
 * Split an SQL file into statements on semicolons outside quoted strings,
 * dropping -- comments. Enough for this project's migrations (no triggers).
 */
function db_sql_statements(string $sql): array {
    $statements = [];
    $current    = '';
    $len        = strlen($sql);
    for ($i = 0; $i < $len; $i++) {
        $c = $sql[$i];
        if ($c === "'" || $c === '"') {
            $end = $i;
            do {
                $end = strpos($sql, $c, $end + 1);
            } while ($end !== false && ($sql[$end + 1] ?? '') === $c && ++$end); // '' escapes a quote
            $end = $end === false ? $len - 1 : $end;
            $current .= substr($sql, $i, $end - $i + 1);
            $i = $end;
        } elseif ($c === '-' && ($sql[$i + 1] ?? '') === '-') {
            $nl = strpos($sql, "\n", $i);
            $i  = $nl === false ? $len : $nl - 1;
        } elseif ($c === ';') {
            if (trim($current) !== '') $statements[] = trim($current);
            $current = '';
        } else {
            $current .= $c;
        }
    }
    if (trim($current) !== '') $statements[] = trim($current);
    return $statements;
}

function db_get(string $sql, array $params = []): ?array {
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $row = $stmt->fetch();
    return $row ?: null;
}

function db_all(string $sql, array $params = []): array {
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function db_run(string $sql, array $params = []): PDOStatement {
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

function db_last_id(): int {
    return (int)db()->lastInsertId();
}

function db_setting(string $key, ?string $default = null): ?string {
    $row = db_get("SELECT value FROM settings WHERE key = ?", [$key]);
    return $row ? $row['value'] : $default;
}

function db_set_setting(string $key, string $value): void {
    db_run(
        "INSERT INTO settings(key,value) VALUES(?,?)
         ON CONFLICT(key) DO UPDATE SET value=excluded.value",
        [$key, $value]
    );
}

function get_account_by_username(string $username): ?array {
    return db_get(
        "SELECT * FROM accounts WHERE username = ? COLLATE NOCASE",
        [$username]
    );
}

function get_account_by_id(int $id): ?array {
    return db_get("SELECT * FROM accounts WHERE id = ?", [$id]);
}

function get_all_accounts(): array {
    return db_all(
        "SELECT a.*,
                (SELECT COUNT(*) FROM followers f WHERE f.account_id = a.id AND f.accepted = 1) AS follower_count
         FROM accounts a
         ORDER BY follower_count DESC, a.username ASC"
    );
}
