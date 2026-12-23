<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/autolink.php';
require_once __DIR__ . '/url_guard.php';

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
        'quoteAuthorization' => ['@id' => 'https://w3id.org/fep/044f#quoteAuthorization', '@type' => '@id'],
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
        // Other servers match the quoted post by its id, not its web page.
        $quoted   = find_local_post_by_url($post['quote_url']);
        $sent     = $quoted ? null : db_get("SELECT quoted_id, stamp_url FROM sent_quotes WHERE post_id = ?", [$post['id']]);
        $quoteUri = $quoted['activity_id'] ?? $sent['quoted_id'] ?? $post['quote_url'];
        $note['quote']          = $quoteUri;  // FEP-044f canonical
        $note['quoteUrl']       = $quoteUri;  // Mastodon/GTS compat
        $note['_misskey_quote'] = $quoteUri;  // Misskey compat
        // Without its author's approval Mastodon leaves a quote pending. A bot
        // here approves quotes of its posts; other authors are asked (quotes.php).
        if ($quoted !== null) {
            $note['quoteAuthorization'] = local_quote_stamp_url($quoted, $post['activity_id']);
        } elseif (!empty($sent['stamp_url'])) {
            $note['quoteAuthorization'] = $sent['stamp_url'];
        }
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

/**
 * URL of the QuoteAuthorization stamp (public/quote_authorization.php) that
 * lets $quotingUri quote the local post $quoted. Created on first use, then
 * always the same one, so posts published before stamps existed get theirs too.
 */
