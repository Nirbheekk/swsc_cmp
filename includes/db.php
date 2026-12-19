<?php
declare(strict_types=1);

define('PROJECT_ROOT', realpath(__DIR__ . '/..') ?: dirname(__DIR__));

// Pinned CDN assets with verified SHA-384 Subresource Integrity hashes
define('CDN_BOOTSTRAP_CSS_URL', 'https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css');
define('CDN_BOOTSTRAP_CSS_SRI', 'sha384-9ndCyUaIbzAi2FUVXJi0CjmCapSmO7SnpJef0486qhLnuZ2cdeRhO02iuK6FUUVM');
define('CDN_BOOTSTRAP_ICONS_URL', 'https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css');
define('CDN_BOOTSTRAP_ICONS_SRI', 'sha384-l4UPAMHGzl7zwogLW4nOwaU2XTk6oiM1jhCRQstZEndoIiA2I5bg6fST3wzBSRBD');
define('CDN_BOOTSTRAP_JS_URL', 'https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js');
define('CDN_BOOTSTRAP_JS_SRI', 'sha384-geWF76RCwLtnZ8qwWowPQNguL3RmwHVBC9FhGdlKrxdiJJigb/j/68SIy3Te4Bkz');

/** Thrown when a security rate-limit storage query fails (forces fail-closed behavior) */
class RateLimitUnavailableException extends \RuntimeException {}

// Database defaults (override via environment variables in staging/production/tests)
if (!defined('DB_HOST')) {
    define('DB_HOST', getenv('SWSC_DB_HOST') !== false ? (string)getenv('SWSC_DB_HOST') : 'localhost');
}
if (!defined('DB_USER')) {
    define('DB_USER', getenv('SWSC_DB_USER') !== false ? (string)getenv('SWSC_DB_USER') : 'root');
}
if (!defined('DB_PASS')) {
    define('DB_PASS', getenv('SWSC_DB_PASS') !== false ? (string)getenv('SWSC_DB_PASS') : '');
}
if (!defined('DB_NAME')) {
    define('DB_NAME', getenv('SWSC_DB_NAME') !== false ? (string)getenv('SWSC_DB_NAME') : 'swsc_cmp_db');
}
if (!defined('DB_PORT')) {
    $rawPort = getenv('SWSC_DB_PORT');
    define('DB_PORT', ($rawPort !== false && ctype_digit((string)$rawPort) && (int)$rawPort > 0) ? (int)$rawPort : 3306);
}

// Load local mail configuration safely (falls back to placeholder template on fresh installs)
if (is_file(__DIR__ . '/mail_config.php')) {
    require_once __DIR__ . '/mail_config.php';
} elseif (is_file(__DIR__ . '/mail_config.example.php')) {
    require_once __DIR__ . '/mail_config.example.php';
}

/**
 * Retrieve configuration value with environment variable precedence over PHP constants.
 * Env var name format: SWSC_<CONSTANT_NAME> (e.g. SWSC_MAIL_HOST, SWSC_BASE_URL).
 */
function getAppConfig(string $name, $default = '') {
    $envVal = getenv('SWSC_' . $name);
    if ($envVal !== false) {
        return $envVal;
    }
    if (defined($name)) {
        return constant($name);
    }
    return $default;
}

date_default_timezone_set((string)getAppConfig('TIMEZONE', 'Asia/Kathmandu'));

/** Append an application error message to logs/app_errors.log without exposing secrets */
function logAppError(string $context, string $message): void {
    $dir = PROJECT_ROOT . '/logs';
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    $cleanMessage = sanitizeSecretFromLog($message);
    $line = '[' . date('Y-m-d H:i:s') . "] [$context] $cleanMessage" . PHP_EOL;
    file_put_contents($dir . '/app_errors.log', $line, FILE_APPEND | LOCK_EX);
}

/** Append a security audit event to logs/security.log (never log passwords or secret tokens) */
function logSecurityEvent(string $event, string $details): void {
    $dir = PROJECT_ROOT . '/logs';
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    $cleanDetails = sanitizeSecretFromLog($details);
    $line = '[' . date('Y-m-d H:i:s') . "] [$event] $cleanDetails" . PHP_EOL;
    file_put_contents($dir . '/security.log', $line, FILE_APPEND | LOCK_EX);
}

/** Redact configured SMTP or DB passwords from log messages */
function sanitizeSecretFromLog(string $text): string {
    $secrets = [
        (string)getAppConfig('MAIL_PASSWORD', ''),
        DB_PASS,
    ];
    foreach ($secrets as $secret) {
        if ($secret !== '' && strlen($secret) >= 4) {
            $text = str_replace($secret, '[REDACTED]', $text);
        }
    }
    return str_replace(["\r", "\n"], ' ', $text);
}

/** Determine whether the current HTTP request uses HTTPS */
function isHttpsRequest(): bool {
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    if ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443) {
        return true;
    }
    if (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') {
        return true;
    }
    return false;
}

/** Emit baseline security headers (strict CSP with no 'unsafe-inline') */
function sendSecurityHeaders(): void {
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }
    header_remove('X-Powered-By');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header(
        "Content-Security-Policy: default-src 'self'; " .
        "style-src 'self' https://cdn.jsdelivr.net; " .
        "script-src 'self' https://cdn.jsdelivr.net; " .
        "font-src 'self' https://cdn.jsdelivr.net; " .
        "img-src 'self' data:; " .
        "form-action 'self'; " .
        "frame-ancestors 'none'; " .
        "base-uri 'self'"
    );
    if (isHttpsRequest()) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}

/** Prevent caching and referrer leakage on pages that display secret tokens */
function sendNoStoreHeaders(): void {
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Referrer-Policy: no-referrer');
}

/** Render pinned Bootstrap CSS, Bootstrap Icons CSS (with SRI), favicon, and app stylesheet */
function renderHeadAssets(string $prefix = ''): string {
    $p = e($prefix);
    return '<link rel="icon" type="image/svg+xml" href="' . $p . 'favicon.svg">' . "\n"
        . '    <link rel="alternate icon" href="' . $p . 'favicon.ico">' . "\n"
        . '    <link href="' . e(CDN_BOOTSTRAP_CSS_URL) . '" rel="stylesheet" integrity="' . e(CDN_BOOTSTRAP_CSS_SRI) . '" crossorigin="anonymous">' . "\n"
        . '    <link rel="stylesheet" href="' . e(CDN_BOOTSTRAP_ICONS_URL) . '" integrity="' . e(CDN_BOOTSTRAP_ICONS_SRI) . '" crossorigin="anonymous">' . "\n"
        . '    <link rel="stylesheet" href="' . $p . 'css/style.css">';
}

/** Render pinned Bootstrap JS bundle (with SRI) and local app.js */
function renderFooterScripts(string $prefix = ''): string {
    $p = e($prefix);
    return '<script src="' . e(CDN_BOOTSTRAP_JS_URL) . '" integrity="' . e(CDN_BOOTSTRAP_JS_SRI) . '" crossorigin="anonymous"></script>' . "\n"
        . '<script src="' . $p . 'js/app.js"></script>';
}

sendSecurityHeaders();

// Register safe fallback exception handler for web requests
if (PHP_SAPI !== 'cli') {
    set_exception_handler(function (\Throwable $e): void {
        logAppError('UNCAUGHT_EXCEPTION', get_class($e) . ': ' . $e->getMessage() . ' in ' . basename($e->getFile()) . ':' . $e->getLine());
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: text/html; charset=UTF-8');
        }
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">'
            . '<title>Service Error - SWSC Complaint Portal</title>'
            . '<link href="' . e(CDN_BOOTSTRAP_CSS_URL) . '" rel="stylesheet" integrity="' . e(CDN_BOOTSTRAP_CSS_SRI) . '" crossorigin="anonymous"></head>'
            . '<body class="bg-light"><div class="container mt-5"><div class="alert alert-danger shadow-sm">'
            . '<h5 class="alert-heading">Something went wrong</h5>'
            . '<p class="mb-0">An unexpected server error occurred. Please try again later.</p>'
            . '</div></div></body></html>';
        exit();
    });
}

// Configure mysqli to throw exceptions so failures are caught and logged cleanly
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT);
    $conn->set_charset('utf8mb4');
} catch (\mysqli_sql_exception $e) {
    logAppError('DB_CONNECT', $e->getMessage());
    if (PHP_SAPI === 'cli') {
        throw $e;
    }
    http_response_code(500);
    exit('Service temporarily unavailable. Please try again later.');
}

