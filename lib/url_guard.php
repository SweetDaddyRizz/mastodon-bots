<?php
declare(strict_types=1);

/**
 * SSRF protection for outbound HTTP requests.
 *
 * Every URL that originates from remote or user-supplied input (keyId, actor
 * URIs, follower inboxes, WebFinger domains, webhooks) must pass through
 * url_guard_resolve() before a request is made. Resolved IPs are pinned onto
 * the cURL handle via CURLOPT_RESOLVE so a hostname cannot re-resolve to an
 * internal address between validation and connection (DNS rebinding).
 */

const URL_GUARD_MAX_REDIRECTS = 3;

/**
 * Validate an outbound URL and resolve it to a vetted set of IPs.
 *
 * Returns ['url','host','port','ips'] on success, or null when the URL is
 * malformed, uses a disallowed scheme/port, or resolves to a non-public address.
 */
function url_guard_resolve(string $url, bool $allowPrivate = false): ?array
{
    $parts = parse_url($url);
    if ($parts === false || empty($parts['host'])) {
        return null;
    }

    $scheme = strtolower($parts['scheme'] ?? '');
    if (!in_array($scheme, ['http', 'https'], true)) {
        return null;
    }
    // Plaintext HTTP is only acceptable for local development targets.
    if ($scheme === 'http' && !$allowPrivate && !url_guard_is_local_host($parts['host'])) {
        return null;
    }

    // Credentials in the URL enable host-confusion tricks (http://evil.com@internal/).
    if (isset($parts['user']) || isset($parts['pass'])) {
        return null;
    }

    $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
    if (!$allowPrivate && !in_array($port, [80, 443], true)) {
        return null;
    }

    $host = $parts['host'];
    $ips  = url_guard_lookup_ips($host);
    if ($ips === []) {
        return null;
    }

    if (!$allowPrivate) {
        foreach ($ips as $ip) {
            if (!url_guard_ip_is_public($ip)) {
                return null;
            }
        }
    }

    return ['url' => $url, 'host' => $host, 'port' => $port, 'ips' => $ips];
}

function url_guard_is_local_host(string $host): bool
{
    $host = strtolower(trim($host, '[]'));
    return in_array($host, ['localhost', '127.0.0.1', '::1'], true)
        || $host === strtolower((string) db_setting('domain', ''));
}

/**
 * Resolve a hostname to every IP it points at (both families).
 * An IP literal resolves to itself.
 */
function url_guard_lookup_ips(string $host): array
{
    $bare = trim($host, '[]');
    if (filter_var($bare, FILTER_VALIDATE_IP) !== false) {
        return [$bare];
    }

    $ips = gethostbynamel($host) ?: [];

    $aaaa = @dns_get_record($host, DNS_AAAA) ?: [];
    foreach ($aaaa as $rec) {
        if (!empty($rec['ipv6'])) {
            $ips[] = $rec['ipv6'];
        }
    }

    return array_values(array_unique($ips));
}

/**
 * Reject loopback, private, link-local, and other reserved ranges.
 */
function url_guard_ip_is_public(string $ip): bool
{
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
        return true;
    }
    return false;
}

/**
 * Apply guard-derived options to a cURL handle: pin the vetted IPs, restrict
 * protocols, and disable automatic redirects (callers follow them manually so
 * each hop is re-validated).
 */
function url_guard_apply(CurlHandle $ch, array $guard): void
{
    curl_setopt_array($ch, [
        CURLOPT_RESOLVE        => url_guard_pin_entries($guard),
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
    ]);
}

/**
 * Build the CURLOPT_RESOLVE entries that pin a guarded host to its vetted IPs.
 *
 * All addresses go into ONE comma-separated entry. curl keeps only the last
 * entry it is given for a host:port, so emitting one entry per IP would pin a
 * dual-stack host to whichever address happened to be last — in practice its
 * AAAA record, which is unreachable from an IPv4-only host and fails every
 * delivery with "Failed to connect". With a single entry curl tries each
 * address in turn instead.
 */
function url_guard_pin_entries(array $guard): array
{
    return [$guard['host'] . ':' . $guard['port'] . ':' . implode(',', $guard['ips'])];
}

/**
 * Perform an SSRF-guarded HTTP request, following redirects manually so that
 * every hop is re-validated against the guard rules.
 *
 * Returns ['body','status'] — status 0 means the request could not be made
 * (blocked URL, transport error).
 */
function url_guard_request(
    string $url,
    string $method = 'GET',
    array $headers = [],
    ?string $body = null,
    int $timeout = 10,
    bool $allowPrivate = false
): array {
    $current = $url;

    for ($hop = 0; $hop <= URL_GUARD_MAX_REDIRECTS; $hop++) {
        $guard = url_guard_resolve($current, $allowPrivate);
        if ($guard === null) {
            return ['body' => '', 'status' => 0, 'error' => 'blocked URL: ' . $current];
        }

        $ch = curl_init($current);
        if ($ch === false) {
            return ['body' => '', 'status' => 0, 'error' => 'curl init failed'];
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => min($timeout, 5),
            CURLOPT_HTTPHEADER     => $headers,
        ]);

        if (strtoupper($method) === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, (string) $body);
        }

        url_guard_apply($ch, $guard);

        $raw        = curl_exec($ch);
        $status     = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $error      = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            return ['body' => '', 'status' => 0, 'error' => $error];
        }

        $rawStr      = (string) $raw;
        $rawHeaders  = substr($rawStr, 0, $headerSize);
        $responseBody = substr($rawStr, $headerSize);

        // Follow redirects ourselves so the next hop is validated too.
        if (in_array($status, [301, 302, 303, 307, 308], true)) {
            $location = url_guard_header_value($rawHeaders, 'location');
            if ($location === null) {
                return ['body' => $responseBody, 'status' => $status, 'error' => ''];
            }
            $current = url_guard_absolutize($location, $current);
            // 303 (and 301/302 in practice) downgrade to GET on redirect.
            if (in_array($status, [301, 302, 303], true)) {
                $method = 'GET';
                $body   = null;
            }
            continue;
        }

        return ['body' => $responseBody, 'status' => $status, 'error' => ''];
    }

    return ['body' => '', 'status' => 0, 'error' => 'too many redirects'];
}

