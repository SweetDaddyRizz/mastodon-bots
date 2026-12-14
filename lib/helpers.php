<?php
declare(strict_types=1);

function base_url(): string {
    $domain = db_setting('domain', 'example.com');
    $domain = rtrim($domain, '/');
    $scheme = in_array($domain, ['localhost', '127.0.0.1', '::1'], true)
           || str_starts_with($domain, 'localhost:')
        ? 'http'
        : 'https';
    return $scheme . '://' . $domain;
}

function actor_url(string $username): string {
    return base_url() . '/users/' . $username;
}

function profile_url(string $username): string {
    return base_url() . '/@' . $username;
}

function inbox_url(string $username): string {
    return actor_url($username) . '/inbox';
}

function outbox_url(string $username): string {
    return actor_url($username) . '/outbox';
}

function followers_url(string $username): string {
    return actor_url($username) . '/followers';
}

function following_url(string $username): string {
    return actor_url($username) . '/following';
}

function featured_tags_url(string $username): string {
    return actor_url($username) . '/featured_tags';
}

function generate_uuid(): string {
    $bytes    = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
}

function new_activity_id(string $username): string {
    return actor_url($username) . '/statuses/' . generate_uuid();
}

/**
 * Convert a database timestamp to a Unix timestamp.
 *
 * SQLite writes datetime('now') in UTC, but PHP's date.timezone is often set to
 * a local zone (and strtotime() applies it), which silently shifts every stored
 * time by the server's UTC offset. Values without an explicit zone are therefore
 * parsed as UTC; values that carry their own offset (ISO-8601 from remote
 * servers) are left to be parsed normally.
 */
function db_time_unix(?string $datetime): int {
    if ($datetime === null || trim($datetime) === '') {
        return time();
    }

    $value = trim($datetime);
    $hasZone = (bool) preg_match('/(Z|[+-]\d{2}:?\d{2})$/', $value);

    try {
        $dt = new DateTimeImmutable($value, $hasZone ? null : new DateTimeZone('UTC'));
        return $dt->getTimestamp();
    } catch (Exception) {
        $ts = strtotime($value);
        return $ts === false ? time() : $ts;
    }
}

function ap_timestamp(?string $datetime = null): string {
    $ts = $datetime !== null ? db_time_unix($datetime) : time();
    return gmdate('Y-m-d\TH:i:s\Z', $ts);
}

/**
 * The timezone used to render timestamps for humans. Defaults to PHP's
 * configured zone; override with the `display_timezone` setting.
 */
function display_timezone(): DateTimeZone {
    static $tz = null;
    if ($tz instanceof DateTimeZone) return $tz;

    $name = (string) db_setting('display_timezone', '');
    if ($name !== '') {
        try {
            return $tz = new DateTimeZone($name);
        } catch (Exception) {
            // Fall through to the server default.
        }
    }
    return $tz = new DateTimeZone(date_default_timezone_get());
}

/**
 * Format a UTC database timestamp for display in the configured local zone.
 */
function format_datetime(?string $datetime, string $format = 'M j, Y g:i A'): string {
    return (new DateTimeImmutable('@' . db_time_unix($datetime)))
        ->setTimezone(display_timezone())
        ->format($format);
}

function wants_activitypub(): bool {
    $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
    return (
        str_contains($accept, 'application/activity+json') ||
        str_contains($accept, 'application/ld+json')
    );
}

function json_response(array $data, int $code = 200, string $contentType = 'application/activity+json'): never {
    http_response_code($code);
    header('Content-Type: ' . $contentType . '; charset=utf-8');
    header('Access-Control-Allow-Origin: *');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

function error_response(int $code, string $message): never {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $message]);
    exit;
}

function request_body(): string {
    static $body = null;
    if ($body !== null) return $body;
    $raw = (string)file_get_contents('php://input', false, null, 0, 2 * 1024 * 1024 + 1);
    if (strlen($raw) > 2 * 1024 * 1024) {
        error_response(413, 'Payload too large');
    }
    $body = $raw;
    return $body;
}

function request_json(): array {
    $body    = request_body();
    $decoded = json_decode($body, true);
    return is_array($decoded) ? $decoded : [];
}

function sanitize_username(string $u): string {
    return preg_replace('/[^a-zA-Z0-9_-]/', '', $u) ?? '';
}

