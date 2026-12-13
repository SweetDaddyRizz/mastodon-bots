<?php
declare(strict_types=1);

/**
 * Admin page markup that silently misbehaves in the browser: forms nested in
 * forms (the browser drops the inner one, so its button submits the outer
 * form), inline event handlers (blocked by the script-src 'self' CSP, so
 * confirmation prompts never appear) and labels tied to no control. Also the
 * log's actor names, and the compose form keeping a draft it could not publish.
 */

require_once __DIR__ . '/bootstrap.php';

$dir = scratch_app();
load_lib('db.php', 'helpers.php');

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

test_group('every label names a control');
foreach ($templates as $tpl) {
    $src = (string) file_get_contents($tpl);
    preg_match_all('#<label\b([^>]*)>(.{0,20})#s', $src, $m, PREG_SET_ORDER);
    $loose = array_filter($m, static fn($l) => !str_contains($l[1], 'for=') && !str_contains($l[2], '<input'));
    check(basename($tpl), !$loose, implode(', ', array_map(static fn($l) => trim($l[2]), $loose)));
}

test_group('Clear Draft submits its own form');
$post = (string) file_get_contents(project_root() . '/templates/admin/post.php');
check('button targets the clear-draft form', str_contains($post, 'form="clear-draft-form"'));
check('which asks for confirmation', (bool) preg_match('#id="clear-draft-form"((?!<input).)*\sdata-confirm=#s', $post));

test_group('log actor names');
$summaryCode = str_replace('foreach ($logs as $log):', '', extract_source('templates/admin/logs.php', '// Build human-readable summary', '?>'));
$followSummary = static function (string $actor) use ($summaryCode): string {
    $log = ['activity_json' => json_encode(['actor' => $actor]), 'activity_type' => 'Follow'];
    eval($summaryCode);
    return $summary;
};
check_same('/users/name becomes @name@host', 'follow from @alice@social.example', $followSummary('https://social.example/users/alice'));
check_same('other paths are kept whole', 'follow from social.example/@u/rusty', $followSummary('https://social.example/u/rusty'));

// The compose handler runs in a child process against a scratch database.
test_group('a failed publish keeps the draft');
db();
db_set_setting('domain', 'bot.example');
db_run("INSERT INTO accounts (username, display_name, public_key, private_key) VALUES ('composer', 'Composer', 'pub', 'priv')");
$botId = db_last_id();
db_run("INSERT INTO media_attachments (account_id, file_path, file_url, mime_type, alt_text)
        VALUES (?, 'a.jpg', 'https://bot.example/uploads/media/a.jpg', 'image/jpeg', 'a staged photo')", [$botId]);
mkdir($dir . '/templates/admin', 0750, true);
foreach ($templates as $tpl) {
    copy($tpl, $dir . '/templates/admin/' . basename($tpl));
}
$runner = '<?php define("BASE_PATH", ' . var_export($dir, true) . '); define("LIB_PATH", ' . var_export(project_root() . '/lib', true) . ');'
    . ' require LIB_PATH . "/db.php"; require LIB_PATH . "/helpers.php"; require LIB_PATH . "/media_helper.php";'
    . ' require ' . var_export(project_root() . '/admin/auth.php', true) . ';'
    . ' $_SERVER["REQUEST_METHOD"] = "POST";'
    . ' $_POST = ["csrf_token" => csrf_token(), "content" => "", "content_warning" => "kept cw", "visibility" => "unlisted"];'
    . ' $adminSegs = ["post", "' . $botId . '", "create"];'
    . ' require ' . var_export(project_root() . '/admin/post.php', true) . ';';
file_put_contents($dir . '/compose_runner.php', $runner);
$page = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($dir . '/compose_runner.php'));
unlink($dir . '/compose_runner.php');
check('says why nothing was published', str_contains($page, 'write something or attach media'), substr($page, 0, 500));
check('typed fields are kept', str_contains($page, 'value="kept cw"') && (bool) preg_match('#<option value="unlisted" selected>#', $page));
check('staged media is not deleted', (int) db_get('SELECT COUNT(*) AS c FROM media_attachments WHERE account_id = ?', [$botId])['c'] === 1);

test_finish();
