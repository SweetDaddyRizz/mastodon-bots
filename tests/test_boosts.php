<?php
declare(strict_types=1);

/**
 * A bot boosting posts: who the boost reaches, which posts may be boosted,
 * undoing it, the profile and outbox listing boosts among posts, and remote
 * edits and deletions of a boosted post.
 *
 * Remote documents come from a stub fetcher, so nothing touches the network.
 * Deliveries are read back from the delivery queue. Pages render in a child
 * process that shares the scratch database, as in test_web_pages.php.
 */

require_once __DIR__ . '/bootstrap.php';

$dir = scratch_app();
load_lib('db.php', 'helpers.php', 'boosts.php');

db(); // apply migrations
db_set_setting('domain', 'bot.example');

db_run("INSERT INTO accounts (username, display_name, public_key, private_key) VALUES ('decoder', 'Decoder Bot', 'pub', 'priv')");
$bot = get_account_by_id(db_last_id());
db_run("INSERT INTO accounts (username, public_key, private_key) VALUES ('other', 'pub', 'priv')");
$other = get_account_by_id(db_last_id());
db_run(
    "INSERT INTO followers (account_id, follower_uri, follower_inbox, accepted)
     VALUES (?, 'https://fan.example/users/f', 'https://fan.example/inbox', 1)",
    [$bot['id']]
);

$alice     = 'https://remote.example/users/alice';
$aliceNote = 'https://remote.example/users/alice/statuses/9';
$note = ['id' => $aliceNote, 'type' => 'Note', 'attributedTo' => $alice, 'to' => [AP_PUBLIC],
         'url' => 'https://remote.example/@alice/9', 'published' => '2026-12-09T08:00:00Z',
         'content' => '<p>Hello <script>x</script>world</p>', 'contentMap' => ['de' => ''], 'summary' => 'cw here'];
$docs = [
    'https://remote.example/@alice/9' => $note,
    $aliceNote => $note,
    $alice => ['id' => $alice, 'type' => 'Person', 'preferredUsername' => 'alice', 'name' => 'Alice',
               'url' => 'https://remote.example/@alice', 'inbox' => $alice . '/inbox',
               'endpoints' => ['sharedInbox' => 'https://remote.example/inbox']],
    'https://remote.example/notes/private' => ['id' => 'https://remote.example/notes/private', 'type' => 'Note',
               'attributedTo' => $alice, 'to' => [$alice . '/followers']],
    'https://remote.example/users/bob' => ['id' => 'https://remote.example/users/bob', 'type' => 'Person',
               'attributedTo' => $alice, 'to' => [AP_PUBLIC]],
    // Claims a Note on another server, which does not confirm it.
    'https://evil.example/notes/1' => ['id' => 'https://victim.example/notes/1', 'type' => 'Note',
               'attributedTo' => 'https://victim.example/users/v', 'to' => [AP_PUBLIC]],
];
$fetch = fn(string $uri): ?array => $docs[$uri] ?? null;

/** Queued deliveries of one activity type, as [inbox => decoded body]. */
function queued(string $type): array {
    $out = [];
    foreach (db_all("SELECT inbox, body FROM delivery_queue WHERE activity_type = ? ORDER BY id", [$type]) as $r) {
        $out[$r['inbox']] = json_decode($r['body'], true);
    }
    return $out;
}

function boost_error(array $account, string $url, callable $fetch): ?string {
    try {
        boost_post($account, $url, $fetch);
        return null;
    } catch (InvalidArgumentException $e) {
        return $e->getMessage();
    }
}

test_group('boosting a remote post');
$boost = boost_post($bot, 'https://remote.example/@alice/9', $fetch);
check_same('stored by its canonical id', $aliceNote, $boost['object_id']);
check_same('with its author', $alice, $boost['author_uri']);
check_same('its text as plain text, and who wrote it', ['Hello xworld', 'cw here', 'de', 'Alice', 'alice@remote.example'],
    [$boost['content_text'], $boost['summary'], $boost['language'], $boost['actor_name'], $boost['actor_handle']]);
