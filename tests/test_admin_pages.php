<?php
declare(strict_types=1);

/**
 * Admin page markup that silently misbehaves in the browser: forms nested in
 * forms (the browser drops the inner one, so its button submits the outer
 * form) and inline event handlers (blocked by the script-src 'self' CSP, so
 * confirmation prompts never appear).
 */

require_once __DIR__ . '/bootstrap.php';

$templates = glob(project_root() . '/templates/admin/*.php') ?: [];

test_group('no form is nested in another');
foreach ($templates as $tpl) {
    $src = (string) file_get_contents($tpl);
    preg_match_all('#<(/?)form\b#i', $src, $m);
    $depth = 0;
    $max   = 0;
    foreach ($m[1] as $closing) {
        $depth += $closing === '' ? 1 : -1;
        $max    = max($max, $depth);
    }
    check(basename($tpl), $max <= 1 && $depth === 0, "max depth {$max}, final depth {$depth}");
}

test_group('no inline event handlers');
foreach ($templates as $tpl) {
    $src = (string) file_get_contents($tpl);
    check(basename($tpl), !preg_match('#\son[a-z]+\s*=#i', $src));
}

test_group('Clear Draft submits its own form');
$post = (string) file_get_contents(project_root() . '/templates/admin/post.php');
check('button targets the clear-draft form', str_contains($post, 'form="clear-draft-form"'));
check('which asks for confirmation', (bool) preg_match('#id="clear-draft-form"((?!<input).)*\sdata-confirm=#s', $post));

test_finish();
