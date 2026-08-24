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
 */
function deliver_to_followers(array $activity, array $account, array $extraInboxes = []): void
{
    $followers = db_all(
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
    $to = (array)($activity['to'] ?? []);
    $cc = (array)($activity['cc'] ?? []);
    if (in_array(AP_PUBLIC, array_merge($to, $cc), true)) {
        require_once __DIR__ . '/relay.php';
        foreach (get_relay_inboxes() as $relayInbox) {
            $inboxes[$relayInbox] = true;
        }
    }

    $body = json_encode($activity, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($body === false)
        return;

    foreach (array_keys($inboxes) as $inboxUrl) {
        deliver_to_inbox($inboxUrl, $body, $account, $activity['type'] ?? 'Activity');
    }

    // No cron in this project, so housekeeping rides along with real traffic.
    maybe_prune_dead_inboxes();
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

        $headers = http_sig_sign($inboxUrl, $body, $account);
        $curlHeaders = [];
        foreach ($headers as $k => $v) {
            $curlHeaders[] = "{$k}: {$v}";
        }
        $curlHeaders[] = 'User-Agent: ActivityPub-Bot/1.0 (+' . base_url() . ')';

        // Signed requests are not replayed to redirect targets: a redirect would
        // invalidate the signature anyway, and following it blindly is an SSRF risk.
        $result = url_guard_request($inboxUrl, 'POST', $curlHeaders, $body, 15);

        $response  = $result['body'];
        $httpCode  = $result['status'];
        $curlError = $result['error'] ?? '';

        if ($httpCode === 0) {
            throw new RuntimeException('cURL error: ' . ($curlError !== '' ? $curlError : 'request failed'));
        }

        if ($httpCode >= 200 && $httpCode < 300) {
            update_log_status($logId, 'delivered');
            if ($trackHealth) record_inbox_success($inboxUrl);
            return true;
        }

        $error = "HTTP {$httpCode}: " . substr((string) $response, 0, 300);
        update_log_status($logId, 'failed', $error);
        if ($trackHealth) record_inbox_failure($inboxUrl, $httpCode, $error);
        return false;
    } catch (Throwable $e) {
        update_log_status($logId, 'failed', $e->getMessage());
        // Nothing reached the far end: an unresolvable/blocked host, a timeout or
        // a redirect loop all land here and count the same as a transport failure.
        if ($trackHealth) record_inbox_failure($inboxUrl, 0, $e->getMessage());
        return false;
    }
}

/**
 * Resolve a remote actor's inbox URLs.
 */
function resolve_actor_inbox(string $actorUri): array
{
    $actor = fetch_remote_actor($actorUri);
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
    $inboxInfo = resolve_actor_inbox($targetActorUri);
    $inbox = $inboxInfo['shared_inbox'] ?: $inboxInfo['inbox'];
    if (empty($inbox))
        return;

    $body = json_encode($activity, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($body === false)
        return;

    deliver_to_inbox($inbox, $body, $account, $activity['type'] ?? 'Activity');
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
