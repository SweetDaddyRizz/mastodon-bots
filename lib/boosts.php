<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/activity.php';
require_once __DIR__ . '/deliver.php';
require_once __DIR__ . '/posting.php';

/*
 * A bot boosting posts, its own or anyone's, on this server or another,
 * shared by the admin and the API.
 *
 * A boost goes to the bot's followers and to the post's author, so the author
 * is notified and their server counts it, as Mastodon does. Only public and
 * unlisted posts can be boosted. The bot's profile and outbox list its boosts
 * among its posts (account_timeline()).
 *
 * $fetch, where taken, is as in posting.php.
 */

/** ActivityPub types a boost may name: posts, not actors or activities. */
const BOOSTABLE_TYPES = ['Note', 'Article', 'Question', 'Page', 'Image', 'Video', 'Audio', 'Event'];

/**
 * Boost the post at $url (its id or web page) as $account. Boosting a post
 * twice keeps the first boost and sends it again. Returns the sent_boosts row.
 *
 * A server that can't fetch the post when a boost arrives drops the boost and
 * still answers 202, so nothing here shows it was lost. The repeat has the same
 * id, which servers that have the boost ignore, and the current time, because
 * Mastodon leaves boosts older than six hours out of home feeds.
 *
 * Throws InvalidArgumentException, with a message for the user, when the
 * post cannot be found or is not public.
 */
function boost_post(array $account, string $url, ?callable $fetch = null): array {
    $fetch ??= remote_fetcher($account);
    $target = resolve_boost_target($url, $fetch);

    $existing = db_get(
        "SELECT * FROM sent_boosts WHERE account_id = ? AND object_id = ?",
        [$account['id'], $target['id']]
    );
    if ($existing) {
        $announce = build_announce($account, $existing['activity_id'], $existing['object_id'], $existing['author_uri']);
        deliver_to_followers($announce, $account, boost_author_inboxes($existing, $fetch));
        return $existing;
    }

    $fields = ['content_text' => null, 'summary' => '', 'language' => '', 'url' => '', 'attachment_count' => 0,
               'published_at' => null, 'updated_at' => null, 'actor_name' => '', 'actor_handle' => '', 'actor_url' => ''];
    if ($target['note'] !== null) {
        $fields = reply_note_fields($target['note']) + reply_actor_fields($fetch($target['author']), $target['author']);
    }

    db_run(
        "INSERT INTO sent_boosts
            (account_id, object_id, activity_id, post_id, author_uri, content_text, summary, language, url,
             attachment_count, published_at, updated_at, actor_name, actor_handle, actor_url)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
        [
            $account['id'], $target['id'], actor_url($account['username']) . '/announces/' . generate_uuid(),
            $target['post_id'], $target['author'], $fields['content_text'], $fields['summary'], $fields['language'],
            $fields['url'], $fields['attachment_count'], $fields['published_at'], $fields['updated_at'],
            $fields['actor_name'], $fields['actor_handle'], $fields['actor_url'],
        ]
    );
    $boost = db_get("SELECT * FROM sent_boosts WHERE id = ?", [db_last_id()]);

    // A post on this server counts the boost here, as it does a remote one.
    if ($boost['post_id'] !== null) {
        db_run(
            "INSERT OR IGNORE INTO boosts (post_id, actor_uri, activity_id) VALUES (?, ?, ?)",
            [$boost['post_id'], actor_url($account['username']), $boost['activity_id']]
        );
    }

    deliver_to_followers(sent_boost_announce($account, $boost), $account, boost_author_inboxes($boost, $fetch));
    return $boost;
}

/**
 * Take a boost back: an Undo to everyone the boost went to.
 */
function unboost_post(array $account, array $boost, ?callable $fetch = null): void {
    $undo = build_undo_announce($account, sent_boost_announce($account, $boost));
    deliver_to_followers($undo, $account, boost_author_inboxes($boost, $fetch ?? remote_fetcher($account)));

    db_run("DELETE FROM sent_boosts WHERE id = ?", [$boost['id']]);
    if ($boost['post_id'] !== null) {
        db_run("DELETE FROM boosts WHERE post_id = ? AND actor_uri = ?", [$boost['post_id'], actor_url($account['username'])]);
    }
}

/**
 * The bot's boost of the post at $url, by the address it was boosted with,
 * the post's id or its web page, or null. Only an address unknown here is
 * looked up on its server.
 */
function find_sent_boost(array $account, string $url, ?callable $fetch = null): ?array {
    $url = trim($url);
    if ($url === '') return null;

    $localId = local_activity_id_from_url($url);
    $row = db_get(
        "SELECT * FROM sent_boosts WHERE account_id = ? AND (object_id = ? OR (url != '' AND url = ?))",
        [$account['id'], $localId ?? $url, $url]
    );
    if ($row || $localId !== null) return $row;

    $remote = resolve_remote_post($url, $fetch ?? remote_fetcher($account));
    return $remote
        ? db_get("SELECT * FROM sent_boosts WHERE account_id = ? AND object_id = ?", [$account['id'], $remote['id']])
        : null;
}

