<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/activity.php';
require_once __DIR__ . '/autolink.php';
require_once __DIR__ . '/http_sig.php';
require_once __DIR__ . '/deliver.php';
require_once __DIR__ . '/media_helper.php';
require_once __DIR__ . '/quotes.php';

/*
 * Creating, editing and deleting a bot's posts, shared by the admin form and
 * the API (which validate their input first).
 *
 * Everyone a post mentions receives it and its later edits and deletion,
 * whatever its visibility, as on Mastodon. A reply also mentions the author
 * of the post it answers, so they are notified and their server threads it,
 * and its target is stored as that post's canonical id rather than the URL
 * as typed.
 *
 * $fetch, where taken, fetches a remote ActivityPub document: fn(string $uri):
 * ?array. It defaults to a signed-when-needed fetch as the bot; tests pass a
 * stub so they never touch the network.
 */

/**
 * $input: content, content_warning, visibility, in_reply_to, quote_url,
 *         language, media_ids.
 * Returns ['id' => post id, 'activity_id' => string].
 */
function create_post(array $account, array $input, ?callable $fetch = null): array {
    $fetch ??= remote_fetcher($account);

    $content = (string)($input['content'] ?? '');
    $parsed  = autolink_content($content, get_domain());
    resolve_mentions($parsed['mentions']);

    $inReplyTo = trim((string)($input['in_reply_to'] ?? ''));
    $target    = resolve_reply_target($inReplyTo, $fetch);
    if ($target !== null) {
        $inReplyTo = $target['id'];
    }
    $mentions = post_mentions($parsed['mentions'], $target, $account, $fetch);

    $activityId = new_activity_id($account['username']);
    db_run(
        "INSERT INTO posts
            (account_id, activity_id, content_raw, content_html, content_warning,
             visibility, in_reply_to_id, quote_url, language)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
        [
            $account['id'], $activityId, $content, $parsed['html'],
            (string)($input['content_warning'] ?? ''), (string)($input['visibility'] ?? 'public'),
            $inReplyTo, (string)($input['quote_url'] ?? ''), (string)($input['language'] ?? 'en'),
        ]
    );
    $postId = db_last_id();

    foreach ((array)($input['media_ids'] ?? []) as $mid) {
        db_run(
            "UPDATE media_attachments SET post_id = ? WHERE id = ? AND account_id = ? AND post_id IS NULL",
            [$postId, (int)$mid, $account['id']]
        );
    }
    store_post_tags($postId, $parsed['hashtags'], $mentions);

    $post = db_get("SELECT * FROM posts WHERE id = ?", [$postId]);
    $sentQuote = record_sent_quote($account, $post, $fetch);
    $note = build_note($post, $account, load_post_attachments($postId), load_post_tags($postId));
    if ($sentQuote) request_quote_approval($account, $post, $note, $sentQuote);
    if ($post['quote_url'] !== '' && local_activity_id_from_url($post['quote_url']) === null && empty($sentQuote['author_inbox'])) {
        db_run("INSERT OR IGNORE INTO quote_repairs (post_id, next_attempt_at) VALUES (?, datetime('now', '+1 minute'))", [$postId]);
    }
    deliver_to_followers(build_create($note, $account), $account, mention_inboxes($mentions, $fetch));

    return ['id' => $postId, 'activity_id' => $activityId];
}

/**
 * Replace a post's text and CW and send the Update. The reply author stays
 * mentioned even though their name is not in the text.
 */
