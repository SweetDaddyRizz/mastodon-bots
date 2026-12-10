<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/autolink.php';

const AP_PUBLIC  = 'https://www.w3.org/ns/activitystreams#Public';
const AP_CONTEXT = [
    'https://www.w3.org/ns/activitystreams',
    'https://w3id.org/security/v1',
    [
        'manuallyApprovesFollowers' => 'as:manuallyApprovesFollowers',
        'toot'        => 'http://joinmastodon.org/ns#',
        'gts'         => 'https://gotosocial.org/ns#',
        'featured'     => ['@id' => 'toot:featured',     '@type' => '@id'],
        'featuredTags' => ['@id' => 'toot:featuredTags', '@type' => '@id'],
        'alsoKnownAs' => ['@id' => 'as:alsoKnownAs', '@type' => '@id'],
        'movedTo'     => ['@id' => 'as:movedTo',     '@type' => '@id'],
        // FEP-044f quote posts (canonical) + compatibility aliases
        'quote'            => ['@id' => 'https://w3id.org/fep/044f#quote',   '@type' => '@id'],
        'quoteUrl'         => ['@id' => 'as:quoteUrl',                        '@type' => '@id'],
        '_misskey_quote'   => 'https://misskey-hub.net/ns/#_misskey_quote',
        // FEP-044f / GoToSocial interaction policy
        'interactionPolicy'   => ['@id' => 'gts:interactionPolicy',   '@type' => '@id'],
        'canQuote'            => ['@id' => 'gts:canQuote',            '@type' => '@id'],
        'automaticApproval'   => ['@id' => 'gts:automaticApproval',   '@type' => '@id'],
        'Hashtag'          => 'as:Hashtag',
        'sensitive'   => 'as:sensitive',
        'indexable'   => 'toot:indexable',
        'blurhash'    => 'toot:blurhash',
        'focalPoint'  => ['@container' => '@list', '@id' => 'toot:focalPoint'],
    ],
];

