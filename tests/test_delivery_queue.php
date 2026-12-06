<?php
declare(strict_types=1);

/**
 * The delivery queue drainer: how claimed rows are settled.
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

test_finish();
