<?php
declare(strict_types=1);

/**
 * Fetch the text of remote replies recorded before it was stored. Run once
 * after upgrading (it is safe to run again; it only asks about replies that
 * still have no text):
 *
 *     php bin/fetch_replies.php
 *
 * In the Docker image: docker compose exec bot php bin/fetch_replies.php
 *
 * Each reply is fetched from its own server, and kept only if that server
 * confirms the Note's id and that its author is the account that sent it.
 * Replies that can't be fetched (deleted, server down) keep showing as a link.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

define('BASE_PATH', dirname(__DIR__));
require_once BASE_PATH . '/lib/http_sig.php';
require_once BASE_PATH . '/lib/activity.php';

$total  = (int) db_get("SELECT COUNT(*) AS c FROM replies WHERE content_text IS NULL")['c'];
$failed = fetch_missing_reply_texts(static fn(string $uri): ?array => fetch_remote_object($uri));

echo 'fetch_replies: stored ' . ($total - count($failed)) . " of {$total} replies\n";
foreach ($failed as $id) {
    echo "  not fetched: {$id}\n";
}