// Configure hardened session cookies, idle timeout, and database session_version validation
if (session_status() === PHP_SESSION_NONE && PHP_SAPI !== 'cli') {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    $cookiePath = trim((string)getAppConfig('SESSION_COOKIE_PATH', '/'));
    if ($cookiePath === '' || $cookiePath[0] !== '/') {
        $cookiePath = '/';
    }
    $secureOverride = getenv('SWSC_SESSION_COOKIE_SECURE');
    $cookieSecure = ($secureOverride !== false && trim($secureOverride) !== '')
        ? filter_var($secureOverride, FILTER_VALIDATE_BOOLEAN)
        : isHttpsRequest();
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => $cookiePath,
        'secure'   => $cookieSecure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

$sessionTimeout = max(5, (int)getAppConfig('SESSION_TIMEOUT', 1800));
if (isset($_SESSION['user_id'])) {
    $lastActivity = (int)($_SESSION['last_activity'] ?? time());
    if ((time() - $lastActivity) > $sessionTimeout) {
        $_SESSION = [];
        session_regenerate_id(true);
        $_SESSION['auth_error'] = 'Your session has expired due to inactivity. Please log in again.';
    } else {
        // Verify active account status, session_version, and forced default-admin password rotation
        $svUid = (int)$_SESSION['user_id'];
        $svSession = (int)($_SESSION['session_version'] ?? -1);
        $svStmt = $conn->prepare('SELECT session_version, is_active, role, full_name, email, password FROM users WHERE user_id = ? LIMIT 1');
        $svStmt->bind_param('i', $svUid);
        $svStmt->execute();
        $svRow = $svStmt->get_result()->fetch_assoc();

        if (!$svRow || (int)$svRow['is_active'] !== 1 || (int)$svRow['session_version'] !== $svSession) {
            $_SESSION = [];
            session_regenerate_id(true);
            $_SESSION['auth_error'] = 'Your session has been invalidated. Please log in again.';
        } else {
            $_SESSION['last_activity'] = time();
            $_SESSION['role'] = (string)$svRow['role'];
            $_SESSION['full_name'] = (string)$svRow['full_name'];
            $_SESSION['email'] = (string)$svRow['email'];
            $_SESSION['must_change_password'] = (
                (string)$svRow['role'] === 'admin'
                && isDefaultAdminPasswordHash((string)$svRow['password'])
            );
        }
    }
}

// ============================================================
// OUTPUT, ROLE & REDIRECT HELPERS
// ============================================================

/** Escape output safely for HTML (prevents XSS) */
function e($value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Validate that a role string is one of the allowed application roles */
function isValidRole(?string $role): bool {
    return in_array($role, ['admin', 'student', 'teacher'], true);
}

/** Build a safe relative dashboard path for a given role */
function dashboardPathForRole(?string $role, string $prefix = ''): string {
    switch ($role) {
        case 'admin':   return $prefix . 'admin/dashboard.php';
        case 'student': return $prefix . 'student/dashboard.php';
        case 'teacher': return $prefix . 'teacher/dashboard.php';
        default:        return $prefix . 'index.php';
    }
}

/** Redirect only to internal relative application paths (prevents open redirects) */
function safeRedirect(string $relativePath): void {
    $clean = str_replace(["\r", "\n"], '', trim($relativePath));
    if ($clean === '' || preg_match('#^(?:[a-z][a-z0-9+\-.]*:|//)#i', $clean)) {
        $clean = 'index.php';
    }
    header('Location: ' . $clean);
    exit();
}

function redirectByRole(?string $role): void {
    safeRedirect(dashboardPathForRole($role));
}

/** Detect whether a stored password hash matches the seeded default admin credential */
function isDefaultAdminPasswordHash(string $storedHash): bool {
    if ($storedHash === '') {
        return false;
    }
    if (password_verify('admin123', $storedHash)) {
        return true;
    }
    if (preg_match('/^[a-f0-9]{32}$/i', $storedHash) === 1 && hash_equals(strtolower($storedHash), md5('admin123'))) {
        return true;
    }
    return false;
}

/** Check whether a candidate plaintext password is a known forbidden default credential */
function isForbiddenDefaultPassword(string $plainPassword): bool {
    return strcasecmp(trim($plainPassword), 'admin123') === 0;
}

function checkRole($allowedRoles, string $prefix = '../'): void {
    if (!isset($_SESSION['user_id']) || !isset($_SESSION['role']) || !isValidRole((string)$_SESSION['role'])) {
        safeRedirect($prefix . 'login.php');
    }
    if (!empty($_SESSION['must_change_password'])) {
        safeRedirect($prefix . 'change_password.php');
    }
    if (!in_array($_SESSION['role'], (array)$allowedRoles, true)) {
        http_response_code(403);
        safeRedirect(dashboardPathForRole((string)$_SESSION['role'], $prefix));
    }
}

/** Completely destroy the active user session and expire its cookie */
function destroyUserSession(): void {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            [
                'expires'  => time() - 42000,
                'path'     => $params['path'] ?: '/',
                'domain'   => $params['domain'] ?: '',
                'secure'   => (bool)$params['secure'],
                'httponly' => (bool)$params['httponly'],
                'samesite' => $params['samesite'] ?: 'Lax',
            ]
        );
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

// ============================================================
// AUTHENTICATION, PASSWORD & FAIL-SAFE RATE-LIMITING HELPERS
// ============================================================

/** Hash a password using bcrypt */
function hashPassword(string $password): string {
    return password_hash($password, PASSWORD_DEFAULT);
}

/** Enforce password policy for new accounts and password resets */
function validatePasswordStrength(string $password): ?string {
    if (strlen($password) < 8) {
        return 'Password must be at least 8 characters long.';
    }
    if (!preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password)) {
        return 'Password must include at least one letter and one number.';
    }
    return null;
}

/**
 * Verify a password.
 * Supports bcrypt hashes and transparently upgrades legacy MD5 hashes on login.
 */
function verifyPassword(string $password, string $storedHash, ?int $userId = null, ?mysqli $conn = null): bool {
    if (password_verify($password, $storedHash)) {
        if ($userId && $conn && password_needs_rehash($storedHash, PASSWORD_DEFAULT)) {
            $newHash = hashPassword($password);
            $stmt = $conn->prepare('UPDATE users SET password = ? WHERE user_id = ?');
            $stmt->bind_param('si', $newHash, $userId);
            $stmt->execute();
        }
        return true;
    }
    // Legacy MD5 support (auto-migration to bcrypt)
    if (strlen($storedHash) === 32 && ctype_xdigit($storedHash) && hash_equals(strtolower($storedHash), md5($password))) {
        if ($userId && $conn) {
            $newHash = hashPassword($password);
            $stmt = $conn->prepare('UPDATE users SET password = ? WHERE user_id = ?');
            $stmt->bind_param('si', $newHash, $userId);
            $stmt->execute();
        }
        return true;
    }
    return false;
}

/** Hash secret tokens (reset tokens, teacher invitation tokens) using SHA-256 */
function hashResetToken(string $rawToken): string {
    return hash('sha256', $rawToken);
}

/** Determine the client IP address safely */
function getClientIp(): string {
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '0.0.0.0';
}

/**
 * Check if login is temporarily throttled for an email/IP combination.
 * FAILS CLOSED: throws RateLimitUnavailableException on DB errors instead of returning false.
 */
function isLoginRateLimited(mysqli $conn, string $email, string $ip, int $maxPerEmail = 5, int $windowSeconds = 900): bool {
    try {
        $emailNorm = strtolower(trim($email));

        $stmt = $conn->prepare('SELECT COUNT(*) AS cnt FROM login_attempts WHERE email = ? AND ip_address = ? AND attempted_at >= DATE_SUB(NOW(), INTERVAL ? SECOND)');
        $stmt->bind_param('ssi', $emailNorm, $ip, $windowSeconds);
        $stmt->execute();
        $cnt = (int)$stmt->get_result()->fetch_assoc()['cnt'];
        if ($cnt >= $maxPerEmail) {
            return true;
        }

        $ipStmt = $conn->prepare('SELECT COUNT(*) AS cnt FROM login_attempts WHERE ip_address = ? AND attempted_at >= DATE_SUB(NOW(), INTERVAL ? SECOND)');
        $ipStmt->bind_param('si', $ip, $windowSeconds);
        $ipStmt->execute();
        $ipCnt = (int)$ipStmt->get_result()->fetch_assoc()['cnt'];
        return $ipCnt >= ($maxPerEmail * 4);
    } catch (\Throwable $e) {
        logAppError('RATE_LIMIT_CHECK_FAIL_CLOSED', $e->getMessage());
        throw new RateLimitUnavailableException('Login rate-limit check failed.', 0, $e);
    }
}

/**
 * Record a failed login attempt.
 * FAILS CLOSED on insert failure; old-entry cleanup runs non-blockingly.
 */
function recordFailedLogin(mysqli $conn, string $email, string $ip): void {
    try {
        $emailNorm = strtolower(trim($email));
        $stmt = $conn->prepare('INSERT INTO login_attempts (email, ip_address) VALUES (?, ?)');
        $stmt->bind_param('ss', $emailNorm, $ip);
        $stmt->execute();
    } catch (\Throwable $e) {
        logAppError('RATE_LIMIT_RECORD_FAIL_CLOSED', $e->getMessage());
        throw new RateLimitUnavailableException('Unable to record login attempt.', 0, $e);
    }

    // Non-blocking cleanup so maintenance never interferes with auth
    try {
        $conn->query('DELETE FROM login_attempts WHERE attempted_at < DATE_SUB(NOW(), INTERVAL 24 HOUR)');
    } catch (\Throwable $e) {
        logAppError('RATE_LIMIT_PRUNE', $e->getMessage());
    }
}

/** Clear failed login attempts after successful authentication (best-effort) */
function clearFailedLogins(mysqli $conn, string $email, string $ip): void {
    try {
        $emailNorm = strtolower(trim($email));
        $stmt = $conn->prepare('DELETE FROM login_attempts WHERE email = ? AND ip_address = ?');
        $stmt->bind_param('ss', $emailNorm, $ip);
        $stmt->execute();
    } catch (\Throwable $e) {
        logAppError('RATE_LIMIT_CLEAR', $e->getMessage());
    }
}

/**
 * Check IP and account password-reset throttling limits (fails closed on DB error).
 *
 * @return array{ip_limited: bool, account_limited: bool, reason: ?string}
 */
function checkPasswordResetRateLimit(mysqli $conn, string $email, string $ip): array {
    $cooldownSec = max(1, (int)getAppConfig('RESET_COOLDOWN_SECONDS', 60));
    $maxPerAccount = max(1, (int)getAppConfig('RESET_MAX_PER_ACCOUNT', 5));
    $maxPerIp = max(1, (int)getAppConfig('RESET_MAX_PER_IP', 15));
    $emailNorm = strtolower(trim($email));

    try {
        $ipStmt = $conn->prepare('SELECT COUNT(*) AS cnt FROM password_reset_requests WHERE ip_address = ? AND requested_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)');
        $ipStmt->bind_param('s', $ip);
        $ipStmt->execute();
        if ((int)$ipStmt->get_result()->fetch_assoc()['cnt'] >= $maxPerIp) {
            return ['ip_limited' => true, 'account_limited' => false, 'reason' => 'ip_hourly_limit'];
        }

        if ($emailNorm !== '') {
            $cdStmt = $conn->prepare('SELECT COUNT(*) AS cnt FROM password_reset_requests WHERE email = ? AND requested_at >= DATE_SUB(NOW(), INTERVAL ? SECOND)');
            $cdStmt->bind_param('si', $emailNorm, $cooldownSec);
            $cdStmt->execute();
            if ((int)$cdStmt->get_result()->fetch_assoc()['cnt'] >= 1) {
                return ['ip_limited' => false, 'account_limited' => true, 'reason' => 'account_cooldown'];
            }

            $acctStmt = $conn->prepare('SELECT COUNT(*) AS cnt FROM password_reset_requests WHERE email = ? AND requested_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)');
            $acctStmt->bind_param('s', $emailNorm);
            $acctStmt->execute();
            if ((int)$acctStmt->get_result()->fetch_assoc()['cnt'] >= $maxPerAccount) {
                return ['ip_limited' => false, 'account_limited' => true, 'reason' => 'account_hourly_limit'];
            }
        }

        return ['ip_limited' => false, 'account_limited' => false, 'reason' => null];
    } catch (\Throwable $e) {
        logAppError('RESET_RATE_LIMIT_FAIL_CLOSED', $e->getMessage());
        throw new RateLimitUnavailableException('Password reset rate-limit check failed.', 0, $e);
    }
}

/** Record a password reset request and safely prune expired tokens/requests */
function recordPasswordResetRequest(mysqli $conn, string $email, string $ip): void {
    try {
        $emailNorm = strtolower(trim($email));
        $stmt = $conn->prepare('INSERT INTO password_reset_requests (email, ip_address) VALUES (?, ?)');
        $stmt->bind_param('ss', $emailNorm, $ip);
        $stmt->execute();
    } catch (\Throwable $e) {
        logAppError('RESET_RECORD_FAIL_CLOSED', $e->getMessage());
        throw new RateLimitUnavailableException('Unable to record password reset request.', 0, $e);
    }

    try {
        $conn->query('DELETE FROM password_reset_requests WHERE requested_at < DATE_SUB(NOW(), INTERVAL 24 HOUR)');
        $conn->query(
            "UPDATE users
             SET reset_token = NULL,
                 reset_expires = NULL,
                 reset_email_sent = 0,
                 reset_delivery_state = 'none',
                 reset_requested_at = NULL
             WHERE reset_expires IS NOT NULL AND reset_expires < NOW()"
        );
    } catch (\Throwable $e) {
        logAppError('RESET_PRUNE', $e->getMessage());
    }
}

/**
 * Conservatively classify an SMTP transport failure as either 'definite_failure'
 * (server/config affirmatively rejected before acceptance) or 'uncertain'
 * (timeout, dropped socket, interrupted post-transmission reply, or unknown error
 * where SMTP acceptance cannot be ruled out).
 */
function classifySmtpFailure(string $errorMessage, bool $dataStageReached = false, int $smtpCode = 0): string {
    $msg = strtolower(trim($errorMessage));

    // Any timeout, socket drop, EOF, or network interruption is ALWAYS uncertain
    $uncertainPatterns = [
        'timed out',
        'timeout',
        'connection reset',
        'broken pipe',
        'unexpected eof',
        'end of file',
        'eof',
        'lost connection',
        'socket closed',
        'gone away',
        'errno=10054',
        'errno=104',
        'errno=32',
        'simulated uncertain',
    ];
    foreach ($uncertainPatterns as $pat) {
        if ($msg !== '' && strpos($msg, $pat) !== false) {
            return 'uncertain';
        }
    }

    // If message transmission (DATA stage) already began, only an explicit 4xx/5xx server reply proves rejection
    if ($dataStageReached) {
        if ($smtpCode >= 400 && $smtpCode <= 599) {
            return 'definite_failure';
        }
        return 'uncertain';
    }

    // Explicit 4xx/5xx SMTP rejection code received before/outside uncertain network drop
    if ($smtpCode >= 400 && $smtpCode <= 599) {
        return 'definite_failure';
    }

    // Confirmed pre-transmission configuration, DNS, connect-refusal, auth, or recipient rejection
    $definitePatterns = [
        'no valid recipient',
        'smtp is not configured',
        'simulated smtp delivery failure',
        'could not authenticate',
        'authentication failed',
        'could not connect to smtp host',
        'failed to connect to server',
        'connection refused',
        'name or service not known',
        'getaddrinfo',
        'the following recipients failed',
        'from address failed',
        'invalid address',
    ];
    foreach ($definitePatterns as $pat) {
        if ($msg !== '' && strpos($msg, $pat) !== false) {
            return 'definite_failure';
        }
    }

    // Default conservatively to uncertain whenever SMTP non-acceptance cannot be established
    return 'uncertain';
}

/**
 * Record the post-SMTP password-reset delivery outcome with strict execution and
 * affected_rows verification. Never logs raw tokens or secrets.
 *
 * Accepts either a classified outcome string ('accepted'|'definite_failure'|'uncertain')
 * or a boolean (true => 'accepted', false => 'definite_failure').
 *
 * @param string|bool $mailResult
 * @return 'sent'|'sent_state_unconfirmed'|'mail_failed'|'delivery_uncertain'
 */
function finalizePasswordResetDeliveryState(mysqli $conn, int $userId, string $tokenHash, $mailResult): string {
    if (is_bool($mailResult)) {
        $outcome = $mailResult ? 'accepted' : 'definite_failure';
    } else {
        $outcome = (string)$mailResult;
    }

    if ($outcome === 'accepted') {
        try {
            $markSent = $conn->prepare(
                "UPDATE users
                 SET reset_email_sent = 1,
                     reset_delivery_state = 'sent'
                 WHERE user_id = ?
                   AND reset_token = ?
                   AND reset_delivery_state = 'pending'"
            );
            $markSent->bind_param('is', $userId, $tokenHash);
            $executed = $markSent->execute();
            $affected = (int)$markSent->affected_rows;
            if ($executed && $affected === 1) {
                return 'sent';
            }
            logAppError(
                'RESET_DELIVERY_STATE_UNCONFIRMED',
                'Post-SMTP delivery state update affected ' . $affected . ' row(s) for user_id=' . $userId
            );
            return 'sent_state_unconfirmed';
        } catch (\Throwable $e) {
            logAppError(
                'RESET_DELIVERY_STATE_UPDATE_ERROR',
                'Post-SMTP delivery state update failed for user_id=' . $userId . ': ' . $e->getMessage()
            );
            return 'sent_state_unconfirmed';
        }
    }

    if ($outcome === 'uncertain') {
        // Conservative rule: SMTP acceptance cannot be ruled out.
        // Preserve reset_token, reset_expires, and 'pending' state so a potentially delivered
        // link is NEVER invalidated automatically before expiration.
        logAppError(
            'RESET_DELIVERY_UNCERTAIN',
            'SMTP delivery outcome uncertain for user_id=' . $userId . '; preserving unexpired pending token.'
        );
        return 'delivery_uncertain';
    }

    // Confirmed definite failure: clear undelivered token and mark state 'failed' so a clean retry is allowed
    try {
        $clearUndelivered = $conn->prepare(
            "UPDATE users
             SET reset_token = NULL,
                 reset_expires = NULL,
                 reset_email_sent = 0,
                 reset_delivery_state = 'failed'
             WHERE user_id = ?
               AND reset_token = ?
               AND reset_delivery_state = 'pending'"
        );
        $clearUndelivered->bind_param('is', $userId, $tokenHash);
        $executed = $clearUndelivered->execute();
        if (!$executed || (int)$clearUndelivered->affected_rows !== 1) {
            logAppError(
                'RESET_FAILED_CLEANUP_MISMATCH',
                'Failed-mail cleanup affected ' . (int)$clearUndelivered->affected_rows . ' row(s) for user_id=' . $userId
            );
        }
    } catch (\Throwable $e) {
        logAppError(
            'RESET_FAILED_CLEANUP_ERROR',
            'Failed-mail cleanup error for user_id=' . $userId . ': ' . $e->getMessage()
        );
    }
    return 'mail_failed';
}

/**
 * Atomically claim, deliver, and record a password-reset token without holding a DB transaction
 * across SMTP network I/O.
 *
 * Security invariants:
 * - Never overwrites an unexpired 'sent' token.
 * - Never overwrites an unexpired 'pending' (in-flight or uncertain) token regardless of age;
 *   only expired tokens (reset_expires <= NOW()), 'none', or definite 'failed' states may be replaced.
 * - Checks execution AND affected_rows === 1 when recording delivery state after SMTP returns.
 * - Never logs raw reset tokens or secrets.
 *
 * @return array{status: 'sent'|'already_active'|'mail_failed'|'delivery_uncertain'|'sent_state_unconfirmed'|'claim_failed', reason: ?string}
 */
function issuePasswordResetWithDeliveryState(
    mysqli $conn,
    int $userId,
    string $email,
    string $fullName,
    bool $invalidateSessions = false,
    ?callable $mailer = null,
    ?mysqli $postMailConn = null
): array {
    $rawToken = bin2hex(random_bytes(32));
    $tokenHash = hashResetToken($rawToken);

    $sessionClause = $invalidateSessions ? ', session_version = session_version + 1' : '';
    $claimSql =
        "UPDATE users
         SET reset_token = ?,
             reset_expires = DATE_ADD(NOW(), INTERVAL 1 HOUR),
             reset_email_sent = 0,
             reset_delivery_state = 'pending',
             reset_requested_at = NOW()$sessionClause
         WHERE user_id = ?
           AND is_active = 1
           AND NOT (
               reset_token IS NOT NULL
               AND reset_expires > NOW()
               AND (
                   reset_delivery_state IN ('sent', 'pending')
                   OR reset_email_sent = 1
               )
           )";

    try {
        $claimStmt = $conn->prepare($claimSql);
        $claimStmt->bind_param('si', $tokenHash, $userId);
        $claimStmt->execute();
        $claimed = ((int)$claimStmt->affected_rows === 1);
    } catch (\Throwable $e) {
        logAppError('RESET_CLAIM_ERROR', 'Reset claim failed for user_id=' . $userId . ': ' . $e->getMessage());
        return ['status' => 'claim_failed', 'reason' => 'db_claim_error'];
    }

    if (!$claimed) {
        try {
            $chk = $conn->prepare(
                "SELECT is_active, reset_token, reset_expires, reset_email_sent, reset_delivery_state
                 FROM users
                 WHERE user_id = ?
                 LIMIT 1"
            );
            $chk->bind_param('i', $userId);
            $chk->execute();
            $row = $chk->get_result()->fetch_assoc();
            if ($row && (int)$row['is_active'] === 1 && !empty($row['reset_token'])) {
                return ['status' => 'already_active', 'reason' => (string)$row['reset_delivery_state']];
            }
        } catch (\Throwable $e) {
            logAppError('RESET_CLAIM_INSPECT_ERROR', $e->getMessage());
        }
        return ['status' => 'claim_failed', 'reason' => 'user_inactive_or_missing'];
    }

    // Perform SMTP / mail network I/O outside any open database transaction
    $mailFn = $mailer ?? 'notifyPasswordResetDetailed';
    $rawMailResult = $mailFn($email, $fullName, $rawToken);
    $mailOutcome = 'uncertain';
    $mailReason = null;
    if (is_array($rawMailResult)) {
        $mailOutcome = (string)($rawMailResult['outcome'] ?? 'uncertain');
        $mailReason = isset($rawMailResult['reason']) ? (string)$rawMailResult['reason'] : null;
    } elseif (is_bool($rawMailResult)) {
        $mailOutcome = $rawMailResult ? 'accepted' : 'definite_failure';
    } elseif (is_string($rawMailResult) && in_array($rawMailResult, ['accepted', 'definite_failure', 'uncertain'], true)) {
        $mailOutcome = $rawMailResult;
    }

    $finalStatus = finalizePasswordResetDeliveryState($postMailConn ?? $conn, $userId, $tokenHash, $mailOutcome);
    return [
        'status' => $finalStatus,
        'reason' => $finalStatus === 'sent' ? null : ($mailReason ?? $finalStatus),
    ];
}

/**
 * Explicitly authorized, audited manual invalidation of an active uncertain ('pending')
 * password-reset token by an administrator who has confirmed the user did not receive the link.
 */
function adminForceInvalidateUncertainReset(mysqli $conn, int $targetUserId, int $adminId): bool {
    try {
        $stmt = $conn->prepare(
            "UPDATE users
             SET reset_token = NULL,
                 reset_expires = NULL,
                 reset_email_sent = 0,
                 reset_delivery_state = 'none',
                 reset_requested_at = NULL
             WHERE user_id = ?
               AND is_active = 1
               AND reset_delivery_state = 'pending'"
        );
        $stmt->bind_param('i', $targetUserId);
        $ok = $stmt->execute();
        $affected = (int)$stmt->affected_rows;
        logSecurityEvent(
            'ADMIN_FORCE_INVALIDATE_UNCERTAIN_RESET',
            'admin_id=' . $adminId . ' target_user_id=' . $targetUserId . ' affected=' . $affected
        );
        return $ok && $affected === 1;
    } catch (\Throwable $e) {
        logAppError('ADMIN_FORCE_INVALIDATE_RESET_ERROR', 'target_user_id=' . $targetUserId . ': ' . $e->getMessage());
        return false;
    }
}

/**
 * Check public tracking IP rate limits (fails closed on DB error).
 * Returns true if the IP is currently throttled.
 */
function isTrackingRateLimited(mysqli $conn, string $ip): bool {
    $maxInvalid = max(1, (int)getAppConfig('TRACK_MAX_INVALID', 10));
    $maxTotal = max(1, (int)getAppConfig('TRACK_MAX_TOTAL', 30));
    $windowSeconds = max(60, (int)getAppConfig('TRACK_WINDOW_SECONDS', 900));

    try {
        $invStmt = $conn->prepare('SELECT COUNT(*) AS cnt FROM tracking_rate_limits WHERE ip_address = ? AND was_valid = 0 AND attempted_at >= DATE_SUB(NOW(), INTERVAL ? SECOND)');
        $invStmt->bind_param('si', $ip, $windowSeconds);
        $invStmt->execute();
        if ((int)$invStmt->get_result()->fetch_assoc()['cnt'] >= $maxInvalid) {
            return true;
        }

        $totStmt = $conn->prepare('SELECT COUNT(*) AS cnt FROM tracking_rate_limits WHERE ip_address = ? AND attempted_at >= DATE_SUB(NOW(), INTERVAL ? SECOND)');
        $totStmt->bind_param('si', $ip, $windowSeconds);
        $totStmt->execute();
        return (int)$totStmt->get_result()->fetch_assoc()['cnt'] >= $maxTotal;
    } catch (\Throwable $e) {
        logAppError('TRACK_RATE_LIMIT_FAIL_CLOSED', $e->getMessage());
        throw new RateLimitUnavailableException('Tracking rate-limit check failed.', 0, $e);
    }
}

/** Record a public tracking lookup attempt (fails closed on DB error) */
function recordTrackingAttempt(mysqli $conn, string $ip, bool $wasValid): void {
    try {
        $flag = $wasValid ? 1 : 0;
        $stmt = $conn->prepare('INSERT INTO tracking_rate_limits (ip_address, was_valid) VALUES (?, ?)');
        $stmt->bind_param('si', $ip, $flag);
        $stmt->execute();
    } catch (\Throwable $e) {
        logAppError('TRACK_RECORD_FAIL_CLOSED', $e->getMessage());
        throw new RateLimitUnavailableException('Unable to record tracking attempt.', 0, $e);
    }

    try {
        $conn->query('DELETE FROM tracking_rate_limits WHERE attempted_at < DATE_SUB(NOW(), INTERVAL 24 HOUR)');
    } catch (\Throwable $e) {
        logAppError('TRACK_PRUNE', $e->getMessage());
    }
}

// ============================================================
// CSRF PROTECTION
// ============================================================

/** Get (and lazily create) the session CSRF token */
function csrfToken(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return (string)$_SESSION['csrf_token'];
}

/** Return a hidden CSRF input field for forms */
function csrfField(): string {
    return '<input type="hidden" name="csrf_token" value="' . e(csrfToken()) . '">';
}

/** Validate the submitted POST CSRF token against the session token */
function csrfCheck(): bool {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        exit('Method not allowed.');
    }
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || empty($_SESSION['csrf_token']) || !hash_equals((string)$_SESSION['csrf_token'], $token)) {
        http_response_code(403);
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">'
            . '<title>Security Error - SWSC Complaint Portal</title>'
            . '<link href="' . e(CDN_BOOTSTRAP_CSS_URL) . '" rel="stylesheet" integrity="' . e(CDN_BOOTSTRAP_CSS_SRI) . '" crossorigin="anonymous"></head>'
            . '<body class="bg-light"><div class="container mt-5"><div class="alert alert-danger shadow-sm">'
            . '<h5 class="alert-heading">Invalid Security Token</h5>'
            . '<p class="mb-0">Your request could not be verified. Please go back, reload the page, and try again.</p>'
            . '</div></div></body></html>';
        exit();
    }
    return true;
}

