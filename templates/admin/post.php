<?php
$pageTitle = 'Posts — @' . $account['username'];
require BASE_PATH . '/templates/admin/layout.php';
?>

<h1>Posts for @<?= h($account['username']) ?></h1>

<div class="section-nav">
  <a href="<?= h(admin_url()) ?>" class="btn btn-secondary btn-sm">← Bots</a>
  <a href="<?= h(admin_url('bots/' . $account['id'] . '/edit')) ?>" class="btn btn-secondary btn-sm">Edit</a>
  <span class="nav-current">Post</span>
  <a href="<?= h(admin_url('social/' . $account['id'])) ?>" class="btn btn-secondary btn-sm">Social</a>
  <a href="<?= h(admin_url('move/' . $account['id'])) ?>" class="btn btn-secondary btn-sm">Move</a>
</div>

<?php if (isset($_GET['created'])): ?><div class="alert alert-success">Post published!</div><?php endif; ?>
<?php if (isset($_GET['updated'])): ?><div class="alert alert-success">Post updated.</div><?php endif; ?>
<?php if (isset($_GET['deleted'])): ?><div class="alert alert-success">Post deleted.</div><?php endif; ?>
<?php if (!empty($postError)): ?><div class="alert alert-error"><?= h($postError) ?></div><?php endif; ?>
<?php if (isset($_GET['boosted'])): ?><div class="alert alert-success">Post boosted.</div><?php endif; ?>
<?php if (isset($_GET['unboosted'])): ?><div class="alert alert-success">Boost undone.</div><?php endif; ?>
<?php if (!empty($boostError)): ?><div class="alert alert-error"><?= h($boostError) ?></div><?php endif; ?>

<?php if ($editPost): ?>
<!-- Edit Post Form -->
<div class="card">
  <h2>Edit Post</h2>
  <form method="POST" action="<?= h(admin_url('post/' . $account['id'] . '/' . $editPost['id'] . '/edit')) ?>">
    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
    <div class="form-group">
      <label for="edit-cw">Content Warning / Spoiler (optional)</label>
      <input type="text" id="edit-cw" name="content_warning" value="<?= h($editPost['content_warning']) ?>"
             placeholder="Leave blank for no CW">
    </div>
    <div class="form-group">
      <label for="edit-content">Post Content</label>
      <textarea id="edit-content" name="content" rows="6" required><?= h($editPost['content_raw']) ?></textarea>
      <small class="form-hint">URLs, #hashtags, and @mentions are autolinked.</small>
    </div>
    <button type="submit" class="btn btn-primary">Save Edit</button>
    <a href="<?= h(admin_url('post/' . $account['id'])) ?>" class="btn btn-secondary">Cancel</a>
  </form>
</div>

