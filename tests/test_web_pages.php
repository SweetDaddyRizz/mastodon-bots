<?php
declare(strict_types=1);

/**
 * The public web pages: content warnings hiding media, honest post counts,
 * paging past the first page, the homepage leaving replies out, and the
 * accessibility markup (post language, decorative avatars, <time>).
 *
 * The pages are front-controller scripts, so they render in a child process
 * that shares the scratch database.
 */

require_once __DIR__ . '/bootstrap.php';

$dir = scratch_app();
load_lib('db.php', 'helpers.php', 'activity.php');

db(); // apply migrations
db_set_setting('domain', 'bot.example');

db_run("INSERT INTO accounts (username, display_name, public_key, private_key) VALUES ('decoder', 'Decoder Bot', 'pub', 'priv')");
$botId = db_last_id();

function add_post(int $accountId, int $n, array $fields = []): int {
    $fields += ['visibility' => 'public', 'in_reply_to_id' => '', 'content_warning' => '', 'language' => 'en'];
    db_run(
        "INSERT INTO posts (account_id, activity_id, content_raw, content_html, visibility, in_reply_to_id,
                            content_warning, language, published_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
        [$accountId, "https://bot.example/users/decoder/statuses/{$n}", "post {$n}", "<p>post {$n}</p>",
         $fields['visibility'], $fields['in_reply_to_id'], $fields['content_warning'], $fields['language'],
         sprintf('2026-12-09 %02d:%02d:00', intdiv($n, 60), $n % 60)]
    );
    return db_last_id();
}

// 25 top-level public posts, then a reply, a private post, a DM, a Spanish
// post and one behind a content warning with an image.
for ($n = 1; $n <= 25; $n++) {
    add_post($botId, $n);
}
add_post($botId, 26, ['in_reply_to_id' => 'https://bot.example/users/decoder/statuses/1']);
add_post($botId, 27, ['visibility' => 'private']);
add_post($botId, 28, ['visibility' => 'direct']);
add_post($botId, 29, ['language' => 'es']);
$cwId = add_post($botId, 30, ['content_warning' => 'spiders']);
db_run(
    "INSERT INTO media_attachments (post_id, account_id, file_path, file_url, mime_type, alt_text, width, height)
     VALUES (?, ?, 'a.jpg', 'https://bot.example/uploads/media/a.jpg', 'image/jpeg', 'a large spider', 800, 600)",
    [$cwId, $botId]
);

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

/** Text of each <p>post N</p> on the page, in order. */
function post_numbers(string $html): array {
    preg_match_all('#<p>post (\d+)</p>#', $html, $m);
    return array_map('intval', $m[1]);
}

$profile = render_page($dir, 'public/actor.php', ['_route' => 'profile', 'username' => 'decoder'], '/@decoder');

test_group('content warnings hide media too');
$cwCard = substr($profile, (int) strpos($profile, 'id="post-' . $cwId . '"'));
$cwCard = substr($cwCard, 0, (int) strpos($cwCard, '</article>'));
$details = substr($cwCard, (int) strpos($cwCard, '<details'), (int) strpos($cwCard, '</details>') - (int) strpos($cwCard, '<details'));
check('image is inside the collapsed block', str_contains($details, 'uploads/media/a.jpg'), $cwCard);
check('text is inside it', str_contains($details, '<p>post 30</p>'));
check('the warning is plain text before it', strpos($cwCard, 'spiders') < strpos($cwCard, '<details') && !str_contains($details, 'spiders'));
check('image has its size and loads lazily', str_contains($cwCard, 'width="800" height="600"') && str_contains($cwCard, 'loading="lazy"'));
check('visible caption is not read twice', str_contains($cwCard, 'class="media-caption" aria-hidden="true"'));

test_group('post counts only include visible posts');
check('profile counts public and unlisted, replies included', str_contains($profile, '<li>28 posts</li>'), 'expected 28 (30 minus private and DM)');
check('each profile count is one piece of text with its word', str_contains($profile, '<li>0 followers</li>')
    && str_contains($profile, '<li>0 following</li>'));

