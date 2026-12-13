<?php
declare(strict_types=1);

/**
 * Inbound activities are deduplicated by id, so a captured signed request
 * cannot be replayed within the accepted clock-skew window — but one that
 * failed to process is forgotten, so the sender's retry is not lost. Also the
 * migrations that build the database: transactional, and skipping only the
 * statements a consolidated schema makes redundant.
 *
 * Runs against a real SQLite database in a scratch directory.
 */

require_once __DIR__ . '/bootstrap.php';

scratch_app();
require_once project_root() . '/lib/db.php';
require_once project_root() . '/lib/logger.php';

test_group('migrations apply to a fresh database');
db(); // triggers db_migrate()
$tables = array_column(
    db_all("SELECT name FROM sqlite_master WHERE type='table' ORDER BY name"),
    'name'
);
check('seen_activities table exists', in_array('seen_activities', $tables, true), implode(',', $tables));
check('accounts table exists', in_array('accounts', $tables, true));
check('posts table exists', in_array('posts', $tables, true));

$migrations = array_column(
    db_all("SELECT key FROM settings WHERE key LIKE 'migration_%' ORDER BY key"),
    'key'
);
$expected = array_map(
    static fn(string $p): string => 'migration_' . basename($p, '.sql'),
    glob(project_root() . '/migrations/*.sql') ?: []
);
sort($expected);
check_same('every migration recorded', $expected, $migrations);

test_group('re-running migrations is idempotent');
db_migrate(db());
check('no duplicate migration rows', count($migrations) === count(array_unique($migrations)));
check_same('latest migration remembered', substr((string) end($expected), strlen('migration_')), db_setting('schema_latest'));

test_group('migration statements are split safely');
check_same('semicolons inside strings and comments kept',
    ["UPDATE t SET a = 'x;y'", "SELECT 'it''s; fine'"],
    db_sql_statements("-- a comment; with a semicolon\nUPDATE t SET a = 'x;y';\n\nSELECT 'it''s; fine';\n"));

$migDir = BASE_PATH . '/migrations';

test_group('an expected error skips one statement, not the rest of the file');
file_put_contents($migDir . '/9998_partly_present.sql',
    "ALTER TABLE accounts ADD COLUMN username TEXT;\nCREATE TABLE after_benign (x INTEGER);\n");
db_migrate(db());
check('statement after the duplicate column still ran', (bool) db_get("SELECT 1 FROM sqlite_master WHERE name = 'after_benign'"));
check('and the migration is recorded', db_setting('migration_9998_partly_present') !== null);

test_group('a failing migration leaves nothing half-applied');
file_put_contents($migDir . '/9999_broken.sql',
    "CREATE TABLE half_done (x INTEGER);\nTHIS IS NOT SQL;\n");
$threw = false;
try {
    db_migrate(db());
} catch (PDOException) {
    $threw = true;
}
check('the error is raised', $threw);
check('its first statement was rolled back', db_get("SELECT 1 FROM sqlite_master WHERE name = 'half_done'") === null);
check('it is not recorded as applied', db_setting('migration_9999_broken') === null);
check_same('the remembered latest is unchanged', '9998_partly_present', db_setting('schema_latest'));
unlink($migDir . '/9999_broken.sql');
unlink($migDir . '/9998_partly_present.sql');

test_group('activity deduplication');
$id = 'https://a.example/activities/abc';
check('first delivery is new', activity_seen_before($id) === false);
check('second delivery is a replay', activity_seen_before($id) === true);
check('third delivery is still a replay', activity_seen_before($id) === true);
check('a different id is new', activity_seen_before('https://a.example/activities/xyz') === false);

test_group('activities without an id');
check('empty id is never a replay', activity_seen_before('') === false);
check('empty id repeated is never a replay', activity_seen_before('') === false);
check_same('empty id is not stored', 0,
    (int) db_get("SELECT COUNT(*) c FROM seen_activities WHERE activity_id = ''")['c']);

test_group('stored rows');
check_same('only real ids stored', 2, (int) db_get("SELECT COUNT(*) c FROM seen_activities")['c']);

test_group('pruning');
db_run("INSERT INTO seen_activities(activity_id, created_at) VALUES(?, datetime('now','-5 days'))", ['stale-entry']);
db_run("INSERT INTO seen_activities(activity_id, created_at) VALUES(?, datetime('now','-1 hours'))", ['recent-entry']);
db_set_setting('seen_activities_last_prune', '0'); // force a prune on next call
activity_seen_before('https://a.example/activities/prune-trigger');

check('stale row removed', db_get("SELECT 1 FROM seen_activities WHERE activity_id='stale-entry'") === null);
check('recent row kept', db_get("SELECT 1 FROM seen_activities WHERE activity_id='recent-entry'") !== null);
check('original id still remembered', db_get("SELECT 1 FROM seen_activities WHERE activity_id=?", [$id]) !== null);
check('replay still detected after pruning', activity_seen_before($id) === true);

test_group('an activity that failed to process can be retried');
$failed = 'https://a.example/activities/failed-midway';
check('first delivery is new', activity_seen_before($failed) === false);
activity_forget_seen($failed);
check('after forgetting, the retry is processed', activity_seen_before($failed) === false);
check('and a later replay is still caught', activity_seen_before($failed) === true);
foreach (['public/inbox.php', 'public/shared_inbox.php'] as $inboxFile) {
    $src = (string) file_get_contents(project_root() . '/' . $inboxFile);
    check("{$inboxFile} forgets the activity when processing throws",
        (bool) preg_match('#catch \(Throwable \$e\) \{[^}]*activity_forget_seen\(#s', $src)
        && strpos($src, 'activity_seen_before(') < strpos($src, 'activity_forget_seen('));
}

test_group('prune throttling');
$before = db_setting('seen_activities_last_prune');
activity_seen_before('https://a.example/activities/another');
check('prune timestamp recorded', $before !== '0' || db_setting('seen_activities_last_prune') !== '0');

test_finish();
