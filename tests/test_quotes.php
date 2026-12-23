<?php
declare(strict_types=1);

/**
 * One bot quoting another bot here. Mastodon shows the quote only if the Note
 * names the quoted post by its id and links a QuoteAuthorization stamp whose
 * fields match both posts and the quoted author.
 */

require_once __DIR__ . '/bootstrap.php';

$dir = scratch_app();
load_lib('db.php', 'helpers.php', 'activity.php', 'posting.php');

db(); // apply migrations
db_set_setting('domain', 'bot.example');

db_run("INSERT INTO accounts (username, public_key, private_key) VALUES ('decoder', 'pub', 'priv')");
$decoder = get_account_by_id(db_last_id());
db_run("INSERT INTO accounts (username, public_key, private_key) VALUES ('weatherdot', 'pub', 'priv')");
$weatherdot = get_account_by_id(db_last_id());

$noFetch = static fn(string $uri): ?array => null;
$noteOf  = static fn(int $id): array => build_note(db_get("SELECT * FROM posts WHERE id = ?", [$id]), $weatherdot);

$alert = create_post($decoder, ['content' => 'Warning'], $noFetch);
$page  = 'https://bot.example/@decoder/' . basename($alert['activity_id']);
$quote = create_post($weatherdot, ['content' => 'The line is moving east', 'quote_url' => $page], $noFetch);

test_group('quoting a local post by its web page URL');
$note = $noteOf($quote['id']);
foreach (['quote', 'quoteUrl', '_misskey_quote'] as $key) {
    check_same("{$key} is the post's id", $alert['activity_id'], $note[$key] ?? null);
}
$stamp = $note['quoteAuthorization'] ?? '';
check('stamp is under the quoted post', str_starts_with($stamp, $alert['activity_id'] . '/quotes/'));
check_same('the same stamp every time', $stamp, $noteOf($quote['id'])['quoteAuthorization'] ?? null);

test_group('the stamp other servers fetch');
$file = $dir . '/stamp_runner.php';
file_put_contents($file, '<?php define("BASE_PATH", ' . var_export($dir, true) . '); define("LIB_PATH", ' . var_export(project_root() . '/lib', true) . ');'
    . ' require LIB_PATH . "/db.php"; require LIB_PATH . "/helpers.php";'
    . ' $_GET = ' . var_export(['username' => 'decoder', 'status_id' => basename($alert['activity_id']), 'quote_uuid' => basename($stamp)], true) . ';'
    . ' require ' . var_export(project_root() . '/public/quote_authorization.php', true) . ';');
$doc = json_decode((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file)), true) ?? [];
unlink($file);
check_same('id', $stamp, $doc['id'] ?? null);
check_same('type', 'QuoteAuthorization', $doc['type'] ?? null);
check_same('attributedTo is the quoted author', 'https://bot.example/users/decoder', $doc['attributedTo'] ?? null);
check_same('interactingObject is the quoting post', $quote['activity_id'], $doc['interactingObject'] ?? null);
check_same('interactionTarget is the quoted post', $alert['activity_id'], $doc['interactionTarget'] ?? null);

test_group('posts that get no stamp');
$note = $noteOf(create_post($weatherdot, ['content' => 'x', 'quote_url' => 'https://remote.example/notes/9'], $noFetch)['id']);
check_same('a remote quote keeps its URL', 'https://remote.example/notes/9', $note['quote'] ?? null);
check('and is not approved by us', !isset($note['quoteAuthorization']));
$private = create_post($decoder, ['content' => 'followers only', 'visibility' => 'private'], $noFetch);
$note = $noteOf(create_post($weatherdot, ['content' => 'x', 'quote_url' => $private['activity_id']], $noFetch)['id']);
check('a followers-only post is not approved', !isset($note['quoteAuthorization']));
check('a post without a quote has no quote fields', !array_intersect(['quote', 'quoteAuthorization'], array_keys($noteOf($alert['id']))));

// ---- Quoting a post on another server ----

