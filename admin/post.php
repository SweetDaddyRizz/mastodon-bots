<?php
declare(strict_types=1);

// $adminSegs: ['post','N'], ['post','N','create'], ['post','N','P','edit'], ['post','N','P','delete'],
//             ['post','N','boost'], ['post','N','unboost']
$botId      = isset($adminSegs[1]) && is_numeric($adminSegs[1]) ? (int)$adminSegs[1] : null;
$postId     = isset($adminSegs[2]) && is_numeric($adminSegs[2]) ? (int)$adminSegs[2] : null;
$postAction = $postId ? ($adminSegs[3] ?? '') : ($adminSegs[2] ?? '');

if (!$botId) {
    redirect(admin_url('bots'));
}

$account = get_account_by_id($botId);
if (!$account) {
    redirect(admin_url('bots'));
}

// Create a post
if ($postAction === 'create' && is_post()) {
    csrf_verify();

    $content    = trim($_POST['content'] ?? '');
    $cw         = trim($_POST['content_warning'] ?? '');
    $visibility = $_POST['visibility'] ?? 'public';
    $inReplyTo  = trim($_POST['in_reply_to'] ?? '');
    $quoteUrl   = trim($_POST['quote_url'] ?? '');
    $language   = trim($_POST['language'] ?? 'en') ?: 'en';
    $mediaIds   = array_filter(array_map('intval', (array)($_POST['media_ids'] ?? [])));

    if (!in_array($visibility, ['public','unlisted','private','direct'], true)) {
        $visibility = 'public';
    }

    // A file attached in the compose form is uploaded with the post, so the
    // typed text survives. On failure the form re-renders with what was typed.
    if (!empty($_FILES['file']['name'])) {
        try {
            $mediaIds[] = handle_media_upload($_FILES['file'], (int)$account['id'], trim($_POST['alt_text'] ?? ''));
        } catch (RuntimeException $e) {
            $postError = 'Not published — the attachment failed: ' . $e->getMessage();
        }
    }

    if (empty($postError) && empty($content) && empty($mediaIds)) {
        $postError = 'Not published — write something or attach media.';
    }

    if (empty($postError)) {
        require_once LIB_PATH . '/posting.php';
        create_post($account, [
            'content'         => $content,
            'content_warning' => $cw,
            'visibility'      => $visibility,
            'in_reply_to'     => $inReplyTo,
            'quote_url'       => $quoteUrl,
            'language'        => $language,
            'media_ids'       => $mediaIds,
        ]);

        redirect(admin_url('post/' . $botId . '?created=1'));
    }
}

// Edit a post
if ($postAction === 'edit' && $postId && is_post()) {
    csrf_verify();

    $post = db_get("SELECT * FROM posts WHERE id = ? AND account_id = ?", [$postId, $account['id']]);
    if (!$post) redirect(admin_url('post/' . $botId));

    $content = trim($_POST['content'] ?? '');
    $cw      = trim($_POST['content_warning'] ?? '');

    require_once LIB_PATH . '/posting.php';
    edit_post($account, $post, $content, $cw);

    redirect(admin_url('post/' . $botId . '?updated=1'));
}

// Delete a post
if ($postAction === 'delete' && $postId && is_post()) {
    csrf_verify();

    $post = db_get("SELECT * FROM posts WHERE id = ? AND account_id = ?", [$postId, $account['id']]);
    if ($post) {
        require_once LIB_PATH . '/posting.php';
        delete_post($account, $post);
    }

    redirect(admin_url('post/' . $botId . '?deleted=1'));
}

require_once LIB_PATH . '/boosts.php';

// Boost a post. On failure the form re-renders with the address and why.
if ($postAction === 'boost' && is_post()) {
    csrf_verify();

    try {
        boost_post($account, (string)($_POST['boost_url'] ?? ''));
        redirect(admin_url('post/' . $botId . '?boosted=1#boosts'));
    } catch (InvalidArgumentException $e) {
        $boostError = 'Not boosted — ' . $e->getMessage();
    }
}

// Undo a boost: ['post','N','unboost'] with the boost's id posted
if ($postAction === 'unboost' && is_post()) {
    csrf_verify();

    $boost = db_get("SELECT * FROM sent_boosts WHERE id = ? AND account_id = ?", [(int)($_POST['boost_id'] ?? 0), $account['id']]);
    if ($boost) {
        unboost_post($account, $boost);
    }

    redirect(admin_url('post/' . $botId . '?unboosted=1#boosts'));
}

// Clear draft (delete all unattached pending media)
if ($postAction === 'clear_draft' && is_post()) {
    csrf_verify();

    $pending = db_all(
        "SELECT id FROM media_attachments WHERE account_id = ? AND post_id IS NULL",
        [$account['id']]
    );
    foreach ($pending as $m) {
        delete_media_attachment((int)$m['id'], (int)$account['id']);
    }

    redirect(admin_url('post/' . $botId));
}

// List posts for this bot
$botPosts = db_all(
    "SELECT * FROM posts WHERE account_id = ? AND deleted_at IS NULL ORDER BY published_at DESC LIMIT 50",
    [$account['id']]
);

foreach ($botPosts as &$p) {
    $p['attachments'] = load_post_attachments((int)$p['id']);
}
unset($p);

// Boosts, newest first. A boosted local post shows its current text.
$botBoosts = db_all(
    "SELECT b.*, p.content_html AS local_html, p.deleted_at AS local_deleted_at, a.username AS local_username
     FROM sent_boosts b
     LEFT JOIN posts p ON p.id = b.post_id
     LEFT JOIN accounts a ON a.id = p.account_id
     WHERE b.account_id = ? ORDER BY b.created_at DESC, b.id DESC LIMIT 50",
    [$account['id']]
);

$editPost = $postId ? db_get("SELECT * FROM posts WHERE id = ? AND account_id = ?", [$postId, $account['id']]) : null;

// Pending media (uploaded but not yet attached to a post)
$pendingMedia = db_all(
    "SELECT * FROM media_attachments WHERE account_id = ? AND post_id IS NULL ORDER BY created_at DESC",
    [$account['id']]
);

require BASE_PATH . '/templates/admin/post.php';
