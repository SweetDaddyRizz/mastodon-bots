<?php
declare(strict_types=1);

/**
 * A bot replying to a post: the target resolved to its canonical id, its
 * author mentioned and sent the reply (and its edits and deletion), without
 * widening visibility or letting a remote document redirect the delivery.
 *
 * Remote documents come from a stub fetcher, so nothing touches the network.
 * Deliveries are read back from the delivery queue.
 */

require_once __DIR__ . '/bootstrap.php';

scratch_app();
load_lib('db.php', 'helpers.php', 'posting.php');

db(); // apply migrations
db_set_setting('domain', 'bot.example');

db_run("INSERT INTO accounts (username, public_key, private_key) VALUES ('decoder', 'pub', 'priv')");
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
$docs = [
    // Mastodon answers the web URL with the Note itself.
    'https://remote.example/@alice/9' => ['id' => $aliceNote, 'type' => 'Note', 'attributedTo' => $alice],
    $aliceNote => ['id' => $aliceNote, 'type' => 'Note', 'attributedTo' => $alice],
    $alice => ['id' => $alice, 'type' => 'Person', 'preferredUsername' => 'alice',
               'inbox' => $alice . '/inbox', 'endpoints' => ['sharedInbox' => 'https://remote.example/inbox']],
    // attributedTo as a list of objects, as some servers send it.
    'https://other.example/notes/1' => ['id' => 'https://other.example/notes/1',
               'attributedTo' => [['type' => 'Person', 'id' => 'https://other.example/u/bob']]],
    // Claims an id on another server, which does not confirm it.
    'https://evil.example/notes/1' => ['id' => 'https://victim.example/notes/1', 'attributedTo' => 'https://victim.example/users/v'],
    // Names an author on another server.
    'https://evil.example/notes/2' => ['id' => 'https://evil.example/notes/2', 'attributedTo' => 'https://victim.example/users/v'],
];
$fetched = [];
$fetch = function (string $uri) use ($docs, &$fetched): ?array {
    $fetched[] = $uri;
    return $docs[$uri] ?? null;
};

/** Queued deliveries of one activity type, as [inbox => decoded body]. */
function queued(string $type): array {
    $out = [];
    foreach (db_all("SELECT inbox, body FROM delivery_queue WHERE activity_type = ? ORDER BY id", [$type]) as $r) {
        $out[$r['inbox']] = json_decode($r['body'], true);
    }
    return $out;
}

test_group('resolve_reply_target');
check_same('web URL resolves to the canonical id and author', ['id' => $aliceNote, 'author' => $alice],
    resolve_reply_target('https://remote.example/@alice/9', $fetch));
check_same('author given as a list of objects', 'https://other.example/u/bob',
    resolve_reply_target('https://other.example/notes/1', $fetch)['author'] ?? null);
check_same('id on another server not confirmed by it', null, resolve_reply_target('https://evil.example/notes/1', $fetch));
check('that server was asked', in_array('https://victim.example/notes/1', $fetched, true));
check_same('author on another server refused', null, resolve_reply_target('https://evil.example/notes/2', $fetch));
check_same('unreachable target', null, resolve_reply_target('https://gone.example/notes/1', $fetch));
check_same('empty target', null, resolve_reply_target('', $fetch));

db_run(
    "INSERT INTO posts (account_id, activity_id, content_raw, content_html, visibility)
     VALUES (?, 'https://bot.example/users/other/statuses/1', 'hi', '<p>hi</p>', 'public')",
    [$other['id']]
);
check_same('local post by its web URL', ['id' => 'https://bot.example/users/other/statuses/1', 'author' => actor_url('other')],
    resolve_reply_target('https://bot.example/@other/1', $fetch));

test_group('a public reply reaches the author');
$reply = create_post($bot, ['content' => 'Nice one', 'visibility' => 'public', 'in_reply_to' => 'https://remote.example/@alice/9'], $fetch);
$post  = db_get("SELECT * FROM posts WHERE id = ?", [$reply['id']]);
check_same('stored target is the canonical id', $aliceNote, $post['in_reply_to_id']);
check_same('author mentioned as user@domain',
    [['actor_uri' => $alice, 'username' => 'alice@remote.example']],
    db_all("SELECT actor_uri, username FROM mentions WHERE post_id = ?", [$reply['id']]));
$creates = queued('Create');
check('delivered to the author\'s shared inbox', isset($creates['https://remote.example/inbox']));
check('and to followers as before', isset($creates['https://fan.example/inbox']));
$note = $creates['https://remote.example/inbox']['object'] ?? [];
check_same('inReplyTo', $aliceNote, $note['inReplyTo'] ?? null);
check_same('Mention tag', [['type' => 'Mention', 'href' => $alice, 'name' => '@alice@remote.example']], $note['tag'] ?? null);
check('author addressed in cc', in_array($alice, $note['cc'] ?? [], true));
check('still public', ($note['to'] ?? []) === [AP_PUBLIC]);