test_group('profile paging');
check_same('first page: newest 20 top-level posts', array_merge([30, 29], range(25, 8)), post_numbers($profile));
preg_match('#href="([^"]*max_id=\d+)"[^>]*>Older posts#', $profile, $m);
check('Older posts link offered', isset($m[1]));
parse_str((string) parse_url(html_entity_decode($m[1] ?? ''), PHP_URL_QUERY), $q);
$page2 = render_page($dir, 'public/actor.php', ['_route' => 'profile', 'username' => 'decoder'] + $q, '/@decoder');
check_same('second page continues without gaps', range(7, 1), post_numbers($page2));
check('no Older posts link on the last page', !str_contains($page2, 'Older posts'));
$withReplies = render_page($dir, 'public/actor.php', ['_route' => 'profile', 'username' => 'decoder', 'with_replies' => '1'], '/@decoder?with_replies=1');
check('paging keeps the replies tab', (bool) preg_match('#href="[^"]*with_replies=1&amp;max_id=\d+"#', $withReplies));
$bogus = render_page($dir, 'public/actor.php', ['_route' => 'profile', 'username' => 'decoder', 'max_id' => 'x'], '/@decoder');
check_same('a bad cursor shows the first page', post_numbers($profile), post_numbers($bogus));

test_group('accessibility markup');
check('Spanish post marked as Spanish', str_contains($profile, '<div class="post-content-body" lang="es"><p>post 29</p>'));
check('CW text marked with the post language', str_contains($cwCard, '<span lang="en">spiders</span>'));
check('post avatar is decorative', !str_contains($profile, 'alt="Decoder Bot"') && str_contains($profile, 'class="post-avatar"'));
check('times are machine-readable', str_contains($profile, '<time datetime="2026-12-09T00:30:00Z">'));

test_group('post card links');
check('profile posts do not link the author to the same page', str_contains($profile, '<span class="post-byline">')
    && !str_contains($profile, '<a href="https://bot.example/@decoder" class="post-byline">'));
check('the card opens the post', (bool) preg_match('#<article [^>]*data-post-url="https://bot\.example/@decoder/[^"]+"#', $profile));
check('reply counts are not a separate link', !str_contains($profile, 'post-replies-link'));
// Scripts are cached for a week; the version makes browsers fetch a new copy.
check('the card script is loaded, versioned', (bool) preg_match('#/public/js/posts\.js\?v=\d+"#', $profile));
check('so is the stylesheet', (bool) preg_match('#/public/css/app\.css\?v=\d+"#', $profile));

test_group('post page');
$status = render_page($dir, 'public/status.php', ['_route' => 'status', 'username' => 'decoder', 'status_id' => '26'], '/@decoder/26');
check('a Thread heading leads straight to the posts', str_contains($status, '<h1 class="visually-hidden">Thread</h1><div class="thread">'));
check('a post without replies still has the Replies heading', str_contains($status,
    '<h3 class="thread-heading">Replies</h3><div class="card empty-state">No replies yet.</div>'));
preg_match_all('#<h([1-6])[^>]*>([^<]+)</h\1>#', $status, $hm);
check_same('headings: Thread, then Post, then Replies', ['1 Thread', '2 Post', '3 Replies'],
    array_map(fn($l, $t) => "$l $t", $hm[1], $hm[2]));
check('the parent post comes before the Post heading', strpos($status, '<p>post 1</p>') < strpos($status, '>Post</h2>')
    && strpos($status, '>Post</h2>') < strpos($status, '<p>post 26</p>'));

test_group('replies from other servers');
$post1 = (int) db_get("SELECT id FROM posts WHERE activity_id LIKE '%/statuses/1'")['id'];
$alice = ['id' => 'https://remote.example/users/alice', 'preferredUsername' => 'alice', 'name' => 'Alice <b>A.</b>',
          'url' => 'https://remote.example/@alice'];
