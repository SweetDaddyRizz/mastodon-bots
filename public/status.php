<?php
declare(strict_types=1);

require_once LIB_PATH . '/activity.php';

$username = sanitize_username($_GET['username'] ?? '');
$statusId = $_GET['status_id'] ?? '';

if (empty($username) || empty($statusId)) {
    error_response(404, 'Not found');
}

$account = get_account_by_username($username);
if (!$account) {
    error_response(404, 'Not found');
}

// activity_id is the full URL
$activityId = actor_url($username) . '/statuses/' . $statusId;
$post = db_get(
    post_card_select() . " WHERE p.activity_id = ? AND p.account_id = ? AND p.deleted_at IS NULL",
    [$activityId, $account['id']]
);

if (!$post) {
    error_response(404, 'Not found');
}

// Serve ActivityPub JSON if requested
if (wants_activitypub()) {
    $attachments = load_post_attachments((int)$post['id']);
    $tags        = load_post_tags((int)$post['id']);
    $note        = build_note($post, $account, $attachments, $tags);
    json_response($note);
}

// Redirect /users/… to /@… for browsers
if (!str_starts_with($_SERVER['REQUEST_URI'] ?? '', '/@')) {
    header('Location: ' . profile_url($username) . '/' . rawurlencode($statusId), true, 301);
    exit;
}

// HTML: render post page
$post['attachments'] = load_post_attachments((int)$post['id']);

// The rest of the thread, as far as it is local and public.
$_ancestors   = load_thread_ancestors($post);
$_descendants = load_thread_descendants($post);
foreach ([&$_ancestors, &$_descendants] as &$_list) {
    foreach ($_list as &$_p) {
        $_p['attachments'] = load_post_attachments((int)$_p['id']);
    }
    unset($_p);
}
unset($_list);

// Behind a content warning the title, description and link preview show the
// warning, never the post.
$_sensitive = !empty($post['content_warning']);
$_teaser    = $_sensitive
    ? 'Content warning: ' . $post['content_warning']
    : html_entity_decode(strip_tags($post['content_html']), ENT_QUOTES | ENT_HTML5, 'UTF-8');
$_teaser    = trim(preg_replace('/\s+/u', ' ', $_teaser));
$pageTitle  = ($account['display_name'] ?: $account['username']) . ': '
            . (mb_strlen($_teaser) > 80 ? mb_substr($_teaser, 0, 79) . '…' : $_teaser);
$metaDesc   = meta_description($_sensitive ? $_teaser : $post['content_html']);
$_ogImage = null;
$_ogVideo = null;
if (!$_sensitive) {
    foreach ($post['attachments'] as $_att) {
        if ($_ogImage === null && str_starts_with($_att['mime_type'], 'image/')) {
            $_ogImage = $_att;
        } elseif ($_ogVideo === null && str_starts_with($_att['mime_type'], 'video/')) {
            $_ogVideo = $_att;
        }
    }
}
$_fallbackImage = account_header_url($account) ?? account_avatar_url($account);

$_postUrl = profile_url($username) . '/' . rawurlencode($statusId);

$headTags  = '<link rel="canonical" href="' . h($_postUrl) . '">' . "\n";
$headTags .= '<link rel="alternate" type="application/activity+json" href="' . h($activityId) . '">' . "\n";
if (!empty($account['fediverse_creator'])) {
    $headTags .= '<meta name="fediverse:creator" content="' . h($account['fediverse_creator']) . '">' . "\n";
}
$headTags .= social_meta_tags([
    'type'           => 'article',
    'title'          => $pageTitle,
    'description'    => $metaDesc,
    'url'            => $_postUrl,
    'image'          => $_ogImage['file_url'] ?? $_fallbackImage,
    'image_alt'      => $_ogImage
        ? ($_ogImage['alt_text'] ?: $pageTitle)
        : (($account['display_name'] ?: $account['username']) . ' avatar'),
    'image_width'    => $_ogImage['width']  ?? null,
    'image_height'   => $_ogImage['height'] ?? null,
    'video'          => $_ogVideo['file_url'] ?? null,
    'video_type'     => $_ogVideo['mime_type'] ?? null,
    'published_time' => ap_timestamp($post['published_at'] ?? null),
    'username'       => $account['username'],
]);
// Scrolls to this post when earlier posts in the thread sit above it.
$headTags .= '<script src="' . h(asset_url('public/js/status.js')) . '" defer></script>' . "\n";

require BASE_PATH . '/templates/layout.php';

echo '<div class="status-page">';
echo '<div class="back-nav"><a href="' . h(profile_url($username)) . '" class="btn btn-secondary btn-sm">← Back to profile</a></div>';

// A jump point for screen reader heading navigation, past the site header and
// back button. The page has no other h1; replies get their own heading below.
echo '<h1 class="visually-hidden">Thread</h1>';
echo '<div class="thread">';
$_detailPost = $post;
$isDetailPage = false;
foreach ($_ancestors as $_i => $post) {
    $parentShown = $_i > 0;
    require BASE_PATH . '/templates/post_card.php';
}
$post = $_detailPost;
$isDetailPage = true;
$parentShown  = !empty($_ancestors);
require BASE_PATH . '/templates/post_card.php';
$isDetailPage = false;
$parentShown  = true;
echo '<h3 class="thread-replies-heading">Replies</h3>';
if (!$_descendants) {
    // The count includes replies from other servers, which aren't stored
    // here, so "No replies yet" would contradict it.
    echo '<div class="card empty-state">'
        . ((int)($_detailPost['replies_count'] ?? 0) > 0
            ? 'Replies from other servers aren’t shown here.'
            : 'No replies yet.')
        . '</div>';
}
foreach ($_descendants as $post) {
    require BASE_PATH . '/templates/post_card.php';
}
echo '</div>';
echo '</div>';

require BASE_PATH . '/templates/layout_end.php';
