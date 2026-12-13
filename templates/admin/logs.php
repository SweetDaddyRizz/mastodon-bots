<?php
$pageTitle = 'Activity Logs';
$extraMainClass = 'logs-page';
require BASE_PATH . '/templates/admin/layout.php';
?>

<?php
$formQuery = $filterQuery ? '?' . http_build_query($filterQuery) : '';
$botName = '';
foreach ($accounts as $acc) {
    if ($botId == $acc['id']) $botName = '@' . $acc['username'];
}
?>
<h1>Activity Logs</h1>
<p class="text-sm text-muted">
  <?= count($logs) >= $logLimit ? 'Showing the newest ' . $logLimit . ' matching entries.' : count($logs) . ' matching ' . (count($logs) === 1 ? 'entry' : 'entries') . '.' ?>
</p>

<?php if (isset($_GET['cleared'])): ?><div class="alert alert-success">Cleared <?= (int)$_GET['cleared'] ?> log entries.</div><?php endif; ?>

<?php if (isset($_GET['replayed'])):
  $rpDone = (int)$_GET['replayed'];
  $rpTried = (int)($_GET['attempted'] ?? 0);
  $rpHours = (int)($_GET['hours'] ?? 0);
?>
<div class="alert <?= $rpDone === $rpTried ? 'alert-success' : 'alert-warning' ?>">
  Replayed <?= $rpDone ?> of <?= $rpTried ?> failed <?= $rpTried === 1 ? 'delivery' : 'deliveries' ?>
  from the last <?= $rpHours ?>h.
  <?php if ($rpTried === 0): ?>Nothing to retry in that period.<?php endif; ?>
  <?php if (!empty($_GET['remaining'])): ?>
  More than <?= (int)REPLAY_MAX_ATTEMPTS ?> were queued — run it again to continue.
  <?php endif; ?>
</div>
<?php endif; ?>

<div class="logs-filter-bar">
  <?php // Clearing ignores the direction/type/failure filters; the label and prompt say exactly what goes. ?>
  <form method="POST" action="<?= h(admin_url('logs' . ($botId ? '/' . $botId : '') . '/clear') . $formQuery) ?>"
        data-confirm="<?= h($botName ? "Delete every log entry for {$botName}? Other filters are not applied." : 'Delete every log entry for all bots? Filters are not applied.') ?>">
    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
    <button type="submit" class="btn btn-danger"><?= h($botName ? "Clear All {$botName} Logs" : 'Clear All Logs') ?></button>
  </form>

  <div class="flex-row" id="logs-filters" data-base="<?= h(admin_url('logs')) ?>">
    <select class="btn btn-secondary logs-filter-select" id="logs-direction-filter" aria-label="Direction">
      <option value="" <?= empty($direction) ? 'selected' : '' ?>>All directions</option>
      <option value="in" <?= $direction === 'in' ? 'selected' : '' ?>>Incoming</option>
      <option value="out" <?= $direction === 'out' ? 'selected' : '' ?>>Outgoing</option>
    </select>
    <select class="btn btn-secondary logs-filter-select" id="logs-bot-filter" aria-label="Bot">
      <option value="">All bots</option>
      <?php foreach ($accounts as $acc): ?>
      <option value="<?= $acc['id'] ?>" <?= $botId == $acc['id'] ? 'selected' : '' ?>>@<?= h($acc['username']) ?></option>
      <?php endforeach; ?>
    </select>
    <select class="btn btn-secondary logs-filter-select" id="logs-event-filter" aria-label="Event type">
      <option value="" <?= empty($eventType) ? 'selected' : '' ?>>All event types</option>
      <?php
      $eventTypes = ['Follow', 'Accept', 'Reject', 'Undo', 'Create', 'Update', 'Delete', 'Announce', 'Like', 'Block', 'Move', 'Replay', 'PruneDeadInboxes'];
      sort($eventTypes, SORT_NATURAL | SORT_FLAG_CASE);
      foreach ($eventTypes as $et): ?>
      <option value="<?= $et ?>" <?= $eventType === $et ? 'selected' : '' ?>><?= $et ?></option>
      <?php endforeach; ?>
    </select>
    <label class="logs-failed-toggle">
      <input type="checkbox" id="logs-failed-filter" <?= !empty($failedOnly) ? 'checked' : '' ?>>
      Failures only
    </label>
  </div>

  <form class="logs-replay" method="POST"
        action="<?= h(admin_url('logs' . ($botId ? '/' . $botId : '') . '/replay') . $formQuery) ?>"
        data-confirm="Retry all failed deliveries from the selected period?">
    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
    <select class="btn btn-secondary logs-filter-select" name="hours" aria-label="Replay period">
      <?php foreach ([1, 3, 6, 12, 24, 48, 72] as $hOpt): ?>
      <option value="<?= $hOpt ?>" <?= $hOpt === 24 ? 'selected' : '' ?>>
        Last <?= $hOpt ?>h<?= $hOpt === 24 ? ' (1 day)' : ($hOpt === 48 ? ' (2 days)' : ($hOpt === 72 ? ' (3 days)' : '')) ?>
      </option>
      <?php endforeach; ?>
    </select>
    <button type="submit" class="btn btn-secondary">Replay Failed</button>
  </form>
