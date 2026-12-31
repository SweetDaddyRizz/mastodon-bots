<?php
// Usage: include this template with $post array available
// $post must have: id, activity_id, content_html, content_warning, visibility,
//                  published_at, attachments[], username, display_name, avatar_path
// and, shown as a bot's boost, boost_id and boosted_by (the booster's name).
$_statusId  = basename($post['activity_id'] ?? '');
$_postUrl   = profile_url($post['username'] ?? '') . '/' . rawurlencode($_statusId);
$_isDetail  = isset($isDetailPage) && $isDetailPage;
// The profile page leaves the author unlinked: it would only link to itself.
$_linkAuthor = !isset($linkAuthor) || $linkAuthor;
$_byline    = '<span class="post-author">' . h(($post['display_name'] ?? '') ?: ($post['username'] ?? '')) . '</span>'
            . ' <span class="post-handle">@' . h($post['username'] ?? '') . '@' . h(get_domain()) . '</span>';
$_depth     = min((int)($post['thread_depth'] ?? 0), 4);
// In a thread the parent sits right above, so the "Reply to" line is noise.
$_parent    = null;
if (!empty($post['in_reply_to_id']) && empty($parentShown)) {
    $_parent = find_local_post_by_url($post['in_reply_to_id']);
}
// Marks the post's own language so screen readers pronounce it correctly.
$_lang      = post_lang($post);
$_hasCw     = !empty($post['content_warning']);
$avatar = !empty($post['avatar_path'])
    ? base_url() . '/uploads/avatars/' . $post['avatar_path']
    : 'data:image/svg+xml,<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 40 40"><rect width="40" height="40" fill="%231877f2"/><text x="50%" y="52%" font-size="20" font-family="system-ui,sans-serif" text-anchor="middle" dominant-baseline="middle" fill="white">' . strtoupper(substr($post['username'] ?? 'B', 0, 1)) . '</text></svg>';
?>
<?php // One rule for the links: the author goes to the profile, the rest of the
      // card opens the post (posts.js; the time is the link without script). ?>