function visibility_to_addressees(string $visibility, string $username, array $mentionedUris = []): array {
    $public    = 'https://www.w3.org/ns/activitystreams#Public';
    $followers = followers_url($username);

    return match ($visibility) {
        'public'   => ['to' => [$public],     'cc' => array_merge([$followers], $mentionedUris)],
        'unlisted' => ['to' => [$followers],  'cc' => array_merge([$public],    $mentionedUris)],
        'private'  => ['to' => [$followers],  'cc' => $mentionedUris],
        'direct'   => ['to' => $mentionedUris,'cc' => []],
        default    => ['to' => [$public],     'cc' => [$followers]],
    };
}

/**
 * Start the session with hardened cookie attributes.
 *
 * Every entry point must go through this — a bare session_start() elsewhere
 * would create the cookie without HttpOnly/SameSite and win the race.
 */
function session_boot(): void {
    if (session_status() !== PHP_SESSION_NONE) {
        return;
    }

    // Reject session IDs we never issued, so a planted cookie can't fixate.
    ini_set('session.use_strict_mode', '1');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        // Only require HTTPS when the request itself is HTTPS, otherwise local
        // HTTP development can never log in.
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function csrf_token(): string {
    session_boot();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_verify(): void {
    session_boot();
    $token    = $_POST['csrf_token'] ?? '';
    $expected = $_SESSION['csrf_token'] ?? '';
    if (empty($token) || !hash_equals($expected, $token)) {
        http_response_code(403);
        echo 'Invalid CSRF token';
        exit;
    }
}

/**
 * bcrypt cost for every stored password. Pinned rather than left to PHP's
 * default (10 before PHP 8.4, 12 since), because the decoy hash in
 * verify_account_password() only hides missing accounts if real hashes cost
 * the same.
 */
const PASSWORD_COST = 12;

function hash_password(string $password): string {
    return password_hash($password, PASSWORD_BCRYPT, ['cost' => PASSWORD_COST]);
}

/**
 * Verify a password against an account row that may not exist.
 *
 * A missing account still costs a full bcrypt verification against a decoy
 * hash, so response timing does not reveal whether the username is valid.
 * A correct password stored at another cost is re-hashed at PASSWORD_COST.
 */
function verify_account_password(?array $account, string $password): bool {
    // Decoy hash — a real bcrypt digest of a random string at PASSWORD_COST,
    // so verification against it takes the same time as a genuine check.
    $decoy = '$2y$12$ucg57bprcP29O1qqAvXarOvvoCFFdmXpWJ2xmg6Vfmj.aRYiCcfj2';

    $hash = (is_array($account) && !empty($account['password_hash']))
        ? (string) $account['password_hash']
        : $decoy;

    // Always verify, decoy included: skipping it is the timing leak.
    $verified = password_verify($password, $hash);
    $ok = $account !== null && $verified;

    if ($ok && isset($account['id'])
        && password_needs_rehash($hash, PASSWORD_BCRYPT, ['cost' => PASSWORD_COST])) {
        db_run("UPDATE accounts SET password_hash = ? WHERE id = ?",
            [hash_password($password), (int) $account['id']]);
    }

    return $ok;
}

function redirect(string $url): never {
    header('Location: ' . $url);
    exit;
}

function h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function is_post(): bool {
    return $_SERVER['REQUEST_METHOD'] === 'POST';
}

function get_domain(): string {
    return db_setting('domain', 'example.com') ?? 'example.com';
}

function is_local(): bool {
    $host = $_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? '';
    $host = strtolower(explode(':', $host)[0]);
    return in_array($host, ['localhost', '127.0.0.1', '::1'], true);
}

/**
 * URL of a file under public/, versioned by its modification time. Scripts
 * and styles are cached for a week, so without it browsers keep running the
 * old copy after an update.
 */
function asset_url(string $path): string {
    $mtime = @filemtime(dirname(__DIR__) . '/' . ltrim($path, '/'));
    return site_url($path) . ($mtime ? '?v=' . $mtime : '');
}

function site_url(string $path = ''): string {
    if (is_local()) {
        // dirname() answers '\' for a root-level script on Windows.
        $base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');
        return $base . ($path !== '' ? '/' . ltrim($path, '/') : ($base !== '' ? '' : '/'));
    }
    $domain = db_setting('domain', '') ?: '';
    if ($domain === '' || $domain === 'example.com') {
        // Domain not configured yet — use relative URLs so setup page works
        return ($path !== '' ? '/' . ltrim($path, '/') : '/');
    }
    return base_url() . ($path !== '' ? '/' . ltrim($path, '/') : '');
}

function meta_description(string $text, int $limit = 155): string {
    $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('/\s+/', ' ', trim($text));
    if (mb_strlen($text) <= $limit) return $text;
    $cut = mb_substr($text, 0, $limit + 1);
    $pos = mb_strrpos(mb_substr($cut, 0, $limit), ' ');
    return rtrim(mb_substr($text, 0, $pos !== false ? $pos : $limit)) . '…';
}

/**
 * Absolute URL of an account's header image, or null when none is set.
 */
function account_header_url(array $account): ?string {
    return !empty($account['header_path'])
        ? base_url() . '/uploads/headers/' . $account['header_path']
        : null;
}

/**
 * Absolute URL of an account's avatar image, or null when none is set.
 */
function account_avatar_url(array $account): ?string {
    return !empty($account['avatar_path'])
        ? base_url() . '/uploads/avatars/' . $account['avatar_path']
        : null;
}

/**
 * Pick a random bot header image for the home page, falling back to a random
 * avatar so the front page still previews with an image when no bot has a header.
 */
function random_bot_image(): ?array {
    $row = db_get(
        "SELECT header_path, avatar_path, display_name, username FROM accounts
         WHERE header_path != '' AND noindex = 0 ORDER BY RANDOM() LIMIT 1"
    );
    if ($row) {
        return ['url' => account_header_url($row), 'alt' => ($row['display_name'] ?: $row['username']) . ' header'];
    }
    $row = db_get(
        "SELECT avatar_path, display_name, username FROM accounts
         WHERE avatar_path != '' AND noindex = 0 ORDER BY RANDOM() LIMIT 1"
    );
    if ($row) {
        return ['url' => account_avatar_url($row), 'alt' => ($row['display_name'] ?: $row['username']) . ' avatar'];
    }
    return null;
}

/**
 * Build Open Graph + Twitter Card meta tags.
 *
 * Recognised keys: type, title, description, url, image, image_alt, image_width,
 * image_height, video, video_type, published_time, username.
 * Returns an HTML fragment intended for $headTags.
 */
function social_meta_tags(array $o): string {
    $tags = [];
    $add  = function (string $property, ?string $content, string $attr = 'property') use (&$tags): void {
        // Scrapers treat a meta content attribute as a single line; collapse any
        // newlines that came from post bodies or bios.
        $content = $content !== null ? trim(preg_replace('/\s+/u', ' ', $content)) : '';
        if ($content === '') return;
        $tags[] = '<meta ' . $attr . '="' . h($property) . '" content="' . h($content) . '">';
    };

    $type  = $o['type'] ?? 'website';
    $title = $o['title'] ?? get_domain();
    $desc  = $o['description'] ?? '';
    $image = $o['image'] ?? null;

    $add('og:type', $type);
    $add('og:site_name', get_domain());
    $add('og:title', $title);
    $add('og:description', $desc);
    $add('og:url', $o['url'] ?? null);
    $add('og:locale', 'en_US');

    if ($image) {
        $add('og:image', $image);
        $add('og:image:alt', $o['image_alt'] ?? $title);
        if (!empty($o['image_width']))  $add('og:image:width', (string)$o['image_width']);
        if (!empty($o['image_height'])) $add('og:image:height', (string)$o['image_height']);
    }

    if (!empty($o['video'])) {
        $add('og:video', $o['video']);
        $add('og:video:type', $o['video_type'] ?? null);
    }

    if ($type === 'article' && !empty($o['published_time'])) {
        $add('article:published_time', $o['published_time']);
    }
    if ($type === 'profile' && !empty($o['username'])) {
        $add('profile:username', $o['username']);
    }

    $add('twitter:card', $image ? 'summary_large_image' : 'summary', 'name');
    $add('twitter:title', $title, 'name');
    $add('twitter:description', $desc, 'name');
    if ($image) {
        $add('twitter:image', $image, 'name');
        $add('twitter:image:alt', $o['image_alt'] ?? $title, 'name');
    }

    return implode("\n", $tags) . "\n";
}

function fire_webhook(string $event, array $payload): void {
    $url = db_setting('webhook_url', '');
    if (empty($url)) return;

    $payload['event']     = $event;
    $payload['timestamp'] = gmdate('Y-m-d\TH:i:s\Z');

    $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    require_once __DIR__ . '/url_guard.php';

    // The webhook target is admin-configured, so a private/internal receiver can
    // be legitimate — but it has to be opted into explicitly.
    $allowPrivate = db_setting('webhook_allow_private', '0') === '1';

    url_guard_request(
        $url,
        'POST',
        ['Content-Type: application/json'],
        (string) $json,
        5,
        $allowPrivate
    );
}
