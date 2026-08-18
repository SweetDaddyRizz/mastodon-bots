<?php
declare(strict_types=1);

/**
 * SSRF guard: outbound requests must never reach internal addresses.
 *
 * Uses IP literals throughout so the suite is deterministic and needs no DNS.
 */

require_once __DIR__ . '/bootstrap.php';

$GLOBALS['settings'] = [];
function db_setting(string $key, ?string $default = null): ?string {
    return $GLOBALS['settings'][$key] ?? $default;
}

load_lib('url_guard.php');

test_group('blocked targets');
$blocked = [
    'cloud metadata endpoint'  => 'http://169.254.169.254/latest/meta-data/',
    'loopback with port'       => 'http://127.0.0.1:8080/x',
    'loopback over https'      => 'https://127.0.0.1/x',
    'private 10/8'             => 'https://10.0.0.5/x',
    'private 172.16/12'        => 'https://172.16.0.1/x',
    'private 192.168/16'       => 'https://192.168.1.1/x',
    'IPv6 loopback'            => 'https://[::1]/x',
    'IPv6 unique-local'        => 'https://[fd00::1]/x',
    'unspecified address'      => 'https://0.0.0.0/x',
    'file scheme'              => 'file:///etc/passwd',
    'gopher scheme'            => 'gopher://example.com/x',
    'credentials in URL'       => 'https://user:pw@93.184.216.34/x',
    'non-web port'             => 'https://93.184.216.34:22/x',
    'plaintext http remote'    => 'http://93.184.216.34/x',
    'empty string'             => '',
    'garbage'                  => 'not a url',
];
foreach ($blocked as $label => $url) {
    check("blocks {$label}", url_guard_resolve($url) === null, $url);
}

test_group('permitted targets');
$allowed = [
    'public IPv4'  => 'https://93.184.216.34/actor',
    'public DNS IP' => 'https://8.8.8.8/actor',
    'public IPv6'  => 'https://[2606:2800:220:1::]/a',
    'explicit 443' => 'https://93.184.216.34:443/a',
];
foreach ($allowed as $label => $url) {
    check("allows {$label}", url_guard_resolve($url) !== null, $url);
}

test_group('opt-in private access (admin webhooks)');
check('allowPrivate permits loopback', url_guard_resolve('http://127.0.0.1:9000/hook', true) !== null);
check('allowPrivate permits odd port', url_guard_resolve('http://127.0.0.1:9000/hook', true) !== null);
check('private still blocked by default', url_guard_resolve('http://127.0.0.1:9000/hook') === null);

test_group('resolved IPs are pinned (anti-DNS-rebinding)');
$guard = url_guard_resolve('https://8.8.8.8/a');
check_same('pins the vetted IP', ['8.8.8.8'], $guard['ips']);
check_same('derives default port', 443, $guard['port']);
check_same('keeps host', '8.8.8.8', $guard['host']);

test_group('multi-address pinning (dual-stack hosts)');
// Regression: one CURLOPT_RESOLVE entry per IP made curl keep only the last one
// for a given host:port, pinning dual-stack hosts to their AAAA record. On a
// v4-only host every delivery then died with "Failed to connect ... port 443".
$ch = curl_init('https://dual.example/inbox');
url_guard_apply($ch, [
    'host' => 'dual.example',
    'port' => 443,
    'ips'  => ['203.0.113.10', '2001:db8::1'],
]);
curl_close($ch);
$pinned = url_guard_pin_entries(['host' => 'dual.example', 'port' => 443, 'ips' => ['203.0.113.10', '2001:db8::1']]);
check_same('one entry per host:port', 1, count($pinned));
check_same('all addresses in that entry', 'dual.example:443:203.0.113.10,2001:db8::1', $pinned[0]);
check_same(
    'single-address host unchanged',
    ['solo.example:443:203.0.113.7'],
    url_guard_pin_entries(['host' => 'solo.example', 'port' => 443, 'ips' => ['203.0.113.7']])
);

test_group('same-origin comparison (key/actor binding)');
check('identical origin', url_guard_same_origin('https://a.example/k#main', 'https://a.example/users/bob'));
check('port-normalised origin', url_guard_same_origin('https://a.example:443/k', 'https://a.example/users/bob'));
check('case-insensitive host', url_guard_same_origin('https://A.Example/k', 'https://a.example/users/bob'));
check('different host rejected', !url_guard_same_origin('https://evil.com/k', 'https://mastodon.social/users/v'));
check('scheme mismatch rejected', !url_guard_same_origin('http://a.example/k', 'https://a.example/users/bob'));
check('different port rejected', !url_guard_same_origin('https://a.example:8443/k', 'https://a.example/users/bob'));
check('subdomain not same origin', !url_guard_same_origin('https://evil.a.example/k', 'https://a.example/users/b'));

test_group('redirect resolution');
check_same('root-relative', 'https://h.example/b', url_guard_absolutize('/b', 'https://h.example/a/c'));
check_same('absolute passthrough', 'https://o.example/x', url_guard_absolutize('https://o.example/x', 'https://h.example/a'));
check_same('path-relative', 'https://h.example/a/rel', url_guard_absolutize('rel', 'https://h.example/a/c'));
check_same('keeps port', 'https://h.example:8443/b', url_guard_absolutize('/b', 'https://h.example:8443/a'));

test_group('header parsing');
check_same('last header wins', 'https://b/', url_guard_header_value("Location: https://a/\r\nLocation: https://b/", 'location'));
check_same('case-insensitive', 'x', url_guard_header_value("LOCATION: x", 'location'));
check_same('absent header', null, url_guard_header_value("Server: nginx", 'location'));

test_finish();
