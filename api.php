<?php
declare(strict_types=1);

/**
 * Bot Posting REST API
 * Auth: HTTP Basic (username = bot username, password = bot password)
 *
 * POST /api/post       - Create a post
 * POST /api/media      - Upload media attachment (multipart/form-data)
 * DELETE /api/post     - Delete a post (?post_id=)
 * PUT /api/post        - Edit a post (?post_id=)
 * GET /api/posts       - List recent posts for this bot
 * POST /api/boost      - Boost a post, here or on another server
 * POST /api/unboost    - Undo a boost
 * GET /api/boosts      - List this bot's recent boosts
 * POST /api/follow     - Follow a remote account
 * POST /api/unfollow   - Unfollow
 * POST /api/block      - Block
 * POST /api/unblock    - Unblock
 *
 * GET /api/public/posts - Any bot's public posts, no auth (lib/public_posts.php)
 */

require_once LIB_PATH . '/activity.php';
require_once LIB_PATH . '/autolink.php';
require_once LIB_PATH . '/boosts.php';
require_once LIB_PATH . '/deliver.php';
require_once LIB_PATH . '/http_sig.php';
require_once LIB_PATH . '/logger.php';
require_once LIB_PATH . '/media_helper.php';
require_once LIB_PATH . '/posting.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$apiPath = $_GET['_api_path'] ?? '';
$method  = $_SERVER['REQUEST_METHOD'];

// Public, read-only endpoints are served before authentication.
if ($apiPath === 'public/posts') {
    api_public_posts($method);
}

// Authenticate via HTTP Basic
$account = api_authenticate();

// Route
if ($apiPath === 'post' && $method === 'POST') {
    api_create_post($account);
} elseif ($apiPath === 'post' && $method === 'PUT') {
    api_edit_post($account);
} elseif ($apiPath === 'post' && $method === 'DELETE') {
    api_delete_post($account);
} elseif ($apiPath === 'posts' && $method === 'GET') {
    api_list_posts($account);
} elseif ($apiPath === 'media' && $method === 'POST') {
    api_upload_media($account);
} elseif ($apiPath === 'boost' && $method === 'POST') {
    api_boost($account);
} elseif ($apiPath === 'unboost' && $method === 'POST') {
    api_unboost($account);
} elseif ($apiPath === 'boosts' && $method === 'GET') {
    api_list_boosts($account);
} elseif ($apiPath === 'follow' && $method === 'POST') {
    api_follow($account);
} elseif ($apiPath === 'unfollow' && $method === 'POST') {
    api_unfollow($account);
} elseif ($apiPath === 'block' && $method === 'POST') {
    api_block($account);
} elseif ($apiPath === 'unblock' && $method === 'POST') {
    api_unblock($account);
} else {
    http_response_code(404);
    echo json_encode(['error' => 'Unknown endpoint']);
    exit;
}

function api_authenticate(): array {
    $user = $_SERVER['PHP_AUTH_USER'] ?? '';
    $pass = $_SERVER['PHP_AUTH_PW']   ?? '';

    if (empty($user) || empty($pass)) {
        http_response_code(401);
        header('WWW-Authenticate: Basic realm="ActivityPub Bot API"');
        echo json_encode(['error' => 'Authentication required']);
        exit;
    }

    $account = get_account_by_username($user);

    if (!verify_account_password($account, $pass)) {
        http_response_code(401);
        echo json_encode(['error' => 'Invalid credentials']);
        exit;
    }

    return $account;
}

