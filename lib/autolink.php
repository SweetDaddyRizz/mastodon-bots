<?php
declare(strict_types=1);

require_once __DIR__ . '/url_guard.php';

/**
 * Escape raw text and wrap it in <p> blocks, with <br> inside a block.
 *
 * Blank lines separate paragraphs. A trailing run of hashtag-only lines is
 * additionally split into its own final paragraph, so Mastodon (which surfaces
 * the tags of the last line under the media) picks up all of them rather than
 * just the last one.
 */
function text_to_paragraphs(string $text): string
{
    $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
    if ($text === '') {
        return '';
    }

    $blocks = preg_split('/\n[ \t]*\n+/u', $text) ?: [$text];

    // Peel a trailing hashtag-only run off the last block.
    $last = (string) array_pop($blocks);
    $lines = explode("\n", $last);
    $tags = [];
    while ($lines) {
        $line = trim((string) end($lines));
        if ($line === '' || !preg_match('/^(?:#[^\s#]+[ \t]*)+$/u', $line)) {
            break;
        }
        array_unshift($tags, $line);
        array_pop($lines);
    }
    if ($tags && $lines) {
        $blocks[] = implode("\n", $lines);
        $blocks[] = implode("\n", $tags);
    } else {
        $blocks[] = $last;
    }

    $out = '';
    foreach ($blocks as $block) {
        if (trim($block) === '') {
            continue;
        }
        $escaped = htmlspecialchars(trim($block, "\n"), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // No literal newline after <br>: servers that keep whitespace (as
        // Mastodon does for bios) would show it as a second line break.
        $out .= '<p>' . str_replace("\n", '<br>', $escaped) . '</p>';
    }

    return $out;
}

/**
 * Process raw text into HTML with autolinked URLs, #hashtags, @mentions.
 * Returns ['html' => string, 'hashtags' => string[], 'mentions' => array]
 */
function autolink_content(string $text, string $localDomain): array
{
    $hashtags = [];
    $mentions = [];

    // Build paragraphs. Mastodon expects status content as <p> blocks; a flat
    // run of <br>-separated lines makes its hashtag bar treat only the last
    // element as the "last line", so a trailing group of tags collapses to one.
    $html = text_to_paragraphs($text);

    // Split on existing HTML tags so we only process plain text nodes.
    // Tokens alternate: text, tag, text, tag, ...
    $tokens = preg_split('/(<[^>]+>)/u', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$html];

    $processed = [];
    foreach ($tokens as $token) {
        // Leave HTML tags untouched
        if (str_starts_with($token, '<')) {
            $processed[] = $token;
            continue;
        }

        // Autolink URLs
        $token = preg_replace_callback(
            '/https?:\/\/[^\s\<\>"\']+/i',
            static function (array $m): string {
                $url = rtrim($m[0], '.,!?);:\'">');
                $display = mb_strlen($url) > 50 ? mb_substr($url, 0, 50) . '…' : $url;
                return '<a href="' . htmlspecialchars($url, ENT_QUOTES) . '"'
                    . ' rel="nofollow noopener noreferrer" target="_blank">'
                    . htmlspecialchars($display, ENT_QUOTES) . '</a>';
            },
            $token
        ) ?? $token;

        // After URL linking, re-split so hashtag/mention regexes skip new <a> tags
        $subTokens = preg_split('/(<[^>]+>)/u', $token, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$token];
        $subProcessed = [];
        foreach ($subTokens as $sub) {
            if (str_starts_with($sub, '<')) {
                $subProcessed[] = $sub;
                continue;
            }

            // Autolink #hashtags (text nodes only)
            $sub = preg_replace_callback(
                '/#([a-zA-Z0-9_\x{00C0}-\x{00FF}]+)/u',
                static function (array $m) use (&$hashtags, $localDomain): string {
                    $tag = $m[1];
                    $hashtags[] = strtolower($tag);
                    $href = 'https://' . $localDomain . '/tags/' . strtolower($tag);
                    return '<a href="' . htmlspecialchars($href, ENT_QUOTES) . '"'
                        . ' class="hashtag" rel="tag">#'
                        . htmlspecialchars($tag, ENT_QUOTES) . '</a>';
                },
                $sub
            ) ?? $sub;

            // Autolink @mentions (@user or @user@domain) (text nodes only)
            $sub = preg_replace_callback(
                '/@([a-zA-Z0-9_.-]+)(?:@([a-zA-Z0-9._-]+))?/u',
                static function (array $m) use (&$mentions, $localDomain): string {
                    $username = rtrim($m[1], '.-');
                    $domain = rtrim($m[2] ?? $localDomain, '.-');
                    $isLocal = ($domain === $localDomain);

                    if ($isLocal) {
                        $actorUri = 'https://' . $localDomain . '/users/' . $username;
                        $href = $actorUri;
                    } else {
                        $actorUri = 'acct:' . $username . '@' . $domain;
                        $href = 'https://' . $domain . '/@' . $username;
                    }

                    $mentions[] = [
                        'username' => $username,
                        'domain' => $domain,
                        'actor_uri' => $actorUri,
                    ];

                    $display = ($domain === $localDomain) ? "@{$username}" : "@{$username}@{$domain}";
                    return '<a href="' . htmlspecialchars($href, ENT_QUOTES) . '" class="mention">'
                        . htmlspecialchars($display, ENT_QUOTES) . '</a>';
                },
                $sub
            ) ?? $sub;

            $subProcessed[] = $sub;
        }
        $processed[] = implode('', $subProcessed);
    }

    $html = implode('', $processed);

    return [
        'html' => $html,
        'hashtags' => array_values(array_unique($hashtags)),
        'mentions' => $mentions,
    ];
}

/**
 * Resolve @mentions that still have an acct: URI to real actor URIs via WebFinger.
 */
function resolve_mentions(array &$mentions): void
{
    foreach ($mentions as &$m) {
        if (str_starts_with($m['actor_uri'], 'acct:')) {
            $uri = webfinger_lookup($m['username'], $m['domain']);
            if ($uri) {
                $m['actor_uri'] = $uri;
            }
        }
    }
    unset($m);
}

/**
 * Look up an actor's self URI via WebFinger.
 */
function webfinger_lookup(string $username, string $domain): ?string
{
    // The domain comes from post text (@user@domain), so constrain it to a
    // plausible hostname before building a URL from it.
    if (!preg_match('/^[a-zA-Z0-9]([a-zA-Z0-9.-]*[a-zA-Z0-9])?$/', $domain) || !str_contains($domain, '.')) {
        return null;
    }

    $url = 'https://' . $domain . '/.well-known/webfinger?resource='
        . urlencode('acct:' . $username . '@' . $domain);

    $result = url_guard_request($url, 'GET', [
        'Accept: application/jrd+json, application/json',
        'User-Agent: ActivityPub-Bot/1.0',
    ], null, 8);

    if ($result['status'] !== 200)
        return null;

    $data = json_decode($result['body'], true);
    if (!is_array($data))
        return null;
    foreach ($data['links'] ?? [] as $link) {
        if (($link['rel'] ?? '') === 'self' && isset($link['href'])) {
            return $link['href'];
        }
    }
    return null;
}