function edit_post(array $account, array $post, string $content, string $cw, ?callable $fetch = null): void {
    $fetch ??= remote_fetcher($account);

    $parsed = autolink_content($content, get_domain());
    resolve_mentions($parsed['mentions']);
    $target   = resolve_reply_target((string)$post['in_reply_to_id'], $fetch);
    $mentions = post_mentions($parsed['mentions'], $target, $account, $fetch);

    db_run(
        "UPDATE posts SET content_raw = ?, content_html = ?, content_warning = ?, updated_at = datetime('now')
         WHERE id = ?",
        [$content, $parsed['html'], $cw, $post['id']]
    );
    db_run("DELETE FROM hashtags WHERE post_id = ?", [$post['id']]);
    db_run("DELETE FROM mentions WHERE post_id = ?", [$post['id']]);
    store_post_tags((int)$post['id'], $parsed['hashtags'], $mentions);

    $updated = db_get("SELECT * FROM posts WHERE id = ?", [$post['id']]);
    // Also asks for quotes posted before approval was requested, or unanswered.
    $sentQuote = record_sent_quote($account, $updated, $fetch);
    $note    = build_note($updated, $account, load_post_attachments((int)$post['id']), load_post_tags((int)$post['id']));
    if ($sentQuote) request_quote_approval($account, $updated, $note, $sentQuote);
    deliver_to_followers(build_update($note, $account), $account, post_audience_inboxes($updated, $account, $fetch));
}

/**
 * Delete a post: send the Delete to everyone who got the post, remove its
 * media and mark it deleted.
 */
function delete_post(array $account, array $post, ?callable $fetch = null): void {
    $postId = (int)$post['id'];
    $mentioned = array_column(load_post_tags($postId)['mentions'], 'actor_uri');
    deliver_to_followers(build_delete($post, $account, $mentioned), $account,
        post_audience_inboxes($post, $account, $fetch));
    delete_post_media($postId, (int)$account['id']);
    db_run("UPDATE posts SET deleted_at = datetime('now') WHERE id = ?", [$postId]);
}

/**
 * Everyone besides the bot's followers who got a stored post, for its later
 * activities: people it mentions, followers of bots that boosted it, and the
 * author it quotes.
 */
function post_audience_inboxes(array $post, array $account, ?callable $fetch = null): array {
    return [
        ...post_mention_inboxes((int)$post['id'], $account, $fetch),
        ...post_booster_inboxes((int)$post['id']),
        ...quoted_author_inboxes($post),
    ];
}

/**
 * Inboxes of the followers of every bot here that boosted a post, so its
 * edits and deletion reach the servers that saw it only through a boost.
 */
function post_booster_inboxes(int $postId): array {
    $rows = db_all(
        "SELECT DISTINCT COALESCE(NULLIF(f.shared_inbox, ''), f.follower_inbox) AS inbox
         FROM sent_boosts b JOIN followers f ON f.account_id = b.account_id AND f.accepted = 1
         WHERE b.post_id = ?",
        [$postId]
    );
    return array_values(array_filter(array_column($rows, 'inbox')));
}

/**
 * Inboxes of the people a stored post mentions, for activities about it that
 * the caller builds itself (its Delete).
 */
function post_mention_inboxes(int $postId, array $account, ?callable $fetch = null): array {
    $mentions = [];
    foreach (db_all("SELECT actor_uri, username FROM mentions WHERE post_id = ?", [$postId]) as $m) {
        $mentions[$m['actor_uri']] = $m;
    }
    return mention_inboxes($mentions, $fetch ?? remote_fetcher($account));
}

/** The default $fetch: fetch_remote_object() signed as $account when a server requires it. */
function remote_fetcher(array $account): callable {
    return static fn(string $uri): ?array => fetch_remote_object($uri, $account);
}

/**
 * The mentions to store, keyed by actor URI: those written in the text plus
 * the author of the post being replied to (unless that is the bot itself).
 * Remote usernames keep their domain so the Mention tag reads @user@domain.
 */
function post_mentions(array $parsedMentions, ?array $replyTarget, array $account, callable $fetch): array {
    $domain   = get_domain();
    $mentions = [];
    foreach ($parsedMentions as $m) {
        $mentions[$m['actor_uri']] = [
            'actor_uri' => $m['actor_uri'],
            'username'  => $m['domain'] === $domain ? $m['username'] : $m['username'] . '@' . $m['domain'],
        ];
    }
    $author = $replyTarget['author'] ?? null;
    if ($author !== null && $author !== actor_url($account['username']) && !isset($mentions[$author])) {
        $mentions[$author] = ['actor_uri' => $author, 'username' => mention_name_for_actor($author, $fetch)];
    }
    return $mentions;
}

