<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/http_sig.php';
require_once __DIR__ . '/logger.php';
require_once __DIR__ . '/activity.php';
require_once __DIR__ . '/inbox_health.php';

/**
 * Deliver an activity to all accepted followers of a local account.
 * Also accepts extra inbox URLs (e.g. for DMs or explicit targets).
 *
 * Followers are left out when the activity names an audience that includes
 * neither them nor the public: a direct message goes to the extra inboxes only.
 */
function deliver_to_followers(array $activity, array $account, array $extraInboxes = []): void
{
    $audience = [...(array)($activity['to'] ?? []), ...(array)($activity['cc'] ?? [])];
    $isPublic = in_array(AP_PUBLIC, $audience, true);
    // A Move names no audience at all; it is for every follower.
    $toFollowers = $isPublic
        || in_array(followers_url($account['username']), $audience, true)
        || (!isset($activity['to']) && !isset($activity['cc']));

    $followers = !$toFollowers ? [] : db_all(
        "SELECT follower_inbox, shared_inbox FROM followers
         WHERE account_id = ? AND accepted = 1",
        [$account['id']]
    );

    // Deduplicate inboxes (prefer shared inbox)
    $inboxes = [];
    foreach ($followers as $f) {
        $inbox = !empty($f['shared_inbox']) ? $f['shared_inbox'] : $f['follower_inbox'];
        if (!empty($inbox))
            $inboxes[$inbox] = true;
    }
    foreach ($extraInboxes as $inbox) {
        if (!empty($inbox))
            $inboxes[$inbox] = true;
    }

    // Include active relay inboxes for public activities
    if ($isPublic) {
        require_once __DIR__ . '/relay.php';
        foreach (get_relay_inboxes() as $relayInbox) {
            $inboxes[$relayInbox] = true;
        }
    }

    $body = json_encode($activity, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($body === false)
        return;

    // Fan-out is queued rather than sent inline: one slow inbox would otherwise
    // hold the whole request open for its full timeout, and a failure would wait
    // for a manual replay. Single-target deliveries (Accept, Reject, Follow,
    // relay operations) stay synchronous — the caller wants the outcome now.
    $type = $activity['type'] ?? 'Activity';
    foreach (array_keys($inboxes) as $inboxUrl) {
        queue_delivery($inboxUrl, $body, $account, $type);
    }

    // No cron in this project, so housekeeping rides along with real traffic.
    maybe_prune_dead_inboxes();
}

/**
 * Record one queued delivery, along with the activities_log row the drainer
 * will write its outcome onto.
 *
 * The log row is created here, at the moment the activity happened, so the
 * Logs page shows queued work as `pending` immediately instead of only once
 * the drainer picks it up.
 */
function queue_delivery(string $inboxUrl, string $body, array $account, string $activityType): void
{
    $logId = log_activity(
        (int) $account['id'],
        'out',
        $activityType,
        $body,
        '',
        $inboxUrl,
        'pending'
    );

    db_run(
        "INSERT INTO delivery_queue (account_id, log_id, inbox, activity_type, body)
         VALUES (?, ?, ?, ?, ?)",
        [(int) $account['id'], $logId, $inboxUrl, $activityType, $body]
    );
}

/**
 * Deliver an activity JSON body to a single inbox URL, signing with HTTP Signatures.
 */
function deliver_to_inbox(string $inboxUrl, string $body, array $account, string $activityType, bool $trackHealth = true): void
{
    $logId = log_activity(
        (int) $account['id'],
        'out',
        $activityType,
        $body,
        '',
        $inboxUrl,
        'pending'
    );

    deliver_body_to_inbox($inboxUrl, $body, $account, $logId, $trackHealth);
}

/**
 * POST an already-built activity body to one inbox and record the outcome on an
 * existing log row.
 *
 * The body is sent byte-for-byte as given — a retry therefore re-delivers the
 * original activity untouched, keeping its id and `published` timestamp. Only
 * the HTTP signature is regenerated, because its Date header must be current or
 * the receiving server rejects the request as stale.
 *
 * Returns true when the inbox accepted the activity.
 */
function deliver_body_to_inbox(string $inboxUrl, string $body, array $account, int $logId, bool $trackHealth = true): bool
{
    try {
        // Inbox URLs come from remote input (follower registrations, actor
        // documents), so they must be validated before we connect.
        if (url_guard_resolve($inboxUrl) === null) {
            throw new RuntimeException('Refusing to deliver to non-public inbox URL');
        }

        // Signed requests are not replayed to redirect targets: a redirect would
        // invalidate the signature anyway, and following it blindly is an SSRF risk.
        $result = url_guard_request($inboxUrl, 'POST', deliver_request_headers($inboxUrl, $body, $account), $body, 15);
    } catch (Throwable $e) {
        return deliver_record_result($inboxUrl, 0, '', $e->getMessage(), $logId, $trackHealth);
    }

    return deliver_record_result($inboxUrl, $result['status'], $result['body'], deliver_transport_error($result), $logId, $trackHealth);
}

/**
 * Signed headers for POSTing $body to an inbox, in cURL's "Name: value" form.
 */
function deliver_request_headers(string $inboxUrl, string $body, array $account): array
{
    $curlHeaders = [];
    foreach (http_sig_sign($inboxUrl, $body, $account) as $k => $v) {
        $curlHeaders[] = "{$k}: {$v}";
    }
    $curlHeaders[] = 'User-Agent: ActivityPub-Bot/1.0 (+' . base_url() . ')';
    return $curlHeaders;
}

/** Log message for a request that got no HTTP response at all. */
function deliver_transport_error(array $result): string
{
    $error = $result['error'] ?? '';
    return 'cURL error: ' . ($error !== '' ? $error : 'request failed');
}

/**
 * Write a delivery outcome onto its log row and the inbox health record.
 *
 * $httpCode 0 means nothing reached the far end: an unresolvable/blocked host,
 * a timeout or a redirect loop all count the same as a transport failure, and
 * $error says which.
 */
function deliver_record_result(string $inboxUrl, int $httpCode, string $response, string $error, int $logId, bool $trackHealth = true): bool
{
    if ($httpCode >= 200 && $httpCode < 300) {
        update_log_status($logId, 'delivered');
        if ($trackHealth) record_inbox_success($inboxUrl);
        return true;
    }

    if ($httpCode !== 0) {
        $error = "HTTP {$httpCode}: " . substr($response, 0, 300);
    }
    update_log_status($logId, 'failed', $error);
    if ($trackHealth) record_inbox_failure($inboxUrl, $httpCode, $error);
    return false;
}

/**
 * Resolve a remote actor's inbox URLs.
 */
function resolve_actor_inbox(string $actorUri, ?array $signAs = null): array
{
    $actor = fetch_remote_actor($actorUri, $signAs);
    if ($actor === null)
        return ['inbox' => '', 'shared_inbox' => ''];

    return [
        'inbox' => $actor['inbox'] ?? '',
        'shared_inbox' => $actor['endpoints']['sharedInbox'] ?? '',
    ];
}

/**
 * Deliver an activity to a single remote actor (by resolving their inbox).
 */
function deliver_to_actor(array $activity, array $account, string $targetActorUri): void
{
    $inboxInfo = resolve_actor_inbox($targetActorUri, $account);
    $inbox = $inboxInfo['shared_inbox'] ?: $inboxInfo['inbox'];
    if (empty($inbox))
        return;

    $body = json_encode($activity, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($body === false)
        return;

    deliver_to_inbox($inbox, $body, $account, $activity['type'] ?? 'Activity');
}

/**
 * Queue an activity for a remote actor whose document is already in hand —
 * the replies an inbox sends (Accepts) to the signer it just verified.
 *
 * Queued rather than sent inline, so a remote server that is briefly down
 * still gets its Accept on a later retry instead of showing the follow as
 * pending forever, and the inbox request answers without waiting on it.
 */
function queue_to_actor(array $activity, array $account, array $actor): void
{
    $inbox = ($actor['endpoints']['sharedInbox'] ?? '') ?: ($actor['inbox'] ?? '');
    if (!is_string($inbox) || $inbox === '')
        return;

    $body = json_encode($activity, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($body === false)
        return;

    queue_delivery($inbox, $body, $account, $activity['type'] ?? 'Activity');
}

/**
 * Oldest failed outbound delivery that may still be replayed, in hours.
 * Anything older than this is considered dead and is not offered for retry.
 */
const REPLAY_MAX_AGE_HOURS = 72;

/** Safety cap on how many deliveries a single replay run will attempt. */
const REPLAY_MAX_ATTEMPTS = 500;

/**
 * Retry every failed outbound delivery from the last $hours hours.
 *
 * Each activity is re-sent exactly as it was originally posted — the stored
 * body goes back out byte-for-byte, so ids and `published` timestamps are
 * preserved. Results are written back onto the original log rows rather than
 * appended as new ones; the only row added is a single summary entry recording
 * what the run covered.
 *
 * Returns ['attempted','delivered','failed','skipped','remaining','hours'].
 */
function replay_failed_deliveries(int $hours, ?int $accountId = null): array
{
    $hours = max(1, min(REPLAY_MAX_AGE_HOURS, $hours));

    $params = ["-{$hours} hours"];
    $sql = "SELECT id, account_id, target_inbox, activity_json
            FROM activities_log
            WHERE direction = 'out'
              AND status = 'failed'
              AND target_inbox <> ''
              AND created_at >= datetime('now', ?)";
    if ($accountId !== null) {
        $sql .= " AND account_id = ?";
        $params[] = $accountId;
    }
    // Oldest first, so the timeline is replayed in the order it happened.
    $sql .= " ORDER BY id ASC LIMIT " . (REPLAY_MAX_ATTEMPTS + 1);

    $rows = db_all($sql, $params);

    $remaining = 0;
    if (count($rows) > REPLAY_MAX_ATTEMPTS) {
        $rows      = array_slice($rows, 0, REPLAY_MAX_ATTEMPTS);
        $remaining = 1; // at least one more waiting; exact count is not worth a second query
    }

    $stats = ['attempted' => 0, 'delivered' => 0, 'failed' => 0, 'skipped' => 0];
    $accounts = [];

    foreach ($rows as $row) {
        $accId = (int) ($row['account_id'] ?? 0);
        if ($accId === 0) {
            $stats['skipped']++;
            continue;
        }

        if (!array_key_exists($accId, $accounts)) {
            $accounts[$accId] = get_account_by_id($accId);
        }
        $account = $accounts[$accId];
        // The account was deleted after the activity was logged; nothing left to sign with.
        if ($account === null) {
            $stats['skipped']++;
            continue;
        }

        $stats['attempted']++;
        $ok = deliver_body_to_inbox(
            (string) $row['target_inbox'],
            (string) $row['activity_json'],
            $account,
            (int) $row['id']
        );
        $ok ? $stats['delivered']++ : $stats['failed']++;
    }

    $stats['remaining'] = $remaining;
    $stats['hours']     = $hours;

    log_activity(
        $accountId,
        'out',
        'Replay',
        json_encode($stats, JSON_UNESCAPED_SLASHES),
        '',
        '',
        'delivered'
    );

    return $stats;
}

/**
 * Backoff schedule, in minutes, indexed by the number of attempts already made.
 * The last entry repeats until QUEUE_MAX_AGE_HOURS retires the row.
 */
const QUEUE_BACKOFF_MINUTES = [1, 5, 30, 120, 360];

/**
 * How long a queued delivery keeps being retried before it is given up on.
 * Shorter than REPLAY_MAX_AGE_HOURS: a day of automatic retries is enough to
 * ride out a restart or a brief outage, and anything still failing after that
 * remains available to a manual replay from the Logs page.
 */
const QUEUE_MAX_AGE_HOURS = 24;

/** Rows claimed by a run that died are handed back after this many minutes. */
const QUEUE_CLAIM_TIMEOUT_MINUTES = 30;

/** Deliveries attempted per drain run. */
const QUEUE_BATCH_SIZE = 200;

/**
 * Deliveries a drain run keeps in flight at once. One slow or dead inbox then
 * only holds up its own slot instead of every delivery queued behind it.
 */
const QUEUE_CONCURRENCY = 10;

/** How many drain runs may work the queue at the same time, by default. */
const QUEUE_DEFAULT_WORKERS = 3;

/** Hard ceiling on concurrent drain runs, whatever the setting says. */
const QUEUE_MAX_WORKERS = 16;

/**
 * Wall-clock budget for one drain run. Kept under a minute so runs triggered
 * once a minute do not pile up, and under the default PHP max_execution_time
 * so a web cron request is never cut off mid-delivery.
 */
const QUEUE_RUN_SECONDS = 25;

/**
 * Concurrent drain runs allowed. A run that finds every slot taken exits
 * instead of waiting, so a long-running batch never delays the next minute's
 * work — it just caps how much of it happens at once.
 */
function queue_max_workers(): int
{
    $n = (int) (db_setting('queue_max_workers') ?? QUEUE_DEFAULT_WORKERS);
    return max(1, min(QUEUE_MAX_WORKERS, $n));
}

/**
 * Take one of the worker slots, or return null when they are all busy.
 *
 * The returned handle must stay open for the whole run: closing it (or the
 * process exiting) releases the slot.
 */
function queue_acquire_worker_slot(): mixed
{
    for ($slot = 1, $slots = queue_max_workers(); $slot <= $slots; $slot++) {
        $handle = fopen(BASE_PATH . '/data/queue.lock.' . $slot, 'c');
        if ($handle === false) {
            return null;
        }
        if (flock($handle, LOCK_EX | LOCK_NB)) {
            return $handle;
        }
        fclose($handle);
    }

    return null;
}

/**
 * How long a delivery may sit due (or claimed by a run) before /health reports
 * the queue as stalled. A healthy drainer picks rows up within its polling
 * interval and finishes a run in under a minute; this leaves room for a
 * backlog after a burst while still catching a drainer that has stopped.
 */
const QUEUE_STALL_SECONDS = 900;

/**
 * How long the most-delayed delivery has been waiting, in seconds: the oldest
 * row that is due but unclaimed (counted from when it became due), or claimed
 * by a run that has not finished (counted from the claim). 0 when nothing waits.
 */
function queue_delay_seconds(): int
{
    $row = db_get(
        "SELECT CAST(strftime('%s', 'now') - strftime('%s', MIN(COALESCE(claimed_at, next_attempt_at))) AS INTEGER) AS wait
         FROM delivery_queue
         WHERE claimed_at IS NOT NULL OR next_attempt_at <= datetime('now')"
    );

    return max(0, (int) ($row['wait'] ?? 0));
}

/**
 * Secret used by the web cron endpoint, generated on first use.
 *
 * The queue has to be drainable on hosting without shell access, which means
 * an ordinary URL — so the URL carries an unguessable key.
 */
function cron_key(): string
{
    $key = db_setting('cron_key', '');
    if ($key === '' || $key === null) {
        $key = bin2hex(random_bytes(16));
        db_set_setting('cron_key', $key);
    }

    return $key;
}

/** Full URL to hand to a web cron service. */
function cron_queue_url(): string
{
    return base_url() . '/cron/queue?key=' . cron_key();
}

/**
 * Deliver one batch of due queue rows.
 *
 * Rows are claimed in a single statement, then delivered QUEUE_CONCURRENCY at a
 * time with no transaction open — an HTTP round trip must never be made while
 * holding a write lock on the database.
 *
 * Returns ['claimed','delivered','failed','expired'].
 */
function drain_delivery_queue(int $limit = QUEUE_BATCH_SIZE, int $maxSeconds = QUEUE_RUN_SECONDS): array
{
    $stats    = ['claimed' => 0, 'delivered' => 0, 'failed' => 0, 'expired' => 0];
    $deadline = time() + max(1, $maxSeconds);

    // Hand back rows whose claiming run died before it could finish them.
    db_run(
        "UPDATE delivery_queue SET claimed_at = NULL
         WHERE claimed_at IS NOT NULL
           AND claimed_at < datetime('now', ?)",
        ['-' . QUEUE_CLAIM_TIMEOUT_MINUTES . ' minutes']
    );

    // Give up on anything that has been retried past the replay window; the
    // activities_log row is already marked failed, so the history is kept.
    $stats['expired'] = db_run(
        "DELETE FROM delivery_queue WHERE created_at < datetime('now', ?)",
        ['-' . QUEUE_MAX_AGE_HOURS . ' hours']
    )->rowCount();

    $claim = 'drain-' . getmypid() . '-' . time();
    db_run(
        "UPDATE delivery_queue
         SET claimed_at = datetime('now'), claim_token = ?
         WHERE id IN (
             SELECT id FROM delivery_queue
             WHERE claimed_at IS NULL AND next_attempt_at <= datetime('now')
             ORDER BY id ASC LIMIT " . max(1, $limit) . "
         )",
        [$claim]
    );

    $rows = db_all("SELECT * FROM delivery_queue WHERE claim_token = ? ORDER BY id ASC", [$claim]);
    $stats['claimed'] = count($rows);

    $accounts = [];
    $requests = [];
    $byId     = [];
    foreach ($rows as $row) {
        $accId = (int) $row['account_id'];
        if (!array_key_exists($accId, $accounts)) {
            $accounts[$accId] = get_account_by_id($accId);
        }
        // The account was deleted after the activity was queued; nothing left
        // to sign the request with.
        if ($accounts[$accId] === null) {
            db_run("DELETE FROM delivery_queue WHERE id = ?", [(int) $row['id']]);
            $stats['expired']++;
            continue;
        }

        try {
            $headers = deliver_request_headers((string) $row['inbox'], (string) $row['body'], $accounts[$accId]);
        } catch (Throwable $e) {
            // An unusable private key: fail the row now rather than send it unsigned.
            $ok = deliver_record_result((string) $row['inbox'], 0, '', $e->getMessage(), (int) $row['log_id']);
            queue_settle_row($row, $ok, $stats);
            continue;
        }

        $id = (int) $row['id'];
        $byId[$id] = $row;
        $requests[$id] = [
            'url'     => (string) $row['inbox'],
            'method'  => 'POST',
            'headers' => $headers,
            'body'    => (string) $row['body'],
        ];
    }

    $unstarted = url_guard_request_parallel(
        $requests,
        static function (int $id, array $result) use ($byId, &$stats): void {
            $row = $byId[$id];
            $ok  = deliver_record_result(
                (string) $row['inbox'],
                $result['status'],
                $result['body'],
                deliver_transport_error($result),
                (int) $row['log_id']
            );
            queue_settle_row($row, $ok, $stats, deliver_is_permanent_failure((int) $result['status']));
        },
        QUEUE_CONCURRENCY,
        15,
        $deadline
    );

    // Out of time: hand the rest of the batch straight back so the next run
    // (or another worker) picks it up instead of waiting out the claim.
    if ($unstarted !== []) {
        $placeholders = implode(',', array_fill(0, count($unstarted), '?'));
        db_run(
            "UPDATE delivery_queue SET claimed_at = NULL, claim_token = NULL WHERE id IN ({$placeholders})",
            array_values($unstarted)
        );
        $stats['claimed'] -= count($unstarted);
    }

    return $stats;
}

/**
 * Whether an inbox's answer means sending the same body again cannot succeed.
 *
 * Follows Mastodon: any 4xx except 401/403 (often a signature or key-fetch
 * hiccup that clears up), 408 (timeout) and 429 (rate limit). Transport
 * errors (0) and 5xx are temporary.
 */
function deliver_is_permanent_failure(int $status): bool
{
    return $status >= 400 && $status < 500 && !in_array($status, [401, 403, 408, 429], true);
}

/**
 * Remove a delivered queue row, or schedule a failed one for retry with
 * backoff. A permanent failure is dropped at once; its log row already says
 * failed, so it can still be replayed by hand.
 */
function queue_settle_row(array $row, bool $ok, array &$stats, bool $permanent = false): void
{
    if ($ok) {
        db_run("DELETE FROM delivery_queue WHERE id = ?", [(int) $row['id']]);
        $stats['delivered']++;
        return;
    }

    if ($permanent) {
        db_run("DELETE FROM delivery_queue WHERE id = ?", [(int) $row['id']]);
        $stats['failed']++;
        return;
    }

    $attempts = (int) $row['attempts'] + 1;
    $wait     = QUEUE_BACKOFF_MINUTES[min($attempts - 1, count(QUEUE_BACKOFF_MINUTES) - 1)];
    db_run(
        "UPDATE delivery_queue
         SET attempts = ?, claimed_at = NULL, claim_token = NULL,
             next_attempt_at = datetime('now', ?)
         WHERE id = ?",
        [$attempts, '+' . $wait . ' minutes', (int) $row['id']]
    );
    $stats['failed']++;
}