$announces = queued('Announce');
check('sent to followers', isset($announces['https://fan.example/inbox']));
check('and to the author\'s server', isset($announces['https://remote.example/inbox']));
$a = $announces['https://remote.example/inbox'] ?? [];
check_same('an Announce of the post', ['Announce', $aliceNote, actor_url('decoder')], [$a['type'] ?? null, $a['object'] ?? null, $a['actor'] ?? null]);
check_same('public, cc followers and author', [[AP_PUBLIC], [followers_url('decoder'), $alice]], [$a['to'] ?? null, $a['cc'] ?? null]);
check_same('its id is the stored one', $boost['activity_id'], $a['id'] ?? null);

db_run("DELETE FROM delivery_queue");
db_run("UPDATE sent_boosts SET created_at = '2026-01-01 00:00:00' WHERE id = ?", [$boost['id']]);
$again = boost_post($bot, $aliceNote, $fetch);
db_run("UPDATE sent_boosts SET created_at = ? WHERE id = ?", [$boost['created_at'], $boost['id']]);
check_same('boosting twice keeps the first boost', $boost['id'], $again['id']);
$repeats = queued('Announce');
check_same('and sends it again, to followers and the author', ['https://fan.example/inbox', 'https://remote.example/inbox'], array_keys($repeats));
$a = $repeats['https://fan.example/inbox'] ?? [];
check_same('with the same id, so servers that have it ignore it', $boost['activity_id'], $a['id'] ?? null);
check('dated now, so Mastodon still puts it in home feeds', abs(time() - strtotime($a['published'] ?? '2000-01-01')) < 60);
check_same('and is counted once', 1, (int) db_get("SELECT COUNT(*) AS c FROM sent_boosts WHERE object_id = ?", [$aliceNote])['c']);
db_run("DELETE FROM delivery_queue");

test_group('what cannot be boosted');
check_same('a followers-only post', 'Only public and unlisted posts can be boosted.',
    boost_error($bot, 'https://remote.example/notes/private', $fetch));
check_same('something that is not a post', 'That address is not a post.', boost_error($bot, 'https://remote.example/users/bob', $fetch));
check('a Note its claimed server does not confirm', str_starts_with((string) boost_error($bot, 'https://evil.example/notes/1', $fetch), 'Could not look up'));
check('an empty address', boost_error($bot, ' ', $fetch) !== null);
check_same('nothing stored for any of them', 1, (int) db_get("SELECT COUNT(*) AS c FROM sent_boosts")['c']);

test_group('boosting a post on this server');
db_run(
    "INSERT INTO posts (account_id, activity_id, content_raw, content_html, visibility, published_at)
     VALUES (?, 'https://bot.example/users/other/statuses/1', 'neighbour', '<p>neighbour post</p>', 'public', '2026-12-09 07:00:00')",
    [$other['id']]
);
$otherPostId = db_last_id();
db_run(
    "INSERT INTO posts (account_id, activity_id, content_raw, content_html, visibility)
     VALUES (?, 'https://bot.example/users/other/statuses/2', 'secret', '<p>secret</p>', 'private')",
    [$other['id']]
);
db_run("DELETE FROM delivery_queue");
$local = boost_post($bot, 'https://bot.example/@other/1', $fetch);
check_same('found by its web page', ['https://bot.example/users/other/statuses/1', $otherPostId],
    [$local['object_id'], (int) $local['post_id']]);
check_same('counted on the post', 1, (int) db_get("SELECT COUNT(*) AS c FROM boosts WHERE post_id = ?", [$otherPostId])['c']);
check_same('sent to followers only, not over HTTP to this server', ['https://fan.example/inbox'], array_keys(queued('Announce')));
check_same('a private post here', 'There is no public or unlisted post at that address on this server.',
    boost_error($bot, 'https://bot.example/@other/2', $fetch));

