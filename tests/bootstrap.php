<?php
declare(strict_types=1);

/**
 * Minimal test harness — no external dependencies.
 *
 * Each test file is run in its own PHP process by tests/run.php, so static
 * caches, constants, and the default timezone stay isolated between files.
 */

$GLOBALS['__tests'] = ['pass' => 0, 'fail' => 0, 'failures' => []];

// Stream results as they happen rather than batching them at exit, so a hanging
// or crashing test still shows everything that passed before it.
ob_implicit_flush(true);
while (ob_get_level() > 0) {
    ob_end_flush();
}

// Code under test may start sessions; give them a writable save path. Note that
// session_start()/session_regenerate_id() cannot succeed once output has been
// flushed, so tests that exercise them silence those CLI-only diagnostics at the
// call site (see test_auth.php).
ini_set('session.save_path', sys_get_temp_dir());

function test_group(string $name): void
{
    echo "  \033[1m{$name}\033[0m\n";
}

function check(string $name, bool $ok, string $detail = ''): void
{
    if ($ok) {
        $GLOBALS['__tests']['pass']++;
        echo "    \033[32mok\033[0m   {$name}\n";
        return;
    }
    $GLOBALS['__tests']['fail']++;
    $GLOBALS['__tests']['failures'][] = $name . ($detail !== '' ? " — {$detail}" : '');
    echo "    \033[31mFAIL\033[0m {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
}

function check_same(string $name, mixed $expected, mixed $actual): void
{
    check(
        $name,
        $expected === $actual,
        $expected === $actual ? '' : 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true)
    );
}

/**
 * Print the summary and exit with a non-zero status if anything failed.
 */
function test_finish(): never
{
    $t = $GLOBALS['__tests'];
    echo "\n  {$t['pass']} passed, {$t['fail']} failed\n";
    exit($t['fail'] > 0 ? 1 : 0);
}

function project_root(): string
{
    return dirname(__DIR__);
}

/**
 * Create an isolated scratch application directory with its own database, and
 * define BASE_PATH to point at it. Must be called before requiring lib/db.php.
 */
function scratch_app(): string
{
    if (defined('BASE_PATH')) {
        return BASE_PATH;
    }

    $dir = sys_get_temp_dir() . '/mastodon-bot-tests-' . bin2hex(random_bytes(6));
    mkdir($dir . '/data', 0750, true);
    mkdir($dir . '/migrations', 0750, true);

    foreach (glob(project_root() . '/migrations/*.sql') ?: [] as $sql) {
        copy($sql, $dir . '/migrations/' . basename($sql));
    }

    define('BASE_PATH', $dir);
    define('LIB_PATH', project_root() . '/lib');

    // Best-effort in-process cleanup. SQLite closes its connection (recreating
    // -wal/-shm) after shutdown functions run, so run.php sweeps any remainder
    // once the process has fully exited.
    register_shutdown_function(static fn(): bool => remove_tree($dir));

    return $dir;
}

/**
 * Recursively delete a directory. Returns true when nothing is left behind.
 */
function remove_tree(string $dir): bool
{
    if (!is_dir($dir)) {
        return true;
    }

    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir . '/' . $entry;
        is_dir($path) ? remove_tree($path) : @unlink($path);
    }

    return @rmdir($dir);
}

/** Glob pattern matching every scratch directory this suite creates. */
function scratch_glob(): string
{
    return sys_get_temp_dir() . '/mastodon-bot-tests-*';
}

/**
 * Load a subset of the library without booting the whole front controller.
 */
function load_lib(string ...$files): void
{
    foreach ($files as $f) {
        require_once project_root() . '/lib/' . $f;
    }
}

/**
 * Extract a top-level function definition from a source file so template or
 * script logic can be exercised in isolation. Returns the PHP source.
 */
function extract_source(string $relativePath, string $from, string $to): string
{
    $src = file_get_contents(project_root() . '/' . $relativePath);
    if ($src === false) {
        throw new RuntimeException("Cannot read {$relativePath}");
    }
    $start = strpos($src, $from);
    $end   = strpos($src, $to, $start === false ? 0 : $start);
    if ($start === false || $end === false) {
        throw new RuntimeException("Markers not found in {$relativePath}");
    }
    return substr($src, $start, $end - $start);
}