<?php else: ?>
<!-- Compose Form -->
<div class="card">
  <h2>Compose Post</h2>
  <?php
    // After a failed publish the form re-renders; keep what was typed.
    $draft        = is_post() ? $_POST : [];
    $draftVis     = $draft['visibility'] ?? 'public';
    $draftMedia   = array_map('intval', (array)($draft['media_ids'] ?? []));
  ?>
  <form method="POST" action="<?= h(admin_url('post/' . $account['id'] . '/create')) ?>" enctype="multipart/form-data">
    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">

    <div class="form-group">
      <label for="compose-cw">Content Warning (optional — adds ⚠️ spoiler)</label>
      <input type="text" id="compose-cw" name="content_warning" placeholder="Leave blank for none"
             value="<?= h($draft['content_warning'] ?? '') ?>">
    </div>

    <div class="form-group">
      <label for="compose-content">Post Content</label>
      <textarea id="compose-content" name="content" rows="6" placeholder="What's happening? URLs, #hashtags and @mentions are autolinked."><?= h($draft['content'] ?? '') ?></textarea>
    </div>

    <div class="compose-grid">
      <div class="form-group">
        <label for="compose-visibility">Visibility</label>
        <select id="compose-visibility" name="visibility">
          <?php foreach (['public' => '🌐 Public', 'unlisted' => '🔓 Unlisted', 'private' => '🔒 Followers only', 'direct' => '✉️ Direct message'] as $vis => $visLabel): ?>
          <option value="<?= $vis ?>" <?= $draftVis === $vis ? 'selected' : '' ?>><?= $visLabel ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-group">
        <label for="compose-language">Language</label>
        <input type="text" id="compose-language" name="language" maxlength="5" placeholder="en"
               value="<?= h($draft['language'] ?? 'en') ?>">
      </div>
    </div>

    <div class="form-group">
      <label for="compose-reply">Reply to (paste post URI, optional)</label>
      <input type="url" id="compose-reply" name="in_reply_to" placeholder="https://..."
             value="<?= h($draft['in_reply_to'] ?? '') ?>">
    </div>

    <div class="form-group">
      <label for="compose-quote">Quote Post URI (optional)</label>
      <input type="url" id="compose-quote" name="quote_url" placeholder="https://..."
             value="<?= h($draft['quote_url'] ?? '') ?>">
    </div>

    <div class="compose-grid">
      <div class="form-group">
        <label for="compose-file">Attach a file (image, video, audio)</label>
        <input type="file" id="compose-file" name="file" accept="image/*,video/mp4,video/webm,audio/mpeg,audio/ogg,audio/wav">
      </div>
      <div class="form-group">
        <label for="compose-alt">Alt text for the file</label>
        <input type="text" id="compose-alt" name="alt_text" placeholder="Describe the media…"
               value="<?= h($draft['alt_text'] ?? '') ?>">
      </div>
    </div>

    <?php if (!empty($pendingMedia)): ?>
    <fieldset class="form-group form-fieldset">
      <legend>Attach uploaded media</legend>
      <div class="media-picker-grid">
        <?php foreach ($pendingMedia as $m): ?>
        <label class="media-picker-item">
          <input type="checkbox" name="media_ids[]" value="<?= $m['id'] ?>" style="width:auto" <?= in_array((int)$m['id'], $draftMedia, true) ? 'checked' : '' ?>>
          <?php if (str_starts_with($m['mime_type'], 'image/')): ?>
          <img src="<?= h($m['file_url']) ?>" alt="" class="media-thumb">
          <?php else: ?>
          <div class="media-placeholder" aria-hidden="true">
            <?= str_starts_with($m['mime_type'], 'video/') ? '🎦' : '🔊' ?>
          </div>
          <?php endif; ?>
          <div class="media-label"><?= h(mb_substr($m['alt_text'] ?: $m['mime_type'], 0, 20)) ?></div>
        </label>
        <?php endforeach; ?>
      </div>
    </fieldset>
    <?php endif; ?>

    <div class="flex-row">
      <button type="submit" class="btn btn-primary">Publish Post</button>
      <?php if (!empty($pendingMedia)): ?>
      <button type="submit" form="clear-draft-form" class="btn btn-danger">Clear Draft</button>
      <?php endif; ?>
    </div>
  </form>
  <?php // Kept outside the compose form: nested forms are invalid, and the browser would submit (publish) the compose form instead. ?>
  <?php if (!empty($pendingMedia)): ?>
  <form id="clear-draft-form" method="POST" action="<?= h(admin_url('post/' . $account['id'] . '/clear_draft')) ?>"
        data-confirm="Delete all uploaded draft media?">
    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
  </form>
  <?php endif; ?>
</div>

<!-- Boost -->
<div class="card">
  <h2>Boost a Post</h2>
  <form method="POST" action="<?= h(admin_url('post/' . $account['id'] . '/boost')) ?>">
    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
    <div class="form-group">
      <label for="boost-url">Post address</label>
      <input type="url" id="boost-url" name="boost_url" required placeholder="https://mastodon.social/@user/123"
             aria-describedby="boost-url-hint" value="<?= h(!empty($boostError) ? (string)($_POST['boost_url'] ?? '') : '') ?>">
      <small class="form-hint" id="boost-url-hint">The post's page or its ActivityPub id, on this instance or any other. Public and unlisted posts only. The boost goes to this bot's followers and the post's author, and shows on the bot's profile. Boosting a post again resends the boost to servers that missed it.</small>
    </div>
    <button type="submit" class="btn btn-primary">Boost</button>
  </form>
</div>

<!-- Media Upload -->
<div class="card" id="upload">
  <h2>Upload Media for Later</h2>
  <p class="form-hint">For posts with several files: upload them here first, then tick them in the compose form. Uploading reloads the page, so do it before writing the post.</p>
  <?php if (isset($_GET['upload_error'])): ?><div class="alert alert-error"><?= h($_GET['upload_error']) ?></div><?php endif; ?>
  <form method="POST" action="<?= h(site_url('media/upload')) ?>" enctype="multipart/form-data">
    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
    <input type="hidden" name="bot_id" value="<?= $account['id'] ?>">
    <input type="hidden" name="redirect_to" value="<?= h(admin_url('post/' . $account['id']) . '#upload') ?>">
    <div class="form-group">
      <label for="upload-file">File (image, video, audio)</label>
      <input type="file" id="upload-file" name="file" accept="image/*,video/mp4,video/webm,audio/mpeg,audio/ogg,audio/wav" required>
    </div>
    <div class="form-group">
      <label for="upload-alt">Alt text (for accessibility)</label>
      <input type="text" id="upload-alt" name="alt_text" placeholder="Describe the media…">
    </div>
    <button type="submit" class="btn btn-primary">Upload</button>
  </form>
