<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/activity.php';
require_once __DIR__ . '/deliver.php';
require_once __DIR__ . '/logger.php';
require_once __DIR__ . '/posting.php';

/*
 * Asking authors on other servers to approve a bot's quote of their post
 * (FEP-044f). Mastodon shows a quote only once its author has approved it.
 *
 * The bot sends a QuoteRequest with its post inside. The author's server
 * answers with an Accept naming a stamp (QuoteAuthorization), or a Reject, and
 * may withdraw the stamp later with a Delete. build_note() puts the stamp on
 * the post, and an Update takes each change to everyone who got the post.
 *
 * Quotes of posts on this server need no request; see local_quote_stamp_url().
 */

/**
 * Look up the remote post a stored post quotes and remember it, so build_note()
 * can name it by its canonical id. Returns the sent_quotes row, or null when
 * there is nothing to ask: no quote, a local one, or one that can't be looked up.
 */
function record_sent_quote(array $account, array $post, callable $fetch): ?array {
    $url = (string)$post['quote_url'];
    if ($url === '' || local_activity_id_from_url($url) !== null) return null;

    $row = db_get("SELECT * FROM sent_quotes WHERE post_id = ?", [$post['id']]);
    if ($row) {
        // The author's server may have been down when their inbox was looked up.
        if ($row['author_inbox'] === '') {
            $row['author_inbox'] = mention_inboxes([$row['author_uri'] => true], $fetch)[0] ?? '';
            db_run("UPDATE sent_quotes SET author_inbox = ? WHERE post_id = ?", [$row['author_inbox'], $post['id']]);
        }
        return $row;
    }

    $target = resolve_remote_post($url, $fetch);
    if ($target === null) return null;

    db_run(
        "INSERT OR IGNORE INTO sent_quotes (post_id, quoted_id, author_uri, author_inbox, activity_id) VALUES (?, ?, ?, ?, ?)",
        [
            $post['id'], $target['id'], $target['author'],
            mention_inboxes([$target['author'] => true], $fetch)[0] ?? '',
            actor_url($account['username']) . '/quote_requests/' . generate_uuid(),
        ]
    );
    return db_get("SELECT * FROM sent_quotes WHERE post_id = ?", [$post['id']]);
}

/**
 * Ask for approval, or ask again with the same request while unanswered. The
 * request contains the post, so only public and unlisted posts are sent: a
 * narrower one would reach someone it was not addressed to.
 */
