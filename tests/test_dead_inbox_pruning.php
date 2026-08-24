<?php
declare(strict_types=1);

/**
 * An inbox that never answers is eventually given up on: its followers are
 * dropped and its relay subscriptions are parked as dead.
 *
 * Runs against a real SQLite database in a scratch directory. Delivery itself is
 * not exercised — only the bookkeeping that decides when a server is dead.
 */

require_once __DIR__ . '/bootstrap.php';

scratch_app();
require_once project_root() . '/lib/db.php';
require_once project_root() . '/lib/inbox_health.php';

db(); // apply migrations

test_group('failure classification');
check('timeout / DNS / redirect loop counts', inbox_failure_counts(0));
check('400 counts', inbox_failure_counts(400));
check('404 counts', inbox_failure_counts(404));
check('410 counts', inbox_failure_counts(410));
check('500 counts', inbox_failure_counts(500));
check('503 counts', inbox_failure_counts(503));
check('401 does not count', !inbox_failure_counts(401));
check('403 does not count', !inbox_failure_counts(403));
check('429 does not count', !inbox_failure_counts(429));

test_group('a failing streak is recorded and reset by success');
$inbox = 'https://dead.example/inbox';

record_inbox_failure($inbox, 0, 'cURL error: Operation timed out after 15001 milliseconds');
record_inbox_failure($inbox, 500, 'HTTP 500: {"error":"Couldn\'t make request"}');
$row = db_get("SELECT * FROM inbox_health WHERE inbox_url = ?", [$inbox]);
check_same('two failures counted', 2, (int)($row['failure_count'] ?? 0));

record_inbox_failure($inbox, 429, 'HTTP 429: slow down');
$row = db_get("SELECT * FROM inbox_health WHERE inbox_url = ?", [$inbox]);
check_same('rate limiting does not extend the streak', 2, (int)($row['failure_count'] ?? 0));

record_inbox_success($inbox);
check(
    'a success ends the streak',
    db_get("SELECT * FROM inbox_health WHERE inbox_url = ?", [$inbox]) === null
);

test_group('pruning respects the grace period');
db_set_setting('dead_inbox_days', '7');
db_run(
    "INSERT INTO accounts (username, public_key, private_key) VALUES ('bot', 'pub', 'priv')"
);
$accountId = db_last_id();

// Two followers on the same shared inbox, plus one on a healthy inbox.
db_run(
    "INSERT INTO followers (account_id, follower_uri, follower_inbox, shared_inbox, accepted, follow_activity_id)
     VALUES (?, 'https://dead.example/users/a', 'https://dead.example/users/a/inbox', ?, 1, 'https://dead.example/a/follow')",
    [$accountId, $inbox]
);
db_run(
    "INSERT INTO followers (account_id, follower_uri, follower_inbox, shared_inbox, accepted, follow_activity_id)
     VALUES (?, 'https://dead.example/users/b', 'https://dead.example/users/b/inbox', ?, 1, 'https://dead.example/b/follow')",
    [$accountId, $inbox]
);
db_run(
    "INSERT INTO followers (account_id, follower_uri, follower_inbox, shared_inbox, accepted, follow_activity_id)
     VALUES (?, 'https://ok.example/users/c', 'https://ok.example/users/c/inbox', '', 1, 'https://ok.example/c/follow')",
    [$accountId]
);
db_run(
    "INSERT INTO relays (inbox_url, account_id, state, follow_activity_id)
     VALUES (?, ?, 'accepted', 'https://local.test/users/bot/follows/1')",
    [$inbox, $accountId]
);

// Six days of failure is not yet enough.
db_run(
    "INSERT INTO inbox_health (inbox_url, first_failure_at, last_failure_at, failure_count, last_error)
     VALUES (?, datetime('now', '-6 days'), datetime('now'), 40, 'HTTP 404: {\"error\":\"Not Found\"}')",
    [$inbox]
);
$stats = prune_dead_inboxes();
check_same('nothing retired before the grace period', 0, $stats['followers']);
check_same('relay untouched before the grace period', 0, $stats['relays']);

// Eight days is.
db_run(
    "UPDATE inbox_health SET first_failure_at = datetime('now', '-8 days') WHERE inbox_url = ?",
    [$inbox]
);
$stats = prune_dead_inboxes();
check_same('both followers on the dead inbox retired', 2, $stats['followers']);
check_same('relay subscription retired', 1, $stats['relays']);
check_same('one dead inbox handled', 1, $stats['inboxes']);

