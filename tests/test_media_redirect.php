<?php
declare(strict_types=1);

/**
 * The media upload endpoint redirects back to an admin page after an upload.
 * That target must never be attacker-controllable off-site, and must still
 * work for the absolute URLs admin_url() produces once a domain is configured.
 */

require_once __DIR__ . '/bootstrap.php';

function base_url(): string { return 'https://bot.example'; }

// Lift the guard straight out of media.php so the test tracks the real code.
eval(extract_source('media.php', 'function safe_same_site_redirect', '$redirectTo = safe_same_site_redirect'));

test_group('same-site targets are allowed');
foreach ([
    'root-relative path'      => '/admin/post/1',
    'path with fragment'      => '/admin/post/1#upload',
    'path with query'         => '/admin/post/1?x=1',
    'absolute own origin'     => 'https://bot.example/admin/post/1',
    'absolute with fragment'  => 'https://bot.example/admin/post/1#upload',
    'own origin, mixed case'  => 'https://BOT.EXAMPLE/admin/post/1',
] as $label => $candidate) {
    check($label, safe_same_site_redirect($candidate) !== '', $candidate);
}

test_group('off-site targets are refused');
foreach ([
    'protocol-relative'          => '//evil.example',
    'backslash bypass'          => '/\\evil.example',
    'double backslash'          => '/\\\\evil.example',
    'absolute foreign origin'   => 'https://evil.example/x',
    'scheme downgrade'          => 'http://bot.example/x',
    'suffix-matching host'      => 'https://bot.example.evil.com/x',
    'prefix-matching host'      => 'https://notbot.example/x',
    'different port'            => 'https://bot.example:8443/x',
    'javascript scheme'         => 'javascript:alert(1)',
    'data scheme'               => 'data:text/html,<script>alert(1)</script>',
    'bare relative path'        => 'admin/post/1',
    'empty value'               => '',
] as $label => $candidate) {
    check($label, safe_same_site_redirect($candidate) === '', $candidate);
}

test_group('header injection is refused');
foreach ([
    'CRLF cookie injection' => "/admin\r\nSet-Cookie: admin=1",
    'LF location injection' => "/admin\nLocation: https://evil.example",
    'bare CR'               => "/admin\rX: y",
] as $label => $candidate) {
    check($label, safe_same_site_redirect($candidate) === '', str_replace(["\r", "\n"], ['\r', '\n'], $candidate));
}

test_finish();
