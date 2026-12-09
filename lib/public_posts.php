<?php
declare(strict_types=1);

/**
 * Public, read-only post listing behind GET /api/public/posts.
 *
 * Serves the same posts the outbox does (public and unlisted only), but as
 * plain JSON with the text as it was typed, and with edits and deletions
 * visible so a reader can keep a mirror in sync:
 *
 *   ?account=NAME                         newest posts, oldest first
 *   ?account=NAME&since_id=N              posts created after id N
 *   ?account=NAME&changed_since=T         posts created, edited or deleted
 *                 [&after_id=N]           at or after time T; with after_id,
 *                                         only those after (T, N)
 *
 * Each response carries a `cursor` to send back on the next poll, and `next`
 * when more results are waiting right now. Timestamps have one-second
 * resolution, so the cursor pairs the time with an id to split ties.
 */

require_once LIB_PATH . '/activity.php';

const PUBLIC_POSTS_DEFAULT_LIMIT = 40;
const PUBLIC_POSTS_MAX_LIMIT     = 100;

// Per client address; a reader polling once a minute uses a small fraction.
const PUBLIC_RATE_LIMIT_HITS   = 60;
const PUBLIC_RATE_LIMIT_WINDOW = 60; // seconds

/**
 * Count a request against the client's window. Returns the seconds until the
 * window resets when the client is over the limit, or null when allowed.
 */
function public_rate_limit_hit(string $clientAddr, ?int $now = null): ?int {
    $now    = $now ?? time();
    $window = intdiv($now, PUBLIC_RATE_LIMIT_WINDOW) * PUBLIC_RATE_LIMIT_WINDOW;
    $bucket = hash('sha256', 'public_api|' . $clientAddr);

    db_run("DELETE FROM public_rate_limits WHERE window_start < ?", [$window]);
    db_run(
        "INSERT INTO public_rate_limits (bucket, window_start, hits) VALUES (?, ?, 1)
         ON CONFLICT(bucket) DO UPDATE SET
             hits         = CASE WHEN window_start = excluded.window_start THEN hits + 1 ELSE 1 END,
             window_start = excluded.window_start",
        [$bucket, $window]
    );
    $hits = (int) (db_get("SELECT hits FROM public_rate_limits WHERE bucket = ?", [$bucket])['hits'] ?? 0);

    return $hits > PUBLIC_RATE_LIMIT_HITS ? $window + PUBLIC_RATE_LIMIT_WINDOW - $now : null;
}

/**
 * Parse an ISO 8601 timestamp into the database's UTC 'Y-m-d H:i:s' form.
 */
function public_posts_parse_time(string $value): string {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?$/', $value)) {
        throw new InvalidArgumentException('changed_since must be an ISO 8601 timestamp');
    }
    try {
        $dt = new DateTimeImmutable($value, new DateTimeZone('UTC'));
    } catch (Exception) {
        throw new InvalidArgumentException('changed_since must be an ISO 8601 timestamp');
    }
    return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

/**
 * Build the response for one account. $query is the request's query string
 * parameters; throws InvalidArgumentException for malformed input.
 */
function public_posts_list(array $account, array $query): array {
    $limit = PUBLIC_POSTS_DEFAULT_LIMIT;
    if (isset($query['limit'])) {
        if (!ctype_digit((string) $query['limit']) || (int) $query['limit'] < 1) {
            throw new InvalidArgumentException('limit must be a positive integer');
        }
        $limit = min((int) $query['limit'], PUBLIC_POSTS_MAX_LIMIT);
    }

    foreach (['since_id', 'after_id'] as $key) {
        if (isset($query[$key]) && !ctype_digit((string) $query[$key])) {
            throw new InvalidArgumentException($key . ' must be a non-negative integer');
        }
    }
    if (isset($query['since_id'], $query['changed_since'])) {
        throw new InvalidArgumentException('use since_id or changed_since, not both');
    }
    if (isset($query['after_id']) && !isset($query['changed_since'])) {
        throw new InvalidArgumentException('after_id only applies with changed_since');
    }

    // Lexicographic MAX works because every column holds 'Y-m-d H:i:s' UTC.
    $changedAt = "MAX(published_at, COALESCE(updated_at, ''), COALESCE(deleted_at, ''))";
    $counts    = "(SELECT COUNT(*) FROM likes  WHERE post_id = posts.id) AS favourites_count,
                  (SELECT COUNT(*) FROM boosts WHERE post_id = posts.id) AS reblogs_count,
                  (SELECT COUNT(*) FROM quotes WHERE post_id = posts.id) AS quotes_count,
                  (SELECT COUNT(*) FROM replies WHERE post_id = posts.id)
                  + (SELECT COUNT(*) FROM posts r WHERE r.in_reply_to_id = posts.activity_id
                       AND r.deleted_at IS NULL AND r.visibility IN ('public','unlisted')) AS replies_count";
    $base      = "SELECT *, {$changedAt} AS changed_at, {$counts} FROM posts
                  WHERE account_id = ? AND visibility IN ('public','unlisted')";
    $params    = [(int) $account['id']];

    if (isset($query['changed_since'])) {
        $since   = public_posts_parse_time((string) $query['changed_since']);
        $afterId = (int) ($query['after_id'] ?? 0);
        $rows    = db_all(
            "{$base} AND ({$changedAt} > ? OR ({$changedAt} = ? AND id > ?))
             ORDER BY changed_at ASC, id ASC LIMIT " . ($limit + 1),
            [...$params, $since, $since, $afterId]
        );
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);

        $last   = $rows === [] ? null : end($rows);
        $cursor = $last === null
            ? ['changed_since' => ap_timestamp($since), 'after_id' => $afterId]
            : ['changed_since' => ap_timestamp($last['changed_at']), 'after_id' => (int) $last['id']];
    } else {
        if (isset($query['since_id'])) {
            $rows = db_all(
                "{$base} AND id > ? ORDER BY id ASC LIMIT " . ($limit + 1),
                [...$params, (int) $query['since_id']]
            );
            $more = count($rows) > $limit;
            $rows = array_slice($rows, 0, $limit);
        } else {
            // No cursor yet: the latest posts, still oldest first.
            $rows = array_reverse(db_all("{$base} ORDER BY id DESC LIMIT " . $limit, $params));
            $more = false;
        }

        $last   = $rows === [] ? null : end($rows);
        $cursor = ['since_id' => $last === null ? (int) ($query['since_id'] ?? 0) : (int) $last['id']];
    }

    $next = null;
    if ($more) {
        $next = base_url() . '/api/public/posts?' . http_build_query(
            ['account' => $account['username'], 'limit' => $limit] + $cursor
        );
    }

    return [
        'account' => $account['username'],
        'posts'   => array_map(fn(array $row): array => public_post_json($row, $account), $rows),
        'cursor'  => $cursor,
        'next'    => $next,
    ];
}