db_run(
    "INSERT INTO followers (account_id, follower_uri, follower_inbox, accepted)
     VALUES (?, 'https://fan.example/users/f', 'https://fan.example/inbox', 1)",
    [$weatherdot['id']]
);
$alice     = 'https://remote.example/users/alice';
$aliceNote = $alice . '/statuses/9';
$aliceIn   = 'https://remote.example/inbox';
$docs = [
    'https://remote.example/@alice/9' => ['id' => $aliceNote, 'type' => 'Note', 'attributedTo' => $alice],
    $alice => ['id' => $alice, 'type' => 'Person', 'inbox' => $alice . '/inbox', 'endpoints' => ['sharedInbox' => $aliceIn]],
];
$fetch = static fn(string $uri): ?array => $docs[$uri] ?? null;

/** Empty the delivery queue, returning its activities of one type as [inbox => body]. */
function take_queued(string $type): array {
    $out = [];
    foreach (db_all("SELECT inbox, body FROM delivery_queue WHERE activity_type = ? ORDER BY id", [$type]) as $r) {
        $out[$r['inbox']] = json_decode($r['body'], true);
    }
    db_run("DELETE FROM delivery_queue");
    return $out;
}
$answer = static fn(array $activity, string $from): bool => handle_quote_answer($activity, $from, (string)json_encode($activity));
$row    = static fn(int $id): ?array => db_get("SELECT * FROM sent_quotes WHERE post_id = ?", [$id]);
$ask    = static function (string $visibility = 'public') use ($weatherdot, $fetch): array {
    return create_post($weatherdot, ['content' => 'Look', 'visibility' => $visibility, 'quote_url' => 'https://remote.example/@alice/9'], $fetch);
};

test_group('the author is asked');
db_run("DELETE FROM delivery_queue");
$q        = $ask();
$creates  = db_all("SELECT body FROM delivery_queue WHERE activity_type = 'Create' AND inbox = 'https://fan.example/inbox'");
$requests = take_queued('QuoteRequest');
check_same('one request, to the author\'s server', [$aliceIn], array_keys($requests));
$request = $requests[$aliceIn] ?? [];
check_same('object is the quoted post\'s id', $aliceNote, $request['object'] ?? null);
check_same('instrument is the quoting post', $q['activity_id'], $request['instrument']['id'] ?? null);
check_same('which names the same quoted post', $aliceNote, $request['instrument']['quote'] ?? null);
check_same('addressed to the author', [$alice], $request['to'] ?? null);
$created = json_decode($creates[0]['body'] ?? '', true)['object'] ?? [];
check_same('followers get the canonical id', $aliceNote, $created['quote'] ?? null);
check('and no approval yet', $created !== [] && !isset($created['quoteAuthorization']));

test_group('only the quoted author can approve, with their own stamp');
$stamp  = $alice . '/quote_authorizations/1';
$accept = ['type' => 'Accept', 'id' => $alice . '#accepts/quote_requests/1', 'object' => $request, 'result' => $stamp];
$answer($accept, 'https://remote.example/users/mallory');
check_same('someone else', 'pending', $row($q['id'])['state']);
$answer(['result' => 'https://evil.example/stamp'] + $accept, $alice);
check_same('a stamp on another server', 'pending', $row($q['id'])['state']);
$answer(array_diff_key($accept, ['result' => 1]), $alice);
check_same('no stamp', 'pending', $row($q['id'])['state']);
check('an Accept of a follow is left alone', !$answer(['type' => 'Accept', 'object' => 'https://bot.example/users/weatherdot/follows/1'], $alice));
check_same('nothing was sent', [], take_queued('Update'));

test_group('approval reaches everyone who got the post');
check('handled', $answer($accept, $alice));
$updates = take_queued('Update');
check_same('followers and the author', ['https://fan.example/inbox', $aliceIn], array_keys($updates));
$object = $updates['https://fan.example/inbox']['object'] ?? [];
check_same('with the stamp', $stamp, $object['quoteAuthorization'] ?? null);
check('not marked as edited', $object !== [] && !isset($object['updated']));
$answer($accept, $alice);
check_same('a repeated Accept sends nothing', [], take_queued('Update'));
edit_post($weatherdot, db_get("SELECT * FROM posts WHERE id = ?", [$q['id']]), 'Look, edited', '', $fetch);
check_same('an edit does not ask again', 0, (int)db_get("SELECT COUNT(*) AS n FROM delivery_queue WHERE activity_type = 'QuoteRequest'")['n']);
check_same('and keeps the stamp', $stamp, take_queued('Update')[$aliceIn]['object']['quoteAuthorization'] ?? null);