function api_create_post(array $account): void {
    $data = request_json();

    $content    = trim($data['content']         ?? '');
    $cw         = trim($data['content_warning'] ?? '');
    $visibility = $data['visibility']            ?? 'public';
    $inReplyTo  = trim($data['in_reply_to']      ?? '');
    $quoteUrl   = trim($data['quote_url']        ?? '');
    $language   = trim($data['language']         ?? 'en') ?: 'en';
    $mediaIds   = array_filter(array_map('intval', (array)($data['media_ids'] ?? [])));

    if (!in_array($visibility, ['public','unlisted','private','direct'], true)) {
        $visibility = 'public';
    }

    if (empty($content) && empty($mediaIds)) {
        http_response_code(422);
        echo json_encode(['error' => 'content or media_ids required']);
        exit;
    }

    $created = create_post($account, [
        'content'         => $content,
        'content_warning' => $cw,
        'visibility'      => $visibility,
        'in_reply_to'     => $inReplyTo,
        'quote_url'       => $quoteUrl,
        'language'        => $language,
        'media_ids'       => $mediaIds,
    ]);

    echo json_encode(['id' => $created['id'], 'activity_id' => $created['activity_id'], 'status' => 'created']);
}

function api_edit_post(array $account): void {
    $postId = isset($_GET['post_id']) ? (int)$_GET['post_id'] : 0;
    $data   = request_json();
    $post   = db_get("SELECT * FROM posts WHERE id = ? AND account_id = ?", [$postId, $account['id']]);

    if (!$post) {
        http_response_code(404);
        echo json_encode(['error' => 'Post not found']);
        exit;
    }

    $content = trim($data['content'] ?? $post['content_raw']);
    $cw      = trim($data['content_warning'] ?? $post['content_warning']);

    edit_post($account, $post, $content, $cw);

    echo json_encode(['id' => $postId, 'status' => 'updated']);
}

function api_delete_post(array $account): void {
    $postId = isset($_GET['post_id']) ? (int)$_GET['post_id'] : 0;
    $post   = db_get("SELECT * FROM posts WHERE id = ? AND account_id = ?", [$postId, $account['id']]);

    if (!$post) {
        http_response_code(404);
        echo json_encode(['error' => 'Post not found']);
        exit;
    }

    delete_post($account, $post);

    echo json_encode(['id' => $postId, 'status' => 'deleted']);
}

function api_boost(array $account): void {
    $url = trim((string)(request_json()['url'] ?? ''));

    try {
        $boost = boost_post($account, $url);
    } catch (InvalidArgumentException $e) {
        http_response_code(422);
        echo json_encode(['error' => $e->getMessage()]);
        exit;
    }

    echo json_encode(['id' => (int)$boost['id'], 'activity_id' => $boost['activity_id'],
                      'object_id' => $boost['object_id'], 'status' => 'boosted']);
}

function api_unboost(array $account): void {
    $data  = request_json();
    $boost = isset($data['id'])
        ? db_get("SELECT * FROM sent_boosts WHERE id = ? AND account_id = ?", [(int)$data['id'], $account['id']])
        : find_sent_boost($account, (string)($data['url'] ?? ''));

    if (!$boost) {
        http_response_code(404);
        echo json_encode(['error' => 'Boost not found']);
        exit;
    }

    unboost_post($account, $boost);
    echo json_encode(['id' => (int)$boost['id'], 'object_id' => $boost['object_id'], 'status' => 'unboosted']);
}

function api_list_boosts(array $account): void {
    $limit  = min((int)($_GET['limit'] ?? 20), 100);
    $boosts = db_all(
        "SELECT id, activity_id, object_id, url, author_uri, created_at
         FROM sent_boosts WHERE account_id = ? ORDER BY created_at DESC, id DESC LIMIT ?",
        [$account['id'], $limit]
    );
    echo json_encode(['boosts' => $boosts]);
}

function api_list_posts(array $account): void {
    $limit = min((int)($_GET['limit'] ?? 20), 100);
    $posts = db_all(
        "SELECT id, activity_id, content_raw, content_warning, visibility, published_at, updated_at
         FROM posts WHERE account_id = ? AND deleted_at IS NULL ORDER BY published_at DESC LIMIT ?",
        [$account['id'], $limit]
    );
    echo json_encode(['posts' => $posts]);
}