</div>
<?php endif; ?>

<!-- Post List -->
<h2 class="posts-heading">Recent Posts</h2>
<?php if (empty($botPosts)): ?>
<div class="card no-posts">No posts yet.</div>
<?php else: ?>
<?php foreach ($botPosts as $p): ?>
<div class="card">
  <div class="flex-between">
    <div class="post-list-body">
      <?php if (!empty($p['content_warning'])): ?>
      <div class="post-cw-label">⚠️ <?= h($p['content_warning']) ?></div>
      <?php endif; ?>
      <div class="post-content-text"><?= $p['content_html'] ?></div>
      <?php if (!empty($p['attachments'])): ?>
      <div class="post-thumbs">
        <?php foreach ($p['attachments'] as $att): ?>
          <?php if (str_starts_with($att['mime_type'], 'image/')): ?>
          <a href="<?= h($att['file_url']) ?>"><img src="<?= h($att['file_url']) ?>" alt="<?= h($att['alt_text']) ?>" class="post-thumb-img"></a>
          <?php else: ?>
          <span class="post-thumb-label"><?= h($att['mime_type']) ?></span>
          <?php endif; ?>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
      <div class="post-meta-line">
        <?= h(format_datetime($p['published_at'], 'M j, Y g:i A')) ?>
        · <span class="post-visibility"><?= h($p['visibility']) ?></span>
        <?php if (!empty($p['updated_at'])): ?> · edited<?php endif; ?>
      </div>
    </div>
    <div class="flex-actions">
      <a href="<?= h(profile_url($account['username']) . '/' . rawurlencode(basename($p['activity_id']))) ?>" target="_blank" class="btn btn-secondary btn-sm">View</a>
      <a href="<?= h(admin_url('post/' . $account['id'] . '/' . $p['id'] . '/edit')) ?>" class="btn btn-secondary btn-sm">Edit</a>
      <form method="POST" action="<?= h(admin_url('post/' . $account['id'] . '/' . $p['id'] . '/delete')) ?>"
            data-confirm="Delete this post?" class="inline-form">
        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
        <button type="submit" class="btn btn-danger btn-sm">Delete</button>
      </form>
    </div>
  </div>
</div>
<?php endforeach; ?>
<?php endif; ?>

<!-- Boost List -->
<h2 class="posts-heading" id="boosts">Recent Boosts</h2>
<?php if (empty($botBoosts)): ?>
<div class="card no-posts">No boosts yet.</div>
<?php else: ?>
<?php foreach ($botBoosts as $b):
    $_bLocal = $b['post_id'] !== null;
    $_bLink  = $_bLocal
        ? profile_url((string)$b['local_username']) . '/' . rawurlencode(basename($b['object_id']))
        : ($b['url'] !== '' ? $b['url'] : $b['object_id']);
    $_bWho   = $_bLocal ? '@' . $b['local_username'] : '@' . ($b['actor_handle'] !== '' ? $b['actor_handle'] : $b['author_uri']);
?>
<div class="card">
  <div class="flex-between">
    <div class="post-list-body">
      <div class="post-meta-line">Boosted from <?= h($_bWho) ?></div>
      <?php if ($_bLocal && $b['local_deleted_at'] !== null): ?>
      <div class="post-content-text"><em>This post has been deleted.</em></div>
      <?php elseif ($_bLocal): ?>
      <div class="post-content-text"><?= $b['local_html'] ?></div>
      <?php elseif ($b['content_text'] !== null): ?>
        <?php if ($b['summary'] !== ''): ?>
        <div class="post-cw-label">⚠️ <?= h($b['summary']) ?></div>
        <?php endif; ?>
      <div class="post-content-text"><?= remote_text_to_html($b['content_text']) ?></div>
      <?php endif; ?>
      <div class="post-meta-line"><?= h(format_datetime($b['created_at'], 'M j, Y g:i A')) ?></div>
    </div>
    <div class="flex-actions">
      <a href="<?= h($_bLink) ?>" target="_blank" rel="noopener noreferrer" class="btn btn-secondary btn-sm">View</a>
      <form method="POST" action="<?= h(admin_url('post/' . $account['id'] . '/unboost')) ?>"
            data-confirm="Undo this boost?" class="inline-form">
        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
        <input type="hidden" name="boost_id" value="<?= (int)$b['id'] ?>">
        <button type="submit" class="btn btn-danger btn-sm">Undo Boost</button>
      </form>
    </div>
  </div>
</div>
<?php endforeach; ?>
<?php endif; ?>

<?php require BASE_PATH . '/templates/admin/layout_end.php'; ?>
