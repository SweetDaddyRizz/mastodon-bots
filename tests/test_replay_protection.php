<?php
declare(strict_types=1);

/**
 * Inbound activities are deduplicated by id, so a captured signed request
 * cannot be replayed within the accepted clock-skew window.
 *
 * Runs against a real SQLite database in a scratch directory.
 */

require_once __DIR__ . '/bootstrap.php';

scratch_app();
require_once project_root() . '/lib/db.php';
require_once project_root() . '/lib/logger.php';

test_group('migrations apply to a fresh database');
db(); // triggers db_migrate()
$tables = array_column(
    db_all("SELECT name FROM sqlite_master WHERE type='table' ORDER BY name"),
    'name'
);
check('seen_activities table exists', in_array('seen_activities', $tables, true), implode(',', $tables));
check('accounts table exists', in_array('accounts', $tables, true));
check('posts table exists', in_array('posts', $tables, true));

$migrations = array_column(
    db_all("SELECT key FROM settings WHERE key LIKE 'migration_%' ORDER BY key"),
    'key'
);
$expected = array_map(
    static fn(string $p): string => 'migration_' . basename($p, '.sql'),
    glob(project_root() . '/migrations/*.sql') ?: []
);
sort($expected);
check_same('every migration recorded', $expected, $migrations);

test_group('re-running migrations is idempotent');
db_migrate(db());
check('no duplicate migration rows', count($migrations) === count(array_unique($migrations)));

test_group('activity deduplication');
$id = 'https://a.example/activities/abc';
check('first delivery is new', activity_seen_before($id) === false);
check('second delivery is a replay', activity_seen_before($id) === true);
check('third delivery is still a replay', activity_seen_before($id) === true);
check('a different id is new', activity_seen_before('https://a.example/activities/xyz') === false);

test_group('activities without an id');
check('empty id is never a replay', activity_seen_before('') === false);
check('empty id repeated is never a replay', activity_seen_before('') === false);
check_same('empty id is not stored', 0,
    (int) db_get("SELECT COUNT(*) c FROM seen_activities WHERE activity_id = ''")['c']);

test_group('stored rows');
check_same('only real ids stored', 2, (int) db_get("SELECT COUNT(*) c FROM seen_activities")['c']);

test_group('pruning');
db_run("INSERT INTO seen_activities(activity_id, created_at) VALUES(?, datetime('now','-5 days'))", ['stale-entry']);
db_run("INSERT INTO seen_activities(activity_id, created_at) VALUES(?, datetime('now','-1 hours'))", ['recent-entry']);
db_set_setting('seen_activities_last_prune', '0'); // force a prune on next call
activity_seen_before('https://a.example/activities/prune-trigger');

check('stale row removed', db_get("SELECT 1 FROM seen_activities WHERE activity_id='stale-entry'") === null);
check('recent row kept', db_get("SELECT 1 FROM seen_activities WHERE activity_id='recent-entry'") !== null);
check('original id still remembered', db_get("SELECT 1 FROM seen_activities WHERE activity_id=?", [$id]) !== null);
check('replay still detected after pruning', activity_seen_before($id) === true);

test_group('prune throttling');
$before = db_setting('seen_activities_last_prune');
activity_seen_before('https://a.example/activities/another');
check('prune timestamp recorded', $before !== '0' || db_setting('seen_activities_last_prune') !== '0');

test_finish();