/**
 * The post a boost names: ['id' => its canonical id, 'author' => actor URI,
 * 'post_id' => local post id or null, 'note' => the remote Note or null].
 */
function resolve_boost_target(string $url, callable $fetch): array {
    $url = trim($url);
    if ($url === '') {
        throw new InvalidArgumentException('Give the address of the post to boost.');
    }

    $localId = local_activity_id_from_url($url);
    if ($localId !== null) {
        $post = db_get(
            "SELECT p.id, p.activity_id, a.username FROM posts p JOIN accounts a ON a.id = p.account_id
             WHERE p.activity_id = ? AND p.deleted_at IS NULL AND p.visibility IN ('public','unlisted')",
            [$localId]
        );
        if (!$post) {
            throw new InvalidArgumentException('There is no public or unlisted post at that address on this server.');
        }
        return ['id' => $post['activity_id'], 'author' => actor_url($post['username']), 'post_id' => (int)$post['id'], 'note' => null];
    }

    $remote = resolve_remote_post($url, $fetch);
    if ($remote === null) {
        throw new InvalidArgumentException('Could not look up that post. Check the address, or try again if its server is down.');
    }
    if (!in_array($remote['object']['type'] ?? null, BOOSTABLE_TYPES, true)) {
        throw new InvalidArgumentException('That address is not a post.');
    }
    if (!ap_is_public($remote['object'])) {
        throw new InvalidArgumentException('Only public and unlisted posts can be boosted.');
    }
    return ['id' => $remote['id'], 'author' => $remote['author'], 'post_id' => null, 'note' => $remote['object']];
}

/** The Announce a sent_boosts row stands for, as first sent. */
function sent_boost_announce(array $account, array $boost): array {
    return build_announce($account, $boost['activity_id'], $boost['object_id'], $boost['author_uri'], $boost['created_at']);
}

/** The author's inbox for a remote boost; a local author reads it from the database. */
function boost_author_inboxes(array $boost, callable $fetch): array {
    return $boost['post_id'] === null ? mention_inboxes([$boost['author_uri'] => true], $fetch) : [];
}

/**
 * Apply an edit (Update{Note}) to a remote post our bots boosted. Only its
 * author can change it.
 */
function update_boosted_post(string $actorUri, array $note, ?array $actor = null): void {
    $objectId = $note['id'] ?? '';
    if (!is_string($objectId) || $objectId === '' || !url_guard_same_origin($objectId, $actorUri)) return;
    if (!db_get("SELECT 1 FROM sent_boosts WHERE object_id = ? AND author_uri = ?", [$objectId, $actorUri])) return;

    $fields = reply_note_fields($note) + reply_actor_fields($actor, $actorUri);
    db_run(
        "UPDATE sent_boosts SET content_text = ?, summary = ?, language = ?, url = ?, attachment_count = ?,
                                published_at = ?, updated_at = ?, actor_name = ?, actor_handle = ?, actor_url = ?
         WHERE object_id = ? AND author_uri = ?",
        [$fields['content_text'], $fields['summary'], $fields['language'], $fields['url'],
         $fields['attachment_count'], $fields['published_at'], $fields['updated_at'],
         $fields['actor_name'], $fields['actor_handle'], $fields['actor_url'], $objectId, $actorUri]
    );
}

/**
 * Drop our boosts of a remote post its author deleted. Their server removes
 * the boosts on its side, so no Undo is sent.
 */
function forget_boosted_post(string $objectId, string $actorUri): void {
    db_run("DELETE FROM sent_boosts WHERE object_id = ? AND author_uri = ?", [$objectId, $actorUri]);
}

/**
 * A bot's public and unlisted posts and its boosts, newest first, for its
 * profile and outbox. Returns ['items' => [...], 'more' => bool], each item
 * ['kind' => 'post'|'boost', 'cursor' => string, 'row' => array], where a
 * boost of a local post also has 'post' (a post_card_select() row).
 *
 * A cursor is a post's id ("12") or a boost's id after a b ("b3"), so links
 * from before boosts existed still work. Items sort by time (a post's
 * published_at, a boost's created_at), then posts before boosts in the same
 * second, then id.
 *
 * $opts: limit (default 20); replies (include replies, default true); before
 * (items older than that cursor) or after (the items just newer than it,
 * still newest first). An unknown cursor gives the first page.
 */