<article class="card post-card<?= $_isDetail ? ' post-card--focus' : '' ?><?= $_depth ? ' post-card--reply' : '' ?>"
         id="<?= !empty($post['boost_id']) ? 'boost-' . h((string)$post['boost_id']) : 'post-' . h((string)$post['id']) ?>"<?= $_depth ? ' style="--thread-depth: ' . $_depth . '"' : '' ?><?= $_isDetail ? '' : ' data-post-url="' . h($_postUrl) . '"' ?>>
  <?php // First, so a screen reader hears who boosted it before whose post it is. ?>
  <?php if (!empty($post['boosted_by'])): ?>
  <p class="post-boosted-by"><span class="post-stat-icon post-stat-icon--boost" aria-hidden="true"></span> <?= h($post['boosted_by']) ?> boosted</p>
  <?php endif; ?>
  <div class="post-body">
    <?php // Hidden itself: Safari reads the letter inside an SVG image despite
          // alt="". Not a link: VoiceOver reaches even hidden links. posts.js
          // sends a click on it to the name link beside it. ?>
    <img src="<?= h($avatar) ?>" alt="" aria-hidden="true" class="post-avatar">
    <div class="post-content">
      <div class="post-meta">
        <?php if ($_linkAuthor): ?>
        <a href="<?= h(profile_url($post['username'] ?? '')) ?>" class="post-byline"><?= $_byline ?></a>
        <?php else: ?>
        <span class="post-byline"><?= $_byline ?></span>
        <?php endif; ?>
        <?php // The opened post shows its full date, unlinked: it is this page. ?>
        <?php if ($_isDetail): ?>
        <span class="post-time">
          <time datetime="<?= h(ap_timestamp($post['published_at'] ?? null)) ?>"><?= h(format_datetime($post['published_at'] ?? null, 'F j, Y, g:i A')) ?></time>
          <?php if (!empty($post['updated_at'])): ?>
          · Edited <time datetime="<?= h(ap_timestamp($post['updated_at'])) ?>"><?= h(format_datetime($post['updated_at'], 'M j, Y, g:i A')) ?></time>
          <?php endif; ?>
        </span>
        <?php else: ?>
        <a href="<?= h($_postUrl) ?>" class="post-time">
          <time datetime="<?= h(ap_timestamp($post['published_at'] ?? null)) ?>"><?= h(format_datetime($post['published_at'] ?? null, 'M j, Y g:i A')) ?></time>
        </a>
        <?php endif; ?>
      </div>

      <?php if ($_parent): ?>
      <div class="post-reply-indicator">
        <span aria-hidden="true">↩</span> Reply to <a href="<?= h(profile_url($_parent['username']) . '/' . rawurlencode(basename($_parent['activity_id']))) ?>">@<?= h($_parent['username']) ?></a>
      </div>
      <?php elseif (!empty($post['in_reply_to_id']) && empty($parentShown)): ?>
      <div class="post-reply-indicator">
        <span aria-hidden="true">↩</span> Reply to <a href="<?= h($post['in_reply_to_id']) ?>"><?= h($post['in_reply_to_id']) ?></a>
      </div>
      <?php endif; ?>

      <?php // A content warning hides everything sensitive: text, quote and media.
            // The warning is plain text, not the summary: VoiceOver can skip a
            // summary. posts.js turns the details into a button for the same reason. ?>
      <?php if ($_hasCw): ?>
      <p class="cw-text"><span aria-hidden="true">⚠️</span> <span lang="<?= h($_lang) ?>"><?= h($post['content_warning']) ?></span></p>
      <details class="cw-details">
        <summary class="btn btn-secondary btn-sm">Show post</summary>
      <?php endif; ?>

      <div class="post-content-body" lang="<?= h($_lang) ?>"><?= $post['content_html'] ?></div>

      <?php if (!empty($post['quote_url'])): ?>
      <div class="post-quote-box">
        <span aria-hidden="true">💬</span> Quoting <a href="<?= h($post['quote_url']) ?>"><?= h($post['quote_url']) ?></a>
      </div>
      <?php endif; ?>

      <?php if (!empty($post['attachments'])): ?>
      <div class="media-grid<?= count($post['attachments']) > 1 ? ' media-grid--multi' : '' ?>">
        <?php foreach ($post['attachments'] as $att): ?>
          <?php if (str_starts_with($att['mime_type'], 'image/')): ?>
            <figure class="media-figure">
              <a href="<?= h($att['file_url']) ?>" target="_blank" rel="noopener">
                <img src="<?= h($att['file_url']) ?>"
                     alt="<?= h($att['alt_text']) ?>"
                     <?php if (!empty($att['width']) && !empty($att['height'])): ?>width="<?= (int)$att['width'] ?>" height="<?= (int)$att['height'] ?>"<?php endif; ?>
                     loading="lazy"
                     class="media-img">
              </a>
              <?php if (!empty($att['alt_text'])): ?>
              <?php // Screen readers already get this as the alt text. ?>
              <figcaption class="media-caption" aria-hidden="true"><?= h($att['alt_text']) ?></figcaption>
              <?php endif; ?>
            </figure>
          <?php elseif (str_starts_with($att['mime_type'], 'video/')): ?>
            <video controls preload="metadata" class="media-video">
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

      <?php if ($_hasCw): ?>
      </details>
      <?php endif; ?>

      <div class="post-footer">
        <?php if ($post['visibility'] !== 'public'): ?>
        <span class="tag"><?= h($post['visibility']) ?></span>
        <?php endif; ?>
        <?php if (!$_isDetail && !empty($post['updated_at'])): ?>
        <span class="post-edited" title="Edited <?= h(format_datetime($post['updated_at'], 'M j, Y, g:i A')) ?>">edited</span>
        <?php endif; ?>
        <ul class="post-stats">
          <?php foreach ([
              ['reply', 'replies_count', 'reply',  'replies'],
              ['like',  'likes_count',   'like',   'likes'],
              ['boost', 'boosts_count',  'boost',  'boosts'],
              ['quote', 'quotes_count',  'quote',  'quotes'],
          ] as [$_icon, $_key, $_one, $_many]):
              $_n     = (int)($post[$_key] ?? 0);
              $_label = $_n . ' ' . ($_n === 1 ? $_one : $_many);
              // The icon is decoration; the words carry the meaning, for
              // screen readers and (as a tooltip) for anyone unsure of an icon.
              // The opened post spells them out for everyone.
              $_stat  = '<span class="post-stat-icon post-stat-icon--' . $_icon . '" aria-hidden="true"></span> ' . $_n
                      . '<span class="' . ($_isDetail ? 'post-stat-word' : 'visually-hidden') . '"> ' . h($_n === 1 ? $_one : $_many) . '</span>';
          ?>
          <li class="post-stat" title="<?= h($_label) ?>"><?= $_stat ?></li>
          <?php endforeach; ?>
        </ul>
      </div>

      <?php if ($_isDetail): ?>
      <div class="post-interact">
        <label for="post-address-<?= h((string)$post['id']) ?>">To reply, like or boost from your own account, search for this address on your server:</label>
        <input type="text" id="post-address-<?= h((string)$post['id']) ?>" value="<?= h($_postUrl) ?>" readonly data-select-on-focus>
      </div>
      <?php endif; ?>
    </div>
  </div>
</article>
