<?php
declare(strict_types=1);

require_once LIB_PATH . '/media_helper.php';
require_once BASE_PATH . '/admin/auth.php';

// Require admin or bot API auth
if (!admin_is_logged_in()) {
    // Try HTTP Basic auth
    $user = $_SERVER['PHP_AUTH_USER'] ?? '';
    $pass = $_SERVER['PHP_AUTH_PW']   ?? '';
    $account = $user ? get_account_by_username($user) : null;

    if (!verify_account_password($account, $pass)) {
        http_response_code(401);
        header('WWW-Authenticate: Basic realm="ActivityPub Bot"');
        echo json_encode(['error' => 'Authentication required']);
        exit;
    }
    $botId = (int)$account['id'];
} else {
    // Session-authenticated uploads are cross-site forgeable without a token.
    csrf_verify();
    $botId = isset($_POST['bot_id']) ? (int)$_POST['bot_id'] : 0;
    if (!$botId) {
        http_response_code(422);
        echo json_encode(['error' => 'bot_id required']);
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'POST required']);
    exit;
}

if (empty($_FILES['file'])) {
    http_response_code(422);
    echo json_encode(['error' => 'No file uploaded (field: file)']);
    exit;
}

$altText = trim($_POST['alt_text'] ?? '');

/**
 * Only allow redirects back to this site.
 *
 * Accepts either a root-relative path or an absolute URL on our own origin
 * (admin_url() produces absolute URLs once a domain is configured). Rejects
 * protocol-relative values — including "/\evil.com", which browsers normalise
 * to "//evil.com" — and header-splitting attempts.
 */
function safe_same_site_redirect(string $candidate): string
{
    if ($candidate === '' || str_contains($candidate, "\r") || str_contains($candidate, "\n")) {
        return '';
    }

    if (str_starts_with($candidate, '/')) {
        if (str_starts_with($candidate, '//') || str_starts_with($candidate, '/\\')) {
            return '';
        }
        return $candidate;
    }

    // Absolute URL: permit only our own origin.
    $base = parse_url(base_url());
    $target = parse_url($candidate);
    if (!is_array($base) || !is_array($target) || empty($target['host']) || empty($base['host'])) {
        return '';
    }
    $sameScheme = strtolower($target['scheme'] ?? '') === strtolower($base['scheme'] ?? '');
    $sameHost   = strtolower($target['host']) === strtolower($base['host']);
    $samePort   = ($target['port'] ?? null) === ($base['port'] ?? null);

    return ($sameScheme && $sameHost && $samePort) ? $candidate : '';
}

$redirectTo = safe_same_site_redirect(trim($_POST['redirect_to'] ?? ''));

try {
    $id  = handle_media_upload($_FILES['file'], $botId, $altText);
    $att = db_get("SELECT * FROM media_attachments WHERE id = ?", [$id]);
    if ($redirectTo) {
        header('Location: ' . $redirectTo);
        exit;
    }
    header('Content-Type: application/json');
    echo json_encode(['id' => $id, 'url' => $att['file_url'], 'mime_type' => $att['mime_type'], 'alt_text' => $att['alt_text']]);
} catch (RuntimeException $e) {
    if ($redirectTo) {
        // The query goes before any #fragment, or the browser never sends it.
        [$path, $fragment] = array_pad(explode('#', $redirectTo, 2), 2, null);
        $sep = str_contains($path, '?') ? '&' : '?';
        header('Location: ' . $path . $sep . 'upload_error=' . rawurlencode($e->getMessage())
            . ($fragment !== null ? '#' . $fragment : ''));
        exit;
    }
    http_response_code(422);
    header('Content-Type: application/json');
    echo json_encode(['error' => $e->getMessage()]);
}