function request_quote_approval(array $account, array $post, array $note, array $sentQuote): void {
    if ($sentQuote['state'] !== 'pending' || $sentQuote['author_inbox'] === '') return;
    if (!in_array($post['visibility'], ['public', 'unlisted'], true)) return;

    $body = json_encode(build_quote_request($account, $note, $sentQuote), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($body !== false) queue_delivery($sentQuote['author_inbox'], $body, $account, 'QuoteRequest');
}

/** Minutes until each retry of a quote whose post or author can't be looked up. */
const QUOTE_REPAIR_BACKOFF_MINUTES = [5, 30, 120, 360, 1440];

/** Quotes repaired per run; each may wait on a slow remote server. */
const QUOTE_REPAIR_BATCH = 3;

/**
 * Put right the quotes listed in quote_repairs. The queue runner calls this
 * before each drain, so old quotes get fixed without anyone saving them again.
 *
 * A quote of a local post is sent out again with its stamp, not marked as
 * edited. The author of a remote one is asked, and followers hear once they
 * answer. Returns how many were tried. Never throws: deliveries must go on.
 */
function repair_quotes(?callable $fetch = null): int {
    $tried = 0;
    try {
        $due = db_all(
            "SELECT * FROM quote_repairs WHERE next_attempt_at <= datetime('now') ORDER BY next_attempt_at, post_id LIMIT ?",
            [QUOTE_REPAIR_BATCH]
        );
        foreach ($due as $repair) {
            // Schedule the retry first: it claims the row from parallel runs,
            // and a quote that crashes the run is not tried forever.
            $wait    = QUOTE_REPAIR_BACKOFF_MINUTES[(int)$repair['attempts']] ?? null;
            $claimed = db_run(
                "UPDATE quote_repairs SET attempts = attempts + 1, next_attempt_at = datetime('now', ?)
                 WHERE post_id = ? AND attempts = ?",
                ['+' . ($wait ?? 1440) . ' minutes', $repair['post_id'], $repair['attempts']]
            )->rowCount();
            if ($claimed === 0) continue;

            $tried++;
            if (repair_quote((int)$repair['post_id'], $fetch) || $wait === null) {
                db_run("DELETE FROM quote_repairs WHERE post_id = ?", [$repair['post_id']]);
            }
        }
    } catch (Throwable $e) {
        error_log('quote repair failed: ' . $e->getMessage());
    }
    return $tried;
}

/** Repair one quote. Returns false when it should be tried again later. */
function repair_quote(int $postId, ?callable $fetch = null): bool {
    $post = db_get("SELECT * FROM posts WHERE id = ? AND deleted_at IS NULL AND quote_url != ''", [$postId]);
    if (!$post) return true;
    $account = get_account_by_id((int)$post['account_id']);

    $local = local_activity_id_from_url($post['quote_url']) !== null;
    $sent  = $local ? null : record_sent_quote($account, $post, $fetch ?? remote_fetcher($account));
    if (!$local && ($sent === null || $sent['author_inbox'] === '')) return false;

    $note = build_note($post, $account, load_post_attachments($postId), load_post_tags($postId));
    if ($sent) {
        request_quote_approval($account, $post, $note, $sent);
    } elseif (isset($note['quoteAuthorization'])) {
        deliver_to_followers(build_update($note, $account), $account, post_audience_inboxes($post, $account, $fetch));
    }
    return true;
}

/**
 * The quoted author's inbox, so edits and deletion of a post reach the server
 * that was sent it for approval. Empty when none was.
 */
function quoted_author_inboxes(array $post): array {
    if (!in_array($post['visibility'], ['public', 'unlisted'], true)) return [];
    $row = db_get("SELECT author_inbox FROM sent_quotes WHERE post_id = ? AND author_inbox != ''", [$post['id']]);
    return $row ? [$row['author_inbox']] : [];
}

/**
 * Handle an incoming activity if it answers one of our quote requests (Accept
 * or Reject) or withdraws an approval (Delete of the stamp). $actorUri is the
 * verified sender. Returns false when it is about something else.
 *
 * Only the quoted author can answer, and only with a stamp on their own server.
 */
function handle_quote_answer(array $activity, string $actorUri, string $body): bool {
    $type = $activity['type'] ?? '';
    $id   = ap_first_id($activity['object'] ?? null);
    if ($id === null || !in_array($type, ['Accept', 'Reject', 'Delete'], true)) return false;

    $row = db_get(
        "SELECT * FROM sent_quotes WHERE " . ($type === 'Delete' ? 'stamp_url' : 'activity_id') . " = ?",
        [$id]
    );
    if (!$row) return false;
    if ($row['author_uri'] !== $actorUri) return true;

    $stamp = '';
    if ($type === 'Accept') {
        $stamp = (string)ap_first_id($activity['result'] ?? null);
        if ($row['state'] !== 'pending' || !preg_match('#^https?://#i', $stamp)
            || !url_guard_same_origin($stamp, $actorUri)) return true;
    }

    db_run(
        "UPDATE sent_quotes SET state = ?, stamp_url = ? WHERE post_id = ?",
        [$type === 'Accept' ? 'accepted' : 'rejected', $stamp, $row['post_id']]
    );

    $post    = db_get("SELECT * FROM posts WHERE id = ?", [$row['post_id']]);
    $account = get_account_by_id((int)$post['account_id']);
    log_activity((int)$account['id'], 'in', $type, $body, $actorUri, '', 'received');

    // The post itself was not edited, so updated_at stays and it isn't marked so.
    if ($stamp !== $row['stamp_url'] && empty($post['deleted_at'])) {
        $note = build_note($post, $account, load_post_attachments((int)$post['id']), load_post_tags((int)$post['id']));
        deliver_to_followers(build_update($note, $account), $account, post_audience_inboxes($post, $account));
    }
    return true;
}
