<?php
require BASE_PATH . '/templates/layout.php';
?>

<h1 class="tag-title"><?= h($pageTitle) ?></h1>

<?php if (empty($posts)): ?>
<div class="card empty-state">No posts with this hashtag.</div>
<?php else: ?>
  <?php foreach ($posts as $post):
    require BASE_PATH . '/templates/post_card.php';
  endforeach; ?>
  <?php if ($olderUrl): ?>
  <nav class="pager"><a href="<?= h($olderUrl) ?>" class="btn btn-secondary">Older posts</a></nav>
  <?php endif; ?>
<?php endif; ?>

<?php require BASE_PATH . '/templates/layout_end.php'; ?>