// Before the local reply (post 26 is at 00:26) and after it.
record_reply($post1, $alice['id'], [
    'id' => 'https://remote.example/users/alice/statuses/1', 'url' => 'https://remote.example/@alice/1',
    'to' => [AP_PUBLIC], 'published' => '2026-12-09T00:20:00Z', 'contentMap' => ['de' => ''],
    'content' => '<p>Hallo <script>alert(1)</script>there</p><p>See <a href="https://x.example/a">'
               . '<span class="invisible">https://</span><span>x.example/a</span></a></p>',
], $alice);
record_reply($post1, $alice['id'], [
    'id' => 'https://remote.example/users/alice/statuses/2', 'to' => [AP_PUBLIC], 'published' => '2026-12-09T00:40:00Z',
    'summary' => 'spoilers', 'content' => '<p>later one</p>', 'attachment' => [['url' => 'https://remote.example/a.png']],
], $alice);
// Sent by alice but naming a Note on another server: counted, text not trusted.
record_reply($post1, $alice['id'], ['id' => 'https://victim.example/notes/1', 'to' => [AP_PUBLIC], 'content' => '<p>forged</p>'], $alice);
check_same('forged text not stored', null,
    db_get("SELECT content_text FROM replies WHERE object_id = 'https://victim.example/notes/1'")['content_text']);

$thread = render_page($dir, 'public/status.php', ['_route' => 'status', 'username' => 'decoder', 'status_id' => '1'], '/@decoder/1');
$at = fn(string $s) => strpos($thread, $s);
check('shown in date order around the local reply', $at('Hallo') !== false && $at('Hallo') < $at('<p>post 26</p>')
    && $at('<p>post 26</p>') < $at('later one'));
check('no remote markup reaches the page', !str_contains($thread, '<script>alert') && str_contains($thread, '<p>Hallo alert(1)there</p>'));
check('links rebuilt from their address', str_contains($thread,
    '<a href="https://x.example/a" rel="nofollow noopener noreferrer ugc">https://x.example/a</a>'));
check('marked with its language', str_contains($thread, '<div class="post-content-body" lang="de"><p>Hallo'));
check('author name as text, handle, profile link', str_contains($thread,
    '<a href="https://remote.example/@alice" rel="nofollow noopener noreferrer" class="post-byline"><span class="post-author">Alice A.</span> <span class="post-handle">@alice@remote.example</span></a>'));
check('the card opens the reply on its server', str_contains($thread, 'data-post-url="https://remote.example/@alice/1"'));
check('content warning hides it', (bool) preg_match('#<p class="cw-text">.*spoilers.*</p>\s*<details class="cw-details">.*later one.*</details>#s', $thread));
check('attachments pointed to', str_contains($thread, 'Has an attachment'));
// iOS VoiceOver still lands on links hidden with aria-hidden.
check('no link is hidden from screen readers', !preg_match('#<a [^>]*aria-hidden#', $thread . $status . $profile));
// Safari reads the letter drawn in an SVG avatar unless the image is hidden.
check('avatars are hidden decorative images, on post pages', preg_match_all('#<img src="[^"]*" alt="" aria-hidden="true" class="post-avatar">#', $thread) >= 4);
check('and on profiles', !str_contains($profile, 'alt="" class="post-avatar"')
    && str_contains($profile, 'alt="" aria-hidden="true" class="post-avatar"'));
check('one not yet fetched links to its server', str_contains($thread, 'hasn’t been fetched yet. <a href="https://victim.example/notes/1"'));

test_group('edits to replies from other servers');
update_reply('https://remote.example/users/mallory', ['id' => 'https://remote.example/users/alice/statuses/2', 'content' => '<p>hijacked</p>'], null);
check_same('only the author can edit', 'later one',
    db_get("SELECT content_text FROM replies WHERE object_id = 'https://remote.example/users/alice/statuses/2'")['content_text']);
