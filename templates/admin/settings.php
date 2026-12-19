<?php
$pageTitle = 'Settings';
require BASE_PATH . '/templates/admin/layout.php';
?>

<h1>Server Settings</h1>

<?php if (!empty($success)): ?><div class="alert alert-success"><?= h($success) ?></div><?php endif; ?>
<?php if (!empty($errors)): ?><div class="alert alert-error"><?= implode('<br>', array_map('h', $errors)) ?></div><?php endif; ?>

<div class="card">
  <form method="POST" action="<?= h(admin_url('settings')) ?>">
    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">

    <div class="form-group">
      <label for="set-domain">Domain (no https:// — e.g. bots.example.com)</label>
      <input type="text" id="set-domain" name="domain" required value="<?= h($settings['domain']) ?>">
      <small class="form-hint">Changing this will break existing actor URIs and followers.</small>
    </div>

    <div class="form-group">
      <label for="set-max-log-rows">Max log rows (auto-clear oldest when exceeded)</label>
      <input type="number" id="set-max-log-rows" name="max_log_rows" value="<?= h($settings['max_log_rows']) ?>" min="100" step="100">
    </div>

    <div class="form-group">
      <label for="set-log-retention">Log retention (days — delete entries older than this, 0 = keep forever)</label>
      <input type="number" id="set-log-retention" name="log_retention_days" value="<?= h($settings['log_retention_days']) ?>" min="0" step="1">
    </div>

    <div class="form-group">
      <label for="set-media-max">Max media upload size (MB)</label>
      <input type="number" id="set-media-max" name="media_max_mb" value="<?= h((string)$settings['media_max_mb']) ?>" min="1" max="500">
    </div>

    <div class="form-group">
      <label for="set-webhook">Webhook URL (leave blank to disable)</label>
      <input type="url" id="set-webhook" name="webhook_url" value="<?= h($settings['webhook_url']) ?>" placeholder="https://example.com/webhook">
      <small class="form-hint">Receives a POST request (JSON) when someone replies to a bot post.</small>
    </div>

    <div class="form-group">
      <label for="set-cron-url">Web cron URL</label>
      <input type="text" id="set-cron-url" value="<?= h($settings['cron_queue_url']) ?>" readonly data-select-on-click>
      <small class="form-hint">
        Deliveries to followers are queued; something has to drain that queue every minute or
        nothing goes out. With shell access run <code>php bin/queue.php</code> from cron —
        otherwise point a web cron service at this URL. Treat it as a secret: anyone with it
        can trigger delivery runs.
      </small>
    </div>

    <div class="form-group">
      <label for="set-workers">Parallel delivery workers</label>
      <input type="number" id="set-workers" name="queue_max_workers" value="<?= h($settings['queue_max_workers']) ?>" min="1" max="<?= QUEUE_MAX_WORKERS ?>" step="1">
      <small class="form-hint">
        How many <code>bin/queue.php</code> runs may deliver at the same time. Each run takes
        the oldest queued deliveries first, so the queue stays first-in, first-out however many
        run at once. A run that finds every worker busy exits immediately, so a slow batch never
        delays the next minute&rsquo;s deliveries.
      </small>
    </div>

    <div class="form-group">
      <label for="set-dead-days">Give up on unreachable servers after (days, 0 = never)</label>
      <input type="number" id="set-dead-days" name="dead_inbox_days" value="<?= h($settings['dead_inbox_days']) ?>" min="0" max="365" step="1">
      <small class="form-hint">
        When an inbox (node/server) has repeatedly answered every delivery with a timeout,
        DNS failure, 404/410 or 5xx for this many days, its followers are sent a Reject of
        their original Follow. The followers are dropped and any dead relays deleted.
        A single successful delivery clears the record entirely. Rate limits (429) and
        signature rejections (401/403) do not count.
      </small>
    </div>

    <div class="form-group">
      <label for="set-relays">Relays (one inbox URL per line)</label>
      <textarea id="set-relays" name="relays" rows="4" placeholder="https://relay.toot.io/inbox"><?= h(implode("\n", $relayUrls)) ?></textarea>
      <small class="form-hint">ActivityPub relays for wider federation. Public posts will be sent to accepted relays.</small>
<?php if (!empty($relayStatus)): ?>
      <div class="relay-status" style="margin-top:0.5rem;">
<?php foreach ($relayStatus as $url => $st): ?>
        <div style="font-size:0.85em;margin-bottom:0.25rem;">
          <code><?= h($url) ?></code> —
<?php if ($st['accepted'] === $st['total']): ?>
          <span class="badge badge-success"><?= $st['accepted'] ?>/<?= $totalBots ?> bots accepted</span>
<?php elseif (!empty($st['dead'])): ?>
          <span class="badge badge-danger"><?= $st['dead'] ?> dead (unreachable — re-save to resubscribe)</span>
<?php elseif ($st['rejected'] > 0): ?>
          <span class="badge badge-danger"><?= $st['rejected'] ?> rejected</span>
<?php else: ?>
          <span class="badge badge-secondary"><?= $st['pending'] ?> pending</span>
<?php endif; ?>
        </div>
<?php endforeach; ?>
      </div>
<?php endif; ?>
    </div>

    <hr class="hr-divider">
    <h2>Change Admin Password</h2>
    <div class="form-group">
      <label for="set-admin-password">New Admin Password (leave blank to keep current)</label>
      <input type="password" id="set-admin-password" name="admin_password" autocomplete="new-password" minlength="8">
    </div>
    <div class="form-group">
      <label for="set-admin-password2">Confirm New Password</label>
      <input type="password" id="set-admin-password2" name="admin_password2" autocomplete="new-password">
    </div>

    <button type="submit" class="btn btn-primary">Save Settings</button>
  </form>
</div>

<div class="card">
  <h2>Delivery Health</h2>
<?php if (!empty($failureWave)): ?>
  <div class="alert alert-warning">
    Most known inboxes are failing at once. Automatic pruning is paused until that clears —
    a wave like this normally means a local problem (signing key, clock, outbound network)
    rather than every server dying at the same time.
  </div>
<?php endif; ?>
<?php if (empty($failingInboxes)): ?>
  <p class="move-description">Every known inbox accepted its last delivery.</p>
<?php else: ?>
  <p class="move-description">
    Inboxes currently in a failing streak. Those still failing after
    <?= h($settings['dead_inbox_days']) ?> day(s) are pruned automatically.
  </p>
  <div class="table-scroll">
  <table class="table">
    <thead>
      <tr><th>Inbox</th><th>Failing since</th><th>Attempts</th><th>Affects</th><th>Last error</th></tr>
    </thead>
    <tbody>
<?php foreach ($failingInboxes as $fi): ?>
      <tr>
        <td><code><?= h($fi['inbox_url']) ?></code></td>
        <td><?= h(format_datetime($fi['first_failure_at'], 'M j, Y g:i A')) ?></td>
        <td><?= (int)$fi['failure_count'] ?></td>
        <td>
          <?= (int)$fi['follower_count'] ?> follower(s)<?php if ((int)$fi['relay_count'] > 0): ?>,
          <?= (int)$fi['relay_count'] ?> relay sub(s)<?php endif; ?>
        </td>
        <td class="failing-inbox-error"><?= h($fi['last_error']) ?></td>
      </tr>
<?php endforeach; ?>
    </tbody>
  </table>
  </div>
<?php endif; ?>

<?php if ((int)$settings['dead_inbox_days'] > 0): ?>
  <form method="POST" action="<?= h(admin_url('settings')) ?>"
        data-confirm="Retire followers and relay subscriptions on every inbox that has been failing for the full grace period?">
    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
    <input type="hidden" name="action" value="prune_dead">
    <button type="submit" class="btn btn-secondary">
      Prune dead inboxes now (failing longer than <?= h($settings['dead_inbox_days']) ?> day(s))
    </button>
  </form>
<?php endif; ?>
</div>

<div class="card">
  <h2>API Usage</h2>
  <p class="move-description">
    Each bot can be controlled programmatically via the REST API using HTTP Basic auth (bot username + password).
  </p>
  <pre class="pre-block">
# Create a post
curl -u botname:botpassword \
     -X POST <?= h(base_url()) ?>/api/post \
     -H "Content-Type: application/json" \
     -d '{"content":"Hello Fediverse! #test","visibility":"public"}'

# Upload media
curl -u botname:botpassword \
     -X POST <?= h(base_url()) ?>/api/media \
     -F "file=@photo.jpg" \
     -F "alt_text=A photo"

# Post with media (use ID from upload response)
curl -u botname:botpassword \
     -X POST <?= h(base_url()) ?>/api/post \
     -H "Content-Type: application/json" \
     -d '{"content":"Check this out!","media_ids":[1]}'

# Edit a post
curl -u botname:botpassword \
     -X PUT "<?= h(base_url()) ?>/api/post?post_id=1" \
     -H "Content-Type: application/json" \
     -d '{"content":"Updated content"}'

# Delete a post
curl -u botname:botpassword \
     -X DELETE "<?= h(base_url()) ?>/api/post?post_id=1"

# Boost a post (here or on another server), and undo it
curl -u botname:botpassword \
     -X POST <?= h(base_url()) ?>/api/boost \
     -H "Content-Type: application/json" \
     -d '{"url":"https://mastodon.social/@alice/123"}'

curl -u botname:botpassword \
     -X POST <?= h(base_url()) ?>/api/unboost \
     -H "Content-Type: application/json" \
     -d '{"url":"https://mastodon.social/@alice/123"}'

# Follow a remote account
curl -u botname:botpassword \
     -X POST <?= h(base_url()) ?>/api/follow \
     -H "Content-Type: application/json" \
     -d '{"actor_uri":"https://mastodon.social/users/alice"}'
  </pre>
</div>

<?php require BASE_PATH . '/templates/admin/layout_end.php'; ?>
