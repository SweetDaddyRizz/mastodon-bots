<?php
declare(strict_types=1);

require_once __DIR__ . '/crypto.php';
require_once __DIR__ . '/url_guard.php';

// Incoming signatures must cover these headers, or the signature proves nothing
// about the request target or the body.
const HTTP_SIG_REQUIRED_HEADERS = ['(request-target)', 'host', 'date'];

// Maximum accepted clock skew for the Date header. One hour is tight enough to
// bound replay while tolerating the clock drift seen across real instances;
// replay within the window is caught by the seen-activity cache (see logger.php).
const HTTP_SIG_MAX_SKEW = 3600;

/**
 * Sign an outgoing HTTP POST request with HTTP Signatures (rsa-sha256).
 * Returns an array of headers to include in the cURL request.
 */
function http_sig_sign(string $targetUrl, string $body, array $account): array
{
    $parsed = parse_url($targetUrl);
    $host = $parsed['host'];
    $path = ($parsed['path'] ?? '/');
    if (!empty($parsed['query'])) {
        $path .= '?' . $parsed['query'];
    }

    $date = gmdate('D, d M Y H:i:s \G\M\T');
    $digest = 'SHA-256=' . base64_encode(hash('sha256', $body, true));
    $keyId = public_key_id($account['username']);

    $signingString = implode("\n", [
        "(request-target): post {$path}",
        "host: {$host}",
        "date: {$date}",
        "digest: {$digest}",
        "content-type: application/activity+json",
    ]);

    $privateKey = openssl_pkey_get_private($account['private_key']);
    if ($privateKey === false) {
        throw new RuntimeException('Invalid private key for account: ' . $account['username']);
    }

    openssl_sign($signingString, $rawSig, $privateKey, OPENSSL_ALGO_SHA256);
    $signature = base64_encode($rawSig);

    $sigHeader = 'keyId="' . $keyId . '",'
        . 'algorithm="rsa-sha256",'
        . 'headers="(request-target) host date digest content-type",'
        . 'signature="' . $signature . '"';

    return [
        'Date' => $date,
        'Digest' => $digest,
        'Signature' => $sigHeader,
        'Content-Type' => 'application/activity+json',
        'Host' => $host,
    ];
}

/**
 * Sign an outgoing HTTP GET request (authorized fetch).
 * Returns an array of headers to include in the cURL request.
 */
function http_sig_sign_get(string $targetUrl, array $account): array
{
    $parsed = parse_url($targetUrl);
    $host = $parsed['host'];
    $path = ($parsed['path'] ?? '/');
    if (!empty($parsed['query'])) {
        $path .= '?' . $parsed['query'];
    }

    $date = gmdate('D, d M Y H:i:s \G\M\T');
    $keyId = public_key_id($account['username']);

    $signingString = implode("\n", [
        "(request-target): get {$path}",
        "host: {$host}",
        "date: {$date}",
    ]);

    $privateKey = openssl_pkey_get_private($account['private_key']);
    if ($privateKey === false) {
        throw new RuntimeException('Invalid private key for account: ' . $account['username']);
    }

    openssl_sign($signingString, $rawSig, $privateKey, OPENSSL_ALGO_SHA256);
    $signature = base64_encode($rawSig);

    $sigHeader = 'keyId="' . $keyId . '",'
        . 'algorithm="rsa-sha256",'
        . 'headers="(request-target) host date",'
        . 'signature="' . $signature . '"';

    return [
        'Date' => $date,
        'Signature' => $sigHeader,
        'Host' => $host,
    ];
}

/**
 * Verify an incoming HTTP Signature on a POST request.
 * Returns the remote actor array on success, null on failure.
 *
 * $actorFetcher exists so tests can supply key documents without network
 * access; production callers omit it and get fetch_remote_actor().
 */
