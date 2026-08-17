<?php
declare(strict_types=1);

/**
 * The admin activity log renders summaries built from remote, unauthenticated
 * activity JSON. Nothing in that data may reach the page as live markup.
 *
 * The summary-building block is lifted directly out of the template so this
 * test tracks the real code rather than a copy of it.
 */

require_once __DIR__ . '/bootstrap.php';

function h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

$summaryCode = extract_source(
    'templates/admin/logs.php',
    '// Build human-readable summary',
    '?>'
);
$summaryCode = str_replace('foreach ($logs as $log):', '', $summaryCode);

/**
 * Run the template's summary builder over one crafted log row.
 */
function build_summary(string $code, string $type, array $activityJson): string {
    $log = ['activity_json' => json_encode($activityJson), 'activity_type' => $type];
    $summary = '';
    eval($code);
    return (string) $summary;
}

/**
 * Strip the anchors the template intentionally emits, then assert that nothing
 * markup-significant survives in the remainder.
 */
function residual_markup(string $summary): array {
    $stripped = preg_replace(
        '#<a href="https?://[^"<>]*" rel="noopener noreferrer nofollow">#',
        '',
        $summary
    );
    $stripped = str_replace('</a>', '', (string) $stripped);

    $found = [];
    foreach (['<' => 'raw <', '>' => 'raw >', '"' => 'raw quote'] as $ch => $label) {
        if (str_contains($stripped, $ch)) $found[] = $label;
    }
    return $found;
}

$SCRIPT = '"><script>alert(1)</script>';

test_group('script injection via object.id');
$payloads = [
    'Delete object.id'        => ['Delete',   ['object' => ['id' => $SCRIPT]]],
    'Delete object as string' => ['Delete',   ['object' => $SCRIPT]],
    'Announce object.id'      => ['Announce', ['object' => ['id' => $SCRIPT]]],
    'Like object.id'          => ['Like',     ['object' => ['id' => $SCRIPT]]],
    'Block object.id'         => ['Block',    ['object' => ['id' => $SCRIPT]]],
    'Move target'             => ['Move',     ['target' => $SCRIPT]],
];
foreach ($payloads as $label => [$type, $aj]) {
    $residue = residual_markup(build_summary($summaryCode, $type, $aj));
    check($label, $residue === [], implode('; ', $residue));
}

test_group('content snippets');
// strip_tags followed by html_entity_decode used to re-animate escaped markup.
$entityEncoded = ['object' => ['id' => 'https://a.example/1', 'content' => '&lt;script&gt;alert(1)&lt;/script&gt;']];
$residue = residual_markup(build_summary($summaryCode, 'Create', $entityEncoded));
check('entity-encoded script in content', $residue === [], implode('; ', $residue));

foreach ([
    'raw script in Create content' => ['Create', ['object' => ['content' => $SCRIPT]]],
    'raw script in Update content' => ['Update', ['object' => ['content' => $SCRIPT, 'id' => $SCRIPT]]],
    'summary fallback field'       => ['Create', ['object' => ['summary' => $SCRIPT]]],
] as $label => [$type, $aj]) {
    $residue = residual_markup(build_summary($summaryCode, $type, $aj));
    check($label, $residue === [], implode('; ', $residue));
}

test_group('attribute-breaking and scheme abuse');
foreach ([
    'quote break in URL'   => ['Like',   ['object' => ['id' => 'https://a.example/x" onmouseover="alert(1)']]],
    'attribute break'      => ['Delete', ['object' => ['id' => 'https://a.example/a"><b>x']]],
    'img onerror'          => ['Delete', ['object' => ['id' => '<img src=x onerror=alert(1)>']]],
    'actor field injection' => ['Follow', ['actor' => 'https://evil.com/users/' . $SCRIPT]],
    'object type injection' => ['Undo',   ['object' => ['type' => $SCRIPT], 'actor' => 'https://e.com/users/x']],
] as $label => [$type, $aj]) {
    $residue = residual_markup(build_summary($summaryCode, $type, $aj));
    check($label, $residue === [], implode('; ', $residue));
}

test_group('javascript: URLs are never linked');
$summary = build_summary($summaryCode, 'Delete', ['object' => ['id' => 'javascript:alert(1)']]);
check('no javascript: href', !preg_match('/href\s*=\s*"javascript:/i', $summary), $summary);
check('rendered as escaped text', str_contains($summary, 'javascript:alert(1)'), $summary);

$summary = build_summary($summaryCode, 'Delete', ['object' => ['id' => 'data:text/html,<script>alert(1)</script>']]);
check('no data: href', !preg_match('/href\s*=\s*"data:/i', $summary), $summary);

test_group('legitimate URLs still render as links');
$summary = build_summary($summaryCode, 'Delete', ['object' => ['id' => 'https://mastodon.social/users/bob/statuses/1']]);
check('https URL becomes an anchor', str_contains($summary, '<a href="https://mastodon.social/users/bob/statuses/1"'), $summary);
check('anchor carries rel protections', str_contains($summary, 'rel="noopener noreferrer nofollow"'), $summary);

test_group('malformed input does not crash');
foreach ([
    'object.id is an array'  => ['Delete', ['object' => ['id' => ['nested' => 'x']]]],
    'target is an array'     => ['Move',   ['target' => ['id' => 'x']]],
    'object.type is an array' => ['Undo',  ['object' => ['type' => ['x']]]],
    'empty activity'         => ['Delete', []],
    'unknown type'           => ['Frobnicate', ['object' => ['id' => $SCRIPT]]],
] as $label => [$type, $aj]) {
    $summary = build_summary($summaryCode, $type, $aj);
    check($label, residual_markup($summary) === [], $summary);
}

test_finish();
