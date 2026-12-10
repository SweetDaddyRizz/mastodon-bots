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

// Otherwise serve HTML profile. Replies live in their thread on the status
// page, so the default tab leaves them out, as Mastodon does.
$withReplies = !empty($_GET['with_replies']);
[$olderSql, $olderParams] = older_than_condition((string)($_GET['max_id'] ?? ''));
$posts = db_all(
    post_card_select() . "
     WHERE p.account_id = ? AND p.deleted_at IS NULL AND p.visibility IN ('public','unlisted')"
     . ($withReplies ? '' : " AND COALESCE(p.in_reply_to_id, '') = ''") . $olderSql . "
     ORDER BY p.published_at DESC, p.id DESC
     LIMIT 21",
    [$account['id'], ...$olderParams]
);
$olderUrl = null;
if (count($posts) > 20) {
    array_pop($posts);
    $olderUrl = profile_url($username) . '?' . http_build_query(
        ($withReplies ? ['with_replies' => 1] : []) + ['max_id' => end($posts)['id']]
    );
}

foreach ($posts as &$post) {
    $post['attachments'] = load_post_attachments((int)$post['id']);
}
unset($post);

require BASE_PATH . '/templates/profile.php';
