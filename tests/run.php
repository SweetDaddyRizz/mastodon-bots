<?php
declare(strict_types=1);

/**
 * Test runner. Executes every tests/test_*.php in its own process.
 *
 *   php tests/run.php            # run everything
 *   php tests/run.php signature  # run files matching a substring
 */

$filter = $argv[1] ?? '';
$files  = glob(__DIR__ . '/test_*.php') ?: [];
sort($files);

if ($filter !== '') {
    $files = array_values(array_filter(
        $files,
        static fn(string $f): bool => str_contains(basename($f), $filter)
    ));
}

if ($files === []) {
    fwrite(STDERR, "No test files matched" . ($filter !== '' ? " '{$filter}'" : '') . ".\n");
    exit(1);
}

$php      = PHP_BINARY;
$failed   = [];
$started  = microtime(true);

require_once __DIR__ . '/bootstrap.php';

foreach ($files as $file) {
    echo "\n\033[1m▶ " . basename($file) . "\033[0m\n";
    $cmd = escapeshellarg($php) . ' ' . escapeshellarg($file);
    passthru($cmd, $code);
    if ($code !== 0) {
        $failed[] = basename($file);
    }

    // The child has exited, so SQLite no longer holds -wal/-shm files open and
    // any scratch database directory can be removed for real.
    foreach (glob(scratch_glob()) ?: [] as $leftover) {
        remove_tree($leftover);
    }
}

$elapsed = number_format(microtime(true) - $started, 2);
$total   = count($files);

echo "\n" . str_repeat('─', 52) . "\n";
if ($failed === []) {
    echo "\033[32mAll {$total} test file(s) passed\033[0m in {$elapsed}s\n";
    exit(0);
}

echo "\033[31m" . count($failed) . " of {$total} test file(s) failed\033[0m in {$elapsed}s\n";
foreach ($failed as $f) {
    echo "  - {$f}\n";
}
exit(1);
