<?php
declare(strict_types=1);

/**
 * GET /api/public/posts and the outbox's min_id paging.
 *
 * Runs against a real SQLite database in a scratch directory. The outbox is a
 * front-controller script that exits, so it runs in a child process that
 * shares the scratch database.
 */

require_once __DIR__ . '/bootstrap.php';

$dir = scratch_app();
load_lib('db.php', 'helpers.php', 'public_posts.php');

db(); // apply migrations
db_set_setting('domain', 'bot.example');

db_run("INSERT INTO accounts (username, public_key, private_key) VALUES ('decoder', 'pub', 'priv')");
$decoder = get_account_by_id(db_last_id());
db_run("INSERT INTO accounts (username, public_key, private_key) VALUES ('other', 'pub', 'priv')");
$otherId = db_last_id();

function add_post(int $accountId, string $raw, string $visibility = 'public', string $publishedAt = '2026-12-07 10:00:00'): int {
    db_run(
        "INSERT INTO posts (account_id, activity_id, content_raw, content_html, visibility, published_at)
         VALUES (?, ?, ?, ?, ?, ?)",
        [$accountId, 'https://bot.example/users/x/statuses/' . bin2hex(random_bytes(8)), $raw, '<p>' . $raw . '</p>', $visibility, $publishedAt]
    );
    return db_last_id();
}

// 25 public posts one minute apart, plus posts the API must never show.
$ids = [];
for ($i = 1; $i <= 25; $i++) {
    $ids[$i] = add_post((int) $decoder['id'], "post {$i}", 'public', sprintf('2026-12-07 10:%02d:00', $i));
}
add_post((int) $decoder['id'], 'followers only', 'private', '2026-12-07 10:30:00');
add_post((int) $decoder['id'], 'a DM', 'direct', '2026-12-07 10:31:00');
add_post($otherId, 'another bot', 'public', '2026-12-07 10:32:00');

$texts = fn(array $res): array => array_column($res['posts'], 'content_raw');

test_group('no cursor: latest posts, oldest first');
$res = public_posts_list($decoder, ['limit' => '3']);
check_same('latest three', ['post 23', 'post 24', 'post 25'], $texts($res));
check_same('cursor is the newest id', ['since_id' => $ids[25]], $res['cursor']);
check_same('no next', null, $res['next']);
check('private, direct and other accounts hidden', !array_intersect(['followers only', 'a DM', 'another bot'], $texts(public_posts_list($decoder, ['limit' => '100']))));

test_group('since_id pages forward without gaps');
$res = public_posts_list($decoder, ['since_id' => (string) $ids[2], 'limit' => '10']);
check_same('the ten after the cursor', array_map(fn($n) => "post {$n}", range(3, 12)), $texts($res));
check('next is offered', str_contains((string) $res['next'], 'since_id=' . $ids[12]));
$seen = [];
$cursor = ['since_id' => (string) $ids[2]];
do {
    $res  = public_posts_list($decoder, $cursor + ['limit' => '10']);
    $seen = [...$seen, ...$texts($res)];
    $cursor = ['since_id' => (string) $res['cursor']['since_id']];
} while ($res['next'] !== null);
check_same('following next reaches every post exactly once', array_map(fn($n) => "post {$n}", range(3, 25)), $seen);
check_same('caught up: empty page keeps the cursor', ['since_id' => $ids[25]], public_posts_list($decoder, $cursor)['cursor']);

test_group('post shape');
db_run("UPDATE posts SET content_warning = 'CAP', in_reply_to_id = 'https://bot.example/root', quote_url = '' WHERE id = ?", [$ids[1]]);
db_run(
    "INSERT INTO media_attachments (post_id, account_id, file_path, file_url, mime_type, alt_text) VALUES (?, ?, 'x.png', 'https://bot.example/media/x.png', 'image/png', 'radar')",
    [$ids[1], $decoder['id']]
);
$post = public_posts_list($decoder, ['since_id' => '0', 'limit' => '1'])['posts'][0];
check_same('plain text as typed', 'post 1', $post['content_raw']);
check_same('content warning', 'CAP', $post['content_warning']);
check_same('reply target', 'https://bot.example/root', $post['in_reply_to']);
check_same('empty quote is null', null, $post['quote_url']);
check_same('timestamps are ISO UTC', '2026-12-07T10:01:00Z', $post['published_at']);
check_same('never edited', null, $post['updated_at']);
check_same('media', [['url' => 'https://bot.example/media/x.png', 'mime_type' => 'image/png', 'alt' => 'radar']], $post['media']);
check('url points at the status page', str_starts_with($post['url'], 'https://bot.example/@decoder/'));

