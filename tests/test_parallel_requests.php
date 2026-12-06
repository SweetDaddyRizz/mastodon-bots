<?php
declare(strict_types=1);

/**
 * Concurrent outbound requests (url_guard_request_parallel), which the delivery
 * queue uses so one slow inbox does not hold up every delivery behind it.
 *
 * Runs against a local PHP built-in server; allowPrivate lets the guard reach it.
 */

require_once __DIR__ . '/bootstrap.php';

function db_setting(string $key, ?string $default = null): ?string { return $default; }

load_lib('url_guard.php');

// --- local server -------------------------------------------------------------

// Replies with ?status=, after sleeping ?sleep= milliseconds, echoing the method and body.
$router = tempnam(sys_get_temp_dir(), 'mastodon-bot-router-');
file_put_contents($router, <<<'PHP'
<?php
parse_str($_SERVER['QUERY_STRING'] ?? '', $q);
if (isset($q['sleep'])) usleep((int) $q['sleep'] * 1000);
http_response_code((int) ($q['status'] ?? 200));
header('Content-Type: text/plain');
echo $_SERVER['REQUEST_METHOD'] . ' ' . file_get_contents('php://input');
PHP);

$probe = stream_socket_server('tcp://127.0.0.1:0');
$port  = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
fclose($probe);

// Workers let the server answer requests in parallel (ignored on Windows).
$env = getenv();
$env['PHP_CLI_SERVER_WORKERS'] = '4';
$server = proc_open(
    [PHP_BINARY, '-S', "127.0.0.1:{$port}", $router],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipes,
    null,
    $env
);
register_shutdown_function(static function () use ($server, $router): void {
    proc_terminate($server);
    proc_close($server);
    @unlink($router);
});

for ($i = 0; $i < 50; $i++) {
    $sock = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
    if ($sock !== false) {
        fclose($sock);
        break;
    }
    usleep(100000);
}

$base = "http://127.0.0.1:{$port}/";

/** Run a batch and collect results by key. */
function run_parallel(array $requests, int $concurrency, ?int $deadline = null, bool $allowPrivate = true): array
{
    $results = [];
    $skipped = url_guard_request_parallel(
        $requests,
        static function ($key, array $result) use (&$results): void { $results[$key] = $result; },
        $concurrency,
        5,
        $deadline,
        $allowPrivate
    );
    return [$results, $skipped];
}

// --- tests ------------------------------------------------------------------

test_group('each result reaches its own key');
[$results, $skipped] = run_parallel([
    'a' => ['url' => $base . '?status=202', 'method' => 'POST', 'headers' => [], 'body' => 'payload-a'],
    'b' => ['url' => $base . '?status=500', 'method' => 'POST', 'headers' => [], 'body' => 'payload-b'],
    'c' => ['url' => $base . '?status=404', 'method' => 'GET'],
], 2);
check_same('accepted', 202, $results['a']['status'] ?? null);
check_same('server error', 500, $results['b']['status'] ?? null);
check_same('not found', 404, $results['c']['status'] ?? null);
check_same('POST body sent', 'POST payload-a', $results['a']['body'] ?? null);
check_same('GET sends no body', 'GET ', $results['c']['body'] ?? null);
check_same('nothing skipped', [], $skipped);

test_group('failures are reported, not thrown');
[$results] = run_parallel(['x' => ['url' => 'http://10.0.0.1/inbox', 'method' => 'POST', 'body' => '{}']], 4, null, false);
check_same('non-public URL is blocked', 0, $results['x']['status'] ?? null);
check('blocked URL is named', str_starts_with($results['x']['error'] ?? '', 'blocked URL'));

$probe = stream_socket_server('tcp://127.0.0.1:0');
$closed = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
fclose($probe);
[$results] = run_parallel(['y' => ['url' => "http://127.0.0.1:{$closed}/", 'method' => 'GET']], 4);
check_same('refused connection has status 0', 0, $results['y']['status'] ?? null);
check('refused connection carries an error', ($results['y']['error'] ?? '') !== '');

test_group('deadline');
$called = 0;
$skipped = url_guard_request_parallel(
    ['p' => ['url' => $base, 'method' => 'GET'], 'q' => ['url' => $base, 'method' => 'GET']],
    static function () use (&$called): void { $called++; },
    4,
    5,
    time() - 1,
    true
);
check_same('unstarted keys are returned', ['p', 'q'], $skipped);
check_same('nothing was sent', 0, $called);

test_group('concurrency');
$batch = [];
foreach (range(1, 6) as $n) {
    $batch[$n] = ['url' => $base . '?sleep=50', 'method' => 'GET'];
}
[$results] = run_parallel($batch, 1);
check_same('a limit of 1 still completes everything', 6, count($results));

if (PHP_OS_FAMILY !== 'Windows') {
    $batch = [];
    foreach (range(1, 4) as $n) {
        $batch[$n] = ['url' => $base . '?sleep=1000', 'method' => 'GET'];
    }
    $started = microtime(true);
    [$results] = run_parallel($batch, 4);
    $elapsed = microtime(true) - $started;
    check_same('all slow requests complete', 4, count($results));
    check('four 1s requests overlap', $elapsed < 2.5, sprintf('took %.2fs', $elapsed));
}

test_finish();
