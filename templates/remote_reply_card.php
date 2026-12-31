<?php
// Usage: include with $reply, a row from load_remote_replies(), or a
// sent_boosts row (with actor_uri and boosted_by) for a bot's boost of it.
// A post from another server, laid out like post_card.php. Its text was
// reduced to plain text when it arrived, so only escaped text and our own
// markup reach the page; the time and author link to it on its own server.
$_r         = $reply + reply_actor_fields(null, $reply['actor_uri']);
$_rHandle   = $reply['actor_handle'] !== '' ? $reply['actor_handle'] : $_r['actor_handle'];
$_rName     = $reply['actor_name'] !== '' ? $reply['actor_name'] : strtok($_rHandle, '@');
$_rProfile  = $reply['actor_url'] !== '' ? $reply['actor_url'] : $reply['actor_uri'];
$_rUrl      = $reply['url'] !== '' ? $reply['url'] : $reply['object_id'];
$_rHost     = (string) parse_url($_rUrl, PHP_URL_HOST);
$_rLang     = post_lang($reply);
$_rWhen     = $reply['published_at'] ?? $reply['created_at'];
$_rLetter   = mb_strtoupper(mb_substr($_rName, 0, 1)) ?: '?';
$_rAvatar   = 'data:image/svg+xml,<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 40 40"><rect width="40" height="40" fill="%23606770"/><text x="50%" y="52%" font-size="20" font-family="system-ui,sans-serif" text-anchor="middle" dominant-baseline="middle" fill="white">' . rawurlencode($_rLetter) . '</text></svg>';
$_rRel      = 'nofollow noopener noreferrer';
$_rBoost    = $reply['boosted_by'] ?? null;
$_rNote     = $_rBoost !== null ? 'This post’s text hasn’t been fetched.' : 'This reply’s text hasn’t been fetched yet.';
?>
<?php if ($_rBoost !== null): ?>
<article class="card post-card" id="boost-<?= h((string)$reply['id']) ?>" data-post-url="<?= h($_rUrl) ?>">
  <p class="post-boosted-by"><span class="post-stat-icon post-stat-icon--boost" aria-hidden="true"></span> <?= h($_rBoost) ?> boosted</p>
<?php else: ?>
<article class="card post-card post-card--reply" id="reply-<?= h((string)$reply['id']) ?>"
         style="--thread-depth: 1" data-post-url="<?= h($_rUrl) ?>">
<?php endif; ?>
  <div class="post-body">
    <?php // Not a link, as in post_card.php. ?>
    <img src="<?= h($_rAvatar) ?>" alt="" aria-hidden="true" class="post-avatar">
    <div class="post-content">
      <div class="post-meta">
        <a href="<?= h($_rProfile) ?>" rel="<?= $_rRel ?>" class="post-byline"><span class="post-author"><?= h($_rName) ?></span> <span class="post-handle">@<?= h($_rHandle) ?></span></a>
        <a href="<?= h($_rUrl) ?>" rel="<?= $_rRel ?>" class="post-time">
          <time datetime="<?= h(ap_timestamp($_rWhen)) ?>"><?= h(format_datetime($_rWhen, 'M j, Y g:i A')) ?></time>
        </a>
      </div>

      <?php if ($reply['content_text'] === null): ?>
      <p class="post-remote-note"><?= $_rNote ?> <a href="<?= h($_rUrl) ?>" rel="<?= $_rRel ?>">Read it on <?= h($_rHost) ?></a></p>
      <?php else: ?>
        <?php if ($reply['summary'] !== ''): ?>
        <?php // As in post_card.php. ?>
        <p class="cw-text"><span aria-hidden="true">⚠️</span> <span lang="<?= h($_rLang) ?>"><?= h($reply['summary']) ?></span></p>
        <details class="cw-details">
          <summary class="btn btn-secondary btn-sm">Show post</summary>
        <?php endif; ?>
        <div class="post-content-body" lang="<?= h($_rLang) ?>"><?= remote_text_to_html($reply['content_text']) ?></div>
        <?php if ($reply['summary'] !== ''): ?>
        </details>
        <?php endif; ?>
        <?php if ((int)$reply['attachment_count'] > 0): ?>
        <p class="post-remote-note">
          <?= (int)$reply['attachment_count'] === 1 ? 'Has an attachment' : 'Has ' . (int)$reply['attachment_count'] . ' attachments' ?>,
          shown on <a href="<?= h($_rUrl) ?>" rel="<?= $_rRel ?>"><?= h($_rHost) ?></a>.
        </p>
        <?php endif; ?>
        <?php if (!empty($reply['updated_at'])): ?>
        <div class="post-footer">
          <span class="post-edited" title="Edited <?= h(format_datetime($reply['updated_at'], 'M j, Y, g:i A')) ?>">edited</span>
        </div>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  </div>
</article>