test_group('finding a boost to undo');
check_same('by the address it was boosted with', $boost['id'], find_sent_boost($bot, 'https://remote.example/@alice/9', $fetch)['id'] ?? null);
check_same('by its id', $boost['id'], find_sent_boost($bot, $aliceNote, $fetch)['id'] ?? null);
check_same('a local one by its web page', $local['id'], find_sent_boost($bot, 'https://bot.example/@other/1', $fetch)['id'] ?? null);
check_same('not another bot\'s', null, find_sent_boost($other, $aliceNote, $fetch));

// Fixed times, so the timeline order below is known: posts at 00:01..00:25,
// alice's boost at 00:10:30, the local boost in the same second as post 20.
db_run("UPDATE sent_boosts SET created_at = '2026-12-09 00:10:30' WHERE id = ?", [$boost['id']]);
db_run("UPDATE sent_boosts SET created_at = '2026-12-09 00:20:00' WHERE id = ?", [$local['id']]);
$boost = db_get("SELECT * FROM sent_boosts WHERE id = ?", [$boost['id']]);
for ($n = 1; $n <= 25; $n++) {
    db_run(
        "INSERT INTO posts (account_id, activity_id, content_raw, content_html, visibility, in_reply_to_id, published_at)
         VALUES (?, ?, ?, ?, 'public', ?, ?)",
        [$bot['id'], "https://bot.example/users/decoder/statuses/{$n}", "post {$n}", "<p>post {$n}</p>",
         $n === 3 ? $aliceNote : '', sprintf('2026-12-09 00:%02d:00', $n)]
    );
}

/** The timeline as labels: "12" for post 12, "alice"/"local" for the boosts. */
function labels(array $timeline): array {
    return array_map(static function (array $item): string {
        if ($item['kind'] === 'boost') return $item['row']['post_id'] === null ? 'alice' : 'local';
        return substr($item['row']['content_raw'], 5);
    }, $timeline['items']);
}

test_group('the timeline mixes boosts into posts');
$first = account_timeline($bot, ['limit' => 10]);
check_same('newest first; a post sorts before a boost of the same second',
    ['25', '24', '23', '22', '21', '20', 'local', '19', '18', '17'], labels($first));
check('more to come', $first['more']);
$second = account_timeline($bot, ['limit' => 10, 'before' => end($first['items'])['cursor']]);
check_same('the next page continues without gaps', ['16', '15', '14', '13', '12', '11', 'alice', '10', '9', '8'], labels($second));
$fromBoost = account_timeline($bot, ['limit' => 3, 'before' => 'b' . $local['id']]);
check_same('a boost works as a cursor', ['19', '18', '17'], labels($fromBoost));
$forward = account_timeline($bot, ['limit' => 3, 'after' => $first['items'][7]['cursor']]); // post 19
check_same('after: the items just newer, still newest first', ['21', '20', 'local'], labels($forward));
check('without replies, the reply is left out', !in_array('3', labels(account_timeline($bot, ['limit' => 40, 'replies' => false])), true));
check_same('an unknown cursor gives the first page', labels($first), labels(account_timeline($bot, ['limit' => 10, 'before' => 'b999'])));
check_same('counted with the posts', 27, account_timeline_count($bot));

mkdir($dir . '/templates');
foreach (glob(project_root() . '/templates/*.php') ?: [] as $tpl) {
    copy($tpl, $dir . '/templates/' . basename($tpl));
}

function render_page(string $dir, string $script, array $get, string $uri): string {
    $runner = '<?php define("BASE_PATH", ' . var_export($dir, true) . '); define("LIB_PATH", ' . var_export(project_root() . '/lib', true) . ');'
        . ' require LIB_PATH . "/db.php"; require LIB_PATH . "/helpers.php";'
        . ' $_GET = ' . var_export($get, true) . ';'
        . ' $_SERVER["REQUEST_URI"] = ' . var_export($uri, true) . ';'
        . ' require ' . var_export(project_root() . '/' . $script, true) . ';';
    $file = $dir . '/page_runner.php';
    file_put_contents($file, $runner);
    $out = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file));
    unlink($file);
    return (string) $out;
}

/** One card's HTML, by its article id. */
function card(string $html, string $id): string {
    $start = strpos($html, 'id="' . $id . '"');
    if ($start === false) return '';
    $card = substr($html, $start);
    return substr($card, 0, (int) strpos($card, '</article>'));
}

