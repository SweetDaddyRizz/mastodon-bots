<?php
declare(strict_types=1);

/**
 * Drain the outbound delivery queue. Run once a minute from cron:
 *
 *     * * * * * php /path/to/bin/queue.php
 *
 * Fan-out deliveries (posts, profile updates, Move) are queued by
 * deliver_to_followers() and sent here, so a slow or dead inbox never holds a
 * web request open. Single-target deliveries — Accept, Reject, Follow, relay
 * operations — are still sent inline by the request that triggers them.
 *
 * Runs may overlap: each takes one of `queue_max_workers` lock slots, so a
 * batch that outlasts its minute never blocks the next run — it only uses up a
 * slot. Rows are claimed atomically, so parallel workers never share a row.
 * A run that finds every slot busy exits quietly.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

define('BASE_PATH', dirname(__DIR__));
require_once BASE_PATH . '/lib/deliver.php';

$lock = null;
for ($slot = 1, $slots = queue_max_workers(); $slot <= $slots; $slot++) {
    $lockPath = BASE_PATH . '/data/queue.lock.' . $slot;
    $handle   = fopen($lockPath, 'c');
    if ($handle === false) {
        fwrite(STDERR, "queue: cannot open {$lockPath}\n");
        exit(1);
    }
    if (flock($handle, LOCK_EX | LOCK_NB)) {
        $lock = $handle;
        break;
    }
    fclose($handle);
}

// Every worker slot is busy: the queue is already being drained as fast as the
// configured concurrency allows.
if ($lock === null) {
    exit(0);
}

try {
    $stats = drain_delivery_queue();
} catch (Throwable $e) {
    fwrite(STDERR, 'queue: ' . $e->getMessage() . "\n");
    flock($lock, LOCK_UN);
    exit(1);
}

// Silent on an idle queue so cron does not mail a message every minute.
if (array_sum($stats) > 0) {
    echo 'queue: ' . json_encode($stats, JSON_UNESCAPED_SLASHES) . "\n";
}

flock($lock, LOCK_UN);