function http_sig_verify(
    array $requestHeaders,
    string $method,
    string $requestPath,
    string $body,
    ?callable $actorFetcher = null
): ?array {
    $headers = [];
    foreach ($requestHeaders as $k => $v) {
        $headers[strtolower($k)] = $v;
    }

    $sigHeader = $headers['signature'] ?? '';
    if (empty($sigHeader))
        return null;

    $isPost = strtoupper($method) === 'POST';

    // Date is mandatory — without it there is no replay bound at all.
    $dateStr = $headers['date'] ?? '';
    if (empty($dateStr))
        return null;
    $ts = strtotime($dateStr);
    if ($ts === false || abs(time() - $ts) > HTTP_SIG_MAX_SKEW) {
        return null;
    }

    // Enforce Digest on POST
    if ($isPost && !isset($headers['digest'])) {
        return null;
    }

    // Parse Signature header
    $params = [];
    foreach (explode(',', $sigHeader) as $part) {
        if (preg_match('/^\s*(\w+)="(.*)"\s*$/', trim($part), $m)) {
            $params[$m[1]] = $m[2];
        }
    }

    $keyId = $params['keyId'] ?? '';
    $signature = $params['signature'] ?? '';

    // The covered-header list is attacker-supplied, so there is no safe default:
    // require it explicitly and check it covers everything that matters.
    $sigHeaders = strtolower(trim($params['headers'] ?? ''));
    if ($keyId === '' || $signature === '' || $sigHeaders === '')
        return null;

    $covered  = preg_split('/\s+/', $sigHeaders) ?: [];
    $required = HTTP_SIG_REQUIRED_HEADERS;
    if ($isPost) {
        // Binds the verified signature to the request body.
        $required[] = 'digest';
    }
    foreach ($required as $needed) {
        if (!in_array($needed, $covered, true)) {
            return null;
        }
    }

    // Verify Digest against the actual body
    if (isset($headers['digest'])) {
        if (!http_sig_digest_matches((string) $headers['digest'], $body)) {
            return null;
        }
    }

    // Fetch the key document (SSRF-guarded) and bind it to the actor it claims.
    $actor = ($actorFetcher ?? 'fetch_remote_actor')($keyId);
    if (!is_array($actor))
        return null;
    if ($actor === null)
        return null;

    if (!http_sig_key_belongs_to_actor($actor, $keyId))
        return null;

    $publicKeyPem = $actor['publicKey']['publicKeyPem'] ?? '';
    if (empty($publicKeyPem))
        return null;

    // Rebuild signing string
    $signingParts = [];
    foreach ($covered as $hName) {
        if ($hName === '(request-target)') {
            $signingParts[] = "(request-target): " . strtolower($method) . " {$requestPath}";
        } else {
            $signingParts[] = $hName . ': ' . ($headers[$hName] ?? '');
        }
    }
    $signingString = implode("\n", $signingParts);

    $pubKey = openssl_pkey_get_public($publicKeyPem);
    if ($pubKey === false)
        return null;

    $result = openssl_verify(
        $signingString,
        base64_decode($signature),
        $pubKey,
        OPENSSL_ALGO_SHA256
    );

    return ($result === 1) ? $actor : null;
}

/**
 * Compare a Digest header against the request body.
 * The algorithm token is case-insensitive; the base64 payload is not.
 */
function http_sig_digest_matches(string $digestHeader, string $body): bool
{
    // A peer may send multiple comma-separated digests; accept if a SHA-256 one matches.
    foreach (explode(',', $digestHeader) as $entry) {
        $entry = trim($entry);
        $pos   = strpos($entry, '=');
        if ($pos === false) {
            continue;
        }
        $algo  = strtolower(trim(substr($entry, 0, $pos)));
        $value = trim(substr($entry, $pos + 1));
        if ($algo !== 'sha-256') {
            continue;
        }
        if (hash_equals(base64_encode(hash('sha256', $body, true)), $value)) {
            return true;
        }
    }
    return false;
}

/**
 * Ensure the fetched document actually owns the key that signed the request.
 *
 * Without this an attacker can host a document claiming any `id` alongside
 * their own public key, and impersonate any actor on any instance.
 */
