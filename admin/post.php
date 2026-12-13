<?php
declare(strict_types=1);

// $adminSegs: ['post','N'], ['post','N','create'], ['post','N','P','edit'], ['post','N','P','delete']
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
        // Send Delete activity before removing
        require_once LIB_PATH . '/posting.php';
        $delete = build_delete($post['activity_id'], $account);
        deliver_to_followers($delete, $account, post_mention_inboxes((int)$post['id'], $account));

        // Remove media files
        delete_post_media($postId, (int)$account['id']);

        // Soft delete
        db_run("UPDATE posts SET deleted_at = datetime('now') WHERE id = ?", [$postId]);
    }

    redirect(admin_url('post/' . $botId . '?deleted=1'));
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

$editPost = $postId ? db_get("SELECT * FROM posts WHERE id = ? AND account_id = ?", [$postId, $account['id']]) : null;

// Pending media (uploaded but not yet attached to a post)
$pendingMedia = db_all(
    "SELECT * FROM media_attachments WHERE account_id = ? AND post_id IS NULL ORDER BY created_at DESC",
    [$account['id']]
);

require BASE_PATH . '/templates/admin/post.php';
