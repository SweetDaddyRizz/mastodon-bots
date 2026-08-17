<?php
declare(strict_types=1);

require_once LIB_PATH . '/db.php';
require_once LIB_PATH . '/helpers.php';

function admin_session_start(): void {
    session_boot();
}

function admin_is_logged_in(): bool {
    admin_session_start();
    return !empty($_SESSION['admin_logged_in']);
}

function admin_require_auth(): void {
    if (!admin_is_logged_in()) {
        header('Location: ' . admin_url('login'));
        exit;
    }
}

// Throttling for admin login: after this many failures from one IP, refuse
// attempts until the window expires.
const ADMIN_LOGIN_MAX_ATTEMPTS = 10;
const ADMIN_LOGIN_LOCKOUT      = 900; // 15 minutes

function admin_login_client_key(): string {
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    return 'login_throttle_' . hash('sha256', $ip);
}

/**
 * Seconds remaining before this client may try again, or 0 when allowed.
 */
function admin_login_lockout_remaining(): int {
    $raw = db_setting(admin_login_client_key(), '');
    if (empty($raw)) return 0;

    [$count, $first] = array_pad(explode(':', $raw, 2), 2, '0');
    $count = (int) $count;
    $first = (int) $first;

    if ($count < ADMIN_LOGIN_MAX_ATTEMPTS) return 0;

    $elapsed = time() - $first;
    return $elapsed >= ADMIN_LOGIN_LOCKOUT ? 0 : (ADMIN_LOGIN_LOCKOUT - $elapsed);
}

function admin_login_record_failure(): void {
    $key = admin_login_client_key();
    $raw = db_setting($key, '');

    $count = 0;
    $first = time();
    if (!empty($raw)) {
        [$c, $f] = array_pad(explode(':', $raw, 2), 2, '0');
        // Start a fresh window once the old one has expired.
        if (time() - (int) $f < ADMIN_LOGIN_LOCKOUT) {
            $count = (int) $c;
            $first = (int) $f;
        }
    }

    db_set_setting($key, ($count + 1) . ':' . $first);
}

function admin_login_clear_failures(): void {
    db_run("DELETE FROM settings WHERE key = ?", [admin_login_client_key()]);
}

function admin_login(string $password): bool {
    if (admin_login_lockout_remaining() > 0) {
        return false;
    }

    $hash = db_setting('admin_password_hash', '');
    if (empty($hash)) {
        // No password set yet — first-time setup
        return false;
    }
    if (password_verify($password, $hash)) {
        admin_session_start();
        session_regenerate_id(true);
        $_SESSION['admin_logged_in'] = true;
        admin_login_clear_failures();
        return true;
    }
    admin_login_record_failure();
    return false;
}

function admin_logout(): void {
    admin_session_start();
    $_SESSION = [];
    // Expire the cookie too — session_destroy() alone leaves it usable.
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires'  => time() - 42000,
            'path'     => $params['path'] ?? '/',
            'domain'   => $params['domain'] ?? '',
            'secure'   => (bool) ($params['secure'] ?? false),
            'httponly' => (bool) ($params['httponly'] ?? true),
            'samesite' => $params['samesite'] ?? 'Lax',
        ]);
    }
    session_destroy();
}

function admin_needs_setup(): bool {
    $hash = db_setting('admin_password_hash', '');
    return empty($hash);
}

/**
 * Build an admin URL relative to the current script path.
 * Works in any subdirectory without needing base_url().
 * e.g. admin_url('bots') → /agent-dev/mastodon-bot/admin/bots
 *      admin_url('bots?created=1') → /agent-dev/mastodon-bot/admin/bots?created=1
 */

function admin_url(string $path = ''): string {
    return site_url('admin/' . ($path !== '' ? ltrim($path, '/') : ''));
}