test_group('changed_since reports creates, edits and deletes');
check_same('a bare changed_since includes its own second', [$ids[25]], array_column(public_posts_list($decoder, ['changed_since' => '2026-12-07T10:25:00Z'])['posts'], 'id'));
$since = '2026-12-07T10:30:00Z';
check_same('nothing changed yet', [], public_posts_list($decoder, ['changed_since' => $since])['posts']);
db_run("UPDATE posts SET content_raw = 'post 4, full CAP root', updated_at = '2026-12-07 11:00:00' WHERE id = ?", [$ids[4]]);
db_run("UPDATE posts SET deleted_at = '2026-12-07 11:00:00' WHERE id = ?", [$ids[5]]);
$new = add_post((int) $decoder['id'], 'post 26', 'public', '2026-12-07 11:00:00');
$res = public_posts_list($decoder, ['changed_since' => $since]);
check_same('three changes, ordered by time then id', [$ids[4], $ids[5], $new], array_column($res['posts'], 'id'));
check_same('edit carries the new text', 'post 4, full CAP root', $res['posts'][0]['content_raw']);
check_same('edit carries updated_at', '2026-12-07T11:00:00Z', $res['posts'][0]['updated_at']);
check_same('delete is a tombstone', true, $res['posts'][1]['deleted']);
check('tombstone has no content', !array_key_exists('content_raw', $res['posts'][1]));
check_same('cursor', ['changed_since' => '2026-12-07T11:00:00Z', 'after_id' => $new], $res['cursor']);
check_same('replaying the cursor returns nothing', [], public_posts_list($decoder, $res['cursor'])['posts']);

$page = public_posts_list($decoder, ['changed_since' => $since, 'limit' => '2']);
check_same('a same-second tie split across pages', [$ids[4], $ids[5]], array_column($page['posts'], 'id'));
parse_str((string) parse_url((string) $page['next'], PHP_URL_QUERY), $nextQuery);
check_same('next resumes after the tie', [$new], array_column(public_posts_list($decoder, $nextQuery)['posts'], 'id'));
check_same('offsets are normalised to UTC', [$ids[4], $ids[5], $new], array_column(public_posts_list($decoder, ['changed_since' => '2026-12-07T04:30:00-06:00'])['posts'], 'id'));

test_group('since_id shows deletions as tombstones too');
$res = public_posts_list($decoder, ['since_id' => (string) $ids[4], 'limit' => '1']);
check_same('deleted post 5 is a tombstone', true, $res['posts'][0]['deleted']);

test_group('bad input is refused');
foreach ([
    'limit=0'           => ['limit' => '0'],
    'limit=abc'         => ['limit' => 'abc'],
    'since_id=-1'       => ['since_id' => '-1'],
    'both cursors'      => ['since_id' => '1', 'changed_since' => $since],
    'after_id alone'    => ['after_id' => '1'],
    'changed_since=now' => ['changed_since' => 'now'],
] as $label => $query) {
    try {
        public_posts_list($decoder, $query);
        check($label, false, 'no exception');
    } catch (InvalidArgumentException) {
        check($label, true);
    }
}
check_same('an oversized limit is clamped, not refused', 26, count(public_posts_list($decoder, ['since_id' => '0', 'limit' => '500'])['posts']));

test_group('interaction counts');
$first   = fn(): array => public_posts_list($decoder, ['since_id' => '0', 'limit' => '1'])['posts'][0];
$post    = $first();
check_same('no interactions yet', [0, 0, 0, 0], [$post['favourites_count'], $post['reblogs_count'], $post['replies_count'], $post['quotes_count']]);

