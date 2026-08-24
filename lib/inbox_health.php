<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/logger.php';

/**
 * Default grace period, in days, before an inbox that has never come back is
 * considered dead and its followers are retired.
 */
const DEAD_INBOX_DEFAULT_DAYS = 7;

/** Safety cap on how many followers a single prune run will retire. */
const DEAD_INBOX_MAX_PRUNE = 2000;

/**
 * Does this delivery outcome say the *server* is broken, rather than this one
 * request?
 *
 * Counted: transport failures (status 0 — DNS/TLS/timeout/redirect loops, and
 * the url_guard refusal a vanished domain produces), 400 (seen from instances
 * that reject everything we send), 404/410 (the inbox is gone) and 5xx (the
 * instance is down or misconfigured).
 *
 * Deliberately not counted: 401/403 (signature or policy dispute — that is a
 * conversation, not a death) and 429 (rate limiting is the opposite of dead).
 * Those leave an existing failing streak untouched rather than extending or
 * resetting it.
 *
 * A blanket 400 can also mean we are the broken party, which is why
 * prune_dead_inboxes() refuses to run during an account-wide failure wave.
 */
function inbox_failure_counts(int $httpCode): bool
{
    if ($httpCode === 0)   return true;   // cURL error, timeout, TLS, blocked/unresolvable host
    if ($httpCode === 400) return true;
    if ($httpCode === 404) return true;
    if ($httpCode === 410) return true;
    return $httpCode >= 500;
}

/**
 * Below this many distinct known inboxes the health-wave guard is meaningless —
 * a bot with three followers on one instance would trip it permanently.
 */
const DEAD_INBOX_WAVE_MIN_INBOXES = 10;

/** Share of known inboxes that must be failing at once to look like our bug. */
const DEAD_INBOX_WAVE_RATIO = 0.5;

/**
 * Are most known inboxes failing simultaneously?
 *
 * Half the fediverse does not die in the same week. When it looks like it has,
 * the likelier explanation is on our side — a broken signing key, a malformed
 * activity, a local network fault — and retiring followers over it would be
 * unrecoverable. Pruning stands down until the picture is less uniform.
 */
function inbox_failure_wave(): bool
{
    $total = (int)(db_get(
        "SELECT COUNT(*) AS c FROM (
            SELECT DISTINCT CASE WHEN shared_inbox <> '' THEN shared_inbox ELSE follower_inbox END AS inbox
            FROM followers
            UNION
            SELECT DISTINCT inbox_url FROM relays WHERE state <> 'dead'
         )"
    )['c'] ?? 0);

    if ($total < DEAD_INBOX_WAVE_MIN_INBOXES) return false;

    $failing = (int)(db_get("SELECT COUNT(*) AS c FROM inbox_health")['c'] ?? 0);

    return $failing >= (int) ceil($total * DEAD_INBOX_WAVE_RATIO);
}

/**
 * Record the outcome of one delivery attempt against an inbox URL.
 *
 * A success ends the streak by dropping the row entirely; the next failure
 * starts a fresh one.
 */
function record_inbox_success(string $inboxUrl): void
{
    if ($inboxUrl === '') return;
    db_run("DELETE FROM inbox_health WHERE inbox_url = ?", [$inboxUrl]);
}

function record_inbox_failure(string $inboxUrl, int $httpCode, string $error): void
{
    if ($inboxUrl === '' || !inbox_failure_counts($httpCode)) return;

    db_run(
        "INSERT INTO inbox_health (inbox_url, first_failure_at, last_failure_at, failure_count, last_error)
         VALUES (?, datetime('now'), datetime('now'), 1, ?)
         ON CONFLICT(inbox_url) DO UPDATE SET
             last_failure_at = datetime('now'),
             failure_count   = failure_count + 1,
             last_error      = excluded.last_error",
        [$inboxUrl, substr($error, 0, 300)]
    );
}

/** Configured grace period in days; 0 disables pruning entirely. */
function dead_inbox_days(): int
{
    $days = (int)(db_setting('dead_inbox_days') ?? DEAD_INBOX_DEFAULT_DAYS);
    return max(0, min(365, $days));
}

/**
 * Inboxes currently in a failing streak, worst (oldest) first, with the number
 * of followers that would be retired if the streak reaches the grace period.
 */