// ============================================================
// COMPLAINT, TRACKING & FILTER HELPERS
// ============================================================

/**
 * Generate a human-readable Reference ID (e.g. CMP-4F8A2B1C).
 * Note: Reference IDs are for communication only; public tracking requires the 128-bit tracking_token.
 */
function generateTrackingId(mysqli $conn): string {
    for ($i = 0; $i < 10; $i++) {
        $tracking = 'CMP-' . strtoupper(bin2hex(random_bytes(4)));
        $check = $conn->prepare('SELECT complaint_id FROM complaints WHERE tracking_id = ?');
        $check->bind_param('s', $tracking);
        $check->execute();
        if ($check->get_result()->num_rows === 0) {
            return $tracking;
        }
    }
    return 'CMP-' . strtoupper(bin2hex(random_bytes(6)));
}

/** Generate a 128-bit (32 hex chars) cryptographically random private public-tracking token */
function generateTrackingToken(): string {
    return bin2hex(random_bytes(16));
}

/** Validate that a category_id exists in the categories table */
function validateCategoryExists(mysqli $conn, int $categoryId): bool {
    if ($categoryId <= 0) {
        return false;
    }
    $stmt = $conn->prepare('SELECT category_id FROM categories WHERE category_id = ?');
    $stmt->bind_param('i', $categoryId);
    $stmt->execute();
    return $stmt->get_result()->num_rows === 1;
}