function build_actor(array $account): array {
    $u   = $account['username'];
    $url = actor_url($u);

    $actor = [
        '@context'                  => AP_CONTEXT,
        'id'                        => $url,
        'type'                      => 'Service',
        'following'                 => following_url($u),
        'followers'                 => followers_url($u),
        'inbox'                     => inbox_url($u),
        'outbox'                    => outbox_url($u),
        'preferredUsername'         => $u,
        'name'                      => $account['display_name'] ?: $u,
        // Same HTML as the web profile: paragraphs and <br> with no raw
        // newlines (nl2br kept the textarea's \r\n, which other servers
        // rendered as extra blank lines), plus clickable links and tags.
        'summary'                   => autolink_content($account['bio'] ?? '', get_domain())['html'],
        'url'                       => profile_url($u),
        'manuallyApprovesFollowers' => (bool)$account['manually_approves_followers'],
        'discoverable'              => (bool)$account['discoverable'],
        'indexable'                 => (bool)$account['indexable'],
        'featuredTags'              => featured_tags_url($u),
        'published'                 => ap_timestamp($account['created_at']),
        'publicKey'                 => [
            'id'           => $url . '#main-key',
            'owner'        => $url,
            'publicKeyPem' => $account['public_key'],
        ],
        'endpoints' => [
            'sharedInbox' => base_url() . '/inbox',
        ],
        'interactionPolicy' => [
            'canQuote' => [
                'automaticApproval' => AP_PUBLIC,
            ],
        ],
    ];

    if (!empty($account['avatar_path'])) {
        $actor['icon'] = [
            'type'      => 'Image',
            'mediaType' => mime_content_type(BASE_PATH . '/uploads/avatars/' . $account['avatar_path']) ?: 'image/jpeg',
            'url'       => base_url() . '/uploads/avatars/' . $account['avatar_path'],
        ];
    }

    if (!empty($account['header_path'])) {
        $actor['image'] = [
            'type'      => 'Image',
            'mediaType' => mime_content_type(BASE_PATH . '/uploads/headers/' . $account['header_path']) ?: 'image/jpeg',
            'url'       => base_url() . '/uploads/headers/' . $account['header_path'],
        ];
    }

    if (!empty($account['moved_to'])) {
        $actor['movedTo'] = $account['moved_to'];
    }

    $alsoKnownAs = json_decode($account['also_known_as'] ?? '[]', true);
    if (!empty($alsoKnownAs)) {
        $actor['alsoKnownAs'] = $alsoKnownAs;
    }

    $profileFields = json_decode($account['profile_fields'] ?? '[]', true) ?: [];
    if (!empty($profileFields)) {
        $actor['attachment'] = array_map(function (array $f): array {
            // Remote servers render these as HTML, so escape both fields.
            $value = (string) ($f['value'] ?? '');
            if (filter_var($value, FILTER_VALIDATE_URL)) {
                $esc   = htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $value = '<a href="' . $esc . '" rel="me nofollow noopener noreferrer" target="_blank">' . $esc . '</a>';
            } else {
                $value = htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
            $name = htmlspecialchars((string) ($f['name'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            return ['type' => 'PropertyValue', 'name' => $name, 'value' => $value];
        }, $profileFields);
    }

    return $actor;
}

function build_note(array $post, array $account, array $attachments = [], array $tags = []): array {
    $mentionedUris = array_map(fn($m) => $m['actor_uri'], $tags['mentions'] ?? []);
    $addr          = visibility_to_addressees($post['visibility'], $account['username'], $mentionedUris);
    $language      = $post['language'] ?: 'en';

    $note = [
        '@context'     => AP_CONTEXT,
        'id'           => $post['activity_id'],
        'type'         => 'Note',
        'published'    => ap_timestamp($post['published_at']),
        'attributedTo' => actor_url($account['username']),
        'content'      => $post['content_html'],
        // Mastodon and most other servers take a post's language from the
        // contentMap key; a bare "language" property is not ActivityStreams
        // and is ignored by them.
        'contentMap'   => [$language => $post['content_html']],
        'to'           => $addr['to'],
        'cc'           => $addr['cc'],
        'sensitive'    => !empty($post['content_warning']),
        'language'     => $language,
        'url'          => base_url() . '/@' . $account['username'] . '/' . basename($post['activity_id']),
        'interactionPolicy' => [
            'canQuote' => [
                'automaticApproval' => AP_PUBLIC,
            ],
        ],
    ];

    if (!empty($post['content_warning'])) {
        $note['summary']    = $post['content_warning'];
        $note['summaryMap'] = [$language => $post['content_warning']];
    }

    if (!empty($post['in_reply_to_id'])) {
        $note['inReplyTo'] = $post['in_reply_to_id'];
    }

    if (!empty($post['updated_at'])) {
        $note['updated'] = ap_timestamp($post['updated_at']);
    }

    if (!empty($post['quote_url'])) {
        $note['quote']          = $post['quote_url'];  // FEP-044f canonical
        $note['quoteUrl']       = $post['quote_url'];  // Mastodon/GTS compat
        $note['_misskey_quote'] = $post['quote_url'];  // Misskey compat
    }

    // AP tag array
    $apTags = [];
    foreach ($tags['hashtags'] ?? [] as $ht) {
        $tag = is_array($ht) ? $ht['tag'] : $ht;
        $apTags[] = [
            'type' => 'Hashtag',
            'href' => base_url() . '/tags/' . strtolower($tag),
            'name' => '#' . $tag,
        ];
    }
    foreach ($tags['mentions'] ?? [] as $m) {
        // name must include domain for AP spec compliance
        $mentionName = str_contains($m['username'], '@') ? '@' . $m['username'] : '@' . $m['username'] . '@' . get_domain();
        $apTags[] = [
            'type' => 'Mention',
            'href' => $m['actor_uri'],
            'name' => $mentionName,
        ];
    }
    if (!empty($apTags)) {
        $note['tag'] = $apTags;
    }

    // Media attachments
    if (!empty($attachments)) {
        $note['attachment'] = array_map(function (array $att): array {
            $obj = [
                'type'      => 'Document',
                'mediaType' => $att['mime_type'],
                'url'       => $att['file_url'],
            ];
            if (!empty($att['alt_text']))  $obj['name']     = $att['alt_text'];
            if (!empty($att['blurhash']))  $obj['blurhash'] = $att['blurhash'];
            if ($att['width'] > 0)         $obj['width']    = (int)$att['width'];
            if ($att['height'] > 0)        $obj['height']   = (int)$att['height'];
            if ($att['duration'] > 0)      $obj['duration'] = (float)$att['duration'];
            return $obj;
        }, $attachments);
    }

    return $note;
}

function build_create(array $note, array $account): array {
    return [
        '@context'  => AP_CONTEXT,
        'id'        => $note['id'] . '/activity',
        'type'      => 'Create',
        'actor'     => actor_url($account['username']),
        'published' => $note['published'],
        'to'        => $note['to'],
        'cc'        => $note['cc'],
        'object'    => $note,
    ];
}

function build_update(array $note, array $account): array {
    return [
        '@context'  => AP_CONTEXT,
        'id'        => $note['id'] . '/update/' . time(),
        'type'      => 'Update',
        'actor'     => actor_url($account['username']),
        'published' => ap_timestamp(),
        'to'        => [AP_PUBLIC],
        'cc'        => [followers_url($account['username'])],
        'object'    => $note,
    ];
}

/**
 * Profile changes only reach remote servers if we announce them: Mastodon
 * re-runs its rel="me" link verification when it processes an actor Update,
 * whereas an unannounced edit waits for its next stale-account refetch.
 */
function build_actor_update(array $account): array {
    $actor = build_actor($account);
    unset($actor['@context']);

    return [
        '@context'  => AP_CONTEXT,
        'id'        => actor_url($account['username']) . '#update/' . time(),
        'type'      => 'Update',
        'actor'     => actor_url($account['username']),
        'published' => ap_timestamp(),
        'to'        => [AP_PUBLIC],
        'cc'        => [followers_url($account['username'])],
        'object'    => $actor,
    ];
}

function build_delete(string $postActivityId, array $account): array {
    return [
        '@context' => AP_CONTEXT,
        'id'       => $postActivityId . '/delete',
        'type'     => 'Delete',
        'actor'    => actor_url($account['username']),
        'to'       => [AP_PUBLIC],
        'object'   => [
            'id'   => $postActivityId,
            'type' => 'Tombstone',
        ],
    ];
}

function build_follow(array $account, string $targetActorUri): array {
    return [
        '@context' => 'https://www.w3.org/ns/activitystreams',
        'id'       => actor_url($account['username']) . '/follows/' . generate_uuid(),
        'type'     => 'Follow',
        'actor'    => actor_url($account['username']),
        'object'   => $targetActorUri,
    ];
}

function build_unfollow(array $account, string $targetActorUri): array {
    return [
        '@context' => 'https://www.w3.org/ns/activitystreams',
        'id'       => actor_url($account['username']) . '/unfollows/' . generate_uuid(),
        'type'     => 'Undo',
        'actor'    => actor_url($account['username']),
        'object'   => [
            'type'   => 'Follow',
            'actor'  => actor_url($account['username']),
            'object' => $targetActorUri,
        ],
    ];
}

function build_accept_follow(array $account, array $followActivity): array {
    return [
        '@context' => 'https://www.w3.org/ns/activitystreams',
        'id'       => actor_url($account['username']) . '/accepts/' . generate_uuid(),
        'type'     => 'Accept',
        'actor'    => actor_url($account['username']),
        'object'   => $followActivity['id'] ?? $followActivity,
    ];
}

function build_accept_quote_request(array $account, array $quoteRequest, string $stampUrl): array {
    return [
        '@context' => [
            'https://www.w3.org/ns/activitystreams',
            ['QuoteRequest' => 'https://w3id.org/fep/044f#QuoteRequest'],
        ],
        'type'   => 'Accept',
        'id'     => actor_url($account['username']) . '/accepts/' . generate_uuid(),
        'actor'  => actor_url($account['username']),
        'to'     => [$quoteRequest['actor'] ?? ''],
        'object' => $quoteRequest,
        'result' => $stampUrl,
    ];
}

function build_reject_follow(array $account, array $followActivity): array {
    return [
        '@context' => 'https://www.w3.org/ns/activitystreams',
        'id'       => actor_url($account['username']) . '/rejects/' . generate_uuid(),
        'type'     => 'Reject',
        'actor'    => actor_url($account['username']),
        'object'   => $followActivity['id'] ?? $followActivity,
    ];
}

function build_block(array $account, string $targetActorUri): array {
    return [
        '@context' => 'https://www.w3.org/ns/activitystreams',
        'id'       => actor_url($account['username']) . '/blocks/' . generate_uuid(),
        'type'     => 'Block',
        'actor'    => actor_url($account['username']),
        'object'   => $targetActorUri,
    ];
}

function build_unblock(array $account, string $targetActorUri): array {
    return [
        '@context' => 'https://www.w3.org/ns/activitystreams',
        'id'       => actor_url($account['username']) . '/unblocks/' . generate_uuid(),
        'type'     => 'Undo',
        'actor'    => actor_url($account['username']),
        'object'   => build_block($account, $targetActorUri),
    ];
}

function build_move(array $account, string $newAccountUri): array {
    return [
        '@context' => 'https://www.w3.org/ns/activitystreams',
        'id'       => actor_url($account['username']) . '/moves/' . generate_uuid(),
        'type'     => 'Move',
        'actor'    => actor_url($account['username']),
        'object'   => actor_url($account['username']),
        'target'   => $newAccountUri,
    ];
}

function build_announce(array $account, string $postUri): array {
    return [
        '@context'  => 'https://www.w3.org/ns/activitystreams',
        'id'        => actor_url($account['username']) . '/announces/' . generate_uuid(),
        'type'      => 'Announce',
        'actor'     => actor_url($account['username']),
        'to'        => [AP_PUBLIC],
        'cc'        => [followers_url($account['username'])],
        'object'    => $postUri,
        'published' => ap_timestamp(),
    ];
}

function build_ordered_collection(string $id, int $totalItems, ?string $firstPage = null): array {
    $col = [
        '@context'   => 'https://www.w3.org/ns/activitystreams',
        'id'         => $id,
        'type'       => 'OrderedCollection',
        'totalItems' => $totalItems,
    ];
    if ($firstPage !== null) {
        $col['first'] = $firstPage;
    }
    return $col;
}

function build_ordered_collection_page(string $id, string $partOf, array $items, ?string $next = null, ?string $prev = null): array {
    $page = [
        '@context'     => 'https://www.w3.org/ns/activitystreams',
        'id'           => $id,
        'type'         => 'OrderedCollectionPage',
        'partOf'       => $partOf,
        'orderedItems' => $items,
    ];
    if ($next !== null) {
        $page['next'] = $next;
    }
    if ($prev !== null) {
        $page['prev'] = $prev;
    }
    return $page;
}

/**
 * Load tags (hashtags + mentions) for a post from DB.
 */
function load_post_tags(int $postId): array {
    $hashtags = db_all("SELECT tag FROM hashtags WHERE post_id = ?", [$postId]);
    $mentions = db_all("SELECT actor_uri, username FROM mentions WHERE post_id = ?", [$postId]);
    return ['hashtags' => $hashtags, 'mentions' => $mentions];
}

/**
 * Load media attachments for a post from DB.
 */
function load_post_attachments(int $postId): array {
    return db_all(
        "SELECT * FROM media_attachments WHERE post_id = ? ORDER BY id ASC",
        [$postId]
    );
}

/**
 * SELECT for posts rendered by templates/post_card.php: the post, its
 * interaction counts and its author's name and avatar.
 */
function post_card_select(): string {
    return "SELECT p.*,
                   (SELECT COUNT(*) FROM likes  WHERE post_id = p.id) AS likes_count,
                   (SELECT COUNT(*) FROM boosts WHERE post_id = p.id) AS boosts_count,
                   (SELECT COUNT(*) FROM quotes WHERE post_id = p.id) AS quotes_count,
                   (SELECT COUNT(*) FROM replies WHERE post_id = p.id)
                   + (SELECT COUNT(*) FROM posts r WHERE r.in_reply_to_id = p.activity_id
                        AND r.deleted_at IS NULL AND r.visibility IN ('public','unlisted')) AS replies_count,
                   a.username, a.display_name, a.avatar_path
            FROM posts p
            JOIN accounts a ON a.id = p.account_id";
}

/**
 * Paging for newest-first post lists: the SQL condition (on alias p) for posts
 * older than post $maxId, and its parameters. A missing or unknown id gives
 * no condition, so a bad link shows the first page rather than an error.
 */
function older_than_condition(string $maxId): array {
    $cursor = ctype_digit($maxId)
        ? db_get("SELECT id, published_at FROM posts WHERE id = ?", [(int)$maxId])
        : null;
    if (!$cursor) return ['', []];
    return [
        " AND (p.published_at < ? OR (p.published_at = ? AND p.id < ?))",
        [$cursor['published_at'], $cursor['published_at'], (int)$cursor['id']],
    ];
}

/** The post's language as a safe HTML lang value, "en" when unset or malformed. */
function post_lang(array $post): string {
    $lang = (string)($post['language'] ?? '');
    return preg_match('/^[a-zA-Z]{2,3}(-[a-zA-Z0-9]{2,8})*$/', $lang) ? $lang : 'en';
}

/**
 * The local post a reply target names, whether it is the post's activity id
 * (/users/NAME/statuses/ID) or its web page (/@NAME/ID). Only live public and
 * unlisted posts are returned, so a thread never exposes a private post.
 */
function find_local_post_by_url(string $url): ?array {
    $activityId = local_activity_id_from_url($url);
    if ($activityId === null) return null;
    return db_get(
        post_card_select() . " WHERE p.activity_id = ? AND p.deleted_at IS NULL
                                AND p.visibility IN ('public','unlisted')",
        [$activityId]
    );
}

/**
 * The activity id a URL on this server names (/users/NAME/statuses/ID as is,
 * /@NAME/ID translated), or null for a URL on another server.
 */
function local_activity_id_from_url(string $url): ?string {
    if ($url === '') return null;
    $prefix = base_url() . '/@';
    if (str_starts_with($url, $prefix)
        && preg_match('#^([a-zA-Z0-9_-]+)/([a-zA-Z0-9_-]+)$#', substr($url, strlen($prefix)), $m)) {
        return actor_url($m[1]) . '/statuses/' . $m[2];
    }
    return str_starts_with($url, base_url() . '/users/') ? $url : null;
}

/**
 * The local posts above $post in its thread, oldest first. Stops at the
 * first parent that is remote, private or gone.
 */
function load_thread_ancestors(array $post, int $limit = 40): array {
    $ancestors = [];
    $seen      = [(int)$post['id'] => true];
    while (count($ancestors) < $limit
           && ($parent = find_local_post_by_url((string)($post['in_reply_to_id'] ?? '')))
           && !isset($seen[(int)$parent['id']])) {
        $seen[(int)$parent['id']] = true;
        array_unshift($ancestors, $parent);
        $post = $parent;
    }
    return $ancestors;
}

/**
 * The local public and unlisted replies below $post, in reading order (each
 * reply followed by its own replies), with 'thread_depth' set from 1.
 */
function load_thread_descendants(array $post, int $limit = 100, int $depth = 1): array {
    $out = [];
    $children = db_all(
        post_card_select() . " WHERE p.in_reply_to_id IN (?, ?) AND p.deleted_at IS NULL
                                AND p.visibility IN ('public','unlisted')
                                ORDER BY p.published_at ASC, p.id ASC LIMIT ?",
        [$post['activity_id'], profile_url($post['username']) . '/' . basename($post['activity_id']), $limit]
    );
    foreach ($children as $child) {
        if ($limit <= 0) break;
        $child['thread_depth'] = $depth;
        $out[] = $child;
        $limit--;
        $below = load_thread_descendants($child, $limit, $depth + 1);
        $limit -= count($below);
        array_push($out, ...$below);
    }
    return $out;
}

/**
 * Record a remote reply to one of our posts. Only public and unlisted replies
 * count, so a reply sent as a DM or to followers only never shows up in a
 * public count.
 */
function record_reply(int $postId, string $actorUri, array $replyObject): void {
    $objectId = $replyObject['id'] ?? '';
    if (!is_string($objectId) || $objectId === '') return;

    $audience = array_filter(
        array_merge((array) ($replyObject['to'] ?? []), (array) ($replyObject['cc'] ?? [])),
        'is_string'
    );
    if (!array_intersect([AP_PUBLIC, 'as:Public', 'Public'], $audience)) return;

    db_run(
        "INSERT OR IGNORE INTO replies (post_id, actor_uri, object_id) VALUES (?, ?, ?)",
        [$postId, $actorUri, $objectId]
    );
}

/**
 * Drop a remote reply when its author deletes it.
 */
function forget_reply(string $objectId, string $actorUri): void {
    db_run("DELETE FROM replies WHERE object_id = ? AND actor_uri = ?", [$objectId, $actorUri]);
}

/**
 * Build a full Create{Note} activity from a post DB row.
 */
function post_to_create_activity(array $post, array $account): array {
    $attachments = load_post_attachments((int)$post['id']);
    $tags        = load_post_tags((int)$post['id']);
    $note        = build_note($post, $account, $attachments, $tags);
    return build_create($note, $account);
}
