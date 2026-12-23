<?php
declare(strict_types=1);

/**
 * Web cron entry point for the delivery queue: the same work bin/queue.php
 * does, for hosting without shell access. Point a web cron service at
 *
 *     https://your.domain/cron/queue?key=<cron_key>
 *
 * once a minute; the URL is shown in admin Settings.
 *
 * Answers 404 on a bad or missing key, so probing the path reveals nothing.
 */

require_once LIB_PATH . '/deliver.php';
require_once LIB_PATH . '/quotes.php';

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

$key = (string) ($_GET['key'] ?? '');
if ($key === '' || !hash_equals(cron_key(), $key)) {
    http_response_code(404);
    echo "404 Not Found\n";
    return;
}

// A cron service that gives up waiting must not abort a delivery in flight.
ignore_user_abort(true);

$lock = queue_acquire_worker_slot();
if ($lock === null) {
    echo "busy\n"; // every worker slot in use; nothing to do
    return;
}

repair_quotes();
$stats = drain_delivery_queue();

flock($lock, LOCK_UN);
fclose($lock);

echo json_encode($stats, JSON_UNESCAPED_SLASHES), "\n";