/**
 * Atomically insert a complaint with unique tracking_id/tracking_token and initial history row.
 * Retries safely on duplicate-key race conditions (errno 1062).
 */
function createComplaintRecord(
    mysqli $conn,
    int $userId,
    int $categoryId,
    string $title,
    string $description,
    ?string $imagePath,
    string $priority,
    int $isAnonymous
): array {
    $maxAttempts = 5;
    for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
        $trackingId = generateTrackingId($conn);
        $trackingToken = generateTrackingToken();

        $conn->begin_transaction();
        try {
            $stmt = $conn->prepare(
                'INSERT INTO complaints (tracking_id, tracking_token, user_id, category_id, title, description, image_path, priority, is_anonymous) ' .
                'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->bind_param('ssiissssi', $trackingId, $trackingToken, $userId, $categoryId, $title, $description, $imagePath, $priority, $isAnonymous);
            $stmt->execute();
            $complaintId = (int)$stmt->insert_id;

            $hist = $conn->prepare(
                "INSERT INTO complaint_status_history (complaint_id, old_status, new_status, changed_by, remarks) VALUES (?, NULL, 'Pending', ?, 'Complaint submitted')"
            );
            $hist->bind_param('ii', $complaintId, $userId);
            $hist->execute();

            $conn->commit();
            return [
                'complaint_id'   => $complaintId,
                'tracking_id'    => $trackingId,
                'tracking_token' => $trackingToken,
            ];
        } catch (\mysqli_sql_exception $e) {
            $conn->rollback();
            if ($e->getCode() === 1062 && $attempt < $maxAttempts) {
                continue;
            }
            throw $e;
        }
    }
    throw new \RuntimeException('Unable to allocate a unique tracking ID.');
}