function get_failing_inboxes(int $limit = 100): array
{
    return db_all(
        "SELECT h.*,
                (SELECT COUNT(*) FROM followers f
                  WHERE CASE WHEN f.shared_inbox <> '' THEN f.shared_inbox ELSE f.follower_inbox END = h.inbox_url
                ) AS follower_count,
                (SELECT COUNT(*) FROM relays r
                  WHERE r.inbox_url = h.inbox_url AND r.state <> 'dead'
                ) AS relay_count
         FROM inbox_health h
         ORDER BY h.first_failure_at ASC
         LIMIT ?",
        [$limit]
    );
}

/**
 * Retire followers whose inbox has been failing continuously for the grace
 * period.
 *
 * There is no way to make a remote server drop its side of the relationship on
 * demand, so each retired follower is sent a Reject of their original Follow —
 * which Mastodon and friends honour by removing the follow — and is then deleted
 * locally regardless of whether that Reject lands. On a genuinely dead server it
 * will not land, and that is fine: the point is to stop paying for deliveries to
 * an inbox that has ignored us for a week.
 *
 * Relays subscribed to a dead inbox get the same treatment: an Undo of their
 * Follow, then the subscription is deleted, so public posts stop being sent
 * there and the relay disappears from the settings list. Adding the URL back
 * resubscribes it from scratch.
 *
 * Returns ['inboxes','followers','relays','skipped','days','wave'].
 */
