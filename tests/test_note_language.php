<?php
declare(strict_types=1);

/**
 * A post's language reaching other servers. Mastodon reads it from the
 * contentMap key, not from a bare "language" property.
 */

require_once __DIR__ . '/bootstrap.php';

scratch_app();
load_lib('db.php', 'helpers.php', 'activity.php');

db(); // apply migrations
db_set_setting('domain', 'bot.example');

$account = ['username' => 'decoder'];
$post = [
    'activity_id'     => 'https://bot.example/users/decoder/statuses/1',
    'published_at'    => '2026-12-09 10:00:00',
    'content_html'    => '<p>Hola</p>',
    'content_warning' => '',
    'visibility'      => 'public',
    'language'        => 'es',
];

test_group('contentMap carries the language');
$note = build_note($post, $account);
check_same('contentMap keyed by language', ['es' => '<p>Hola</p>'], $note['contentMap'] ?? null);
check('no summaryMap without a CW', !isset($note['summaryMap']));

$note = build_note(['content_warning' => 'spoilers'] + $post, $account);
check_same('summaryMap keyed by language', ['es' => 'spoilers'], $note['summaryMap'] ?? null);

$note = build_note(['language' => ''] + $post, $account);
check_same('empty language falls back to en', ['en'], array_keys($note['contentMap'] ?? []));

test_group('edits carry it too');
$update = build_update(build_note($post, $account), $account);
check_same('Update object keeps contentMap', ['es' => '<p>Hola</p>'], $update['object']['contentMap'] ?? null);

test_finish();
