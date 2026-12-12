<?php

declare(strict_types=1);

// Block direct browser access
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit;
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';

/**
 * Send a standardized success JSON response and terminate execution.
 */
function json_response(array $data, int $status = 200): never
{
    if (ob_get_level() > 0) {
        ob_clean();
    }
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
    }
    http_response_code($status);

    $payload = array_key_exists('ok', $data) ? $data : (['ok' => true] + $data);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Send a standardized error JSON response and terminate execution.
 */
function json_error(string $code, string $message, int $status = 400): never
{
    if (ob_get_level() > 0) {
        ob_clean();
    }
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
    }
    http_response_code($status);

    echo json_encode([
        'ok'    => false,
        'error' => [
            'code'    => $code,
            'message' => $message,
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Read and decode a JSON request body with a strict byte size limit.
 */
function read_json_input(int $maxBytes = 32768): array
{
    $raw = file_get_contents('php://input', false, null, 0, $maxBytes + 1);
    if ($raw === false) {
        json_error('BAD_REQUEST', 'Unable to read request body.', 400);
    }

    if (strlen($raw) > $maxBytes) {
        json_error('BAD_REQUEST', 'Request body exceeds maximum allowed size.', 400);
    }

    if (trim($raw) === '') {
        json_error('BAD_REQUEST', 'Empty JSON request body.', 400);
    }

    $decoded = json_decode($raw, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
        json_error('BAD_REQUEST', 'Invalid JSON payload.', 400);
    }

    return $decoded;
}

/**
 * Emit CORS headers strictly for origins listed in ALLOWED_ORIGINS and handle preflight.
 */
function cors_headers(): void
{
    if (!headers_sent()) {
        header('Vary: Origin');
        header('X-Content-Type-Options: nosniff');

        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        $allowedOrigin = $origin !== '' && in_array($origin, ALLOWED_ORIGINS, true);

        if (APP_ENV === 'dev' && $origin !== '') {
            $originParts = parse_url($origin);
            $originHost = is_array($originParts) ? ($originParts['host'] ?? '') : '';
            $originScheme = is_array($originParts) ? ($originParts['scheme'] ?? '') : '';
            if (
                in_array($originScheme, ['http', 'https'], true)
                && in_array(strtolower($originHost), ['localhost', '127.0.0.1'], true)
            ) {
                $allowedOrigin = true;
            }
        }

        if ($allowedOrigin) {
            header('Access-Control-Allow-Origin: ' . $origin);
            header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
            header('Access-Control-Allow-Headers: Content-Type');
            header('Access-Control-Max-Age: 600');
        }
    }

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
}

/**
 * Trim, remove control characters, and enforce a multibyte max length.
 */
function clean_text(mixed $s, int $max): string
{
    if (!is_string($s) && !is_numeric($s)) {
        return '';
    }

    $text = (string) $s;
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    // Strip ASCII control characters except newline (\x0A) and tab (\x09)
    $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? '';
    $text = trim($text);

    if ($max > 0 && mb_strlen($text, 'UTF-8') > $max) {
        $text = mb_substr($text, 0, $max, 'UTF-8');
    }

    return $text;
}

/**
 * Validate an email address up to 190 characters.
 */
function valid_email(string $email): bool
{
    return $email !== ''
        && mb_strlen($email, 'UTF-8') <= 190
        && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}

/**
 * Escape output safely for HTML rendering.
 */
function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Generate a 64-character hex session token.
 */
function new_token(): string
{
    return bin2hex(random_bytes(32));
}

/**
 * Hash a raw session token with SHA-256 for database storage and lookup.
 */
function hash_token(string $token): string
{
    return hash('sha256', $token);
}

/**
 * Determine the client IP address safely from REMOTE_ADDR.
 */
function client_ip(): string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : '0.0.0.0';
}

/**
 * Atomic database-backed fixed-window rate limiter.
 * Returns true if the request is within limit, false if exceeded.
 */
function rate_limit(string $bucket, int $max, int $windowSeconds): bool
{
    $bucketKey = substr($bucket, 0, 120);
    $pdo = get_pdo();

    $sql = '
        INSERT INTO `rate_limits` (`bucket`, `hits`, `window_start`)
        VALUES (?, 1, UTC_TIMESTAMP())
        ON DUPLICATE KEY UPDATE
            `hits` = IF(TIMESTAMPDIFF(SECOND, `window_start`, UTC_TIMESTAMP()) >= ?, 1, `hits` + 1),
            `window_start` = IF(TIMESTAMPDIFF(SECOND, `window_start`, UTC_TIMESTAMP()) >= ?, UTC_TIMESTAMP(), `window_start`)
    ';

    $stmt = $pdo->prepare($sql);
    $stmt->execute([$bucketKey, $windowSeconds, $windowSeconds]);

    $select = $pdo->prepare('SELECT `hits` FROM `rate_limits` WHERE `bucket` = ?');
    $select->execute([$bucketKey]);
    $hits = (int) $select->fetchColumn();

    return $hits <= $max;
}

/**
 * Start the admin PHP session with secure cookie parameters.
 */
function start_admin_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443);

    $savePath = session_save_path();
    if ($savePath === '' || !is_writable($savePath)) {
        session_save_path(sys_get_temp_dir());
    }

    ini_set('session.use_strict_mode', '1');
    session_name('smartfaq_admin');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

/**
 * Ensure an admin agent is authenticated; redirects to login.php or returns 401 JSON.
 *
 * @return array{id: int, name: string, email: string}
 */
function require_agent(): array
{
    start_admin_session();

    if (empty($_SESSION['agent_id'])) {
        if (($_GET['format'] ?? '') === 'json') {
            json_error('UNAUTHORIZED', 'Authentication required.', 401);
        }
        header('Location: login.php');
        exit;
    }

    return [
        'id'    => (int) $_SESSION['agent_id'],
        'name'  => (string) ($_SESSION['agent_name'] ?? ''),
        'email' => (string) ($_SESSION['agent_email'] ?? ''),
    ];
}

/**
 * Get or initialize the per-session CSRF token.
 */
function csrf_token(): string
{
    start_admin_session();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return (string) $_SESSION['csrf_token'];
}

/**
 * Verify a submitted CSRF token against the session token.
 */
function verify_csrf(?string $token = null): bool
{
    start_admin_session();
    $submitted = $token ?? (string) ($_POST['csrf_token'] ?? '');
    $expected = (string) ($_SESSION['csrf_token'] ?? '');
    if ($submitted === '' || $expected === '') {
        return false;
    }
    return hash_equals($expected, $submitted);
}