update_reply($alice['id'], ['id' => 'https://remote.example/users/alice/statuses/2', 'content' => '<p>later, edited</p>',
    'published' => '2026-12-09T00:40:00Z', 'updated' => '2026-12-09T01:00:00Z'], $alice);
$row = db_get("SELECT * FROM replies WHERE object_id = 'https://remote.example/users/alice/statuses/2'");
check_same('the author\'s edit applies', 'later, edited', $row['content_text']);
check_same('and is marked edited', '2026-12-09 01:00:00', $row['updated_at']);

test_group('fetching replies recorded before their text was kept');
$post2 = (int) db_get("SELECT id FROM posts WHERE activity_id LIKE '%/statuses/2'")['id'];
foreach (['https://old.example/notes/1', 'https://old.example/notes/2', 'https://old.example/notes/3'] as $id) {
    db_run("INSERT INTO replies (post_id, object_id, actor_uri) VALUES (?, ?, 'https://old.example/users/bob')", [$post2, $id]);
}
$docs = [
    'https://old.example/notes/1' => ['id' => 'https://old.example/notes/1', 'attributedTo' => 'https://old.example/users/bob',
                                      'content' => '<p>from before</p>', 'published' => '2026-12-01T10:00:00Z'],
    // Answers with a Note by someone else.
    'https://old.example/notes/2' => ['id' => 'https://old.example/notes/2', 'attributedTo' => 'https://old.example/users/eve',
                                      'content' => '<p>not bob</p>'],
    'https://old.example/users/bob' => ['id' => 'https://old.example/users/bob', 'preferredUsername' => 'bob', 'name' => 'Bob'],
];
$failed = fetch_missing_reply_texts(fn(string $uri) => $docs[$uri] ?? null);
$fetchedRow = db_get("SELECT * FROM replies WHERE object_id = 'https://old.example/notes/1'");
check_same('text and author stored', ['from before', 'Bob', 'bob@old.example'],
    [$fetchedRow['content_text'], $fetchedRow['actor_name'], $fetchedRow['actor_handle']]);
check_same('a Note by someone else, or none, is not stored',
    ['https://victim.example/notes/1', 'https://old.example/notes/2', 'https://old.example/notes/3'], $failed);

test_group('homepage');
$home = render_page($dir, 'public/home.php', [], '/');
check('replies left out of recent posts', !str_contains($home, 'post 26'));
check('recent posts are the newest top-level ones', str_contains($home, 'post 29') && str_contains($home, 'post 25'));
check('private posts left out', !str_contains($home, 'post 27') && !str_contains($home, 'post 28'));
check('bot list has its own heading and is a list', str_contains($home, '<h2 id="bots-heading" class="visually-hidden">Bots</h2>')
    && str_contains($home, '<ul class="bots-grid">'));
check('main content is a landmark', str_contains($home, '<main class="container">') && str_contains($home, '</main>'));
check('bot name is the link, not the whole card', str_contains($home, '<h3 class="bot-name"><a href="https://bot.example/@decoder" class="bot-card-link">')
    && !preg_match('#<a [^>]*class="card#', $home));
check('placeholder avatar letter hidden from screen readers', str_contains($home, '<div class="bot-avatar-placeholder" aria-hidden="true">')
    && str_contains($profile, '<div class="profile-avatar-placeholder" aria-hidden="true">'));
check('recent posts are a list', str_contains($home, '<ul class="recent-posts"') && !str_contains($home, '<table'));
check('recent posts are a labelled list, not a heading', str_contains($home, 'aria-label="Recent posts"') && !str_contains($home, '>Recent posts</h'));
check('homepage count matches the profile', str_contains($home, '28 posts'));

test_group('an empty display name falls back to the username');
db_run("UPDATE accounts SET display_name = '' WHERE id = ?", [$botId]);
$unnamed = render_page($dir, 'public/actor.php', ['_route' => 'profile', 'username' => 'decoder'], '/@decoder');
check('post author name is not blank', (bool) preg_match('#class="post-author">\s*decoder\s*</span>#', $unnamed));

test_finish();
