<?php
declare(strict_types=1);

/**
 * Replies shown in their thread rather than as separate posts: the thread
 * helpers, the profile's Posts / Posts and replies tabs, and the status page.
 *
 * The pages are front-controller scripts, so they render in a child process
 * that shares the scratch database.
 */

require_once __DIR__ . '/bootstrap.php';

$dir = scratch_app();
load_lib('db.php', 'helpers.php', 'activity.php');

db(); // apply migrations
db_set_setting('domain', 'bot.example');

db_run("INSERT INTO accounts (username, public_key, private_key) VALUES ('decoder', 'pub', 'priv')");
$decoderId = db_last_id();
db_run("INSERT INTO accounts (username, public_key, private_key) VALUES ('other', 'pub', 'priv')");
$otherId = db_last_id();

function add_post(int $accountId, string $user, string $statusId, string $raw, string $inReplyTo = '',
                  string $visibility = 'public', string $publishedAt = '2026-12-09 10:00:00'): array {
    db_run(
        "INSERT INTO posts (account_id, activity_id, content_raw, content_html, visibility, in_reply_to_id, published_at)
         VALUES (?, ?, ?, ?, ?, ?, ?)",
        [$accountId, "https://bot.example/users/{$user}/statuses/{$statusId}", $raw, '<p>' . $raw . '</p>',
         $visibility, $inReplyTo, $publishedAt]
    );
    return db_get(post_card_select() . " WHERE p.id = ?", [db_last_id()]);
}

// root ← r1 ← r1a (r1a names its parent by web URL), root ← r2 (another bot),
// root ← secret (followers only), and a reply to a remote post.
$root   = add_post($decoderId, 'decoder', '1', 'root post', '', 'public', '2026-12-09 10:00:00');
$r1     = add_post($decoderId, 'decoder', '2', 'first reply', $root['activity_id'], 'public', '2026-12-09 10:01:00');
$r1a    = add_post($decoderId, 'decoder', '3', 'nested reply', 'https://bot.example/@decoder/2', 'public', '2026-12-09 10:02:00');
$r2     = add_post($otherId, 'other', '4', 'other bot reply', $root['activity_id'], 'unlisted', '2026-12-09 10:03:00');
$secret = add_post($decoderId, 'decoder', '5', 'secret reply', $root['activity_id'], 'private', '2026-12-09 10:04:00');
$remote = add_post($decoderId, 'decoder', '6', 'remote reply', 'https://remote.example/users/x/statuses/9', 'public', '2026-12-09 10:05:00');

test_group('find_local_post_by_url');
check_same('activity id', (int) $r1['id'], (int) (find_local_post_by_url($r1['activity_id'])['id'] ?? 0));
check_same('web page URL', (int) $r1['id'], (int) (find_local_post_by_url('https://bot.example/@decoder/2')['id'] ?? 0));
check_same('remote URL', null, find_local_post_by_url('https://remote.example/users/x/statuses/9'));
check_same('private post hidden', null, find_local_post_by_url($secret['activity_id']));

test_group('ancestors and descendants');
check_same('ancestors of the nested reply, oldest first', ['root post', 'first reply'],
    array_column(load_thread_ancestors($r1a), 'content_raw'));
check_same('a remote parent ends the chain', [], load_thread_ancestors($remote));
$desc = load_thread_descendants($root);
check_same('descendants in reading order', ['first reply', 'nested reply', 'other bot reply'], array_column($desc, 'content_raw'));
check_same('depths', [1, 2, 1], array_column($desc, 'thread_depth'));
check_same('author of a reply from another bot', 'other', $desc[2]['username']);
$rootNow = db_get(post_card_select() . " WHERE p.id = ?", [$root['id']]);
check_same('replies_count counts public and unlisted local replies', 2, (int) $rootNow['replies_count']);

db_run("UPDATE posts SET in_reply_to_id = ? WHERE id = ?", [$r1a['activity_id'], $root['id']]);
check('a reply loop terminates', count(load_thread_ancestors($r1a)) <= 2);
db_run("UPDATE posts SET in_reply_to_id = '' WHERE id = ?", [$root['id']]);

// The pages load templates from BASE_PATH, which is the scratch directory.
mkdir($dir . '/templates');
foreach (glob(project_root() . '/templates/*.php') ?: [] as $tpl) {
    copy($tpl, $dir . '/templates/' . basename($tpl));
}

function render_page(string $dir, string $script, array $get, string $uri): string {
    $runner = '<?php define("BASE_PATH", ' . var_export($dir, true) . '); define("LIB_PATH", ' . var_export(project_root() . '/lib', true) . ');'
        . ' require LIB_PATH . "/db.php"; require LIB_PATH . "/helpers.php";'
        . ' $_GET = ' . var_export($get, true) . ';'
        . ' $_SERVER["REQUEST_URI"] = ' . var_export($uri, true) . ';'
        . ' require ' . var_export(project_root() . '/' . $script, true) . ';';
    $file = $dir . '/page_runner.php';
    file_put_contents($file, $runner);
    $out = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file));
    unlink($file);
    return (string) $out;
}