/**
 * Perform many SSRF-guarded requests concurrently, keeping up to $concurrency
 * in flight at once.
 *
 * $requests maps a caller-chosen key to ['url','method','headers','body'].
 * $onDone($key, $result) is called as each request finishes, with the same
 * ['body','status','error'] shape url_guard_request() returns.
 *
 * Redirects are not followed: this is for signed deliveries, and a redirect
 * would invalidate the signature anyway, so the 3xx is reported as the result.
 *
 * Requests not yet started when $deadline (a Unix timestamp) passes are left
 * alone; their keys are returned so the caller can hand them back.
 */
function url_guard_request_parallel(
    array $requests,
    callable $onDone,
    int $concurrency,
    int $timeout = 10,
    ?int $deadline = null,
    bool $allowPrivate = false
): array {
    $pending = $requests;
    $active  = [];
    $skipped = [];
    $mh      = curl_multi_init();

    while ($pending !== [] || $active !== []) {
        // Top up the in-flight set.
        while ($pending !== [] && count($active) < max(1, $concurrency)) {
            if ($deadline !== null && time() >= $deadline) {
                $skipped = array_merge($skipped, array_keys($pending));
                $pending = [];
                break;
            }

            $key = array_key_first($pending);
            $req = $pending[$key];
            unset($pending[$key]);

            $guard = url_guard_resolve($req['url'], $allowPrivate);
            if ($guard === null) {
                $onDone($key, ['body' => '', 'status' => 0, 'error' => 'blocked URL: ' . $req['url']]);
                continue;
            }

            $ch = curl_init($req['url']);
            if ($ch === false) {
                $onDone($key, ['body' => '', 'status' => 0, 'error' => 'curl init failed']);
                continue;
            }

            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => $timeout,
                CURLOPT_CONNECTTIMEOUT => min($timeout, 5),
                CURLOPT_HTTPHEADER     => $req['headers'] ?? [],
            ]);
            if (strtoupper($req['method'] ?? 'GET') === 'POST') {
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, (string) ($req['body'] ?? ''));
            }
            url_guard_apply($ch, $guard);

            curl_multi_add_handle($mh, $ch);
            $active[spl_object_id($ch)] = [$key, $ch];
        }

        if ($active === []) {
            continue;
        }

        curl_multi_exec($mh, $running);
        if ($running > 0 && curl_multi_select($mh, 1.0) === -1) {
            // select() can fail spuriously; back off briefly instead of spinning.
            usleep(10000);
        }

        while (($info = curl_multi_info_read($mh)) !== false) {
            $ch = $info['handle'];
            [$key] = $active[spl_object_id($ch)];
            unset($active[spl_object_id($ch)]);

            $result = $info['result'] === CURLE_OK
                ? ['body' => (string) curl_multi_getcontent($ch), 'status' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'error' => '']
                : ['body' => '', 'status' => 0, 'error' => curl_error($ch) ?: curl_strerror($info['result'])];

            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
            $onDone($key, $result);
        }
    }

    curl_multi_close($mh);
    return $skipped;
}

function url_guard_header_value(string $rawHeaders, string $name): ?string
{
    $name  = strtolower($name);
    $value = null;
    foreach (preg_split('/\r?\n/', $rawHeaders) ?: [] as $line) {
        $pos = strpos($line, ':');
        if ($pos === false) {
            continue;
        }
        if (strtolower(trim(substr($line, 0, $pos))) === $name) {
            $value = trim(substr($line, $pos + 1));
        }
    }
    return $value;
}

/**
 * Resolve a possibly-relative Location header against the request URL.
 */
function url_guard_absolutize(string $location, string $base): string
{
    if (preg_match('#^https?://#i', $location)) {
        return $location;
    }

    $parts  = parse_url($base);
    if ($parts === false || empty($parts['host'])) {
        return $location;
    }
    $origin = ($parts['scheme'] ?? 'https') . '://' . $parts['host']
        . (isset($parts['port']) ? ':' . $parts['port'] : '');

    if (str_starts_with($location, '/')) {
        return $origin . $location;
    }

    // dirname() answers '\' for a root-level path on Windows.
    $dir = rtrim(str_replace('\\', '/', dirname($parts['path'] ?? '/')), '/');
    return $origin . $dir . '/' . $location;
}

/**
 * True when two URLs share the same scheme+host+port (used to bind a signing
 * key to the actor that claims it).
 */
function url_guard_same_origin(string $a, string $b): bool
{
    $pa = parse_url($a);
    $pb = parse_url($b);
    if ($pa === false || $pb === false || empty($pa['host']) || empty($pb['host'])) {
        return false;
    }

    $norm = static function (array $p): string {
        $scheme = strtolower($p['scheme'] ?? '');
        $port   = $p['port'] ?? ($scheme === 'https' ? 443 : 80);
        return $scheme . '://' . strtolower($p['host']) . ':' . $port;
    };

    return $norm($pa) === $norm($pb);
}
