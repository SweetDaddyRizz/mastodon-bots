<?php
// Usage: include this template with $post array available
// $post must have: id, activity_id, content_html, content_warning, visibility,
//                  published_at, attachments[], username, display_name, avatar_path
$_statusId  = basename($post['activity_id'] ?? '');
$_postUrl   = profile_url($post['username'] ?? '') . '/' . rawurlencode($_statusId);
$_isDetail  = isset($isDetailPage) && $isDetailPage;
$_depth     = min((int)($post['thread_depth'] ?? 0), 4);
// In a thread the parent sits right above, so the "Reply to" line is noise.
$_parent    = null;
if (!empty($post['in_reply_to_id']) && empty($parentShown)) {
    $_parent = find_local_post_by_url($post['in_reply_to_id']);
}
$avatar = !empty($post['avatar_path'])
    ? base_url() . '/uploads/avatars/' . $post['avatar_path']
    : 'data:image/svg+xml,<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 40 40"><rect width="40" height="40" fill="%231877f2"/><text x="50%" y="55%" font-size="20" text-anchor="middle" fill="white">' . strtoupper(substr($post['username'] ?? 'B', 0, 1)) . '</text></svg>';
?>
<article class="card post-card<?= $_isDetail ? ' post-card--focus' : '' ?><?= $_depth ? ' post-card--reply' : '' ?>"
         id="post-<?= h((string)$post['id']) ?>"<?= $_depth ? ' style="--thread-depth: ' . $_depth . '"' : '' ?>>
  <div class="post-body">
    <img src="<?= h($avatar) ?>" alt="<?= h($post['display_name'] ?? $post['username'] ?? '') ?>"
         class="post-avatar">
    <div class="post-content">
      <div class="post-meta">
        <a href="<?= h(profile_url($post['username'] ?? '')) ?>" class="post-author">
          <?= h($post['display_name'] ?? $post['username'] ?? '') ?>
        </a>
        <span class="post-handle">@<?= h($post['username'] ?? '') ?>@<?= h(get_domain()) ?></span>
        <a href="<?= h($_postUrl) ?>" class="post-time">
          <?= h(format_datetime($post['published_at'] ?? null, 'M j, Y g:i A')) ?>
        </a>
      </div>

      <?php if (!empty($post['content_warning'])): ?>
      <details class="cw-details">
        <summary class="cw-summary">
          <span aria-hidden="true">⚠️</span> <?= h($post['content_warning']) ?>
        </summary>
        <div class="post-content-body"><?= $post['content_html'] ?></div>
      </details>
      <?php else: ?>
      <div class="post-content-body"><?= $post['content_html'] ?></div>
      <?php endif; ?>

      <?php if ($_parent): ?>
      <div class="post-reply-indicator">
        <span aria-hidden="true">↩</span> Reply to <a href="<?= h(profile_url($_parent['username']) . '/' . rawurlencode(basename($_parent['activity_id']))) ?>">@<?= h($_parent['username']) ?></a>
      </div>
      <?php elseif (!empty($post['in_reply_to_id']) && empty($parentShown)): ?>
      <div class="post-reply-indicator">
        <span aria-hidden="true">↩</span> Reply to <a href="<?= h($post['in_reply_to_id']) ?>"><?= h($post['in_reply_to_id']) ?></a>
      </div>
      <?php endif; ?>

      <?php if (!empty($post['quote_url'])): ?>
      <div class="post-quote-box">
        <span aria-hidden="true">💬</span> Quoting <a href="<?= h($post['quote_url']) ?>"><?= h($post['quote_url']) ?></a>
      </div>
      <?php endif; ?>

      <?php if (!empty($post['attachments'])): ?>
      <div class="media-grid">
        <?php foreach ($post['attachments'] as $att): ?>
          <?php if (str_starts_with($att['mime_type'], 'image/')): ?>
            <figure class="media-figure">
              <a href="<?= h($att['file_url']) ?>" target="_blank" rel="noopener">
                <img src="<?= h($att['file_url']) ?>"
                     alt="<?= h($att['alt_text']) ?>"
                     class="media-img">
              </a>
              <?php if (!empty($att['alt_text'])): ?>
              <figcaption class="media-caption"><?= h($att['alt_text']) ?></figcaption>
              <?php endif; ?>
            </figure>
          <?php elseif (str_starts_with($att['mime_type'], 'video/')): ?>
            <video controls class="media-video">
              <source src="<?= h($att['file_url']) ?>" type="<?= h($att['mime_type']) ?>">
            </video>
          <?php elseif (str_starts_with($att['mime_type'], 'audio/')): ?>
            <audio controls class="media-audio">
              <source src="<?= h($att['file_url']) ?>" type="<?= h($att['mime_type']) ?>">
            </audio>
          <?php endif; ?>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>

      <div class="post-footer">
        <?php if ($post['visibility'] !== 'public'): ?>
        <span class="tag"><?= h($post['visibility']) ?></span>
        <?php endif; ?>
        <ul class="post-stats">
          <?php foreach ([
              ['↩️', 'replies_count', 'reply',  'replies'],
              ['❤️', 'likes_count',   'like',   'likes'],
              ['🔁', 'boosts_count',  'boost',  'boosts'],
              ['💬', 'quotes_count',  'quote',  'quotes'],
          ] as [$_icon, $_key, $_one, $_many]):
              $_n     = (int)($post[$_key] ?? 0);
              $_label = $_n . ' ' . ($_n === 1 ? $_one : $_many);
              // The icon is decoration; the words carry the meaning, for
              // screen readers and (as a tooltip) for anyone unsure of an icon.
              $_stat  = '<span aria-hidden="true">' . $_icon . '</span> ' . $_n
                      . '<span class="visually-hidden"> ' . h($_n === 1 ? $_one : $_many) . '</span>';
          ?>
          <li class="post-stat" title="<?= h($_label) ?>">
            <?php if ($_key === 'replies_count' && !$_isDetail): ?>
            <a href="<?= h($_postUrl) ?>" class="post-replies-link"><?= $_stat ?></a>
            <?php else: ?>
            <?= $_stat ?>
            <?php endif; ?>
          </li>
          <?php endforeach; ?>
        </ul>
      </div>
    </div>
  </div>
</article>
