<?php
declare(strict_types=1);

require_once LIB_PATH . '/activity.php';

$username = sanitize_username($_GET['username'] ?? '');
if (empty($username)) {
    error_response(400, 'Missing username');
}

$account = get_account_by_username($username);
if (!$account) {
    http_response_code(404);
    // Return 404 as AP JSON or HTML depending on client
    if (wants_activitypub()) {
        json_response(['error' => 'Not found'], 404);
    }
    require BASE_PATH . '/templates/layout.php';
    exit;
}

// Serve ActivityPub JSON if requested
if (wants_activitypub()) {
    $actor = build_actor($account);
    json_response($actor);
}

// Redirect /users/{username} HTML requests to /@{username}
if (($_GET['_route'] ?? '') !== 'profile') {
    header('Location: ' . profile_url($username), true, 301);
    exit;
}

// Otherwise serve HTML profile: posts and boosts. Replies live in their thread
// on the status page, so the default tab leaves them out, as Mastodon does.
require_once LIB_PATH . '/boosts.php';
$withReplies = !empty($_GET['with_replies']);
$timeline    = account_timeline($account, [
    'replies' => $withReplies,
    'before'  => (string)($_GET['max_id'] ?? ''),
]);
$olderUrl = null;
if ($timeline['more']) {
    $olderUrl = profile_url($username) . '?' . http_build_query(
        ($withReplies ? ['with_replies' => 1] : []) + ['max_id' => end($timeline['items'])['cursor']]
    );
}

$boostedBy = $account['display_name'] ?: $account['username'];
$posts = [];
foreach ($timeline['items'] as $item) {
    if ($item['kind'] === 'post') {
        $posts[] = ['post' => $item['row']];
    } elseif (isset($item['post'])) {
        $posts[] = ['post' => $item['post'] + ['boost_id' => $item['row']['id'], 'boosted_by' => $boostedBy]];
    } else {
        $posts[] = ['remote' => $item['row'] + ['boosted_by' => $boostedBy]];
    }
}
foreach ($posts as &$entry) {
    if (isset($entry['post'])) {
        $entry['post']['attachments'] = load_post_attachments((int)$entry['post']['id']);
    }
}
unset($entry);

require BASE_PATH . '/templates/profile.php';
