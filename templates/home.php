<?php
$pageTitle = get_domain();

$_botCount = count($accounts);
if ($_botCount > 0) {
    $_base  = $_botCount === 1
        ? '1 ActivityPub bot on ' . get_domain() . ': '
        : $_botCount . ' ActivityPub bots on ' . get_domain() . ': ';
    $_names = [];
    foreach ($accounts as $_a) {
        $_name = $_a['display_name'] ?: $_a['username'];
        $_candidate = $_base . implode(', ', array_merge($_names, [$_name]));
        if (mb_strlen($_candidate) > 155) break;
        $_names[] = $_name;
    }
    $metaDesc = $_base . implode(', ', $_names);
    if (count($_names) < $_botCount) $metaDesc .= '…';
}

$_ogImage = random_bot_image();
$headTags  = '<link rel="canonical" href="' . h(base_url() . '/') . '">' . "\n";
$headTags .= social_meta_tags([
    'type'        => 'website',
    'title'       => $pageTitle,
    'description' => $metaDesc ?? ('ActivityPub-powered bot server on ' . get_domain() . '.'),
    'url'         => base_url() . '/',
    'image'       => $_ogImage['url'] ?? null,
    'image_alt'   => $_ogImage['alt'] ?? null,
]);

require BASE_PATH . '/templates/layout.php';
?>

<h1 class="page-title">Welcome to <?= h(get_domain()) ?></h1>
<p class="page-subtitle">ActivityPub-powered bot server on the Fediverse.</p>

<?php if (empty($accounts)): ?>
<div class="card empty-state">No bots yet.</div>
<?php else: ?>
<section aria-labelledby="bots-heading">
<h2 id="bots-heading" class="visually-hidden">Bots</h2>
<ul class="bots-grid">
  <?php foreach ($accounts as $acc):
    $avatar = !empty($acc['avatar_path'])
        ? base_url() . '/uploads/avatars/' . $acc['avatar_path']
        : null;
    $postCount = (int)(db_get("SELECT COUNT(*) as c FROM posts WHERE account_id = ? AND deleted_at IS NULL AND visibility IN ('public','unlisted')", [$acc['id']])['c'] ?? 0);
    $followerCount = (int)(db_get("SELECT COUNT(*) as c FROM followers WHERE account_id = ? AND accepted = 1", [$acc['id']])['c'] ?? 0);
  ?>
  <?php
    $recentPosts = db_all(
        "SELECT p.id, p.content_html, p.content_warning, p.published_at, p.language FROM posts p
         WHERE p.account_id = ? AND p.deleted_at IS NULL AND p.visibility = 'public'
           AND COALESCE(p.in_reply_to_id, '') = ''
         ORDER BY p.published_at DESC LIMIT 3",
        [$acc['id']]
    );
    foreach ($recentPosts as &$rp) {
        // Behind a content warning only the warning shows: no text, no thumbnail.
        $rp['thumb'] = null;
        if (!empty($rp['content_warning'])) continue;
        $thumb = db_get(
            "SELECT file_url, mime_type FROM media_attachments WHERE post_id = ? AND mime_type LIKE 'image/%' LIMIT 1",
            [$rp['id']]
        );
        $rp['thumb'] = $thumb ?: null;
    }
    unset($rp);
  ?>
  <?php // Only the name is a link; CSS stretches it over the card so the whole card stays clickable. ?>
  <li>
  <article class="card bot-card">
    <div class="bot-card-header">
      <?php if ($avatar): ?>
      <img src="<?= h($avatar) ?>" alt="" class="bot-avatar">
      <?php else: ?>
      <div class="bot-avatar-placeholder" aria-hidden="true">
        <?= strtoupper(substr($acc['username'], 0, 1)) ?>
      </div>
      <?php endif; ?>
      <div>
        <h3 class="bot-name"><a href="<?= h(profile_url($acc['username'])) ?>" class="bot-card-link"><?= h($acc['display_name'] ?: $acc['username']) ?></a></h3>
        <div class="bot-handle">@<?= h($acc['username']) ?>@<?= h($domain) ?></div>
        <div class="bot-stats"><?= $postCount ?> posts · <?= $followerCount ?> followers</div>
      </div>
    </div>
    <?php if (!empty($acc['bio'])): ?>
    <p class="bot-bio"><?= h(mb_substr($acc['bio'], 0, 120)) ?><?= mb_strlen($acc['bio']) > 120 ? '…' : '' ?></p>
    <?php endif; ?>
    <?php if (!empty($recentPosts)): ?>
    <ul class="recent-posts" aria-label="Recent posts">
      <?php foreach ($recentPosts as $rp): ?>
      <li>
        <?php if ($rp['thumb']): ?>
        <img src="<?= h($rp['thumb']['file_url']) ?>" alt="" loading="lazy" class="recent-thumb">
        <?php endif; ?>
        <?php if (!empty($rp['content_warning'])): ?>
        <span class="recent-text recent-cw" lang="<?= h(post_lang($rp)) ?>"><span aria-hidden="true">⚠️</span> <?= h(mb_substr($rp['content_warning'], 0, 80)) ?><?= mb_strlen($rp['content_warning']) > 80 ? '…' : '' ?></span>
        <?php else: ?>
        <?php $_plain = html_entity_decode(strip_tags($rp['content_html']), ENT_QUOTES | ENT_HTML5, 'UTF-8'); ?>
        <span class="recent-text" lang="<?= h(post_lang($rp)) ?>"><?= h(mb_substr($_plain, 0, 80)) ?><?= mb_strlen($_plain) > 80 ? '…' : '' ?></span>
        <?php endif; ?>
        <time class="recent-time" datetime="<?= h(ap_timestamp($rp['published_at'])) ?>"><?= h(format_datetime($rp['published_at'], 'M j')) ?></time>
      </li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
  </article>
  </li>
  <?php endforeach; ?>
</ul>
</section>
<?php endif; ?>

<?php require BASE_PATH . '/templates/layout_end.php'; ?>