test_group('visibility is not widened');
db_run("DELETE FROM delivery_queue");
$private = create_post($bot, ['content' => 'Just for followers', 'visibility' => 'private', 'in_reply_to' => $aliceNote], $fetch);
$creates = queued('Create');
$note    = $creates['https://remote.example/inbox']['object'] ?? [];
check('followers-only reply still reaches the author', isset($creates['https://remote.example/inbox']));
check('but is not public', !in_array(AP_PUBLIC, array_merge($note['to'] ?? [], $note['cc'] ?? []), true));

test_group('a direct message goes only to the person it is for');
$aliceOnly = ['https://remote.example/inbox'];
db_run("DELETE FROM delivery_queue");
$dm    = create_post($bot, ['content' => 'Between us', 'visibility' => 'direct', 'in_reply_to' => $aliceNote], $fetch);
$dmRow = static fn(): array => db_get("SELECT * FROM posts WHERE id = ?", [$dm['id']]);
check_same('not to followers', $aliceOnly, array_keys(queued('Create')));
edit_post($bot, $dmRow(), 'Between us, edited', '', $fetch);
check_same('nor its edits', $aliceOnly, array_keys(queued('Update')));
delete_post($bot, $dmRow(), $fetch);
$deletes = queued('Delete');
check_same('nor its deletion', $aliceOnly, array_keys($deletes));
check_same('which is addressed to them alone', [[$alice], []], [$deletes[$aliceOnly[0]]['to'] ?? null, $deletes[$aliceOnly[0]]['cc'] ?? null]);
db_run("DELETE FROM delivery_queue");
create_post($bot, ['content' => 'Note to self', 'visibility' => 'direct'], $fetch);
check_same('one that mentions no one is sent nowhere', [], queued('Create'));
delete_post($bot, db_get("SELECT * FROM posts WHERE id = ?", [$private['id']]), $fetch);
$deletes = queued('Delete');
check_same('a followers-only deletion still reaches followers and the author',
    ['https://fan.example/inbox', 'https://remote.example/inbox'], array_keys($deletes));
check('but is not public', $deletes !== [] && !ap_is_public(reset($deletes)));

test_group('activities for all followers still reach them');
db_run("DELETE FROM delivery_queue");
deliver_to_followers(build_move($bot, 'https://new.example/users/b'), $bot);
check('a Move, which names no audience', isset(queued('Move')['https://fan.example/inbox']));
deliver_to_followers(build_actor_update($bot), $bot);
check('a profile update', isset(queued('Update')['https://fan.example/inbox']));
create_post($bot, ['content' => 'Quietly', 'visibility' => 'unlisted'], $fetch);
check('an unlisted post', isset(queued('Create')['https://fan.example/inbox']));

test_group('edits and deletion reach the author too');
db_run("DELETE FROM delivery_queue");
$row = db_get("SELECT * FROM posts WHERE id = ?", [$reply['id']]);
edit_post($bot, $row, 'Nice one, edited', '', $fetch);
check_same('author still mentioned after an edit', [$alice],
    array_column(db_all("SELECT actor_uri FROM mentions WHERE post_id = ?", [$reply['id']]), 'actor_uri'));
check('Update delivered to the author', isset(queued('Update')['https://remote.example/inbox']));
check_same('Delete goes to the author', ['https://remote.example/inbox'], post_mention_inboxes($reply['id'], $bot, $fetch));

test_group('when the target cannot be resolved');
db_run("DELETE FROM delivery_queue");
$lost = create_post($bot, ['content' => 'Hello?', 'visibility' => 'public', 'in_reply_to' => 'https://gone.example/notes/1'], $fetch);
check_same('stored as typed', 'https://gone.example/notes/1', db_get("SELECT in_reply_to_id FROM posts WHERE id = ?", [$lost['id']])['in_reply_to_id']);
check_same('no mention added', [], db_all("SELECT * FROM mentions WHERE post_id = ?", [$lost['id']]));
check_same('followers only', ['https://fan.example/inbox'], array_keys(queued('Create')));

test_group('replies on this server');
db_run("DELETE FROM delivery_queue");
$own = db_get("SELECT activity_id FROM posts WHERE id = ?", [$lost['id']])['activity_id'];
$self = create_post($bot, ['content' => 'Thread, part 2', 'visibility' => 'public', 'in_reply_to' => $own], $fetch);
check_same('replying to itself mentions no one', [], db_all("SELECT * FROM mentions WHERE post_id = ?", [$self['id']]));
$toOther = create_post($bot, ['content' => 'Hi neighbour', 'visibility' => 'public', 'in_reply_to' => 'https://bot.example/@other/1'], $fetch);
check_same('another local bot is mentioned by name', [['actor_uri' => actor_url('other'), 'username' => 'other']],
    db_all("SELECT actor_uri, username FROM mentions WHERE post_id = ?", [$toOther['id']]));
check('but not delivered over HTTP', !array_filter(array_keys(queued('Create')), fn($i) => str_starts_with($i, 'https://bot.example/')));

test_finish();