function account_timeline(array $account, array $opts = []): array {
    $limit  = (int)($opts['limit'] ?? 20);
    $after  = timeline_cursor($account, (string)($opts['after'] ?? ''));
    $cursor = $after ?? timeline_cursor($account, (string)($opts['before'] ?? ''));
    $dir    = $after ? '>' : '<';
    $order  = $after ? 'ASC' : 'DESC';

    [$postSql, $postParams] = timeline_condition('p.published_at', 'p.id', 1, $cursor, $dir);
    $posts = db_all(
        post_card_select() . "
         WHERE p.account_id = ? AND p.deleted_at IS NULL AND p.visibility IN ('public','unlisted')"
         . (($opts['replies'] ?? true) ? '' : " AND COALESCE(p.in_reply_to_id, '') = ''") . $postSql . "
         ORDER BY p.published_at {$order}, p.id {$order} LIMIT ?",
        [$account['id'], ...$postParams, $limit + 1]
    );

    // A boost of a local post disappears with the post, or if it turns private.
    [$boostSql, $boostParams] = timeline_condition('b.created_at', 'b.id', 0, $cursor, $dir);
    $boosts = db_all(
        "SELECT b.*, b.author_uri AS actor_uri FROM sent_boosts b LEFT JOIN posts p ON p.id = b.post_id
         WHERE b.account_id = ?
           AND (b.post_id IS NULL OR (p.deleted_at IS NULL AND p.visibility IN ('public','unlisted')))"
         . $boostSql . "
         ORDER BY b.created_at {$order}, b.id {$order} LIMIT ?",
        [$account['id'], ...$boostParams, $limit + 1]
    );

    $items = [];
    foreach ($posts as $p) {
        $items[] = ['kind' => 'post', 'cursor' => (string)$p['id'], 'row' => $p, 'sort' => [$p['published_at'], 1, (int)$p['id']]];
    }
    foreach ($boosts as $b) {
        $items[] = ['kind' => 'boost', 'cursor' => 'b' . $b['id'], 'row' => $b, 'sort' => [$b['created_at'], 0, (int)$b['id']]];
    }
    usort($items, $after
        ? static fn($x, $y) => $x['sort'] <=> $y['sort']
        : static fn($x, $y) => $y['sort'] <=> $x['sort']);

    $more  = count($items) > $limit;
    $items = array_slice($items, 0, $limit);
    if ($after) $items = array_reverse($items);

    foreach ($items as $i => &$item) {
        unset($item['sort']);
        if ($item['kind'] === 'boost' && $item['row']['post_id'] !== null) {
            $item['post'] = find_local_post_by_url($item['row']['object_id']);
            if ($item['post'] === null) unset($items[$i]);
        }
    }
    unset($item);

    return ['items' => array_values($items), 'more' => $more];
}

/** How many items account_timeline() holds in all, replies included. */
function account_timeline_count(array $account): int {
    return (int) db_get(
        "SELECT (SELECT COUNT(*) FROM posts WHERE account_id = ? AND deleted_at IS NULL AND visibility IN ('public','unlisted'))
              + (SELECT COUNT(*) FROM sent_boosts b LEFT JOIN posts p ON p.id = b.post_id
                 WHERE b.account_id = ? AND (b.post_id IS NULL OR (p.deleted_at IS NULL AND p.visibility IN ('public','unlisted'))))
                AS c",
        [$account['id'], $account['id']]
    )['c'];
}

/** A timeline cursor's sort position, ['at', 'rank', 'id'], or null when unknown. */
function timeline_cursor(array $account, string $cursor): ?array {
    if (preg_match('/^b(\d+)$/', $cursor, $m)) {
        $row = db_get("SELECT id, created_at AS at FROM sent_boosts WHERE id = ? AND account_id = ?", [(int)$m[1], $account['id']]);
        return $row ? ['at' => $row['at'], 'rank' => 0, 'id' => (int)$row['id']] : null;
    }
    if (ctype_digit($cursor)) {
        $row = db_get("SELECT id, published_at AS at FROM posts WHERE id = ? AND account_id = ?", [(int)$cursor, $account['id']]);
        return $row ? ['at' => $row['at'], 'rank' => 1, 'id' => (int)$row['id']] : null;
    }
    return null;
}

/**
 * SQL condition and parameters for the rows of one kind (posts rank 1,
 * boosts 0) on the $dir side ('<' older, '>' newer) of a cursor.
 */
function timeline_condition(string $timeCol, string $idCol, int $rank, ?array $cursor, string $dir): array {
    if ($cursor === null) return ['', []];
    if ($rank === $cursor['rank']) {
        return [" AND ({$timeCol} {$dir} ? OR ({$timeCol} = ? AND {$idCol} {$dir} ?))", [$cursor['at'], $cursor['at'], $cursor['id']]];
    }
    // The other kind in the cursor's second sorts by rank alone.
    $sameSecondCounts = ($dir === '<') === ($rank < $cursor['rank']);
    return [" AND {$timeCol} {$dir}" . ($sameSecondCounts ? '=' : '') . ' ?', [$cursor['at']]];
}
