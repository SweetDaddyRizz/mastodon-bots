<?php
declare(strict_types=1);

/**
 * Admin and bot authentication: password verification must not leak whether an
 * account exists, and repeated admin login failures must lock out the client.
 */

require_once __DIR__ . '/bootstrap.php';

scratch_app();
require_once project_root() . '/lib/db.php';
require_once project_root() . '/lib/helpers.php';
require_once project_root() . '/admin/auth.php';

db();

/**
 * admin_login() starts a session and regenerates its id on success. Under CLI
 * those calls cannot succeed once results have been printed, and they warn.
 * Session handling is not what this file tests — the return value is — so the
 * diagnostics are suppressed here rather than by buffering all output, which
 * would stop results from streaming.
 */
function attempt_login(string $password): bool {
    return @admin_login($password);
}

test_group('account password verification');
$hash    = password_hash('correct-horse', PASSWORD_BCRYPT);
$account = ['id' => 1, 'password_hash' => $hash];

check('correct password accepted', verify_account_password($account, 'correct-horse') === true);
check('wrong password rejected', verify_account_password($account, 'nope') === false);
check('empty password rejected', verify_account_password($account, '') === false);
check('missing account rejected', verify_account_password(null, 'correct-horse') === false);
check('missing account with empty password rejected', verify_account_password(null, '') === false);
check('account row without a hash rejected', verify_account_password(['id' => 2], 'anything') === false);

test_group('no username-enumeration timing oracle');
$measure = static function (callable $fn): float {
    $iterations = 5;
    $start = hrtime(true);
    for ($i = 0; $i < $iterations; $i++) $fn();
    return (hrtime(true) - $start) / $iterations / 1e6; // ms per call
};
$known   = $measure(static fn() => verify_account_password($account, 'wrong-password'));
$unknown = $measure(static fn() => verify_account_password(null, 'wrong-password'));
$ratio   = $unknown > 0.0 ? $known / $unknown : INF;

check(
    'unknown account costs a full hash verification',
    $ratio > 0.5 && $ratio < 2.0,
    sprintf('known %.1fms vs unknown %.1fms (ratio %.2f)', $known, $unknown, $ratio)
);
check('decoy verification is not trivially fast', $unknown > 1.0, sprintf('%.2fms', $unknown));

test_group('admin login throttling');
db_set_setting('admin_password_hash', password_hash('admin-password', PASSWORD_BCRYPT));
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';

check('not locked out initially', admin_login_lockout_remaining() === 0);

for ($i = 0; $i < ADMIN_LOGIN_MAX_ATTEMPTS - 1; $i++) {
    attempt_login('wrong');
}
check('still permitted below the threshold', admin_login_lockout_remaining() === 0);

attempt_login('wrong'); // reaches the limit
check('locked out at the threshold', admin_login_lockout_remaining() > 0);
check('lockout is bounded by the window', admin_login_lockout_remaining() <= ADMIN_LOGIN_LOCKOUT);
check('correct password refused while locked out', attempt_login('admin-password') === false);

test_group('throttling is per client');
$_SERVER['REMOTE_ADDR'] = '198.51.100.4';
check('a different address is unaffected', admin_login_lockout_remaining() === 0);
check('a different address can authenticate', attempt_login('admin-password') === true);

test_group('a successful login clears the counter');
$_SERVER['REMOTE_ADDR'] = '192.0.2.77';
for ($i = 0; $i < 3; $i++) attempt_login('wrong');
check('partial failures do not lock out', admin_login_lockout_remaining() === 0);
check('correct password still works', attempt_login('admin-password') === true);
check('counter cleared after success', admin_login_lockout_remaining() === 0);
$stored = db_setting(admin_login_client_key(), '');
check('failure record removed', $stored === '' || $stored === null, var_export($stored, true));

test_group('an expired window resets');
$_SERVER['REMOTE_ADDR'] = '203.0.113.200';
for ($i = 0; $i < ADMIN_LOGIN_MAX_ATTEMPTS; $i++) attempt_login('wrong');
check('locked out after hitting the limit', admin_login_lockout_remaining() > 0);
// Backdate the window so it has expired.
db_set_setting(admin_login_client_key(), ADMIN_LOGIN_MAX_ATTEMPTS . ':' . (time() - ADMIN_LOGIN_LOCKOUT - 60));
check('lockout expires with the window', admin_login_lockout_remaining() === 0);
check('can authenticate again afterwards', attempt_login('admin-password') === true);

test_group('setup state');
db_run("DELETE FROM settings WHERE key = 'admin_password_hash'");
check('needs setup when no password is set', admin_needs_setup() === true);
check('login refused before setup', attempt_login('anything') === false);

test_finish();
