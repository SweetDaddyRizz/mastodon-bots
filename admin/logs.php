<?php
declare(strict_types=1);

// $adminSegs: ['logs'], ['logs','N'], ['logs','clear'], ['logs','N','clear'],
//             ['logs','replay'], ['logs','N','replay']
$seg1   = $adminSegs[1] ?? '';
$seg2   = $adminSegs[2] ?? '';
$botId  = is_numeric($seg1) ? (int)$seg1 : null;
$action = in_array($seg2, ['clear', 'replay'], true) ? $seg2
    : (in_array($seg1, ['clear', 'replay'], true) ? $seg1 : '');

$logsUrl = static fn(?int $botId): string => admin_url('logs' . ($botId ? '/' . $botId : ''));

// The view filters ride along on the clear/replay form URLs, so the page
// comes back filtered the same way afterwards.
$filterQuery = array_filter([
    'direction'  => $_GET['direction'] ?? '',
    'event_type' => $_GET['event_type'] ?? '',
    'failed'     => !empty($_GET['failed']) ? '1' : '',
], static fn($v) => $v !== '');

if ($action === 'clear' && is_post()) {
    csrf_verify();
    $cleared = log_clear_all($botId ?: null);
    redirect($logsUrl($botId) . '?' . http_build_query($filterQuery + ['cleared' => $cleared]));
}

if ($action === 'replay' && is_post()) {
    csrf_verify();
    $hours = (int)($_POST['hours'] ?? 24);
    $stats = replay_failed_deliveries($hours, $botId ?: null);
    redirect($logsUrl($botId) . '?' . http_build_query($filterQuery + [
        'replayed'  => $stats['delivered'],
        'attempted' => $stats['attempted'],
        'hours'     => $stats['hours'],
        'remaining' => $stats['remaining'],
    ]));
}

$direction = $_GET['direction'] ?? '';
$eventType = $_GET['event_type'] ?? '';
$failedOnly = !empty($_GET['failed']);
$logLimit  = 200;
$logs      = log_get_recent($logLimit, $botId ?: null, $direction, $eventType, $failedOnly);
$accounts  = get_all_accounts();

require BASE_PATH . '/templates/admin/logs.php';
