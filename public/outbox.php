<?php
declare(strict_types=1);

require_once LIB_PATH . '/activity.php';

$username = sanitize_username($_GET['username'] ?? '');
if (empty($username)) {
    error_response(400, 'Missing username');
}

$account = get_account_by_username($username);
if (!$account) {
    error_response(404, 'Account not found');
}

require_once LIB_PATH . '/boosts.php';

$outboxUrl = outbox_url($username);
$page      = isset($_GET['page']);

if (!$page) {
    // Return collection stub
    $col = build_ordered_collection(
        $outboxUrl,
        account_timeline_count($account),
        $outboxUrl . '?page=true'
    );
    json_response($col);
}

// Paginated page: posts as Create, boosts as Announce, newest first. The
// cursors are account_timeline()'s. min_id walks forward from a cursor (the
// items just above it), max_id back.
$perPage  = 20;
$minId    = (string)($_GET['min_id'] ?? '');
$maxId    = (string)($_GET['max_id'] ?? '');
$timeline = account_timeline($account, $maxId !== ''
    ? ['limit' => $perPage, 'before' => $maxId]
    : ['limit' => $perPage, 'after' => $minId]);

$items = [];
foreach ($timeline['items'] as $item) {
    $items[] = $item['kind'] === 'post'
        ? post_to_create_activity($item['row'], $account)
        : sent_boost_announce($account, $item['row']);
}

$pageId  = $outboxUrl . '?page=true';
$next    = null;
$prev    = null;
$cursors = array_column($timeline['items'], 'cursor');
if (count($cursors) === $perPage) {
    $next = $outboxUrl . '?page=true&max_id=' . end($cursors);
}
if ($cursors !== []) {
    $prev = $outboxUrl . '?page=true&min_id=' . $cursors[0];
}

$col = build_ordered_collection_page($pageId, $outboxUrl, $items, $next, $prev);
json_response($col);