/** Shared complaint filter builder used by admin/complaints.php and admin/export.php */
function buildComplaintFilters(array $input): array {
    $where = '1=1';
    $params = [];
    $types = '';
    $active = [];

    $validStatuses = ['Pending', 'Under Review', 'In Progress', 'Resolved', 'Rejected'];
    $validPriorities = ['High', 'Medium', 'Low'];
    $validRoles = ['student', 'teacher'];

    $status = (string)($input['status'] ?? '');
    if (in_array($status, $validStatuses, true)) {
        $where .= ' AND c.status = ?';
        $params[] = $status;
        $types .= 's';
        $active['status'] = $status;
    }

    $priority = (string)($input['priority'] ?? '');
    if (in_array($priority, $validPriorities, true)) {
        $where .= ' AND c.priority = ?';
        $params[] = $priority;
        $types .= 's';
        $active['priority'] = $priority;
    }

    $role = (string)($input['role'] ?? '');
    if (in_array($role, $validRoles, true)) {
        $where .= ' AND u.role = ?';
        $params[] = $role;
        $types .= 's';
        $active['role'] = $role;
    }

    $dateFrom = trim((string)($input['date_from'] ?? ''));
    if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
        $where .= ' AND c.created_at >= ?';
        $params[] = $dateFrom . ' 00:00:00';
        $types .= 's';
        $active['date_from'] = $dateFrom;
    }

    $dateTo = trim((string)($input['date_to'] ?? ''));
    if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
        $where .= ' AND c.created_at <= ?';
        $params[] = $dateTo . ' 23:59:59';
        $types .= 's';
        $active['date_to'] = $dateTo;
    }

    $q = trim((string)($input['q'] ?? ''));
    if ($q !== '') {
        $where .= ' AND (c.tracking_id LIKE ? OR c.title LIKE ?)';
        $like = '%' . $q . '%';
        $params[] = $like;
        $params[] = $like;
        $types .= 'ss';
        $active['q'] = $q;
    }

    return [
        'where'  => $where,
        'types'  => $types,
        'params' => $params,
        'active' => $active,
    ];
}

/** Neutralize spreadsheet formula injection in CSV export cells */
function sanitizeCsvCell($value): string {
    $str = (string)($value ?? '');
    if ($str !== '' && preg_match('/^[\s]*[=+\-@\t\r]/', $str)) {
        return "'" . $str;
    }
    return $str;
}

function getStatusBadge(string $status): string {
    $badges = [
        'Pending'      => 'warning text-dark',
        'Under Review' => 'info text-dark',
        'In Progress'  => 'primary',
        'Resolved'     => 'success',
        'Rejected'     => 'danger',
    ];
    return '<span class="badge bg-' . ($badges[$status] ?? 'secondary') . '">' . e($status) . '</span>';
}

function getPriorityBadge(string $priority): string {
    $badges = [
        'High'   => 'danger',
        'Medium' => 'warning text-dark',
        'Low'    => 'success',
    ];
    return '<span class="badge bg-' . ($badges[$priority] ?? 'secondary') . '">' . e($priority) . '</span>';
}

// ============================================================
// CENTRALIZED PRIVATE IMAGE UPLOAD HANDLING (OUTSIDE WEB ROOT)
// ============================================================

/** Case-safe directory containment check (supports Windows and POSIX paths) */
function isPathInsideDirectory(string $candidatePath, string $directoryPath): bool {
    $normCand = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $candidatePath), DIRECTORY_SEPARATOR);
    $normDir = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $directoryPath), DIRECTORY_SEPARATOR);
    if ($normCand === '' || $normDir === '') {
        return false;
    }
    if (DIRECTORY_SEPARATOR === '\\') {
        $normCand = strtolower($normCand);
        $normDir = strtolower($normDir);
    }
    return $normCand === $normDir || strpos($normCand, $normDir . DIRECTORY_SEPARATOR) === 0;
}

/**
 * Resolve the configured private attachment storage directory OUTSIDE the public web root.
 * Fails safely (returns null) if configured inside PROJECT_ROOT or DOCUMENT_ROOT or not writable.
 */
function getPrivateUploadDir(bool $createIfMissing = true): ?string {
    $configured = trim((string)getAppConfig('UPLOAD_STORAGE_DIR', ''));
    if ($configured !== '') {
        $candidate = $configured;
    } else {
        // Default sibling outside web root (e.g. <parent-of-webroot>/swsc_cmp_storage/uploads)
        $candidate = dirname(dirname(PROJECT_ROOT)) . DIRECTORY_SEPARATOR . 'swsc_cmp_storage' . DIRECTORY_SEPARATOR . 'uploads';
    }

    $webRoots = [PROJECT_ROOT];
    $docRoot = realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? ''));
    if ($docRoot !== false && $docRoot !== '') {
        $webRoots[] = $docRoot;
    }

    foreach ($webRoots as $root) {
        if (isPathInsideDirectory($candidate, $root)) {
            logAppError('UPLOAD_STORAGE_INSECURE', 'Private upload storage directory must not reside inside the public web root.');
            return null;
        }
    }

    if (!is_dir($candidate)) {
        if (!$createIfMissing) {
            return null;
        }
        if (!@mkdir($candidate, 0750, true) && !is_dir($candidate)) {
            logAppError('UPLOAD_STORAGE_CREATE', 'Failed to create private upload storage directory.');
            return null;
        }
    }

    $resolved = realpath($candidate);
    if ($resolved === false || !is_dir($resolved) || !is_writable($resolved)) {
        logAppError('UPLOAD_STORAGE_UNWRITABLE', 'Private upload storage directory is unavailable or not writable.');
        return null;
    }

    foreach ($webRoots as $root) {
        if (isPathInsideDirectory($resolved, $root)) {
            logAppError('UPLOAD_STORAGE_INSECURE', 'Resolved private upload storage path points inside the public web root.');
            return null;
        }
    }

    return $resolved;
}