$target = db_get("SELECT activity_id FROM posts WHERE id = ?", [$ids[1]])['activity_id'];
db_run("INSERT INTO likes (post_id, actor_uri) VALUES (?, 'https://remote.example/users/a'), (?, 'https://remote.example/users/b')", [$ids[1], $ids[1]]);
db_run("INSERT INTO boosts (post_id, actor_uri, activity_id) VALUES (?, 'https://remote.example/users/a', 'https://remote.example/announce/1')", [$ids[1]]);
db_run("INSERT INTO quotes (post_id, actor_uri, activity_id) VALUES (?, 'https://remote.example/users/c', 'https://remote.example/create/1')", [$ids[1]]);

$alice = 'https://remote.example/users/alice';
record_reply($ids[1], $alice, ['id' => 'https://remote.example/notes/1', 'to' => [AP_PUBLIC]]);
record_reply($ids[1], $alice, ['id' => 'https://remote.example/notes/1', 'to' => [AP_PUBLIC]]);
record_reply($ids[1], $alice, ['id' => 'https://remote.example/notes/2', 'to' => ['https://remote.example/users/alice/followers'], 'cc' => [AP_PUBLIC]]);
record_reply($ids[1], $alice, ['id' => 'https://remote.example/notes/dm', 'to' => ['https://bot.example/users/decoder']]);
record_reply($ids[1], $alice, ['id' => 'https://remote.example/notes/fo', 'to' => ['https://remote.example/users/alice/followers']]);
check_same('public and unlisted remote replies count once each; DMs and followers-only do not', 2, (int) db_get("SELECT COUNT(*) AS n FROM replies")['n']);

$localReply = add_post($otherId, 'local reply', 'public', '2026-12-07 12:00:00');
$hidden     = add_post($otherId, 'private local reply', 'private', '2026-12-07 12:00:00');
$gone       = add_post($otherId, 'deleted local reply', 'public', '2026-12-07 12:00:00');
db_run("UPDATE posts SET in_reply_to_id = ? WHERE id IN (?, ?, ?)", [$target, $localReply, $hidden, $gone]);
db_run("UPDATE posts SET deleted_at = '2026-12-07 12:01:00' WHERE id = ?", [$gone]);

$post = $first();
check_same('favourites_count', 2, $post['favourites_count']);
check_same('reblogs_count', 1, $post['reblogs_count']);
check_same('quotes_count', 1, $post['quotes_count']);
check_same('replies_count: two remote plus one visible local reply', 3, $post['replies_count']);

forget_reply('https://remote.example/notes/1', 'https://remote.example/users/mallory');
check_same('only the author can delete a reply', 3, $first()['replies_count']);
forget_reply('https://remote.example/notes/1', $alice);
check_same('a deleted remote reply stops counting', 2, $first()['replies_count']);
check('tombstones carry no counts', !array_key_exists('favourites_count', public_posts_list($decoder, ['since_id' => (string) $ids[4], 'limit' => '1'])['posts'][0]));

test_group('legacy quote rows are rekeyed to the quoting Note');
db_run("INSERT INTO quotes (post_id, actor_uri, activity_id) VALUES (?, 'https://remote.example/users/d', 'https://remote.example/users/d/statuses/7/activity')", [$ids[3]]);
db()->exec(file_get_contents(project_root() . '/migrations/0016_quotes_store_note_id.sql'));
check_same('Create id becomes the Note id', 'https://remote.example/users/d/statuses/7', db_get("SELECT activity_id FROM quotes WHERE post_id = ?", [$ids[3]])['activity_id']);
check_same('other ids untouched', 'https://remote.example/create/1', db_get("SELECT activity_id FROM quotes WHERE post_id = ?", [$ids[1]])['activity_id']);