test_group('withdrawing approval');
$delete = ['type' => 'Delete', 'object' => ['id' => $stamp, 'type' => 'QuoteAuthorization']];
$answer($delete, 'https://remote.example/users/mallory');
check_same('not by someone else', 'accepted', $row($q['id'])['state']);
$answer($delete, $alice);
$object = take_queued('Update')['https://fan.example/inbox']['object'] ?? [];
check('followers get the post without the stamp', $object !== [] && !isset($object['quoteAuthorization']));

test_group('refusal, and asking again');
$q2 = $ask();
$first = take_queued('QuoteRequest')[$aliceIn]['id'] ?? '';
edit_post($weatherdot, db_get("SELECT * FROM posts WHERE id = ?", [$q2['id']]), 'Look', '', $fetch);
check_same('saving an unanswered quote repeats the same request', $first, take_queued('QuoteRequest')[$aliceIn]['id'] ?? null);
$answer(['type' => 'Reject', 'object' => $first], $alice);
check_same('refused', 'rejected', $row($q2['id'])['state']);
check_same('no Update for a refusal', [], take_queued('Update'));
edit_post($weatherdot, db_get("SELECT * FROM posts WHERE id = ?", [$q2['id']]), 'Look', '', $fetch);
check_same('a refused quote is not asked again', [], take_queued('QuoteRequest'));
db_run("DELETE FROM sent_quotes WHERE post_id = ?", [$q2['id']]);
edit_post($weatherdot, db_get("SELECT * FROM posts WHERE id = ?", [$q2['id']]), 'Look', '', $fetch);
check_same('saving a quote from before requests existed asks', [$aliceIn], array_keys(take_queued('QuoteRequest')));
delete_post($weatherdot, db_get("SELECT * FROM posts WHERE id = ?", [$q2['id']]), $fetch);
check('its deletion reaches the author', isset(take_queued('Delete')[$aliceIn]));

test_group('visibility is not widened');
$q3 = $ask('private');
check_same('a followers-only quote is not sent to the author', ['https://fan.example/inbox'],
    array_column(db_all("SELECT DISTINCT inbox FROM delivery_queue"), 'inbox'));
db_run("DELETE FROM delivery_queue");
edit_post($weatherdot, db_get("SELECT * FROM posts WHERE id = ?", [$q3['id']]), 'Still private', '', $fetch);
$updates = take_queued('Update');
check_same('nor its edits', ['https://fan.example/inbox'], array_keys($updates));
$update = $updates['https://fan.example/inbox'] ?? [];
check('whose activity is not public either', $update !== [] && !ap_is_public($update) && !ap_is_public($update['object']));

test_group('old and failed quotes are repaired without saving them');
db_run("DELETE FROM quote_repairs");
$repairs = static fn(): array => array_column(db_all("SELECT post_id FROM quote_repairs ORDER BY post_id"), 'post_id');
$due     = static fn() => db_run("UPDATE quote_repairs SET next_attempt_at = datetime('now')");
$oldLocal  = create_post($weatherdot, ['content' => 'old', 'quote_url' => $page], $fetch)['id'];
$oldRemote = $ask()['id'];
$oldDm     = $ask('direct')['id'];
check_same('a quote that worked needs no repair', [], $repairs());
db_run("DELETE FROM sent_quotes WHERE post_id = ?", [$oldRemote]);
db_run("UPDATE posts SET quote_url = '' WHERE id NOT IN (?, ?, ?)", [$oldLocal, $oldRemote, $oldDm]);
db_run("DELETE FROM delivery_queue");
db()->exec(file_get_contents(project_root() . '/migrations/0020_quote_repairs.sql'));
check_same('the upgrade lists old quotes, but not DMs', [$oldLocal, $oldRemote], $repairs());
check_same('both tried', 2, repair_quotes($fetch));
$asked = db_all("SELECT inbox FROM delivery_queue WHERE activity_type = 'QuoteRequest'");
check_same('the remote author is asked', [$aliceIn], array_column($asked, 'inbox'));
$object = take_queued('Update')['https://fan.example/inbox']['object'] ?? [];
check('the local quote goes out with its stamp, not as an edit', isset($object['quoteAuthorization']) && !isset($object['updated']));
check_same('nothing left to repair', [], $repairs());
check_same('and nothing sent twice', [0, []], [repair_quotes($fetch), take_queued('Update')]);

