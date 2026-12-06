<?php
declare(strict_types=1);

/**
 * HTTP Signature verification.
 *
 * The critical property under test: a signature only ever authenticates the
 * actor that actually owns the signing key. An attacker who can host a key
 * document must not be able to speak as an actor on another instance.
 */

require_once __DIR__ . '/bootstrap.php';

$GLOBALS['settings'] = [];
function db_setting(string $key, ?string $default = null): ?string {
    return $GLOBALS['settings'][$key] ?? $default;
}
function base_url(): string { return 'https://bot.example'; }
function actor_url(string $username): string { return 'https://bot.example/users/' . $username; }

load_lib('http_sig.php');

// --- fixtures ---------------------------------------------------------------

$actorKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
openssl_pkey_export($actorKey, $actorPriv);
$actorPub = openssl_pkey_get_details($actorKey)['key'];

$attackerKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
openssl_pkey_export($attackerKey, $attackerPriv);
$attackerPub = openssl_pkey_get_details($attackerKey)['key'];

const ACTOR_ID = 'https://a.example/users/bob';
const KEY_ID   = ACTOR_ID . '#main-key';
const REQ_PATH = '/users/alice/inbox';

$legitDoc = [
    'id'        => ACTOR_ID,
    'publicKey' => ['id' => KEY_ID, 'owner' => ACTOR_ID, 'publicKeyPem' => $actorPub],
];

/** Returns a fetcher that always yields $doc, mimicking a remote key lookup. */
function fetcher(?array $doc): callable {
    return static fn(string $uri): ?array => $doc;
}

/**
 * Build a signed request the way a real ActivityPub server does.
 * Options: covered, date, digestBody, path.
 */
function sign_request(string $privateKey, string $keyId, string $body, array $opts = []): array {
    $covered = $opts['covered'] ?? '(request-target) host date digest content-type';
    $date    = $opts['date']    ?? gmdate('D, d M Y H:i:s \G\M\T');
    $path    = $opts['path']    ?? REQ_PATH;
    $digest  = 'SHA-256=' . base64_encode(hash('sha256', $opts['digestBody'] ?? $body, true));

    $available = [
        '(request-target)' => "(request-target): post {$path}",
        'host'             => 'host: bot.example',
        'date'             => "date: {$date}",
        'digest'           => "digest: {$digest}",
        'content-type'     => 'content-type: application/activity+json',
    ];

    $parts = [];
    foreach (preg_split('/\s+/', trim($covered)) ?: [] as $h) {
        if ($h !== '' && isset($available[$h])) $parts[] = $available[$h];
    }

    openssl_sign(implode("\n", $parts), $raw, $privateKey, OPENSSL_ALGO_SHA256);

    $headers = [
        'Host'         => 'bot.example',
        'Date'         => $date,
        'Digest'       => $digest,
        'Content-Type' => 'application/activity+json',
        'Signature'    => 'keyId="' . $keyId . '",algorithm="rsa-sha256",headers="' . $covered
            . '",signature="' . base64_encode($raw) . '"',
    ];

    return [$headers, 'POST', $path, $body];
}

$body = json_encode(['id' => 'https://a.example/act/1', 'type' => 'Create', 'actor' => ACTOR_ID]);

// --- tests ------------------------------------------------------------------

test_group('legitimate requests are accepted');
[$h, $m, $p, $b] = sign_request($actorPriv, KEY_ID, $body);
check('fully signed POST', http_sig_verify($h, $m, $p, $b, fetcher($legitDoc)) !== null);

[$h, $m, $p, $b] = sign_request($actorPriv, KEY_ID, $body, ['covered' => '(request-target) host date digest']);
check('signed without content-type', http_sig_verify($h, $m, $p, $b, fetcher($legitDoc)) !== null);

[$h, $m, $p, $b] = sign_request($actorPriv, KEY_ID, $body, ['date' => gmdate('D, d M Y H:i:s \G\M\T', time() - 600)]);
check('tolerates 10 minutes of clock skew', http_sig_verify($h, $m, $p, $b, fetcher($legitDoc)) !== null);

[$h, $m, $p, $b] = sign_request($actorPriv, KEY_ID, $body);
$doc = $legitDoc;
unset($doc['publicKey']['id'], $doc['publicKey']['owner']);
check('accepts key doc without optional id/owner', http_sig_verify($h, $m, $p, $b, fetcher($doc)) !== null);

test_group('actor impersonation is rejected');
// Attacker hosts a key document that claims a victim's id, signed with their own key.
$spoofDoc = ['id' => 'https://mastodon.social/users/victim', 'publicKey' => ['publicKeyPem' => $attackerPub]];
[$h, $m, $p, $b] = sign_request($attackerPriv, 'https://evil.com/key#main-key', $body);
check('cross-origin key claiming another actor', http_sig_verify($h, $m, $p, $b, fetcher($spoofDoc)) === null);