test_group('quoted posts');
db_run(
    "INSERT INTO posts (account_id, activity_id, content_raw, content_html, content_warning, visibility, published_at)
     VALUES (?, 'https://bot.example/users/other/statuses/q1', 'quoted text', '<p>quoted text</p>', 'cw', 'public', '2026-12-07 09:00:00')",
    [$otherId]
);
db_run("UPDATE accounts SET display_name = 'Other Bot' WHERE id = ?", [$otherId]);
$quoteOf = function (string $url) use ($decoder, $ids): ?array {
    db_run("UPDATE posts SET quote_url = ? WHERE id = ?", [$url, $ids[2]]);
    return public_posts_list($decoder, ['since_id' => (string) $ids[1], 'limit' => '1'])['posts'][0]['quote'];
};
check_same('local quote by activity id', [
    'url'             => 'https://bot.example/@other/q1',
    'author'          => ['name' => 'Other Bot', 'acct' => 'other@bot.example'],
    'content'         => 'quoted text',
    'content_warning' => 'cw',
    'published_at'    => '2026-12-07T09:00:00Z',
], $quoteOf('https://bot.example/users/other/statuses/q1'));
check_same('local quote by status page url', 'quoted text', $quoteOf('https://bot.example/@other/q1')['content'] ?? null);
check_same('remote quote is null', null, $quoteOf('https://remote.example/notes/9'));
check_same('quote_url still set for a remote quote', 'https://remote.example/notes/9', public_posts_list($decoder, ['since_id' => (string) $ids[1], 'limit' => '1'])['posts'][0]['quote_url']);
db_run("UPDATE posts SET visibility = 'private' WHERE activity_id = 'https://bot.example/users/other/statuses/q1'");
check_same('a private quoted post is not revealed', null, $quoteOf('https://bot.example/users/other/statuses/q1'));
check_same('no quote_url, no quote', null, public_posts_list($decoder, ['since_id' => '0', 'limit' => '1'])['posts'][0]['quote']);

test_group('rate limit');
$t = 1_800_000_020;
for ($i = 0; $i < PUBLIC_RATE_LIMIT_HITS; $i++) {
    $blocked = public_rate_limit_hit('203.0.113.5', $t);
}
check_same('allowed up to the limit', null, $blocked);
check_same('refused past it, with seconds to wait', 40, public_rate_limit_hit('203.0.113.5', $t));
check_same('other clients unaffected', null, public_rate_limit_hit('198.51.100.7', $t));
check_same('next window starts fresh', null, public_rate_limit_hit('203.0.113.5', $t + 40));
check_same('old windows are pruned', 1, (int) db_get("SELECT COUNT(*) AS n FROM public_rate_limits")['n']);
check('addresses are not stored', db_get("SELECT 1 FROM public_rate_limits WHERE bucket LIKE '%203.0.113%'") === null);

test_group('outbox min_id pages forward without gaps');
function outbox_page(string $dir, array $get): array {
    $script = '<?php define("BASE_PATH", ' . var_export($dir, true) . '); define("LIB_PATH", ' . var_export(project_root() . '/lib', true) . ');'
        . ' require LIB_PATH . "/db.php"; require LIB_PATH . "/helpers.php";'
        . ' $_GET = ' . var_export($get + ['username' => 'decoder', 'page' => 'true'], true) . ';'
        . ' require ' . var_export(project_root() . '/public/outbox.php', true) . ';';
    $file = $dir . '/outbox_runner.php';
    file_put_contents($file, $script);
    $out = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file));
    unlink($file);
    return json_decode((string) $out, true) ?? [];
}
$ids3 = (int) $ids[3];
$page = outbox_page($dir, ['min_id' => (string) $ids3]);
$got  = array_map(fn($item) => $item['object']['content'], $page['orderedItems'] ?? []);
// Post 5 was deleted above, so the 20 after post 3 run up to post 24.
$expected = array_map(fn($n) => "<p>post {$n}</p>", array_values(array_diff(range(24, 4), [5])));
check_same('the 20 just after the cursor, newest first', $expected, $got);
check('prev walks further forward', str_ends_with((string) ($page['prev'] ?? ''), 'min_id=' . $ids[24]));
$plain = outbox_page($dir, []);
check_same('first page still newest first', '<p>post 26</p>', $plain['orderedItems'][0]['object']['content'] ?? null);
check('next walks backwards', str_contains((string) ($plain['next'] ?? ''), 'max_id='));

test_finish();