</div>

<?php if (empty($logs)): ?>
<div class="card no-logs">No log entries.</div>
<?php else: ?>
<div class="card table-no-padding">
  <div class="table-scroll">
  <table>
    <thead class="logs-thead">
      <tr>
        <th>ID</th>
        <th>Bot</th>
        <th>Dir</th>
        <th>Type</th>
        <th>Summary</th>
        <th>Status</th>
        <th>Target</th>
        <th>Time</th>
        <th>Details</th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($logs as $log):
    // Build human-readable summary from activity JSON
    $aj = json_decode($log['activity_json'] ?? '{}', true) ?? [];
    $type = $log['activity_type'] ?? '';
    $actor = $aj['actor'] ?? '';
    $actorShort = is_string($actor) ? (parse_url($actor, PHP_URL_HOST) . '/@' . preg_replace('#^/(users/)?#', '', (string) parse_url($actor, PHP_URL_PATH))) : '';
    // Simplify actor to just @user@host when possible
    if (is_string($actor) && preg_match('#/users/([^/]+)$#', $actor, $m)) {
        $actorShort = '@' . $m[1] . '@' . parse_url($actor, PHP_URL_HOST);
    }
    $obj = $aj['object'] ?? '';
    $objId = is_array($obj) ? ($obj['id'] ?? '') : (is_string($obj) ? $obj : '');
    $objId = is_string($objId) ? $objId : '';
    $objType = is_array($obj) ? ($obj['type'] ?? '') : '';
    $objType = is_string($objType) ? $objType : '';

    // Everything below comes from remote, unauthenticated activity JSON, so each
    // piece is escaped before it reaches the page. $objLink renders a link only
    // for real http(s) URLs — anything else is shown as escaped text.
    $objLink = static function (string $id): string {
        if ($id === '') return '';
        if (filter_var($id, FILTER_VALIDATE_URL) && preg_match('#^https?://#i', $id)) {
            return '<a href="' . h($id) . '" rel="noopener noreferrer nofollow">' . h($id) . '</a>';
        }
        return h($id);
    };
    $snippet = static function ($raw, int $limit): string {
        $text = is_string($raw) ? $raw : '';
        // Decode first, then escape once at the end — decoding after escaping
        // would re-introduce live markup.
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return h(mb_substr($text, 0, $limit));
    };
    $actorShortHtml = h($actorShort);
    $objIdHtml = $objLink($objId);
    $summary = match ($type) {
        'Follow' => $actorShort ? "follow from {$actorShortHtml}" : 'follow',
        'Accept' => $actorShort ? "accepted by {$actorShortHtml}" : 'accept',
        'Reject' => $actorShort ? "rejected by {$actorShortHtml}" : 'reject',
        'Undo' => $objType ?
        'undo ' . h(strtolower($objType)) . ($actorShort ? " by {$actorShortHtml}" : '') :
        'undo' . ($actorShort ? " by {$actorShortHtml}" : ''),
        'Create' => 'post: ' . $snippet(is_array($obj) ? ($obj['content'] ?? $obj['summary'] ?? '') : '', 120)
        . ($objIdHtml !== '' ? ' [' . $objIdHtml . ']' : ''),
        'Update' => 'update: ' . $snippet(is_array($obj) ? ($obj['content'] ?? $obj['summary'] ?? $objId) : $objId, 100)
        . ($objIdHtml !== '' ? ' [' . $objIdHtml . ']' : ''),
        'Delete' => 'delete: ' . $objIdHtml,
        'Announce' => 'boost: ' . $objIdHtml,
        'Like' => 'like: ' . $objIdHtml,
        'Block' => 'block: ' . $objIdHtml,
        'Move' => 'move → ' . h(is_string($aj['target'] ?? '') ? (string)($aj['target'] ?? '') : ''),
        'Replay' => 'replayed ' . (int)($aj['delivered'] ?? 0) . ' of ' . (int)($aj['attempted'] ?? 0)
        . ' failed deliveries from the last ' . (int)($aj['hours'] ?? 0) . 'h',
        default => '',
    };