// Same, but the key is served from a subdomain of the victim's host.
$spoofDoc2 = ['id' => 'https://a.example/users/bob', 'publicKey' => ['publicKeyPem' => $attackerPub]];
[$h, $m, $p, $b] = sign_request($attackerPriv, 'https://evil.a.example/key', $body);
check('subdomain-hosted key', http_sig_verify($h, $m, $p, $b, fetcher($spoofDoc2)) === null);

// Key document whose publicKey.owner points at someone else.
$doc = ['id' => ACTOR_ID, 'publicKey' => ['owner' => 'https://a.example/users/eve', 'publicKeyPem' => $actorPub]];
[$h, $m, $p, $b] = sign_request($actorPriv, KEY_ID, $body);
check('publicKey.owner mismatch', http_sig_verify($h, $m, $p, $b, fetcher($doc)) === null);

$doc = ['id' => ACTOR_ID, 'publicKey' => ['id' => 'https://a.example/users/eve#main-key', 'publicKeyPem' => $actorPub]];
check('publicKey.id mismatch', http_sig_verify($h, $m, $p, $b, fetcher($doc)) === null);

check('key document without id', http_sig_verify($h, $m, $p, $b, fetcher(['publicKey' => ['publicKeyPem' => $actorPub]])) === null);
check('key document without publicKey', http_sig_verify($h, $m, $p, $b, fetcher(['id' => ACTOR_ID])) === null);
check('unfetchable key document', http_sig_verify($h, $m, $p, $b, fetcher(null)) === null);

test_group('signature must cover the body and target');
// Signature covers only "date", so the body is unbound — attacker swaps it.
[$h, $m, $p, $b] = sign_request($actorPriv, KEY_ID, $body, ['covered' => 'date']);
$h['Digest'] = 'SHA-256=' . base64_encode(hash('sha256', '{"evil":1}', true));
check('headers="date" only is refused', http_sig_verify($h, $m, $p, '{"evil":1}', fetcher($legitDoc)) === null);

[$h, $m, $p, $b] = sign_request($actorPriv, KEY_ID, $body, ['covered' => '(request-target) host date content-type']);
check('POST without digest covered', http_sig_verify($h, $m, $p, $b, fetcher($legitDoc)) === null);

[$h, $m, $p, $b] = sign_request($actorPriv, KEY_ID, $body, ['covered' => 'host date digest']);
check('missing (request-target)', http_sig_verify($h, $m, $p, $b, fetcher($legitDoc)) === null);

[$h, $m, $p, $b] = sign_request($actorPriv, KEY_ID, $body, ['covered' => '(request-target) date digest']);
check('missing host', http_sig_verify($h, $m, $p, $b, fetcher($legitDoc)) === null);

[$h, $m, $p, $b] = sign_request($actorPriv, KEY_ID, $body, ['digestBody' => '{"other":1}']);
check('digest does not match body', http_sig_verify($h, $m, $p, $b, fetcher($legitDoc)) === null);

[$h, $m, $p, $b] = sign_request($actorPriv, KEY_ID, $body);
unset($h['Digest']);
check('Digest header absent on POST', http_sig_verify($h, $m, $p, $b, fetcher($legitDoc)) === null);

[$h, $m, $p, $b] = sign_request($actorPriv, KEY_ID, $body);
$h['Signature'] = str_replace('headers="(request-target) host date digest content-type"', 'headers=""', $h['Signature']);
check('empty covered-header list', http_sig_verify($h, $m, $p, $b, fetcher($legitDoc)) === null);

[$h, $m, $p, $b] = sign_request($actorPriv, KEY_ID, $body);
$h['Signature'] = preg_replace('/,headers="[^"]*"/', '', $h['Signature']);
check('omitted headers parameter', http_sig_verify($h, $m, $p, $b, fetcher($legitDoc)) === null);

test_group('replay window');
[$h, $m, $p, $b] = sign_request($actorPriv, KEY_ID, $body, ['date' => gmdate('D, d M Y H:i:s \G\M\T', time() - 7200)]);
check('two-hour-old request', http_sig_verify($h, $m, $p, $b, fetcher($legitDoc)) === null);

[$h, $m, $p, $b] = sign_request($actorPriv, KEY_ID, $body, ['date' => gmdate('D, d M Y H:i:s \G\M\T', time() + 7200)]);
check('two hours in the future', http_sig_verify($h, $m, $p, $b, fetcher($legitDoc)) === null);