test_group('the profile shows boosts');
$profile = render_page($dir, 'public/actor.php', ['_route' => 'profile', 'username' => 'decoder'], '/@decoder');
$localCard = card($profile, 'boost-' . $local['id']);
check('a boost of a local post is a card of its own', str_contains($localCard, '<p>neighbour post</p>'), $localCard);
check('saying who boosted it, before the author', str_contains($localCard, 'Decoder Bot boosted</p>')
    && strpos($localCard, 'boosted</p>') < strpos($localCard, 'post-byline'));
check('the boost icon is decoration', str_contains($localCard, '<span class="post-stat-icon post-stat-icon--boost" aria-hidden="true"></span> Decoder Bot boosted'));
check('another bot\'s name links to its profile', str_contains($localCard, '<a href="https://bot.example/@other" class="post-byline">'));
check('and the card opens its post', str_contains($localCard, 'data-post-url="https://bot.example/@other/1"'));
check('the post counts the boost', str_contains($localCard, '1<span class="visually-hidden"> boost</span>'));
check('the bot\'s own posts still leave its name unlinked', str_contains(card($profile, 'post-' . (int) db_get("SELECT id FROM posts WHERE content_raw = 'post 25'")['id']), '<span class="post-byline">'));
check('in timeline order', strpos($profile, '<p>post 20</p>') < strpos($profile, '<p>neighbour post</p>')
    && strpos($profile, '<p>neighbour post</p>') < strpos($profile, '<p>post 19</p>'));
check_same('no article id twice', [], array_keys(array_filter(array_count_values(
    preg_match_all('#<article [^>]*id="([^"]+)"#', $profile, $ids) ? $ids[1] : []), fn($c) => $c > 1)));
preg_match('#href="([^"]*max_id=[^"]+)"[^>]*>Older posts#', $profile, $m);
parse_str((string) parse_url(html_entity_decode($m[1] ?? ''), PHP_URL_QUERY), $q);
$page2 = render_page($dir, 'public/actor.php', ['_route' => 'profile', 'username' => 'decoder'] + $q, '/@decoder');
check_same('the next page continues after the last item', ['7', '6', '5', '4', '2', '1'],
    preg_match_all('#<p>post (\d+)</p>#', $page2, $pm) ? $pm[1] : []);
$remoteCard = card($profile, 'boost-' . $boost['id']);
check('a remote boost is a card too', $remoteCard !== '', $profile);
check('with its text escaped and its language', str_contains($remoteCard, '<div class="post-content-body" lang="de"><p>Hello xworld</p>')
    && !str_contains($remoteCard, '<script'));
check('behind its content warning', (bool) preg_match('#<p class="cw-text">.*cw here.*</p>\s*<details class="cw-details">.*Hello xworld.*</details>#s', $remoteCard));
check('its author linking to their server', str_contains($remoteCard,
    '<a href="https://remote.example/@alice" rel="nofollow noopener noreferrer" class="post-byline"><span class="post-author">Alice</span> <span class="post-handle">@alice@remote.example</span></a>'));
check('not styled as a reply', !str_contains($remoteCard, 'post-card--reply') && str_contains($remoteCard, 'Decoder Bot boosted</p>'));

