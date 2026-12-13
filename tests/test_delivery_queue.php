<?php
declare(strict_types=1);

/**
 * The delivery queue drainer: how claimed rows are settled, which failures are
 * retried, the delay /health reports, and Accepts going through the queue.
 *
 * Runs against a real SQLite database in a scratch directory. Every inbox here
 * is non-public, so the SSRF guard refuses it before any connection is made —
 * which exercises the failure, backoff and bookkeeping paths without network.
 */

require_once __DIR__ . '/bootstrap.php';

scratch_app();
require_once project_root() . '/lib/deliver.php';

db(); // apply migrations
db_set_setting('domain', 'bot.example');

$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
openssl_pkey_export($key, $priv);
$pub = openssl_pkey_get_details($key)['key'];

db_run("INSERT INTO accounts (username, public_key, private_key) VALUES ('bot', ?, ?)", [$pub, $priv]);
$bot = get_account_by_id(db_last_id());

db_run("INSERT INTO accounts (username, public_key, private_key) VALUES ('broken', 'pub', 'not a key')");
$broken = get_account_by_id(db_last_id());

$body = json_encode(['type' => 'Create', 'id' => 'https://bot.example/act/1']);
queue_delivery('https://10.0.0.1/inbox', $body, $bot, 'Create');
queue_delivery('https://192.168.1.1/inbox', $body, $bot, 'Create');
queue_delivery('https://10.0.0.3/inbox', $body, $broken, 'Create');

// A row whose account has since been deleted.
db_run(
    "INSERT INTO delivery_queue (account_id, log_id, inbox, activity_type, body) VALUES (999, 0, 'https://10.0.0.4/inbox', 'Create', ?)",
    [$body]
);

test_group('one drain run settles every claimed row');
$stats = drain_delivery_queue();
check_same('all four claimed', 4, $stats['claimed']);
check_same('nothing delivered', 0, $stats['delivered']);
check_same('three failed', 3, $stats['failed']);
check_same('orphaned row expired', 1, $stats['expired']);

test_group('failed rows are rescheduled with backoff');
$rows = db_all("SELECT * FROM delivery_queue ORDER BY id");
check_same('failed rows stay queued, orphan removed', 3, count($rows));
check('attempts counted', array_sum(array_column($rows, 'attempts')) === 3);
check('claims released', array_filter(array_column($rows, 'claim_token')) === []);
$future = db_get("SELECT COUNT(*) AS n FROM delivery_queue WHERE next_attempt_at > datetime('now')");
check_same('next attempt is in the future', 3, (int) $future['n']);

test_group('outcomes are logged');
$logs = db_all("SELECT target_inbox, status, error FROM activities_log WHERE direction = 'out' ORDER BY id");
check_same('one log row per delivery', 3, count($logs));
check('all marked failed', array_unique(array_column($logs, 'status')) === ['failed']);
check('blocked inbox is explained', str_starts_with($logs[0]['error'], 'cURL error: blocked URL'));
check('unusable key is explained', str_contains($logs[2]['error'], 'Invalid private key'));
$health = db_get("SELECT COUNT(*) AS n FROM inbox_health");
check_same('inbox health tracks each failing inbox', 3, (int) $health['n']);

test_group('backoff is honoured');
$again = drain_delivery_queue();
check_same('nothing due on an immediate re-run', 0, $again['claimed']);

test_group('answers that can never succeed are not retried');
foreach ([400 => true, 404 => true, 410 => true, 422 => true, 401 => false, 403 => false,
          408 => false, 429 => false, 500 => false, 503 => false, 0 => false] as $status => $permanent) {
    check_same("{$status} " . ($permanent ? 'is permanent' : 'is retried'), $permanent, deliver_is_permanent_failure($status));
}
queue_delivery('https://10.0.0.9/inbox', $body, $bot, 'Create');
$gone = db_get("SELECT * FROM delivery_queue WHERE inbox = 'https://10.0.0.9/inbox'");
$s = ['claimed' => 0, 'delivered' => 0, 'failed' => 0, 'expired' => 0];
queue_settle_row($gone, false, $s, true);
check('a 410 Gone row is dropped, not rescheduled', db_get("SELECT 1 FROM delivery_queue WHERE id = ?", [(int) $gone['id']]) === null);
check_same('and counted as failed', 1, $s['failed']);

test_group('queue delay for /health');
db_run("DELETE FROM delivery_queue");
check_same('empty queue has no delay', 0, queue_delay_seconds());
queue_delivery('https://10.0.0.5/inbox', $body, $bot, 'Create');
db_run("UPDATE delivery_queue SET next_attempt_at = datetime('now', '+1 hour')");
check_same('a row waiting out its backoff is not delayed', 0, queue_delay_seconds());
db_run("UPDATE delivery_queue SET next_attempt_at = datetime('now', '-20 minutes')");
$delay = queue_delay_seconds();
check('a row due 20 minutes ago reports about 20 minutes', $delay >= 1195 && $delay <= 1210, (string) $delay);
check('which counts as stalled', $delay >= QUEUE_STALL_SECONDS);
db_run("UPDATE delivery_queue SET claimed_at = datetime('now', '-30 seconds')");
$delay = queue_delay_seconds();
check('a row claimed 30 seconds ago reports its claim age', $delay >= 29 && $delay <= 35, (string) $delay);

test_group('Accepts to new followers are queued, not sent inline');
db_run("DELETE FROM delivery_queue");
eval(extract_source('public/inbox.php', 'function handle_follow', 'function handle_accept_activity'));
$follower = [
    'id'        => 'https://10.0.0.6/users/fan',
    'inbox'     => 'https://10.0.0.6/users/fan/inbox',
    'endpoints' => ['sharedInbox' => 'https://10.0.0.6/inbox'],
];
$follow = ['id' => 'https://10.0.0.6/follows/1', 'type' => 'Follow', 'actor' => $follower['id'], 'object' => actor_url('bot')];
handle_follow($bot, $follower, $follow, json_encode($follow), $follower['id']);
$queued = db_all("SELECT * FROM delivery_queue");
check_same('one delivery queued', 1, count($queued));
check_same('to the shared inbox', 'https://10.0.0.6/inbox', $queued[0]['inbox'] ?? null);
check_same('it is the Accept', 'Accept', $queued[0]['activity_type'] ?? null);
check('naming the Follow', str_contains($queued[0]['body'] ?? '', 'https://10.0.0.6/follows/1'));
check('the follower is accepted', (bool) db_get("SELECT 1 FROM followers WHERE follower_uri = ? AND accepted = 1", [$follower['id']]));
check_same('nothing was attempted yet', 'pending',
    db_get("SELECT status FROM activities_log WHERE id = ?", [(int) $queued[0]['log_id']])['status'] ?? null);

test_finish();
