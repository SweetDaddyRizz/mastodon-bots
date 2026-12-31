<?php
$pageTitle  = ($account['display_name'] ?: $account['username']) . ' (@' . $account['username'] . '@' . get_domain() . ')';
$avatar     = !empty($account['avatar_path'])
    ? base_url() . '/uploads/avatars/' . $account['avatar_path']
    : null;
$header     = !empty($account['header_path'])
    ? base_url() . '/uploads/headers/' . $account['header_path']
    : null;
$robotsMeta = $account['noindex'] ? 'noindex,nofollow' : 'index,follow';

$headTags  = '<link rel="canonical" href="' . h(profile_url($account['username'])) . '">' . "\n";
$headTags .= '<link rel="alternate" type="application/activity+json" href="' . h(actor_url($account['username'])) . '">' . "\n";
if (!empty($account['fediverse_creator'])) {
    $headTags .= '<meta name="fediverse:creator" content="' . h($account['fediverse_creator']) . '">' . "\n";
}

if (!empty($account['bio'])) {
    $metaDesc = meta_description($account['bio']);
} else {
    // Fall back to top hashtags used in posts
    $_topTags = db_all(
        "SELECT h.tag, COUNT(*) AS c FROM hashtags h
         JOIN posts p ON p.id = h.post_id
         WHERE p.account_id = ? AND p.deleted_at IS NULL
         GROUP BY h.tag ORDER BY c DESC LIMIT 10",
        [$account['id']]
    );
    if (!empty($_topTags)) {
        $metaDesc = meta_description('Posts about ' . implode(', ', array_map(fn($r) => '#' . $r['tag'], $_topTags)) . '.');
    }
}

$headTags .= social_meta_tags([
    'type'        => 'profile',
    'title'       => $pageTitle,
    'description' => $metaDesc ?? '',
    'url'         => profile_url($account['username']),
    'image'       => $header ?: $avatar,
    'image_alt'   => ($account['display_name'] ?: $account['username'])
                     . ($header ? ' header' : ' avatar'),
    'username'    => $account['username'],
]);

require BASE_PATH . '/templates/layout.php';
?>

<?php if ($header): ?>
<a href="<?= h($header) ?>" target="_blank" rel="noopener" class="profile-header-link">
  <div class="profile-header-image" style="background-image:url('<?= h($header) ?>')"></div>
</a>
<?php endif; ?>

<div class="card <?= $header ? 'profile-card--with-header' : 'profile-card--no-header' ?>">
  <div class="profile-info">
    <?php if ($avatar): ?>
    <a href="<?= h($avatar) ?>" target="_blank" rel="noopener">
      <img src="<?= h($avatar) ?>" alt="<?= h($account['display_name'] ?: $account['username']) ?>"
           class="profile-avatar">
    </a>
    <?php else: ?>
    <div class="profile-avatar-placeholder" aria-hidden="true">
      <?= strtoupper(substr($account['username'], 0, 1)) ?>
    </div>
    <?php endif; ?>

    <div>
      <h1 class="profile-name"><?= h($account['display_name'] ?: $account['username']) ?></h1>
      <p class="profile-username">@<?= h($account['username']) ?>@<?= h(get_domain()) ?></p>
    </div>

    <?php // Each count is one piece of text: markup around the number makes
          // VoiceOver stop on the number and its word separately. ?>
    <ul class="profile-counts">
      <?php
        $followerCount = (int)(db_get("SELECT COUNT(*) as c FROM followers WHERE account_id = ? AND accepted = 1", [$account['id']])['c'] ?? 0);
        $followingCount = (int)(db_get("SELECT COUNT(*) as c FROM following WHERE account_id = ?", [$account['id']])['c'] ?? 0);
        $postCount = (int)(db_get("SELECT COUNT(*) as c FROM posts WHERE account_id = ? AND deleted_at IS NULL AND visibility IN ('public','unlisted')", [$account['id']])['c'] ?? 0);
      ?>
      <li><?= $postCount . ($postCount === 1 ? ' post' : ' posts') ?></li>
      <li><?= $followerCount . ($followerCount === 1 ? ' follower' : ' followers') ?></li>
      <li><?= $followingCount . ' following' ?></li>
    </ul>
  </div>

  <?php if (!empty($account['bio'])): ?>
  <?php
    require_once LIB_PATH . '/autolink.php';
    $bioHtml = autolink_content($account['bio'], get_domain())['html'];
  ?>
  <div class="profile-bio"><?= $bioHtml ?></div>
  <?php endif; ?>

  <?php
    $profileFields = json_decode($account['profile_fields'] ?? '[]', true) ?: [];
    if (!empty($profileFields)):
  ?>
  <table class="profile-fields">
    <?php foreach ($profileFields as $field): ?>
    <tr>
      <td class="field-label"><?= h($field['name']) ?></td>
      <td class="field-value"><?= filter_var($field['value'], FILTER_VALIDATE_URL)
        ? '<a href="' . h($field['value']) . '" rel="nofollow noopener noreferrer" target="_blank">' . h($field['value']) . '</a>'
        : h($field['value']) ?></td>
    </tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>

  <?php
    $featuredTags = json_decode($account['featured_hashtags'] ?? '[]', true) ?: [];
    if (!empty($featuredTags)):
  ?>
  <div class="profile-hashtags">
    <?php foreach ($featuredTags as $tag): ?>
    <a href="<?= h(base_url() . '/tags/' . urlencode($tag)) ?>" class="tag">#<?= h($tag) ?></a>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <?php if (!empty($account['moved_to'])): ?>
  <div class="alert alert-error profile-moved">
    ⚠️ This account has moved to <a href="<?= h($account['moved_to']) ?>"><?= h($account['moved_to']) ?></a>
  </div>
  <?php endif; ?>
</div>

<h2 class="profile-posts-heading">Posts</h2>
<nav class="profile-tabs">
  <a href="<?= h(profile_url($account['username'])) ?>"
     class="profile-tab<?= $withReplies ? '' : ' active' ?>">Posts</a>
  <a href="<?= h(profile_url($account['username']) . '?with_replies=1') ?>"
     class="profile-tab<?= $withReplies ? ' active' : '' ?>">Posts and replies</a>
</nav>

<?php if (empty($posts)): ?>
<div class="card empty-state">No posts yet.</div>
<?php else: ?>
  <?php foreach ($posts as $entry):
    if (isset($entry['remote'])) {
        $reply = $entry['remote'];
        require BASE_PATH . '/templates/remote_reply_card.php';
        continue;
    }
    // A boosted post may be another bot's, whose name links to its profile.
    $post       = $entry['post'];
    $linkAuthor = $post['username'] !== $account['username'];
    require BASE_PATH . '/templates/post_card.php';
  endforeach; ?>
  <?php if ($olderUrl): ?>
  <nav class="pager"><a href="<?= h($olderUrl) ?>" class="btn btn-secondary">Older posts</a></nav>
  <?php endif; ?>
<?php endif; ?>

<?php require BASE_PATH . '/templates/layout_end.php'; ?>
