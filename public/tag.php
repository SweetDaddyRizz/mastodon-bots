<?php
declare(strict_types=1);

require_once LIB_PATH . '/activity.php';

$tag = strtolower(trim($_GET['tag'] ?? ''));
if (empty($tag)) {
    error_response(400, 'Missing tag');
}

if (wants_activitypub()) {
    // Return AP OrderedCollection for hashtag
    $total = (int)(db_get(
        "SELECT COUNT(*) as c FROM hashtags h
         JOIN posts p ON p.id = h.post_id
         WHERE h.tag = ? AND p.deleted_at IS NULL AND p.visibility = 'public'",
        [$tag]
    )['c'] ?? 0);

    $tagUrl = base_url() . '/tags/' . urlencode($tag);
    $col    = build_ordered_collection($tagUrl, $total);
    json_response($col);
}

// HTML tag page
[$olderSql, $olderParams] = older_than_condition((string)($_GET['max_id'] ?? ''));
$posts = db_all(
    post_card_select() . "
     JOIN hashtags h ON h.post_id = p.id
     WHERE h.tag = ? AND p.deleted_at IS NULL AND p.visibility = 'public'" . $olderSql . "
     ORDER BY p.published_at DESC, p.id DESC
     LIMIT 41",
    [$tag, ...$olderParams]
);
$olderUrl = null;
if (count($posts) > 40) {
    array_pop($posts);
    $olderUrl = base_url() . '/tags/' . urlencode($tag) . '?max_id=' . end($posts)['id'];
}

foreach ($posts as &$post) {
    $post['attachments'] = load_post_attachments((int)$post['id']);
}
unset($post);

$pageTitle  = '#' . $tag;
$robotsMeta = 'noindex,follow';
require BASE_PATH . '/templates/tag.php';