/**
 * Extract and strictly validate a server-generated attachment filename.
 * Rejects any directory traversal, slashes, or disallowed extensions.
 */
function normalizeAttachmentFilename(?string $storedPath): ?string {
    if ($storedPath === null || trim($storedPath) === '') {
        return null;
    }
    $clean = str_replace('\\', '/', trim($storedPath));
    $clean = preg_replace('#^(?:\.\./)+#', '', $clean);
    $clean = ltrim((string)$clean, '/');
    if (strpos($clean, '..') !== false) {
        return null;
    }
    if (strpos($clean, 'private/') === 0) {
        $filename = substr($clean, strlen('private/'));
    } elseif (strpos($clean, 'uploads/') === 0) {
        $filename = substr($clean, strlen('uploads/'));
    } else {
        $filename = $clean;
    }
    if ($filename === '' || strpos($filename, '/') !== false) {
        return null;
    }
    if (!preg_match('/^[a-zA-Z0-9_-]+\.(?:jpg|jpeg|png|gif|webp)$/i', $filename)) {
        return null;
    }
    return $filename;
}

/**
 * Validate and store an uploaded image into private storage outside the public web root.
 * Always distinguishes between no file uploaded vs upload/validation errors.
 *
 * @return array{status: 'none'|'ok'|'error', path: ?string, error: ?string}
 */
function handleImageUpload(string $fileKey): array {
    if (!isset($_FILES[$fileKey]) || !is_array($_FILES[$fileKey])) {
        return ['status' => 'none', 'path' => null, 'error' => null];
    }

    $file = $_FILES[$fileKey];
    $errorCode = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);

    if ($errorCode === UPLOAD_ERR_NO_FILE) {
        return ['status' => 'none', 'path' => null, 'error' => null];
    }

    if ($errorCode !== UPLOAD_ERR_OK) {
        $errorMessages = [
            UPLOAD_ERR_INI_SIZE   => 'Uploaded image exceeds the maximum allowed size of 2 MB.',
            UPLOAD_ERR_FORM_SIZE  => 'Uploaded image exceeds the maximum allowed size of 2 MB.',
            UPLOAD_ERR_PARTIAL    => 'Image upload was interrupted. Please try again.',
            UPLOAD_ERR_NO_TMP_DIR => 'Server temporary upload folder is unavailable.',
            UPLOAD_ERR_CANT_WRITE => 'Server failed to store the uploaded image.',
            UPLOAD_ERR_EXTENSION  => 'Image upload was blocked by server configuration.',
        ];
        return [
            'status' => 'error',
            'path'   => null,
            'error'  => $errorMessages[$errorCode] ?? 'Image upload failed. Please try again.',
        ];
    }

    $tmpName = (string)($file['tmp_name'] ?? '');
    if ($tmpName === '' || !is_uploaded_file($tmpName)) {
        return ['status' => 'error', 'path' => null, 'error' => 'Invalid upload source.'];
    }

    $size = (int)($file['size'] ?? 0);
    if ($size <= 0) {
        return ['status' => 'error', 'path' => null, 'error' => 'Uploaded image file is empty.'];
    }
    if ($size > 2 * 1024 * 1024) {
        return ['status' => 'error', 'path' => null, 'error' => 'File is too large. Maximum allowed image size is 2 MB.'];
    }

    $originalName = basename((string)($file['name'] ?? ''));
    if (preg_match('/\.(php\d?|phtml|phar|pl|py|cgi|sh|exe|bat|cmd|asp|aspx|jsp|html?|js|svg)\./i', $originalName)) {
        return ['status' => 'error', 'path' => null, 'error' => 'Disallowed filename pattern detected. Please rename the image and try again.'];
    }

    $allowed = [
        'jpg'  => ['mime' => 'image/jpeg', 'type' => IMAGETYPE_JPEG],
        'jpeg' => ['mime' => 'image/jpeg', 'type' => IMAGETYPE_JPEG],
        'png'  => ['mime' => 'image/png',  'type' => IMAGETYPE_PNG],
        'gif'  => ['mime' => 'image/gif',  'type' => IMAGETYPE_GIF],
        'webp' => ['mime' => 'image/webp', 'type' => IMAGETYPE_WEBP],
    ];

    $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    if (!isset($allowed[$ext])) {
        return ['status' => 'error', 'path' => null, 'error' => 'Invalid file format. Allowed formats: JPEG, PNG, GIF, or WebP.'];
    }

    $finfo = new \finfo(FILEINFO_MIME_TYPE);
    $detectedMime = (string)$finfo->file($tmpName);
    if ($detectedMime !== $allowed[$ext]['mime']) {
        return ['status' => 'error', 'path' => null, 'error' => 'File content does not match an allowed image type (JPEG, PNG, GIF, or WebP).'];
    }

    $imgInfo = @getimagesize($tmpName);
    if ($imgInfo === false || (int)($imgInfo[0] ?? 0) <= 0 || (int)($imgInfo[1] ?? 0) <= 0 || (int)($imgInfo[2] ?? 0) !== $allowed[$ext]['type']) {
        return ['status' => 'error', 'path' => null, 'error' => 'Uploaded file is not a valid image.'];
    }

    $privateDir = getPrivateUploadDir(true);
    if ($privateDir === null) {
        return ['status' => 'error', 'path' => null, 'error' => 'Attachment storage is not available. Please contact an administrator.'];
    }

    $canonicalExt = ($ext === 'jpeg') ? 'jpg' : $ext;
    $randomName = time() . '_' . bin2hex(random_bytes(10)) . '.' . $canonicalExt;
    $absoluteTarget = $privateDir . DIRECTORY_SEPARATOR . $randomName;

    if (!move_uploaded_file($tmpName, $absoluteTarget)) {
        logAppError('UPLOAD_MOVE', 'move_uploaded_file failed for ' . $randomName);
        return ['status' => 'error', 'path' => null, 'error' => 'Failed to save uploaded image.'];
    }
    @chmod($absoluteTarget, 0640);

    return [
        'status' => 'ok',
        'path'   => 'private/' . $randomName,
        'error'  => null,
    ];
}

/** Backward-compatible wrapper around handleImageUpload() */
function saveUploadedImage(string $fileKey, string $destDir = 'private') {
    $res = handleImageUpload($fileKey);
    if ($res['status'] === 'none') {
        return null;
    }
    return $res['status'] === 'ok' ? $res['path'] : false;
}

/** Normalize stored attachment reference (supports private/ and legacy uploads/ paths) */
function normalizeUploadPath(?string $storedPath): ?string {
    $filename = normalizeAttachmentFilename($storedPath);
    if ($filename === null) {
        return null;
    }
    $clean = str_replace('\\', '/', trim((string)$storedPath));
    if (strpos($clean, 'private/') === 0) {
        return 'private/' . $filename;
    }
    return 'uploads/' . $filename;
}

/**
 * Resolve a stored attachment reference to an absolute file path inside private storage
 * (with read-only fallback to legacy PROJECT_ROOT/uploads for un-migrated files).
 */
function resolveStoredAttachmentPath(?string $storedPath): ?string {
    $filename = normalizeAttachmentFilename($storedPath);
    if ($filename === null) {
        return null;
    }

    $privateDir = getPrivateUploadDir(false);
    if ($privateDir !== null) {
        $cand = $privateDir . DIRECTORY_SEPARATOR . $filename;
        $real = realpath($cand);
        if ($real !== false && isPathInsideDirectory($real, $privateDir) && is_file($real)) {
            return $real;
        }
    }

    // Legacy fallback for un-migrated files still under PROJECT_ROOT/uploads (direct HTTP access blocked)
    $clean = str_replace('\\', '/', trim((string)$storedPath));
    if (strpos($clean, 'private/') !== 0) {
        $legacyRoot = realpath(PROJECT_ROOT . DIRECTORY_SEPARATOR . 'uploads');
        if ($legacyRoot !== false) {
            $candLegacy = $legacyRoot . DIRECTORY_SEPARATOR . $filename;
            $realLegacy = realpath($candLegacy);
            if ($realLegacy !== false && isPathInsideDirectory($realLegacy, $legacyRoot) && is_file($realLegacy)) {
                return $realLegacy;
            }
        }
    }

    return null;
}

/** Build the authorized attachment endpoint URL for a complaint */
function attachmentEndpointUrl(int $complaintId, string $prefix = ''): string {
    return $prefix . 'attachment.php?id=' . $complaintId;
}

/** Safely delete a stored upload file only inside private storage or legacy uploads directory */
function deleteStoredUpload(?string $storedPath): void {
    $resolved = resolveStoredAttachmentPath($storedPath);
    if ($resolved !== null && is_file($resolved)) {
        unlink($resolved);
    }
}

// ============================================================
// EMAIL FUNCTIONS (PHPMailer + SMTP, with Test/Log Transport)
// ============================================================