function prune_dead_inboxes(?int $accountId = null): array
{
    require_once __DIR__ . '/activity.php';
    require_once __DIR__ . '/deliver.php';
    require_once __DIR__ . '/relay.php';

    $days  = dead_inbox_days();
    $stats = ['inboxes' => 0, 'followers' => 0, 'relays' => 0, 'skipped' => 0, 'days' => $days, 'wave' => false];
    if ($days === 0) return $stats;

    if (inbox_failure_wave()) {
        $stats['wave'] = true;
        log_activity(
            $accountId,
            'out',
            'PruneDeadInboxes',
            json_encode(
                ['skipped' => 'most known inboxes are failing at once — looks like a local fault, not dead servers'],
                JSON_UNESCAPED_SLASHES
            ),
            '',
            '',
            'failed'
        );
        return $stats;
    }

    $dead = db_all(
        "SELECT inbox_url, first_failure_at, failure_count, last_error
         FROM inbox_health
         WHERE first_failure_at <= datetime('now', ?)
         ORDER BY first_failure_at ASC",
        ["-{$days} days"]
    );
    if (!$dead) return $stats;

    $accounts = [];
    $retired  = 0;

    foreach ($dead as $row) {
        $inbox = (string) $row['inbox_url'];

        $params = [$inbox];
        $sql = "SELECT * FROM followers
                 WHERE CASE WHEN shared_inbox <> '' THEN shared_inbox ELSE follower_inbox END = ?";
        if ($accountId !== null) {
            $sql .= " AND account_id = ?";
            $params[] = $accountId;
        }
        $followers = db_all($sql, $params);

        $inboxTouched = false;

        foreach ($followers as $follower) {
            if ($retired >= DEAD_INBOX_MAX_PRUNE) break 2;

            $accId = (int) $follower['account_id'];
            if (!array_key_exists($accId, $accounts)) {
                $accounts[$accId] = get_account_by_id($accId);
            }
            $account = $accounts[$accId];
            if ($account === null) {
                $stats['skipped']++;
                continue;
            }

            // Best-effort Reject of the original Follow. Health tracking is off
            // for this send: the inbox is already condemned, and letting a
            // farewell that was always going to fail restart the streak would
            // leave a permanent orphan row behind.
            $reject = build_reject_follow($account, [
                'id'     => $follower['follow_activity_id'],
                'type'   => 'Follow',
                'actor'  => $follower['follower_uri'],
                'object' => actor_url($account['username']),
            ]);
            $body = json_encode($reject, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($body !== false) {
                deliver_to_inbox($inbox, $body, $account, 'Reject', false);
            }

            db_run(
                "DELETE FROM followers WHERE account_id = ? AND follower_uri = ?",
                [$accId, $follower['follower_uri']]
            );

            // One row per removal, so the log answers "where did this follower
            // go?" on its own — with the evidence that condemned the inbox.
            log_activity(
                $accId,
                'out',
                'PruneDeadInboxes',
                json_encode([
                    'removed'          => 'follower',
                    'follower_uri'     => $follower['follower_uri'],
                    'inbox'            => $inbox,
                    'failing_since'    => $row['first_failure_at'],
                    'grace_days'       => $days,
                    'failed_attempts'  => (int) $row['failure_count'],
                    'last_error'       => $row['last_error'],
                ], JSON_UNESCAPED_SLASHES),
                (string) $follower['follower_uri'],
                $inbox,
                'delivered'
            );

            $retired++;
            $stats['followers']++;
            $inboxTouched = true;
        }

        // Relay subscriptions pointing at the same dead inbox.
        $relayParams = [$inbox];
        $relaySql = "SELECT r.*, a.username, a.private_key, a.public_key
                     FROM relays r
                     JOIN accounts a ON a.id = r.account_id
                     WHERE r.inbox_url = ?";
        if ($accountId !== null) {
            $relaySql .= " AND r.account_id = ?";
            $relayParams[] = $accountId;
        }

        foreach (db_all($relaySql, $relayParams) as $relay) {
            $relayAccount = [
                'id'          => $relay['account_id'],
                'username'    => $relay['username'],
                'private_key' => $relay['private_key'],
                'public_key'  => $relay['public_key'],
            ];
            // Rows an older build already parked as 'dead' have had their Undo
            // sent; they are here only to be cleared out.
            if ((string) $relay['state'] !== 'dead') {
                $undo = build_relay_unfollow($relayAccount, (string) $relay['follow_activity_id']);
                $body = json_encode($undo, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                if ($body !== false) {
                    deliver_to_inbox($inbox, $body, $relayAccount, 'Undo', false);
                }
            }

            db_run("DELETE FROM relays WHERE id = ?", [$relay['id']]);

            log_activity(
                (int) $relay['account_id'],
                'out',
                'PruneDeadInboxes',
                json_encode([
                    'removed'          => 'relay',
                    'inbox'            => $inbox,
                    'failing_since'    => $row['first_failure_at'],
                    'grace_days'       => $days,
                    'failed_attempts'  => (int) $row['failure_count'],
                    'last_error'       => $row['last_error'],
                ], JSON_UNESCAPED_SLASHES),
                '',
                $inbox,
                'delivered'
            );

            $stats['relays']++;
            $inboxTouched = true;
        }

        // Drop the health row once nothing is left pointing at the inbox. With an
        // account filter other accounts may still deliver there, so the streak has
        // to stay open for them.
        $left = db_get(
            "SELECT
                (SELECT COUNT(*) FROM followers
                  WHERE CASE WHEN shared_inbox <> '' THEN shared_inbox ELSE follower_inbox END = ?)
              + (SELECT COUNT(*) FROM relays WHERE inbox_url = ?) AS c",
            [$inbox, $inbox]
        );
        if ((int)($left['c'] ?? 0) === 0) {
            db_run("DELETE FROM inbox_health WHERE inbox_url = ?", [$inbox]);
        }

        if ($inboxTouched) $stats['inboxes']++;
    }

    // Summary row closing out the run, after the per-removal detail above.
    if ($stats['followers'] > 0 || $stats['relays'] > 0) {
        log_activity(
            $accountId,
            'out',
            'PruneDeadInboxes',
            json_encode($stats, JSON_UNESCAPED_SLASHES),
            '',
            '',
            'delivered'
        );
    }

    return $stats;
}

/**
 * Run a prune at most once a day, piggybacking on normal delivery traffic the
 * way log_auto_clear() does — this project has no cron.
 */
function maybe_prune_dead_inboxes(): void
{
    if (dead_inbox_days() === 0) return;

    $last = (int)(db_setting('dead_inbox_last_prune') ?? 0);
    if (time() - $last < 86400) return;

    db_set_setting('dead_inbox_last_prune', (string)time());
    try {
        prune_dead_inboxes();
    } catch (Throwable $e) {
        // Housekeeping must never break the delivery that triggered it.
        error_log('prune_dead_inboxes failed: ' . $e->getMessage());
    }
}