function api_public_posts(string $method): never {
    require_once LIB_PATH . '/public_posts.php';

    if ($method !== 'GET' && $method !== 'HEAD') {
        header('Allow: GET, HEAD');
        error_response(405, 'Method not allowed');
    }

    $retryAfter = public_rate_limit_hit($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    if ($retryAfter !== null) {
        header('Retry-After: ' . $retryAfter);
        error_response(429, 'Rate limit exceeded');
    }

    $username = sanitize_username((string) ($_GET['account'] ?? ''));
    if ($username === '') {
        error_response(400, 'account is required');
    }
    $account = get_account_by_username($username);
    if (!$account) {
        error_response(404, 'Account not found');
    }

    try {
        $result = public_posts_list($account, $_GET);
    } catch (InvalidArgumentException $e) {
        error_response(400, $e->getMessage());
    }

    json_response($result, 200, 'application/json');
}

function api_upload_media(array $account): void {
    if (empty($_FILES['file'])) {
        http_response_code(422);
        echo json_encode(['error' => 'No file uploaded (field name: file)']);
        exit;
    }

    $altText = trim($_POST['alt_text'] ?? '');

    try {
        $id  = handle_media_upload($_FILES['file'], (int)$account['id'], $altText);
        $att = db_get("SELECT * FROM media_attachments WHERE id = ?", [$id]);
        echo json_encode(['id' => $id, 'url' => $att['file_url'], 'mime_type' => $att['mime_type']]);
    } catch (RuntimeException $e) {
        http_response_code(422);
        echo json_encode(['error' => $e->getMessage()]);
    }
}

function api_follow(array $account): void {
    $data      = request_json();
    $targetUri = trim($data['actor_uri'] ?? '');

    if (empty($targetUri)) {
        http_response_code(422);
        echo json_encode(['error' => 'actor_uri required']);
        exit;
    }

    $actor = fetch_remote_actor($targetUri, $account);
    if (!$actor) {
        http_response_code(422);
        echo json_encode(['error' => 'Could not fetch actor']);
        exit;
    }

    $followActivity = build_follow($account, $actor['id']);

    db_run(
        "INSERT OR IGNORE INTO following (account_id, following_uri, following_inbox, shared_inbox, accepted, follow_activity_id) VALUES (?, ?, ?, ?, 0, ?)",
        [$account['id'], $actor['id'], $actor['inbox'] ?? '', $actor['endpoints']['sharedInbox'] ?? '', $followActivity['id']]
    );

    deliver_to_actor($followActivity, $account, $actor['id']);

    echo json_encode(['status' => 'follow_sent', 'target' => $actor['id']]);
}

function api_unfollow(array $account): void {
    $data      = request_json();
    $targetUri = trim($data['actor_uri'] ?? '');

    if (!empty($targetUri)) {
        $undo = build_unfollow($account, $targetUri);
        deliver_to_actor($undo, $account, $targetUri);
        db_run("DELETE FROM following WHERE account_id = ? AND following_uri = ?", [$account['id'], $targetUri]);
    }

    echo json_encode(['status' => 'unfollowed']);
}

function api_block(array $account): void {
    $data      = request_json();
    $targetUri = trim($data['actor_uri'] ?? '');

    if (!empty($targetUri)) {
        db_run("INSERT OR IGNORE INTO blocks (account_id, target_uri) VALUES (?, ?)", [$account['id'], $targetUri]);
        db_run("DELETE FROM followers WHERE account_id = ? AND follower_uri = ?", [$account['id'], $targetUri]);
        $block = build_block($account, $targetUri);
        deliver_to_actor($block, $account, $targetUri);
    }

    echo json_encode(['status' => 'blocked']);
}

function api_unblock(array $account): void {
    $data      = request_json();
    $targetUri = trim($data['actor_uri'] ?? '');

    if (!empty($targetUri)) {
        $unblock = build_unblock($account, $targetUri);
        deliver_to_actor($unblock, $account, $targetUri);
        db_run("DELETE FROM blocks WHERE account_id = ? AND target_uri = ?", [$account['id'], $targetUri]);
    }

    echo json_encode(['status' => 'unblocked']);
}