function local_quote_stamp_url(array $quoted, string $quotingUri): string {
    $find = static fn(): ?array => db_get(
        "SELECT stamp_uuid FROM quote_authorizations WHERE post_id = ? AND quoting_post_uri = ?",
        [$quoted['id'], $quotingUri]
    );
    $stamp = $find();
    if ($stamp === null) {
        db_run(
            "INSERT OR IGNORE INTO quote_authorizations (post_id, stamp_uuid, quoting_post_uri) VALUES (?, ?, ?)",
            [$quoted['id'], generate_uuid(), $quotingUri]
        );
        $stamp = $find(); // reread: a parallel request may have inserted first
    }
    return $quoted['activity_id'] . '/quotes/' . $stamp['stamp_uuid'];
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

/** An edit goes to the same audience as the post, so a followers-only one stays so. */
function build_update(array $note, array $account): array {
    return [
        '@context'  => AP_CONTEXT,
        'id'        => $note['id'] . '/update/' . time(),
        'type'      => 'Update',
        'actor'     => actor_url($account['username']),
        'published' => ap_timestamp(),
        'to'        => $note['to'],
        'cc'        => $note['cc'],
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

/** $post is its row and $mentionedUris the people it mentions: the same audience it had. */
function build_delete(array $post, array $account, array $mentionedUris = []): array {
    $postActivityId = $post['activity_id'];
    $addr = visibility_to_addressees($post['visibility'], $account['username'], $mentionedUris);
    return [
        '@context' => AP_CONTEXT,
        'id'       => $postActivityId . '/delete',
        'type'     => 'Delete',
        'actor'    => actor_url($account['username']),
        'to'       => $addr['to'],
        'cc'       => $addr['cc'],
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

/** Ask a remote author to approve $note's quote of their post; $sentQuote is its sent_quotes row. */
function build_quote_request(array $account, array $note, array $sentQuote): array {
    unset($note['@context']);
    return [
        '@context'   => [...AP_CONTEXT, ['QuoteRequest' => 'https://w3id.org/fep/044f#QuoteRequest']],
        'id'         => $sentQuote['activity_id'],
        'type'       => 'QuoteRequest',
        'actor'      => actor_url($account['username']),
        'to'         => [$sentQuote['author_uri']],
        'object'     => $sentQuote['quoted_id'],
        'instrument' => $note,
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

/**
 * A boost: public, and addressed to the post's author as well as the bot's
 * followers, as Mastodon addresses it. $published is a database time.
 */
function build_announce(array $account, string $id, string $postUri, string $authorUri, ?string $published = null): array {
    $cc = [followers_url($account['username'])];
    if ($authorUri !== actor_url($account['username'])) $cc[] = $authorUri;
    return [
        '@context'  => 'https://www.w3.org/ns/activitystreams',
        'id'        => $id,
        'type'      => 'Announce',
        'actor'     => actor_url($account['username']),
        'to'        => [AP_PUBLIC],
        'cc'        => $cc,
        'object'    => $postUri,
        'published' => ap_timestamp($published),
    ];
}

function build_undo_announce(array $account, array $announce): array {
    $object = $announce;
    unset($object['@context']);
    return [
        '@context' => 'https://www.w3.org/ns/activitystreams',
        'id'       => $announce['id'] . '/undo',
        'type'     => 'Undo',
        'actor'    => actor_url($account['username']),
        'to'       => $announce['to'],
        'cc'       => $announce['cc'],
        'object'   => $object,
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
 *
 * Its text and author are kept too, from the delivered Note and the signing
 * actor's document, so the post page can show it. A Note whose id is on
 * another server than its sender is counted but its text is not trusted;
 * bin/fetch_replies.php can fetch it from its own server later.
 */
function record_reply(int $postId, string $actorUri, array $replyObject, ?array $actor = null): void {
    $objectId = $replyObject['id'] ?? '';
    if (!is_string($objectId) || $objectId === '') return;
    if (!ap_is_public($replyObject)) return;

    db_run(
        "INSERT OR IGNORE INTO replies (post_id, actor_uri, object_id) VALUES (?, ?, ?)",
        [$postId, $actorUri, $objectId]
    );
    if (url_guard_same_origin($objectId, $actorUri)) {
        store_reply_content($objectId, $actorUri, $replyObject, $actor);
    }
}

/** Whether an object is public or unlisted: addressed to Public in to or cc. */
function ap_is_public(array $object): bool {
    $audience = array_filter(
        array_merge((array) ($object['to'] ?? []), (array) ($object['cc'] ?? [])),
        'is_string'
    );
    return (bool) array_intersect([AP_PUBLIC, 'as:Public', 'Public'], $audience);
}

/**
 * Apply an edit (Update{Note}) to a remote reply we have recorded. Only the
 * reply's own author can change it.
 */
function update_reply(string $actorUri, array $replyObject, ?array $actor = null): void {
    $objectId = $replyObject['id'] ?? '';
    if (!is_string($objectId) || $objectId === '' || !url_guard_same_origin($objectId, $actorUri)) return;
    store_reply_content($objectId, $actorUri, $replyObject, $actor);
}

/** Save a reply Note's text and its author's names onto its replies row. */
function store_reply_content(string $objectId, string $actorUri, array $note, ?array $actor): void {
    $fields = reply_note_fields($note) + reply_actor_fields($actor, $actorUri);
    db_run(
        "UPDATE replies SET content_text = ?, summary = ?, language = ?, url = ?, attachment_count = ?,
                            published_at = ?, updated_at = ?, actor_name = ?, actor_handle = ?, actor_url = ?
         WHERE object_id = ? AND actor_uri = ?",
        [$fields['content_text'], $fields['summary'], $fields['language'], $fields['url'],
         $fields['attachment_count'], $fields['published_at'], $fields['updated_at'],
         $fields['actor_name'], $fields['actor_handle'], $fields['actor_url'], $objectId, $actorUri]
    );
}

/** What a remote reply Note says, reduced to plain text and checked values. */
function reply_note_fields(array $note): array {
    $html = $note['content'] ?? '';
    $lang = '';
    if (is_array($note['contentMap'] ?? null) && $note['contentMap']) {
        $lang = (string) array_key_first($note['contentMap']);
        if (!is_string($html) || $html === '') $html = reset($note['contentMap']);
    }
    $summary = $note['summary'] ?? '';
    $time = static fn($v) => is_string($v) && $v !== '' ? gmdate('Y-m-d H:i:s', db_time_unix($v)) : null;

    return [
        'content_text'     => remote_html_to_text(is_string($html) ? $html : ''),
        'summary'          => is_string($summary) ? mb_substr(remote_html_to_text($summary), 0, 500) : '',
        'language'         => preg_match('/^[a-zA-Z]{2,3}(-[a-zA-Z0-9]{2,8})*$/', $lang) ? $lang : '',
        'url'              => remote_web_url($note['url'] ?? null) ?? (string) $note['id'],
        'attachment_count' => count(array_filter((array) ($note['attachment'] ?? []))),
        'published_at'     => $time($note['published'] ?? null) ?? gmdate('Y-m-d H:i:s'),
        'updated_at'       => $time($note['updated'] ?? null),
    ];
}

/** Display name, user@host and profile page of a reply's author. */
function reply_actor_fields(?array $actor, string $actorUri): array {
    $host = (string) parse_url($actorUri, PHP_URL_HOST);
    $user = is_string($actor['preferredUsername'] ?? null) && $actor['preferredUsername'] !== ''
        ? $actor['preferredUsername']
        : basename((string) parse_url($actorUri, PHP_URL_PATH));
    $name = is_string($actor['name'] ?? null) ? trim(remote_html_to_text($actor['name'])) : '';
    return [
        'actor_name'   => mb_substr($name, 0, 100),
        'actor_handle' => mb_substr($user, 0, 100) . '@' . $host,
        'actor_url'    => remote_web_url($actor['url'] ?? null) ?? $actorUri,
    ];
}

/**
 * The first http(s) address in an ActivityPub url value, which may be a
 * string, a Link object or a list of either.
 */
function remote_web_url(mixed $value): ?string {
    foreach (is_array($value) && array_is_list($value) ? $value : [$value] as $item) {
        $href = is_array($item) ? ($item['href'] ?? null) : $item;
        if (is_string($href) && preg_match('#^https?://#i', $href) && filter_var($href, FILTER_VALIDATE_URL)) {
            return $href;
        }
    }
    return null;
}

/**
 * Plain text of another server's post HTML: paragraphs become blank lines and
 * <br> a line break. No markup from another server reaches our pages; links
 * keep their address as text (Mastodon hides part of it in spans, which
 * stripping the tags puts back together).
 */
function remote_html_to_text(string $html): string {
    $html = (string) preg_replace('#<br\s*/?>#i', "\n", $html);
    $html = (string) preg_replace('#</p\s*>#i', "\n\n", $html);
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = (string) preg_replace("/[ \t]+\n/", "\n", $text);
    $text = (string) preg_replace("/\n{3,}/", "\n\n", $text);
    return mb_substr(trim($text), 0, 5000);
}

/**
 * Remote reply text as HTML: escaped paragraphs and line breaks, with web
 * addresses made into links that search engines don't follow.
 */
function remote_text_to_html(string $text): string {
    $paragraphs = preg_split("/\n{2,}/", trim($text)) ?: [];
    $out = '';
    foreach ($paragraphs as $para) {
        $parts = preg_split('#(https?://[^\s<>"]+)#i', $para, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $html = '';
        foreach ($parts as $i => $part) {
            // Odd parts are the captured addresses.
            if ($i % 2 === 1) {
                $url   = rtrim($part, '.,;:!?)');
                $html .= '<a href="' . h($url) . '" rel="nofollow noopener noreferrer ugc">' . h($url) . '</a>'
                       . h(substr($part, strlen($url)));
            } else {
                $html .= nl2br(h($part), false);
            }
        }
        $out .= '<p>' . $html . '</p>';
    }
    return $out;
}

/**
 * Fetch the text of replies recorded before it was stored (bin/fetch_replies.php).
 * A reply is kept only if its own server confirms the Note's id and that its
 * author is the account that sent it. Returns the object ids not fetched.
 */
function fetch_missing_reply_texts(callable $fetch): array {
    $failed = [];
    foreach (db_all("SELECT object_id, actor_uri FROM replies WHERE content_text IS NULL ORDER BY id") as $row) {
        $note   = $fetch($row['object_id']);
        $author = is_array($note) ? ($note['attributedTo'] ?? null) : null;
        if (is_array($author)) $author = $author['id'] ?? ($author[0]['id'] ?? $author[0] ?? null);

        if (!is_array($note) || ($note['id'] ?? null) !== $row['object_id'] || $author !== $row['actor_uri']) {
            $failed[] = $row['object_id'];
            continue;
        }
        store_reply_content($row['object_id'], $row['actor_uri'], $note, $fetch($row['actor_uri']));
    }
    return $failed;
}

/**
 * The remote replies to a post, oldest first. Those whose text was never
 * stored still come back (content_text NULL), so the page can link to them.
 */
function load_remote_replies(int $postId): array {
    return db_all(
        "SELECT * FROM replies WHERE post_id = ? ORDER BY COALESCE(published_at, created_at) ASC, id ASC",
        [$postId]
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