$down = create_post($weatherdot, ['content' => 'x', 'quote_url' => 'https://remote.example/@alice/9'], $noFetch)['id'];
check_same('a failed lookup is listed', [$down], $repairs());
check_same('but not retried at once', 0, repair_quotes($noFetch));
$due();
repair_quotes($noFetch);
check_same('still down: kept for later', [[$down], 0], [$repairs(), repair_quotes($noFetch)]);
$due();
db_run("DELETE FROM delivery_queue");
repair_quotes($fetch);
check_same('back up: the author is asked', [[], [$aliceIn]], [$repairs(), array_keys(take_queued('QuoteRequest'))]);
create_post($weatherdot, ['content' => 'x', 'quote_url' => 'https://gone.example/1'], $noFetch);
for ($i = 0; $i < 6; $i++) { $due(); repair_quotes($noFetch); }
check_same('given up on in the end', [], $repairs());
// An author whose post was found but whose inbox was not.
$noInbox = static fn(string $uri): ?array => $uri === $alice ? null : $fetch($uri);
$half = create_post($weatherdot, ['content' => 'x', 'quote_url' => 'https://remote.example/@alice/9'], $noInbox)['id'];
check_same('a missing inbox is listed too', [$half], $repairs());
$due();
db_run("DELETE FROM delivery_queue");
repair_quotes($fetch);
check_same('and found later', [$aliceIn], array_keys(take_queued('QuoteRequest')));
foreach (['bin/queue.php', 'public/cron.php'] as $runner) {
    check("{$runner} repairs before it drains", (bool)preg_match('/repair_quotes\(\);\s+\$stats = drain_delivery_queue\(\)/', (string)file_get_contents(project_root() . '/' . $runner)));
}

test_group('both inboxes handle the answer');
foreach (['public/inbox.php' => ['username' => 'weatherdot'], 'public/shared_inbox.php' => []] as $script => $get) {
    $q4  = $ask();
    $id  = take_queued('QuoteRequest')[$aliceIn]['id'] ?? '';
    // No "to", as Mastodon sends it. The real script, given a verified sender.
    $act = ['type' => 'Accept', 'id' => $id . '#accept', 'actor' => $alice, 'object' => ['id' => $id, 'type' => 'QuoteRequest'], 'result' => $stamp . $q4['id']];
    $src = str_replace(
        ['http_sig_verify($headers, $method, $path, $body)', 'request_json()', 'request_body()'],
        [var_export(['id' => $alice], true), var_export($act, true), var_export(json_encode($act), true)],
        (string)file_get_contents(project_root() . '/' . $script)
    );
    file_put_contents($dir . '/inbox_script.php', $src);
    file_put_contents($file, '<?php define("BASE_PATH", ' . var_export($dir, true) . '); define("LIB_PATH", ' . var_export(project_root() . '/lib', true) . ');'
        . ' require LIB_PATH . "/db.php"; require LIB_PATH . "/helpers.php";'
        . ' $_SERVER["REQUEST_METHOD"] = "POST"; $_GET = ' . var_export($get, true) . '; require ' . var_export($dir . '/inbox_script.php', true) . ';');
    $out = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file));
    check_same("{$script} answers", '{"status":"accepted"}', $out);
    check_same("{$script} records the approval", $stamp . $q4['id'], $row($q4['id'])['stamp_url']);
    db_run("DELETE FROM delivery_queue");
}
unlink($file);
unlink($dir . '/inbox_script.php');

test_finish();