$removalLogs = db_all(
    "SELECT * FROM activities_log
      WHERE activity_type = 'PruneDeadInboxes' AND remote_actor <> ''
      ORDER BY id ASC"
);
check_same('one log row per removed follower', 2, count($removalLogs));
$firstRemoval = json_decode((string)($removalLogs[0]['activity_json'] ?? ''), true);
check_same('the removed follower is named', 'follower', $firstRemoval['removed'] ?? '');
check_same('with the inbox that failed', $inbox, $firstRemoval['inbox'] ?? '');
check_same('and the grace period it outlived', 7, $firstRemoval['grace_days'] ?? 0);
check(
    'and the error that condemned it',
    str_contains((string)($firstRemoval['last_error'] ?? ''), '404')
);
check_same(
    'the retired relay is logged too',
    1,
    count(db_all(
        "SELECT id FROM activities_log
          WHERE activity_type = 'PruneDeadInboxes' AND activity_json LIKE ?",
        ['%"removed":"relay"%']
    ))
);

$left = db_all("SELECT follower_uri FROM followers WHERE account_id = ?", [$accountId]);
check_same('the follower on the healthy inbox survives', 1, count($left));
check_same(
    'and it is the right one',
    'https://ok.example/users/c',
    (string)($left[0]['follower_uri'] ?? '')
);

$relay = db_get("SELECT state FROM relays WHERE inbox_url = ?", [$inbox]);
check_same('relay parked as dead, not deleted', 'dead', (string)($relay['state'] ?? ''));

check(
    'health row cleared once nothing points at the inbox',
    db_get("SELECT * FROM inbox_health WHERE inbox_url = ?", [$inbox]) === null
);

test_group('a success resets the whole grace period');
$reset = 'https://flaky.example/inbox';
db_run(
    "INSERT INTO inbox_health (inbox_url, first_failure_at, last_failure_at, failure_count, last_error)
     VALUES (?, datetime('now', '-6 days'), datetime('now'), 100, 'HTTP 500: ')",
    [$reset]
);
record_inbox_success($reset);
record_inbox_failure($reset, 500, 'HTTP 500: ');
$row = db_get("SELECT * FROM inbox_health WHERE inbox_url = ?", [$reset]);
check_same('the streak restarts at one failure', 1, (int)($row['failure_count'] ?? 0));
$age = db_get(
    "SELECT CAST(julianday('now') - julianday(first_failure_at) AS INTEGER) AS days
     FROM inbox_health WHERE inbox_url = ?",
    [$reset]
);
check_same('and the clock restarts from today', 0, (int)($age['days'] ?? -1));
db_run("DELETE FROM inbox_health WHERE inbox_url = ?", [$reset]);

test_group('an account-wide failure wave stands the prune down');
// 12 followers, each on its own inbox, all failing for well past the grace period.
for ($i = 0; $i < 12; $i++) {
    $waveInbox = "https://wave{$i}.example/inbox";
    db_run(
        "INSERT INTO followers (account_id, follower_uri, follower_inbox, shared_inbox, accepted, follow_activity_id)
         VALUES (?, ?, ?, '', 1, 'f')",
        [$accountId, "https://wave{$i}.example/users/x", $waveInbox]
    );
    db_run(
        "INSERT INTO inbox_health (inbox_url, first_failure_at, last_failure_at, failure_count, last_error)
         VALUES (?, datetime('now', '-30 days'), datetime('now'), 50, 'HTTP 400: ')",
        [$waveInbox]
    );
}
check('the wave is detected', inbox_failure_wave());
$stats = prune_dead_inboxes();
check('prune stood down', $stats['wave'] === true);
check_same('nothing retired during a wave', 0, $stats['followers']);
check_same(
    'every follower kept',
    13,
    (int)db_get("SELECT COUNT(*) AS c FROM followers WHERE account_id = ?", [$accountId])['c']
);

// Once most instances recover, the genuinely dead ones are pruned as normal.
for ($i = 0; $i < 11; $i++) {
    record_inbox_success("https://wave{$i}.example/inbox");
}
check('no wave once the others recover', !inbox_failure_wave());
$stats = prune_dead_inboxes();
check_same('the one still-dead inbox is pruned', 1, $stats['followers']);

test_group('pruning can be disabled');
db_set_setting('dead_inbox_days', '0');
db_run(
    "INSERT INTO followers (account_id, follower_uri, follower_inbox, shared_inbox, accepted, follow_activity_id)
     VALUES (?, 'https://dead2.example/users/d', 'https://dead2.example/inbox', '', 1, 'f')",
    [$accountId]
);
db_run(
    "INSERT INTO inbox_health (inbox_url, first_failure_at, last_failure_at, failure_count, last_error)
     VALUES ('https://dead2.example/inbox', datetime('now', '-90 days'), datetime('now'), 900, 'gone')"
);
$stats = prune_dead_inboxes();
check_same('nothing retired when the grace period is 0', 0, $stats['followers']);
check_same(
    'the follower is still there',
    1,
    count(db_all("SELECT id FROM followers WHERE follower_uri = 'https://dead2.example/users/d'"))
);

test_finish();