function sanitizeEmailHeader(string $value): string {
    return trim(str_replace(["\r", "\n", "\0"], '', $value));
}

function emailTemplate(string $title, string $intro, string $bodyHtml, string $buttonText = '', string $buttonUrl = ''): string {
    $safeTitle = e($title);
    $safeIntro = e($intro);
    $button = '';
    if ($buttonText !== '' && $buttonUrl !== '') {
        $button = "<p style='text-align:center;margin:30px 0;'>
            <a href='" . e($buttonUrl) . "' style='background:#0d6efd;color:#ffffff;text-decoration:none;padding:12px 28px;border-radius:6px;font-weight:bold;display:inline-block;'>" . e($buttonText) . "</a>
        </p>";
    }
    return "
    <!DOCTYPE html>
    <html>
    <body style='margin:0;padding:0;background:#f5f6f8;font-family:Arial,Helvetica,sans-serif;'>
      <table role='presentation' width='100%' cellpadding='0' cellspacing='0' style='background:#f5f6f8;padding:20px;'>
        <tr><td align='center'>
          <table role='presentation' width='600' cellpadding='0' cellspacing='0' style='max-width:600px;width:100%;background:#ffffff;border-radius:10px;overflow:hidden;'>
            <tr>
              <td style='background:#0d6efd;padding:22px 30px;'>
                <h2 style='color:#ffffff;margin:0;font-size:20px;'>&#128737; SWSC Complaint Portal</h2>
              </td>
            </tr>
            <tr>
              <td style='padding:30px;'>
                <h3 style='color:#1a1a2e;margin:0 0 6px;'>$safeTitle</h3>
                <p style='color:#666;font-size:13px;margin:0 0 20px;'>$safeIntro</p>
                <div style='background:#f8f9fa;border-left:4px solid #0d6efd;padding:16px 20px;border-radius:4px;font-size:14px;line-height:1.7;color:#333;'>
                  $bodyHtml
                </div>
                $button
                <p style='color:#999;font-size:12px;line-height:1.6;margin:24px 0 0;'>
                  Southwestern State College, Kathmandu.<br>
                  This is an automated message. Please do not reply to this email.
                </p>
              </td>
            </tr>
          </table>
        </td></tr>
      </table>
    </body>
    </html>";
}

/** Resolve SMTP encryption mode (supports SWSC_MAIL_ENCRYPTION and legacy SWSC_MAIL_SMTP_SECURE) */
function getMailEncryption(): string {
    $enc = getenv('SWSC_MAIL_ENCRYPTION');
    if ($enc !== false && trim($enc) !== '') {
        return strtolower(trim($enc));
    }
    return strtolower((string)getAppConfig('MAIL_SMTP_SECURE', 'tls'));
}

/** Resolve SMTP From address (supports SWSC_MAIL_FROM_ADDRESS, SWSC_MAIL_FROM, MAIL_FROM, or MAIL_USERNAME) */
function getMailFromAddress(string $fallback = ''): string {
    foreach (['SWSC_MAIL_FROM_ADDRESS', 'SWSC_MAIL_FROM'] as $envName) {
        $v = getenv($envName);
        if ($v !== false && trim((string)$v) !== '') {
            return trim((string)$v);
        }
    }
    $cfg = trim((string)getAppConfig('MAIL_FROM', ''));
    return $cfg !== '' ? $cfg : $fallback;
}

/**
 * Detailed email sender returning classified SMTP outcome:
 *   - 'accepted': SMTP server accepted message for processing (does not guarantee final inbox delivery)
 *   - 'definite_failure': confirmed configuration, auth, recipient, or pre-acceptance SMTP rejection
 *   - 'uncertain': timeout, dropped socket, interrupted post-transmission reply, or ambiguous exception
 *
 * Supports SWSC_MAIL_MODE=log, SWSC_MAIL_MODE=fail, SWSC_MAIL_MODE=uncertain, and smtp.
 *
 * @return array{outcome: 'accepted'|'definite_failure'|'uncertain', reason: ?string}
 */
function sendEmailDetailed(string $to, string $subject, string $body): array {
    $safeSubject = sanitizeEmailHeader($subject);
    $recipients = array_values(array_filter(
        array_map('trim', explode(',', $to)),
        fn(string $addr): bool => (bool)filter_var($addr, FILTER_VALIDATE_EMAIL)
    ));

    if (count($recipients) === 0) {
        logMailFailure($to, $safeSubject, 'No valid recipient addresses.');
        return ['outcome' => 'definite_failure', 'reason' => 'invalid_recipient'];
    }

    $plainText = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($body), ENT_QUOTES, 'UTF-8')) ?? '');
    $mailMode = strtolower((string)getAppConfig('MAIL_MODE', 'smtp'));

    if ($mailMode === 'log') {
        $dir = PROJECT_ROOT . '/logs';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $entry = [
            'timestamp' => date('c'),
            'to'        => $recipients,
            'subject'   => $safeSubject,
            'html'      => $body,
            'text'      => $plainText,
        ];
        file_put_contents($dir . '/test_emails.jsonl', json_encode($entry) . PHP_EOL, FILE_APPEND | LOCK_EX);
        return ['outcome' => 'accepted', 'reason' => null];
    }

    if ($mailMode === 'fail') {
        logMailFailure(implode(', ', $recipients), $safeSubject, 'Simulated SMTP delivery failure (SWSC_MAIL_MODE=fail).');
        return ['outcome' => 'definite_failure', 'reason' => 'simulated_failure'];
    }

    if ($mailMode === 'uncertain') {
        logMailFailure(implode(', ', $recipients), $safeSubject, 'Simulated uncertain SMTP timeout/interruption (SWSC_MAIL_MODE=uncertain).');
        return ['outcome' => 'uncertain', 'reason' => 'simulated_uncertain'];
    }

    $mailHost = (string)getAppConfig('MAIL_HOST', '');
    $mailPort = (int)getAppConfig('MAIL_PORT', 587);
    $mailAuth = filter_var(getAppConfig('MAIL_SMTP_AUTH', true), FILTER_VALIDATE_BOOLEAN);
    $mailUser = (string)getAppConfig('MAIL_USERNAME', '');
    $mailPass = (string)getAppConfig('MAIL_PASSWORD', '');
    $mailSecure = getMailEncryption();
    $mailFrom = getMailFromAddress($mailUser);
    $mailFromName = (string)getAppConfig('MAIL_FROM_NAME', 'SWSC Complaint Portal');

    if ($mailHost === '' || ($mailAuth && ($mailUser === '' || $mailPass === ''))) {
        logMailFailure(implode(', ', $recipients), $safeSubject, 'SMTP is not configured (missing host, username, or password).');
        return ['outcome' => 'definite_failure', 'reason' => 'smtp_not_configured'];
    }

    require_once PROJECT_ROOT . '/mailer/PHPMailer.php';
    require_once PROJECT_ROOT . '/mailer/SMTP.php';
    require_once PROJECT_ROOT . '/mailer/Exception.php';

    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host       = $mailHost;
        $mail->SMTPAuth   = $mailAuth;
        $mail->Username   = $mailUser;
        $mail->Password   = $mailPass;
        $mail->SMTPSecure = $mailSecure;
        $mail->Port       = $mailPort;
        $mail->Timeout    = 10;
        $mail->SMTPOptions = [
            'ssl' => [
                'verify_peer'       => true,
                'verify_peer_name'  => true,
                'allow_self_signed' => false,
            ],
        ];

        $mail->setFrom($mailFrom, $mailFromName);
        foreach ($recipients as $r) {
            $mail->addAddress($r);
        }

        $mail->isHTML(true);
        $mail->CharSet = 'UTF-8';
        $mail->Subject = $safeSubject;
        $mail->Body    = $body;
        $mail->AltBody = $plainText;

        if (!$mail->send()) {
            $err = $mail->ErrorInfo ?: 'send() returned false';
            $smtpCode = 0;
            $dataStage = (stripos($err, 'data not accepted') !== false || stripos($err, 'end of data') !== false);
            $smtpInst = $mail->getSMTPInstance();
            if ($smtpInst !== null) {
                $smtpErr = $smtpInst->getError();
                $smtpCode = (int)($smtpErr['smtp_code'] ?? 0);
            }
            $classification = classifySmtpFailure($err, $dataStage, $smtpCode);
            logMailFailure(implode(', ', $recipients), $safeSubject, $err . ' [classification=' . $classification . ']');
            return ['outcome' => $classification, 'reason' => $classification];
        }
        return ['outcome' => 'accepted', 'reason' => null];
    } catch (\PHPMailer\PHPMailer\Exception $e) {
        $err = $mail->ErrorInfo ?: $e->getMessage();
        $smtpCode = 0;
        $dataStage = (stripos($err, 'data not accepted') !== false || stripos($err, 'end of data') !== false);
        $smtpInst = $mail->getSMTPInstance();
        if ($smtpInst !== null) {
            $smtpErr = $smtpInst->getError();
            $smtpCode = (int)($smtpErr['smtp_code'] ?? 0);
        }
        $classification = classifySmtpFailure($err, $dataStage, $smtpCode);
        logMailFailure(implode(', ', $recipients), $safeSubject, $err . ' [classification=' . $classification . ']');
        return ['outcome' => $classification, 'reason' => $classification];
    } catch (\Throwable $e) {
        logMailFailure(implode(', ', $recipients), $safeSubject, $e->getMessage() . ' [classification=uncertain]');
        return ['outcome' => 'uncertain', 'reason' => 'unexpected_transport_error'];
    }
}