[$h, $m, $p, $b] = sign_request($actorPriv, KEY_ID, $body);
unset($h['Date']);
check('missing Date header', http_sig_verify($h, $m, $p, $b, fetcher($legitDoc)) === null);

[$h, $m, $p, $b] = sign_request($actorPriv, KEY_ID, $body, ['date' => 'not-a-date']);
check('unparseable Date header', http_sig_verify($h, $m, $p, $b, fetcher($legitDoc)) === null);

test_group('signature integrity');
[$h, $m, $p, $b] = sign_request($attackerPriv, KEY_ID, $body);
check('signed by the wrong key', http_sig_verify($h, $m, $p, $b, fetcher($legitDoc)) === null);

[$h, $m, $p, $b] = sign_request($actorPriv, KEY_ID, $body);
$h['Signature'] = preg_replace('/signature="[^"]*"/', 'signature="' . base64_encode('garbage') . '"', $h['Signature']);
check('corrupt signature value', http_sig_verify($h, $m, $p, $b, fetcher($legitDoc)) === null);

[$h, $m, $p, $b] = sign_request($actorPriv, KEY_ID, $body);
check('request path tampered after signing', http_sig_verify($h, $m, '/users/eve/inbox', $b, fetcher($legitDoc)) === null);

check('no Signature header at all', http_sig_verify(['Date' => gmdate('D, d M Y H:i:s \G\M\T')], 'POST', REQ_PATH, '', fetcher($legitDoc)) === null);

test_group('digest parsing');
$payload = '{"hello":"world"}';
$correct = 'SHA-256=' . base64_encode(hash('sha256', $payload, true));
check('matching digest', http_sig_digest_matches($correct, $payload));
check('lowercase algorithm token', http_sig_digest_matches('sha-256=' . base64_encode(hash('sha256', $payload, true)), $payload));
check('tampered body detected', !http_sig_digest_matches($correct, $payload . 'x'));
check('unsupported algorithm alone', !http_sig_digest_matches('MD5=abc', $payload));
check('multiple digests, one valid', http_sig_digest_matches('MD5=abc, ' . $correct, $payload));
check('malformed digest header', !http_sig_digest_matches('garbage', $payload));

test_group('activity actor must match the verified signer');
$verified = ['id' => ACTOR_ID];
check('matching actor string', http_sig_activity_actor_matches($verified, ['actor' => ACTOR_ID]));
check('matching actor object', http_sig_activity_actor_matches($verified, ['actor' => ['id' => ACTOR_ID]]));
check('spoofed actor rejected', !http_sig_activity_actor_matches($verified, ['actor' => 'https://mastodon.social/users/victim']));
check('absent actor allowed', http_sig_activity_actor_matches($verified, ['type' => 'Follow']));
check('unverified signer rejected', !http_sig_activity_actor_matches([], ['actor' => ACTOR_ID]));

test_group('signed GET (authorized fetch)');
// Our own outgoing GET, checked by the same verifier a remote server would use.
const LOCAL_ACTOR = 'https://bot.example/users/alice';
$localDoc = [
    'id'        => LOCAL_ACTOR,
    'publicKey' => ['id' => LOCAL_ACTOR . '#main-key', 'owner' => LOCAL_ACTOR, 'publicKeyPem' => $actorPub],
];
$alice = ['username' => 'alice', 'private_key' => $actorPriv];

$h = http_sig_sign_get('https://a.example/users/bob?page=1', $alice);
check('verifies as a GET', http_sig_verify($h, 'GET', '/users/bob?page=1', '', fetcher($localDoc)) !== null);
check_same('keyId names the signing bot', LOCAL_ACTOR . '#main-key', preg_match('/keyId="([^"]*)"/', $h['Signature'], $km) ? $km[1] : null);
check_same('Host header is the target host', 'a.example', $h['Host']);
check('query string is covered', http_sig_verify($h, 'GET', '/users/bob', '', fetcher($localDoc)) === null);
check('path is covered', http_sig_verify($h, 'GET', '/users/eve?page=1', '', fetcher($localDoc)) === null);
check('method is covered', http_sig_verify($h, 'POST', '/users/bob?page=1', '', fetcher($localDoc)) === null);

$moved = $h;
$moved['Host'] = 'b.example';
check('host is covered', http_sig_verify($moved, 'GET', '/users/bob?page=1', '', fetcher($localDoc)) === null);

$h = http_sig_sign_get('https://a.example', $alice);
check('bare origin signs path /', http_sig_verify($h, 'GET', '/', '', fetcher($localDoc)) !== null);

$threw = false;
try {
    http_sig_sign_get('https://a.example/users/bob', ['username' => 'alice', 'private_key' => 'not a key']);
} catch (RuntimeException) {
    $threw = true;
}
check('unusable private key throws', $threw);

test_finish();