test_group('the outbox lists boosts as Announces');
function outbox_page(string $dir, array $get): array {
    $runner = '<?php define("BASE_PATH", ' . var_export($dir, true) . '); define("LIB_PATH", ' . var_export(project_root() . '/lib', true) . ');'
        . ' require LIB_PATH . "/db.php"; require LIB_PATH . "/helpers.php";'
        . ' $_GET = ' . var_export($get + ['username' => 'decoder'], true) . ';'
        . ' require ' . var_export(project_root() . '/public/outbox.php', true) . ';';
    $file = $dir . '/outbox_runner.php';
    file_put_contents($file, $runner);
    $out = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file));
    unlink($file);
    return json_decode((string) $out, true) ?? [];
}
check_same('totalItems counts boosts', 27, outbox_page($dir, [])['totalItems'] ?? null);
$out = outbox_page($dir, ['page' => 'true']);
$types = array_map(fn($i) => $i['type'] . ':' . (is_array($i['object']) ? basename($i['object']['id']) : $i['object']), $out['orderedItems'] ?? []);
check_same('the local boost in its place', ['Create:20', 'Announce:https://bot.example/users/other/statuses/1', 'Create:19'], array_slice($types, 5, 3));
$ann = $out['orderedItems'][6] ?? [];
check_same('as first sent', [$local['activity_id'], '2026-12-09T00:20:00Z'], [$ann['id'] ?? null, $ann['published'] ?? null]);
check('the remote boost too', in_array($aliceNote, array_column($out['orderedItems'] ?? [], 'object'), true));
parse_str((string) parse_url((string) ($out['next'] ?? ''), PHP_URL_QUERY), $nq);
$out2 = outbox_page($dir, $nq);
check_same('next continues with the older posts', ['7', '6', '5', '4', '3', '2', '1'],
    array_map(fn($i) => basename($i['object']['id'] ?? ''), $out2['orderedItems'] ?? []));
parse_str((string) parse_url((string) ($out2['prev'] ?? ''), PHP_URL_QUERY), $pq);
check_same('and prev walks forward to the first page again',
    array_column($out['orderedItems'] ?? [], 'id'), array_column(outbox_page($dir, $pq)['orderedItems'] ?? [], 'id'));

test_group('edits and deletion of a boosted remote post');
update_boosted_post('https://remote.example/users/mallory', ['id' => $aliceNote, 'content' => '<p>hijacked</p>'], null);
check_same('only the author can edit it', 'Hello xworld', db_get("SELECT content_text FROM sent_boosts WHERE id = ?", [$boost['id']])['content_text']);
update_boosted_post($alice, array_merge($note, ['updated' => '2026-12-09T09:00:00Z', 'content' => '<p>edited</p>']), $docs[$alice]);
check_same('the author\'s edit applies', ['edited', '2026-12-09 09:00:00'],
    array_values(db_get("SELECT content_text, updated_at FROM sent_boosts WHERE id = ?", [$boost['id']])));
forget_boosted_post($aliceNote, 'https://remote.example/users/mallory');
check('only the author can delete it', db_get("SELECT 1 FROM sent_boosts WHERE id = ?", [$boost['id']]) !== null);

test_group('undoing a boost');
db_run("DELETE FROM delivery_queue");
unboost_post($bot, $boost, $fetch);
$undos = queued('Undo');
check('sent to followers and the author', isset($undos['https://fan.example/inbox'], $undos['https://remote.example/inbox']));
$u = $undos['https://remote.example/inbox'] ?? [];
check_same('naming the Announce', ['Announce', $boost['activity_id'], $aliceNote],
    [$u['object']['type'] ?? null, $u['object']['id'] ?? null, $u['object']['object'] ?? null]);
check_same('the boost is gone', null, db_get("SELECT 1 FROM sent_boosts WHERE id = ?", [$boost['id']]));
unboost_post($bot, $local, $fetch);
check_same('a local post no longer counts it', 0, (int) db_get("SELECT COUNT(*) AS c FROM boosts WHERE post_id = ?", [$otherPostId])['c']);

test_group('a boosted post\'s deletion reaches the booster\'s followers');
$local = boost_post($bot, 'https://bot.example/@other/1', $fetch);
db_run("DELETE FROM delivery_queue");
delete_post($other, db_get("SELECT * FROM posts WHERE id = ?", [$otherPostId]));
check('Delete queued for the booster\'s followers', isset(queued('Delete')['https://fan.example/inbox']));
check('and the boost leaves the timeline', !in_array('local', labels(account_timeline($bot, ['limit' => 40])), true));

test_group('remote Delete of a boosted post');
$boost = boost_post($bot, $aliceNote, $fetch);
forget_boosted_post($aliceNote, $alice);
check_same('the author\'s Delete drops it', null, db_get("SELECT 1 FROM sent_boosts WHERE id = ?", [$boost['id']]));

test_finish();