?>
    <tr class="log-row">
      <td class="log-id-cell" data-label="ID"><?= (int)$log['id'] ?></td>
      <td class="log-bot-cell" data-label="Bot"><?= $log['username'] ? '@' . h($log['username']) : '—' ?></td>
      <td data-label="Dir">
        <?php if ($log['direction'] === 'in'): ?>
        <span class="badge badge-secondary">↙ in</span>
        <?php else: ?>
        <span class="badge badge-secondary">↗ out</span>
        <?php endif; ?>
      </td>
      <td class="log-type-cell" data-label="Type"><?= h($type) ?></td>
      <td class="log-summary-cell" data-label="Summary"><span class="log-cell-value"><?= $summary ?: '—' ?></span></td>
      <td data-label="Status">
        <?php if ($log['status'] === 'delivered' || $log['status'] === 'received'): ?>
        <span class="badge badge-success"><?= h($log['status']) ?></span>
        <?php elseif ($log['status'] === 'failed'): ?>
        <span class="badge badge-danger">failed</span>
        <?php else: ?>
        <span class="badge badge-warning"><?= h($log['status']) ?></span>
        <?php endif; ?>
      </td>
      <td class="log-target-cell" data-label="Target"><span class="log-cell-value"><?php
        // Same treatment as object ids: a link only for real http(s) URLs,
        // escaped text for anything else.
        $target = (string)($log['target_inbox'] ?: $log['remote_actor'] ?: '');
        echo $target === '' ? '—' : $objLink($target);
      ?></span></td>
      <td class="log-time-cell" data-label="Time"><?= h(format_datetime($log['created_at'], 'M j H:i')) ?></td>
      <td data-label="Details">
        <?php if (!empty($log['error'])): ?>
        <button type="button" class="btn btn-secondary btn-sm btn-error" data-toggle-next aria-expanded="false">⚠ error</button>
        <pre class="error-detail-box"><?= h($log['error']) ?></pre>
        <?php else: ?>
        <button type="button" class="btn btn-secondary btn-sm" data-toggle-next aria-expanded="false">JSON</button>
        <pre class="json-detail-box"><?= h(json_encode(json_decode($log['activity_json']), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) ?></pre>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</div>
<?php endif; ?>

<?php require BASE_PATH . '/templates/admin/layout_end.php'; ?>
