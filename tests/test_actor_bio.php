<?php
declare(strict_types=1);

/**
 * The bio other servers receive as the actor's summary. nl2br() kept the
 * textarea's \r\n after each <br />, and servers that keep whitespace in bios
 * (Mastodon) showed every line break twice.
 */

require_once __DIR__ . '/bootstrap.php';

scratch_app();
load_lib('db.php', 'helpers.php', 'activity.php');

db(); // apply migrations
db_set_setting('domain', 'bot.example');

function summary_for(string $bio): string {
    return build_actor([
        'username' => 'decoder', 'display_name' => '', 'bio' => $bio, 'public_key' => 'pub',
        'manually_approves_followers' => 0, 'discoverable' => 1, 'indexable' => 1,
        'created_at' => '2026-12-09 10:00:00',
    ])['summary'];
}

test_group('no raw line breaks reach other servers');
$summary = summary_for("Line one\r\nLine two\r\n\r\nNew paragraph");
check_same('lines and paragraphs as HTML only', '<p>Line one<br>Line two</p><p>New paragraph</p>', $summary);
check('no \\r or \\n left', !preg_match('/[\r\n]/', $summary));
check('unix newlines too', !preg_match('/[\r\n]/', summary_for("a\nb\n\nc")));

test_group('the bio matches the web profile');
$summary = summary_for("Posts #weather from https://example.com/feed by @dusoft@fosstodon.org");
check('links clickable', str_contains($summary, '<a href="https://example.com/feed"'));
check('hashtags linked', str_contains($summary, 'href="https://bot.example/tags/weather"'));
check('mentions linked', str_contains($summary, 'href="https://fosstodon.org/@dusoft" class="mention"'));
check('markup escaped', summary_for('<script>x</script> & co') === '<p>&lt;script&gt;x&lt;/script&gt; &amp; co</p>');
check_same('empty bio stays empty', '', summary_for(''));

test_finish();