function http_sig_key_belongs_to_actor(array $actor, string $keyId): bool
{
    $actorId = $actor['id'] ?? '';
    if (!is_string($actorId) || $actorId === '') {
        return false;
    }

    // The key must be served from the same origin as the actor it belongs to.
    if (!url_guard_same_origin($keyId, $actorId)) {
        return false;
    }

    $publicKey = $actor['publicKey'] ?? null;
    if (!is_array($publicKey)) {
        return false;
    }

    $keyIdNoFragment = (string) preg_replace('/#.*$/', '', $keyId);

    // publicKey.id, when present, must be the key we were pointed at.
    $declaredId = $publicKey['id'] ?? '';
    if (is_string($declaredId) && $declaredId !== '') {
        $declaredNoFragment = (string) preg_replace('/#.*$/', '', $declaredId);
        if ($declaredId !== $keyId && $declaredNoFragment !== $keyIdNoFragment) {
            return false;
        }
    }

    // publicKey.owner / controller, when present, must be this actor.
    foreach (['owner', 'controller'] as $ownerField) {
        $owner = $publicKey[$ownerField] ?? '';
        if (is_string($owner) && $owner !== '' && $owner !== $actorId) {
            return false;
        }
    }

    return true;
}

/**
 * Check that an activity's claimed `actor` matches the signature-verified actor.
 */
function http_sig_activity_actor_matches(array $actor, array $activity): bool
{
    $claimed = $activity['actor'] ?? null;
    if (is_array($claimed)) {
        $claimed = $claimed['id'] ?? null;
    }
    // Nothing claimed — the verified identity stands on its own.
    if (!is_string($claimed) || $claimed === '') {
        return true;
    }

    $verified = $actor['id'] ?? '';
    return is_string($verified) && $verified !== '' && $claimed === $verified;
}

/**
 * Fetch a remote ActivityPub actor document by URI.
 * Strips #fragment from keyId URIs. SSRF-guarded: rejects non-public targets
 * and re-validates every redirect hop.
 *
 * Servers in authorized-fetch / secure mode answer unsigned requests with
 * 401/403; the request is then retried signed as $signAs, or as the first
 * local account when the caller has none (e.g. verifying an incoming key).
 */
function fetch_remote_actor(string $uri, ?array $signAs = null): ?array
{
    return fetch_remote_object($uri, $signAs);
}

/**
 * Fetch any remote ActivityPub object (actor, Note, …) by URI, with the same
 * SSRF guard, #fragment stripping and signed retry as fetch_remote_actor().
 * A web page URL works too where the server does content negotiation, as
 * Mastodon does for /@user/123.
 */
function fetch_remote_object(string $uri, ?array $signAs = null): ?array
{
    // Strip fragment (e.g. #main-key)
    $objectUri = (string) preg_replace('/#.*$/', '', $uri);

    static $cache = [];
    if (array_key_exists($objectUri, $cache))
        return $cache[$objectUri];

    $headers = [
        'Accept: application/activity+json, application/ld+json',
        'User-Agent: ActivityPub-Bot/1.0 (+' . base_url() . ')',
    ];
    $result = url_guard_request($objectUri, 'GET', $headers, null, 10);

    if (in_array($result['status'], [401, 403], true)) {
        $signAs ??= db_get(
            "SELECT * FROM accounts WHERE private_key IS NOT NULL AND private_key != '' ORDER BY id LIMIT 1"
        );
        if ($signAs !== null) {
            foreach (http_sig_sign_get($objectUri, $signAs) as $k => $v) {
                $headers[] = "{$k}: {$v}";
            }
            $result = url_guard_request($objectUri, 'GET', $headers, null, 10);
        }
    }

    if ($result['status'] !== 200) {
        $cache[$objectUri] = null;
        return null;
    }

    $object = json_decode($result['body'], true);
    if (!is_array($object)) {
        $cache[$objectUri] = null;
        return null;
    }

    $cache[$objectUri] = $object;
    return $object;
}

/**
 * Get all request headers as an associative array.
 */
function get_all_request_headers(): array
{
    if (function_exists('getallheaders')) {
        return getallheaders() ?: [];
    }
    $headers = [];
    foreach ($_SERVER as $k => $v) {
        if (str_starts_with($k, 'HTTP_')) {
            $name = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($k, 5)))));
            $headers[$name] = $v;
        }
    }
    if (isset($_SERVER['CONTENT_TYPE'])) {
        $headers['Content-Type'] = $_SERVER['CONTENT_TYPE'];
    }
    if (isset($_SERVER['CONTENT_LENGTH'])) {
        $headers['Content-Length'] = $_SERVER['CONTENT_LENGTH'];
    }
    return $headers;
}
