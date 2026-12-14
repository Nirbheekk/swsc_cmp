<?php
declare(strict_types=1);

/**
 * Automated PHP unit tests for core security primitives and fail-safe rate limiting.
 * Runs exclusively against SWSC_DB_NAME=swsc_cmp_test_db (never the live database).
 */

putenv('SWSC_DB_NAME=' . (getenv('SWSC_DB_NAME') ?: 'swsc_cmp_test_db'));
putenv('SWSC_MAIL_MODE=log');

require_once __DIR__ . '/../../includes/db.php';

if (DB_NAME === 'swsc_cmp_db') {
    fwrite(STDERR, "REFUSING TO RUN UNIT TESTS AGAINST LIVE DATABASE swsc_cmp_db\n");
    exit(1);
}

$passed = 0;
$failed = 0;

function assertTrue(bool $cond, string $name): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "  PASS: $name\n";
    } else {
        $failed++;
        echo "  FAIL: $name\n";
    }
}

echo "Running PHP security unit tests against DB=" . DB_NAME . "...\n";

// 1. Password strength policy
assertTrue(validatePasswordStrength('short1') !== null, 'Rejects password under 8 characters');
assertTrue(validatePasswordStrength('onlyletters') !== null, 'Rejects password without digits');
assertTrue(validatePasswordStrength('12345678') !== null, 'Rejects password without letters');
assertTrue(validatePasswordStrength('SecurePass1') === null, 'Accepts strong alphanumeric password');

// 2. CSV formula sanitization
assertTrue(sanitizeCsvCell('=SUM(A1:A2)') === "'=SUM(A1:A2)", 'Neutralizes leading = formula');
assertTrue(sanitizeCsvCell('+1+1') === "'+1+1", 'Neutralizes leading + formula');
assertTrue(sanitizeCsvCell('-2+3') === "'-2+3", 'Neutralizes leading - formula');
assertTrue(sanitizeCsvCell('@CMD') === "'@CMD", 'Neutralizes leading @ formula');
assertTrue(sanitizeCsvCell('Normal title') === 'Normal title', 'Preserves normal CSV text');

// 3. Upload path traversal normalization
assertTrue(normalizeUploadPath('../uploads/abc.png') === 'uploads/abc.png', 'Normalizes legacy ../uploads/ path');
assertTrue(normalizeUploadPath('uploads/../../etc/passwd') === null, 'Rejects path traversal in upload path');
assertTrue(normalizeUploadPath('/etc/passwd') === null, 'Rejects absolute path outside uploads');

// 4. Token hashing
$rawTok = bin2hex(random_bytes(32));
$hashedTok = hashResetToken($rawTok);
assertTrue(strlen($hashedTok) === 64 && $hashedTok !== $rawTok, 'hashResetToken returns 64-char SHA-256 hex distinct from raw token');

// 5. Normal login rate limiting (email limit = 5, IP limit = 20) + recovery
$testIp = '198.51.100.77';
$testEmail = 'unit.throttle@test.swsc.local';
$conn->query("DELETE FROM login_attempts WHERE ip_address = '198.51.100.77'");

assertTrue(isLoginRateLimited($conn, $testEmail, $testIp) === false, 'Healthy DB starts not rate-limited');
for ($i = 0; $i < 5; $i++) {
    recordFailedLogin($conn, $testEmail, $testIp);
}
assertTrue(isLoginRateLimited($conn, $testEmail, $testIp) === true, 'Email-specific login limit triggers at 5 attempts');
assertTrue(isLoginRateLimited($conn, 'other@test.swsc.local', $testIp) === false, 'Other email on same IP not blocked at 5 attempts');

for ($i = 0; $i < 15; $i++) {
    recordFailedLogin($conn, "ipfill{$i}@test.swsc.local", $testIp);
}
assertTrue(isLoginRateLimited($conn, 'brandnew@test.swsc.local', $testIp) === true, 'IP-wide login limit triggers at 20 attempts');
$conn->query("DELETE FROM login_attempts WHERE ip_address = '198.51.100.77'");

// 6. Fail-closed behavior on DB errors for ALL rate limiters
$brokenConn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
$brokenConn->close();

$threwLoginCheck = false;
try {
    isLoginRateLimited($brokenConn, $testEmail, $testIp);
} catch (RateLimitUnavailableException $e) {
    $threwLoginCheck = true;
}
assertTrue($threwLoginCheck, 'isLoginRateLimited fails CLOSED (throws RateLimitUnavailableException) on DB error');

$threwLoginRecord = false;
try {
    recordFailedLogin($brokenConn, $testEmail, $testIp);
} catch (RateLimitUnavailableException $e) {
    $threwLoginRecord = true;
}
assertTrue($threwLoginRecord, 'recordFailedLogin fails CLOSED on DB error');

$threwResetCheck = false;
try {
    checkPasswordResetRateLimit($brokenConn, $testEmail, $testIp);
} catch (RateLimitUnavailableException $e) {
    $threwResetCheck = true;
}
assertTrue($threwResetCheck, 'checkPasswordResetRateLimit fails CLOSED on DB error');

$threwTrackCheck = false;
try {
    isTrackingRateLimited($brokenConn, $testIp);
} catch (RateLimitUnavailableException $e) {
    $threwTrackCheck = true;
}
assertTrue($threwTrackCheck, 'isTrackingRateLimited fails CLOSED on DB error');

// 7. Recovery after DB availability returns
assertTrue(isLoginRateLimited($conn, $testEmail, $testIp) === false, 'Rate limiter recovers cleanly when healthy DB connection returns');

echo "\nUnit test summary: PASSED=$passed FAILED=$failed\n";
exit($failed > 0 ? 1 : 0);