test_group('profile hides replies unless asked');
$profile = render_page($dir, 'public/actor.php', ['_route' => 'profile', 'username' => 'decoder'], '/@decoder');
check('root post listed', str_contains($profile, 'root post'));
check('replies left out', !str_contains($profile, 'first reply') && !str_contains($profile, 'remote reply'));
$withReplies = render_page($dir, 'public/actor.php', ['_route' => 'profile', 'username' => 'decoder', 'with_replies' => '1'], '/@decoder?with_replies=1');
check('Posts and replies lists them', str_contains($withReplies, 'first reply') && str_contains($withReplies, 'remote reply'));
check('local parent linked by name', str_contains($withReplies, 'Reply to <a href="https://bot.example/@decoder/1">@decoder</a>'));
// VoiceOver stops on the number and its word separately when markup splits them.
check('counts and their words are one piece of text', (bool) preg_match('#</span> \d+ replies</li>#', $profile)
    && str_contains($profile, '</span> 0 likes</li>') && str_contains($profile, '</span> 0 quotes</li>'));
check('icons hidden from screen readers', !preg_match('/>\s*(❤️|🔁|💬|↩️?)/u', preg_replace('#<span aria-hidden="true">[^<]*</span>#u', '', $withReplies)));
check('followers-only reply still hidden', !str_contains($withReplies, 'secret reply'));

test_group('status page shows the thread');
$page = render_page($dir, 'public/status.php', ['username' => 'decoder', 'status_id' => '2'], '/@decoder/2');
$pos  = fn(string $s) => strpos($page, $s);
check('parent, post, then its reply', $pos('<p>root post</p>') !== false
    && $pos('<p>root post</p>') < $pos('<p>first reply</p>')
    && $pos('<p>first reply</p>') < $pos('<p>nested reply</p>'), substr($page, 0, 400));
check('sibling reply not shown under this post', !str_contains($page, 'other bot reply'));
check('nested reply indented', str_contains($page, '--thread-depth: 1'));
check('no redundant "Reply to" in the thread', !str_contains($page, 'Reply to'));

test_group('the opened post');
check('no heading repeating the post', substr_count($page, '<h1') === 1
    && str_contains($page, '<h1 class="visually-hidden">Thread</h1>'));
check('a Replies heading separates it from its replies',
    $pos('<p>first reply</p>') < $pos('<h3 class="thread-heading">Replies</h3>')
    && $pos('<h3 class="thread-heading">Replies</h3>') < $pos('<p>nested reply</p>'));
check('a Post heading separates it from the posts above', $pos('<p>root post</p>') < $pos('<h2 class="thread-heading">Post</h2>')
    && $pos('<h2 class="thread-heading">Post</h2>') < $pos('<p>first reply</p>'));
// Screen readers read in source order, so the date belongs with the name.
$focus = substr($page, (int) strpos($page, 'post-card--focus'));
check('its date comes before its text', strpos($focus, '<time') !== false
    && strpos($focus, '<time') < strpos($focus, '<p>first reply</p>'));
check('only the opened post is marked as such', substr_count($page, 'post-card--focus') === 1);
check('every count is spelled out as one piece of text', substr_count($page, '<li class="post-stat">') > 0
    && preg_match_all('#<li class="post-stat"><span [^>]*></span> \d+ [a-z]+</li>#', $page) === substr_count($page, '<li class="post-stat">'));
check('its full date is shown', str_contains($page, 'December 9, 2026'));
check('its address is offered for remote replies', str_contains($page, 'value="https://bot.example/@decoder/2" readonly'));
check('the thread script is loaded', str_contains($page, '/public/js/status.js'));
check('no emoji icons', !preg_match('/❤️|🔁|↩️/u', $page));

db_run("UPDATE posts SET updated_at = '2026-12-10 08:00:00' WHERE id = ?", [$r1['id']]);
$page = render_page($dir, 'public/status.php', ['username' => 'decoder', 'status_id' => '2'], '/@decoder/2');
check('an edit is shown with its time', str_contains($page, 'Edited <time datetime="2026-12-10T08:00:00Z">'));

test_group('a content warning hides the post everywhere');
db_run(
    "INSERT INTO posts (account_id, activity_id, content_raw, content_html, content_warning, visibility, in_reply_to_id, published_at)
     VALUES (?, 'https://bot.example/users/decoder/statuses/7', 'x', '<p>hidden flood details</p>', 'Flood damage', 'public', '', '2026-12-09 11:00:00')",
    [$decoderId]
);
$cwPage = render_page($dir, 'public/status.php', ['username' => 'decoder', 'status_id' => '7'], '/@decoder/7');
$head   = substr($cwPage, 0, (int) strpos($cwPage, '</head>'));
check('the post itself is on the page', str_contains($cwPage, 'hidden flood details'));
check('title, description and previews leave it out', !str_contains($head, 'hidden flood'), $head);
check('they show the warning instead', str_contains($head, '<title>decoder: Content warning: Flood damage</title>'));
$home = render_page($dir, 'public/home.php', [], '/');
check('the homepage leaves it out', !str_contains($home, 'hidden flood'));
check('and shows the warning', str_contains($home, 'Flood damage'));

test_finish();
