<?php
declare(strict_types=1);

/**
 * Health check for the Docker healthcheck and outside uptime monitors:
 *
 *     https://your.domain/health
 *
 * 200 when the database answers and the delivery queue is moving; 503 when
 * the database is unavailable or deliveries have waited longer than
 * QUEUE_STALL_SECONDS (usually: the queue drainer has stopped). Reports
 * nothing beyond the queue delay.
 */

require_once LIB_PATH . '/deliver.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

try {
    $delay = queue_delay_seconds();
} catch (Throwable $e) {
    error_log('health: database unavailable: ' . $e->getMessage());
    http_response_code(503);
    echo json_encode(['status' => 'error', 'database' => 'unavailable']), "\n";
    return;
}

$stalled = $delay >= QUEUE_STALL_SECONDS;
http_response_code($stalled ? 503 : 200);
echo json_encode([
    'status'              => $stalled ? 'queue_stalled' : 'ok',
    'database'            => 'ok',
    'queue_delay_seconds' => $delay,
]), "\n";
