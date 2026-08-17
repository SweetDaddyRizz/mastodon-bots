<?php
declare(strict_types=1);

/**
 * Container bootstrap: apply migrations and write instance settings from the
 * environment. Run as the web user before Apache starts.
 *
 *   php docker/bootstrap.php
 *
 * Environment:
 *   DOMAIN_NAME       public hostname the instance federates under (required)
 *   DISPLAY_TIMEZONE  timezone for rendering timestamps in the admin UI
 *
 * Exits non-zero if the database cannot be prepared, so the container fails
 * loudly rather than serving a broken instance.
 */

define('BASE_PATH', dirname(__DIR__));
require_once BASE_PATH . '/lib/db.php';

function say(string $message): void
{
    fwrite(STDOUT, '[bootstrap] ' . $message . PHP_EOL);
}

function warn(string $message): void
{
    fwrite(STDERR, '[bootstrap] WARNING: ' . $message . PHP_EOL);
}

// --- database ---------------------------------------------------------------

// Opening the connection runs every pending migration, so this initialises a
// fresh database and upgrades an existing volume in place.
try {
    db();
    say('migrations applied');
} catch (Throwable $e) {
    fwrite(STDERR, '[bootstrap] ERROR: migrations failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

// --- domain -----------------------------------------------------------------

$domain = trim((string) getenv('DOMAIN_NAME'));

if ($domain !== '') {
    // Strip a scheme or trailing slash if one was supplied, since the setting is
    // a bare hostname and base_url() prepends the scheme itself.
    $domain = preg_replace('#^https?://#i', '', $domain) ?? $domain;
    $domain = rtrim($domain, '/');

    if (!preg_match('/^[a-zA-Z0-9]([a-zA-Z0-9.-]*[a-zA-Z0-9])?(:\d+)?$/', $domain)) {
        fwrite(STDERR, "[bootstrap] ERROR: DOMAIN_NAME is not a valid hostname: {$domain}" . PHP_EOL);
        exit(1);
    }

    $current = (string) db_setting('domain', '');
    if ($current !== '' && $current !== 'example.com' && $current !== $domain) {
        warn("domain changes from {$current} to {$domain}; actor URIs already "
            . 'published under the old host will no longer resolve');
    }

    db_set_setting('domain', $domain);
    say("domain set to {$domain}");
} else {
    warn('DOMAIN_NAME is unset — federation will not work until it is configured');
}

// --- display timezone -------------------------------------------------------

$timezone = trim((string) getenv('DISPLAY_TIMEZONE'));

if ($timezone !== '') {
    if (!in_array($timezone, timezone_identifiers_list(), true)) {
        warn("DISPLAY_TIMEZONE '{$timezone}' is not a known timezone; keeping UTC");
    } else {
        db_set_setting('display_timezone', $timezone);
        say("display timezone set to {$timezone}");
    }
}

// --- first-run hint ---------------------------------------------------------

if ((string) db_setting('admin_password_hash', '') === '') {
    say('first run: open /admin in a browser to set the admin password');
}

exit(0);