/**
 * One post as the public API presents it. Deleted posts keep only what a
 * reader needs to drop its copy.
 */
function public_post_json(array $post, array $account): array {
    $out = [
        'id'          => (int) $post['id'],
        'activity_id' => $post['activity_id'],
        'url'         => base_url() . '/@' . $account['username'] . '/' . basename($post['activity_id']),
        'changed_at'  => ap_timestamp($post['changed_at']),
        'deleted'     => !empty($post['deleted_at']),
    ];

    if ($out['deleted']) {
        return $out + ['deleted_at' => ap_timestamp($post['deleted_at'])];
    }

    return $out + [
        'content_raw'     => $post['content_raw'],
        'content_warning' => $post['content_warning'],
        'in_reply_to'     => $post['in_reply_to_id'] !== '' ? $post['in_reply_to_id'] : null,
        'quote_url'       => $post['quote_url'] !== '' ? $post['quote_url'] : null,
        'visibility'      => $post['visibility'],
        'language'        => $post['language'],
        'published_at'    => ap_timestamp($post['published_at']),
        'updated_at'      => !empty($post['updated_at']) ? ap_timestamp($post['updated_at']) : null,
        'media'           => array_map(fn(array $att): array => [
            'url'       => $att['file_url'],
            'mime_type' => $att['mime_type'],
            'alt'       => $att['alt_text'],
        ], load_post_attachments((int) $post['id'])),
        'quote'            => $post['quote_url'] !== '' ? public_post_quote($post['quote_url']) : null,
        'favourites_count' => (int) $post['favourites_count'],
        'reblogs_count'    => (int) $post['reblogs_count'],
        'replies_count'    => (int) $post['replies_count'],
        'quotes_count'     => (int) $post['quotes_count'],
    ];
}

/**
 * The quoted post, when it is a public or unlisted post on this instance.
 * Remote quotes aren't fetched, so they come back null; quote_url still
 * links to them.
 */
function public_post_quote(string $quoteUrl): ?array {
    $activityId = $quoteUrl;
    // Accept the status page URL (/@user/ID) as well as the activity id.
    $prefix = base_url() . '/@';
    if (str_starts_with($quoteUrl, $prefix)
        && preg_match('#^([a-zA-Z0-9_-]+)/([a-zA-Z0-9_-]+)$#', substr($quoteUrl, strlen($prefix)), $m)) {
        $activityId = actor_url($m[1]) . '/statuses/' . $m[2];
    }

    $row = db_get(
        "SELECT p.activity_id, p.content_raw, p.content_warning, p.published_at, a.username, a.display_name
         FROM posts p JOIN accounts a ON a.id = p.account_id
         WHERE p.activity_id = ? AND p.deleted_at IS NULL AND p.visibility IN ('public','unlisted')",
        [$activityId]
    );
    if ($row === null) {
        return null;
    }

    return [
        'url'             => base_url() . '/@' . $row['username'] . '/' . basename($row['activity_id']),
        'author'          => [
            'name' => $row['display_name'] ?: $row['username'],
            'acct' => $row['username'] . '@' . get_domain(),
        ],
        'content'         => $row['content_raw'],
        'content_warning' => $row['content_warning'],
        'published_at'    => ap_timestamp($row['published_at']),
    ];
}