/**
 * Core email sender using PHPMailer + SMTP (boolean compatibility wrapper around sendEmailDetailed).
 */
function sendEmail(string $to, string $subject, string $body): bool {
    $res = sendEmailDetailed($to, $subject, $body);
    return $res['outcome'] === 'accepted';
}

/** Append a failed-send line to logs/mail_errors.log (never storing secrets) */
function logMailFailure(string $to, string $subject, string $error): void {
    $dir = PROJECT_ROOT . '/logs';
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    $safeTo = sanitizeSecretFromLog($to);
    $safeSubject = sanitizeSecretFromLog($subject);
    $safeError = sanitizeSecretFromLog($error);
    $line = '[' . date('Y-m-d H:i:s') . "] To: $safeTo | Subject: $safeSubject | Error: $safeError" . PHP_EOL;
    file_put_contents($dir . '/mail_errors.log', $line, FILE_APPEND | LOCK_EX);
}

/** Return the most recent mail error log lines (for the admin email test page) */
function lastMailErrors(int $lines = 20): array {
    $file = PROJECT_ROOT . '/logs/mail_errors.log';
    if (!is_file($file)) {
        return [];
    }
    $content = (string)file_get_contents($file);
    $arr = array_values(array_filter(array_map('trim', explode(PHP_EOL, $content))));
    return array_slice($arr, -$lines);
}

function getBaseUrl(): string {
    return rtrim((string)getAppConfig('BASE_URL', 'http://localhost/swsc_cmp'), '/');
}

function sendWelcomeEmail(string $email, string $fullName): bool {
    $subject = 'Welcome to SWSC Complaint Portal';
    $bodyHtml = "<p>Dear <strong>" . e($fullName) . "</strong>,</p>
        <p>Your account has been created successfully on the SWSC Complaint Portal.</p>
        <p>You can now login and submit complaints about classroom, Wi-Fi, faculty, examination or any other college-related issues. Every complaint receives a <strong>Reference ID</strong> and a private <strong>Tracking Token</strong> so you can securely check its progress.</p>";
    $body = emailTemplate('Welcome to SWSC Complaint Portal', 'Thanks for registering.', $bodyHtml, 'Login to Your Account', getBaseUrl() . '/login.php');
    return sendEmail($email, $subject, $body);
}

function notifyUserNewComplaint(string $email, string $fullName, string $trackingId, string $title, string $priority, string $category, string $trackingToken = ''): bool {
    $subject = "Complaint Received - $trackingId";
    $tokenRow = $trackingToken !== ''
        ? "<tr><td style='padding:4px 12px 4px 0;color:#666;'>Private Tracking Token</td><td style='padding:4px 0;'><code>" . e($trackingToken) . "</code></td></tr>"
        : '';
    $bodyHtml = "<p>Dear <strong>" . e($fullName) . "</strong>,</p>
        <p>Your complaint has been submitted successfully. Keep your <strong>Private Tracking Token</strong> confidential &mdash; it is required to check status on the public tracking page (the short Reference ID alone cannot be used for public lookup).</p>
        <table style='font-size:14px;'>
            <tr><td style='padding:4px 12px 4px 0;color:#666;'>Reference ID</td><td style='padding:4px 0;'><strong>" . e($trackingId) . "</strong></td></tr>
            $tokenRow
            <tr><td style='padding:4px 12px 4px 0;color:#666;'>Title</td><td style='padding:4px 0;'>" . e($title) . "</td></tr>
            <tr><td style='padding:4px 12px 4px 0;color:#666;'>Category</td><td style='padding:4px 0;'>" . e($category) . "</td></tr>
            <tr><td style='padding:4px 12px 4px 0;color:#666;'>Priority</td><td style='padding:4px 0;'>" . e($priority) . "</td></tr>
            <tr><td style='padding:4px 12px 4px 0;color:#666;'>Status</td><td style='padding:4px 0;'>Pending</td></tr>
        </table>";
    $body = emailTemplate('Complaint Received', 'Your complaint is now in the queue.', $bodyHtml, 'Open Tracking Page', getBaseUrl() . '/track.php');
    return sendEmail($email, $subject, $body);
}

function notifyUserComplaintUpdated(string $email, string $fullName, string $trackingId, string $title): bool {
    $subject = "Complaint Updated - $trackingId";
    $pendingPill = "<span style='display:inline-block;padding:2px 8px;border-radius:4px;background:#ffc107;color:#212529;font-weight:bold;font-size:12px;'>Pending</span>";
    $bodyHtml = "<p>Dear <strong>" . e($fullName) . "</strong>,</p>
        <p>Your complaint <strong>" . e($trackingId) . "</strong> &mdash; &ldquo;" . e($title) . "&rdquo; has been updated by you.</p>
        <p>The changes are saved and the complaint remains $pendingPill until an admin reviews it.</p>
        <p>You can view the latest details anytime by logging in or entering your Private Tracking Token on the tracking page.</p>";
    $body = emailTemplate('Complaint Updated', 'Your complaint details have been changed.', $bodyHtml, 'Open Tracking Page', getBaseUrl() . '/track.php');
    return sendEmail($email, $subject, $body);
}

function notifyAdminNewComplaint(string $trackingId, string $title, string $priority): bool {
    $subject = "New Complaint Submitted - $trackingId";
    $bodyHtml = "<p>A new complaint has been submitted by a user.</p>
        <p><strong>Reference ID:</strong> " . e($trackingId) . "<br>
        <strong>Title:</strong> " . e($title) . "<br>
        <strong>Priority:</strong> " . e($priority) . "</p>
        <p>Please login to the admin panel to review it.</p>";
    $body = emailTemplate('New Complaint Received', 'Action may be required.', $bodyHtml, 'Go to Admin Dashboard', getBaseUrl() . '/admin/dashboard.php');
    return sendEmail((string)getAppConfig('ADMIN_EMAILS', ''), $subject, $body);
}

function notifyUserStatusChange(string $email, string $fullName, string $trackingId, string $title, string $status, string $publicMessage = ''): bool {
    $subject = "Complaint Status Updated - $trackingId";
    $bodyHtml = "<p>Dear <strong>" . e($fullName) . "</strong>,</p>
        <p>The status of your complaint <strong>" . e($trackingId) . "</strong> has been updated.</p>
        <p><strong>Complaint:</strong> " . e($title) . "<br>
        <strong>New Status:</strong> <span style='color:#0d6efd;font-weight:bold;'>" . e($status) . "</span></p>" .
        ($publicMessage !== '' ? "<p><strong>Resolution Update:</strong> " . nl2br(e($publicMessage)) . "</p>" : '') .
        "<p>You can track live progress anytime by logging in or using your Private Tracking Token.</p>";
    $body = emailTemplate('Complaint Status Updated', 'Progress update on your complaint.', $bodyHtml, 'Open Tracking Page', getBaseUrl() . '/track.php');
    return sendEmail($email, $subject, $body);
}

/**
 * Send password-reset email and return classified SMTP delivery outcome.
 *
 * @return array{outcome: 'accepted'|'definite_failure'|'uncertain', reason: ?string}
 */
function notifyPasswordResetDetailed(string $email, string $fullName, string $token): array {
    $resetLink = getBaseUrl() . '/reset_password.php?token=' . urlencode($token);
    $subject = 'Password Reset - SWSC Complaint Portal';
    $bodyHtml = "<p>Dear <strong>" . e($fullName) . "</strong>,</p>
        <p>We received a request to reset your password. Click the button below to choose a new password.</p>
        <p>This link is valid for <strong>1 hour</strong> and can only be used once. Completing a reset will sign out all existing sessions.</p>";
    $body = emailTemplate('Password Reset Request', 'No changes until you reset it.', $bodyHtml, 'Reset Password', $resetLink);
    return sendEmailDetailed($email, $subject, $body);
}

function notifyPasswordReset(string $email, string $fullName, string $token): bool {
    $res = notifyPasswordResetDetailed($email, $fullName, $token);
    return $res['outcome'] === 'accepted';
}

function notifyTeacherInvitation(string $email, string $fullName, string $token): bool {
    $inviteLink = getBaseUrl() . '/accept_invite.php?token=' . urlencode($token);
    $subject = 'Teacher Account Invitation - SWSC Complaint Portal';
    $bodyHtml = "<p>Dear <strong>" . e($fullName) . "</strong>,</p>
        <p>An administrator at Southwestern State College has invited you to activate a <strong>Teacher</strong> account on the SWSC Complaint Portal.</p>
        <p>Click the button below to set your own password and activate your account. This invitation link is single-use and valid for <strong>24 hours</strong>.</p>";
    $body = emailTemplate('Teacher Account Invitation', 'Set your password to activate your account.', $bodyHtml, 'Activate Teacher Account', $inviteLink);
    return sendEmail($email, $subject, $body);
}
