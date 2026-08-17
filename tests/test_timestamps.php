<?php
declare(strict_types=1);

/**
 * Timestamp handling across the SQLite/PHP boundary.
 *
 * SQLite writes datetime('now') in UTC. PHP's date.timezone is frequently a
 * local zone, and strtotime() applies it — which silently shifted every
 * federated `published` value by the server's UTC offset, so freshly created
 * posts appeared hours old to remote servers.
 *
 * The test pins a non-UTC zone so a regression fails here rather than in
 * production.
 */

date_default_timezone_set('Europe/Bratislava'); // UTC+1/+2

require_once __DIR__ . '/bootstrap.php';

$GLOBALS['settings'] = [];
function db_setting(string $key, ?string $default = null): ?string {
    return $GLOBALS['settings'][$key] ?? $default;
}

load_lib('helpers.php');

$offset = (int) (new DateTimeZone(date_default_timezone_get()))
    ->getOffset(new DateTimeImmutable('now'));

test_group('environment reproduces the original bug conditions');
check('server zone is not UTC', $offset !== 0, 'offset ' . $offset . 's');

$now      = time();
$dbStored = gmdate('Y-m-d H:i:s', $now); // what SQLite writes

test_group('naive database timestamps are read as UTC');
check_same('db_time_unix matches the stored instant', $now, db_time_unix($dbStored));
check(
    'bare strtotime would have been wrong (regression guard)',
    strtotime($dbStored) !== $now,
    'strtotime happened to agree; the zone may no longer be offset'
);
check_same('offset error is exactly the zone offset', $offset, $now - strtotime($dbStored));

test_group('explicit zones are respected');
check_same('trailing Z', $now, db_time_unix(gmdate('Y-m-d\TH:i:s\Z', $now)));
check_same('numeric offset', $now, db_time_unix(date('Y-m-d\TH:i:sP', $now)));
check_same('offset without colon', $now, db_time_unix(gmdate('Y-m-d\TH:i:s', $now) . '+0000'));

test_group('degenerate input falls back to now');
foreach ([['null', null], ['empty string', ''], ['whitespace', '   '], ['garbage', 'not-a-date']] as [$label, $value]) {
    check("{$label} yields current time", abs(db_time_unix($value) - time()) <= 1);
}

test_group('ActivityPub published timestamps');
$published = ap_timestamp($dbStored);
check('formatted as UTC Zulu time', (bool) preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $published), $published);
check_same('round-trips to the same instant', $now, strtotime($published));
check('a just-created post is not backdated', abs(strtotime($published) - $now) <= 1,
    'skew ' . (strtotime($published) - $now) . 's');
check('no-argument form is current', abs(strtotime(ap_timestamp()) - time()) <= 1);

// The reported symptom: a brand-new post shown as hours old.
$ageMinutes = (int) round((time() - strtotime(ap_timestamp($dbStored))) / 60);
check_same('age of a new post is zero minutes', 0, $ageMinutes);

test_group('human-facing formatting uses the display zone');
check_same('renders local wall-clock time', date('M j, Y g:i A', $now), format_datetime($dbStored));
check_same('honours an explicit format', date('H:i', $now), format_datetime($dbStored, 'H:i'));
check('local render differs from UTC digits', format_datetime($dbStored, 'H:i') !== gmdate('H:i', $now));

test_group('display_timezone setting');
// display_timezone() memoises, so assert the setting is read in a fresh process.
$script = <<<'PHP'
<?php
date_default_timezone_set('Europe/Bratislava');
$GLOBALS['settings'] = ['display_timezone' => 'UTC'];
function db_setting(string $k, ?string $d = null): ?string { return $GLOBALS['settings'][$k] ?? $d; }
require %s;
$now = time();
echo format_datetime(gmdate('Y-m-d H:i:s', $now), 'H:i'), "|", gmdate('H:i', $now);
PHP;
$tmp = tempnam(sys_get_temp_dir(), 'tzsetting') . '.php';
file_put_contents($tmp, sprintf($script, var_export(project_root() . '/lib/helpers.php', true)));
$out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmp));
@unlink($tmp);
[$rendered, $expected] = array_pad(explode('|', trim($out), 2), 2, '');
check_same('override renders in UTC', $expected, $rendered);

$script2 = str_replace("'display_timezone' => 'UTC'", "'display_timezone' => 'Not/AZone'", $script);
$tmp2 = tempnam(sys_get_temp_dir(), 'tzbad') . '.php';
file_put_contents($tmp2, sprintf($script2, var_export(project_root() . '/lib/helpers.php', true)));
$out2 = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmp2) . ' 2>&1');
@unlink($tmp2);
check('invalid zone falls back without fatal error', !str_contains(strtolower($out2), 'fatal'), $out2);

test_finish();