function store_post_tags(int $postId, array $hashtags, array $mentions): void {
    foreach ($hashtags as $tag) {
        db_run("INSERT INTO hashtags (post_id, tag) VALUES (?, ?)", [$postId, $tag]);
    }
    foreach ($mentions as $m) {
        db_run("INSERT INTO mentions (post_id, actor_uri, username) VALUES (?, ?, ?)",
            [$postId, $m['actor_uri'], $m['username']]);
    }
}

/**
 * Inboxes of mentioned remote actors (shared inbox preferred). Local bots
 * read each other's posts from the database, and an unresolved acct: URI has
 * nowhere to go.
 */
function mention_inboxes(array $mentions, callable $fetch): array {
    $inboxes = [];
    foreach (array_keys($mentions) as $actorUri) {
        if (str_starts_with($actorUri, 'acct:') || str_starts_with($actorUri, base_url() . '/')) continue;
        $actor = $fetch($actorUri);
        $inbox = $actor['endpoints']['sharedInbox'] ?? $actor['inbox'] ?? null;
        if (is_string($inbox) && $inbox !== '') $inboxes[] = $inbox;
    }
    return array_values(array_unique($inboxes));
}

/**
 * What a reply answers: ['id' => the post's canonical id, 'author' => its
 * author's actor URI], or null when it cannot be worked out (the reply is
 * then posted with the target as typed, as before).
 *
 * Accepts a post's id or its web page URL, on this server or another. The id
 * is trusted only from the server that hosts it, and the author only when it
 * lives on that same server, so a remote document cannot point the reply's
 * delivery at a third party.
 */
function resolve_reply_target(string $url, callable $fetch): ?array {
    if ($url === '') return null;

    $localId = local_activity_id_from_url($url);
    if ($localId !== null) {
        $row = db_get(
            "SELECT a.username FROM posts p JOIN accounts a ON a.id = p.account_id
             WHERE p.activity_id = ? AND p.deleted_at IS NULL",
            [$localId]
        );
        return $row ? ['id' => $localId, 'author' => actor_url($row['username'])] : null;
    }

    $remote = resolve_remote_post($url, $fetch);
    return $remote ? ['id' => $remote['id'], 'author' => $remote['author']] : null;
}

/**
 * A post on another server: ['id' => its canonical id, 'author' => its
 * author's actor URI, 'object' => the document its own server sent], or null.
 * Trusted as resolve_reply_target() describes.
 */
function resolve_remote_post(string $url, callable $fetch): ?array {
    $object = $fetch($url);
    $id     = $object['id'] ?? null;
    if (!is_string($id) || $id === '') return null;

    if (!url_guard_same_origin($id, $url)) {
        // Ask the server the document names; only its own answer counts.
        $object = $fetch($id);
        if (($object['id'] ?? null) !== $id) return null;
    }

    $author = ap_first_id($object['attributedTo'] ?? null);
    if ($author === null || !url_guard_same_origin($author, $id)) return null;

    return ['id' => $id, 'author' => $author, 'object' => $object];
}

/** The first id in an AS2 reference: a string, an object with an id, or a list of either. */
function ap_first_id(mixed $ref): ?string {
    if (is_string($ref) && $ref !== '') return $ref;
    if (is_array($ref)) {
        if (isset($ref['id']) && is_string($ref['id'])) return $ref['id'];
        if (array_is_list($ref)) {
            foreach ($ref as $item) {
                $id = ap_first_id($item);
                if ($id !== null) return $id;
            }
        }
    }
    return null;
}

/** "user@domain" for a remote actor (or "user" for a local one), for its Mention tag. */
function mention_name_for_actor(string $actorUri, callable $fetch): string {
    if (str_starts_with($actorUri, actor_url(''))) {
        return substr($actorUri, strlen(actor_url('')));
    }
    $actor = $fetch($actorUri);
    $user  = is_string($actor['preferredUsername'] ?? null) && $actor['preferredUsername'] !== ''
        ? $actor['preferredUsername']
        : basename((string) parse_url($actorUri, PHP_URL_PATH));
    return $user . '@' . parse_url($actorUri, PHP_URL_HOST);
}
