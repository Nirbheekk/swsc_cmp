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

// 8. Atomic password-reset token consumption & true parallel two-process concurrency test
$raceEmail = 'unit.reset.race.' . bin2hex(random_bytes(4)) . '@test.swsc.local';
$initHash = hashPassword('InitialPass1');
$rawRaceToken = bin2hex(random_bytes(32));
$raceTokenHash = hashResetToken($rawRaceToken);

$insRace = $conn->prepare("INSERT INTO users (full_name, email, password, phone, role, reset_token, reset_expires, session_version, is_active) VALUES ('Race User', ?, ?, '9841009999', 'student', ?, DATE_ADD(NOW(), INTERVAL 1 HOUR), 1, 1)");
$insRace->bind_param('sss', $raceEmail, $initHash, $raceTokenHash);
$insRace->execute();
$raceUid = (int)$insRace->insert_id;

$workerScript = sprintf(
    'putenv("SWSC_DB_NAME=%s"); require %s; ' .
    '$h = hashPassword("RaceNewPass9"); $uid = %d; $th = %s; ' .
    '$conn->begin_transaction(); ' .
    '$u = $conn->prepare("UPDATE users SET password = ?, reset_token = NULL, reset_expires = NULL, session_version = session_version + 1 WHERE user_id = ? AND reset_token = ? AND reset_expires > NOW() AND is_active = 1"); ' .
    '$u->bind_param("sis", $h, $uid, $th); $u->execute(); $aff = $u->affected_rows; ' .
    'if ($aff === 1) { $conn->commit(); } else { $conn->rollback(); } echo "AFFECTED=" . $aff;',
    DB_NAME,
    var_export(realpath(__DIR__ . '/../../includes/db.php'), true),
    $raceUid,
    var_export($raceTokenHash, true)
);

$phpExe = PHP_BINARY;
$procs = [];
$pipesList = [];
for ($w = 0; $w < 2; $w++) {
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $procs[$w] = proc_open([$phpExe, '-r', $workerScript], $descriptors, $pipesList[$w]);
    fclose($pipesList[$w][0]);
}
$affectedCounts = [];
for ($w = 0; $w < 2; $w++) {
    $out = stream_get_contents($pipesList[$w][1]);
    fclose($pipesList[$w][1]);
    fclose($pipesList[$w][2]);
    proc_close($procs[$w]);
    if (preg_match('/AFFECTED=(\d+)/', (string)$out, $m)) {
        $affectedCounts[] = (int)$m[1];
    }
}
sort($affectedCounts);
assertTrue($affectedCounts === [0, 1], 'Two parallel OS processes racing same reset token yield exactly [0, 1] affected_rows');

$chkRace = $conn->prepare('SELECT reset_token, session_version FROM users WHERE user_id = ?');
$chkRace->bind_param('i', $raceUid);
$chkRace->execute();
$raceRow = $chkRace->get_result()->fetch_assoc();
assertTrue($raceRow['reset_token'] === null && (int)$raceRow['session_version'] === 2, 'Concurrent reset clears token and increments session_version exactly once (1 -> 2)');

// Expired token conditional UPDATE must affect 0 rows
$expTokenHash = hashResetToken(bin2hex(random_bytes(32)));
$setExp = $conn->prepare('UPDATE users SET reset_token = ?, reset_expires = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE user_id = ?');
$setExp->bind_param('si', $expTokenHash, $raceUid);
$setExp->execute();

$newHash = hashPassword('ExpiredTry9');
$tryExp = $conn->prepare('UPDATE users SET password = ?, reset_token = NULL, reset_expires = NULL, session_version = session_version + 1 WHERE user_id = ? AND reset_token = ? AND reset_expires > NOW() AND is_active = 1');
$tryExp->bind_param('sis', $newHash, $raceUid, $expTokenHash);
$tryExp->execute();
assertTrue($tryExp->affected_rows === 0, 'Atomic reset UPDATE rejects expired token (affected_rows === 0)');

$delRace = $conn->prepare('DELETE FROM users WHERE user_id = ?');
$delRace->bind_param('i', $raceUid);
$delRace->execute();

// 9. Private upload storage refuses directories inside PROJECT_ROOT (fails closed)
$origUploadDir = getenv('SWSC_UPLOAD_STORAGE_DIR');
putenv('SWSC_UPLOAD_STORAGE_DIR=' . PROJECT_ROOT . DIRECTORY_SEPARATOR . 'uploads');
assertTrue(getPrivateUploadDir(false) === null, 'getPrivateUploadDir refuses storage path inside public PROJECT_ROOT');
if ($origUploadDir !== false) {
    putenv('SWSC_UPLOAD_STORAGE_DIR=' . $origUploadDir);
} else {
    putenv('SWSC_UPLOAD_STORAGE_DIR');
}

// 10. Parallel two-OS-process teacher invitation transactional race (token_hash + FOR UPDATE + affected_rows)
$invRaceEmail = 'unit.inv.race.' . bin2hex(random_bytes(4)) . '@test.swsc.local';
$invRaw = bin2hex(random_bytes(32));
$invHash = hashResetToken($invRaw);
$insInv = $conn->prepare("INSERT INTO teacher_invitations (full_name, email, phone, token_hash, expires_at) VALUES ('Unit Race Teacher', ?, '9841008888', ?, DATE_ADD(NOW(), INTERVAL 24 HOUR))");
$insInv->bind_param('ss', $invRaceEmail, $invHash);
$insInv->execute();
$invRaceId = (int)$insInv->insert_id;

$invWorkerScript = sprintf(
    'putenv("SWSC_DB_NAME=%s"); require %s; ' .
    '$invId = %d; $th = %s; $pw = hashPassword("InvRacePass9"); ' .
    '$conn->begin_transaction(); ' .
    'try { ' .
    '  $l = $conn->prepare("SELECT invite_id, full_name, email, phone FROM teacher_invitations WHERE invite_id = ? AND token_hash = ? AND used_at IS NULL AND expires_at > NOW() FOR UPDATE"); ' .
    '  $l->bind_param("is", $invId, $th); $l->execute(); $row = $l->get_result()->fetch_assoc(); ' .
    '  if (!$row) { $conn->rollback(); echo "WIN=0"; exit(0); } ' .
    '  $m = $conn->prepare("UPDATE teacher_invitations SET used_at = NOW() WHERE invite_id = ? AND token_hash = ? AND used_at IS NULL AND expires_at > NOW()"); ' .
    '  $m->bind_param("is", $invId, $th); $m->execute(); ' .
    '  if ($m->affected_rows !== 1) { $conn->rollback(); echo "WIN=0"; exit(0); } ' .
    '  $u = $conn->prepare("INSERT INTO users (full_name, email, password, phone, role, session_version, is_active) VALUES (?, ?, ?, ?, \'teacher\', 1, 1)"); ' .
    '  $u->bind_param("ssss", $row["full_name"], $row["email"], $pw, $row["phone"]); $u->execute(); ' .
    '  $conn->commit(); echo "WIN=1"; ' .
    '} catch (\Throwable $e) { $conn->rollback(); echo "WIN=0"; }',
    DB_NAME,
    var_export(realpath(__DIR__ . '/../../includes/db.php'), true),
    $invRaceId,
    var_export($invHash, true)
);

$invProcs = [];
$invPipes = [];
for ($w = 0; $w < 2; $w++) {
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $invProcs[$w] = proc_open([$phpExe, '-r', $invWorkerScript], $descriptors, $invPipes[$w]);
    fclose($invPipes[$w][0]);
}
$invWins = [];
for ($w = 0; $w < 2; $w++) {
    $out = stream_get_contents($invPipes[$w][1]);
    fclose($invPipes[$w][1]);
    fclose($invPipes[$w][2]);
    proc_close($invProcs[$w]);
    if (preg_match('/WIN=(\d+)/', (string)$out, $m)) {
        $invWins[] = (int)$m[1];
    }
}
sort($invWins);
assertTrue($invWins === [0, 1], 'Two parallel OS processes racing same teacher invitation yield exactly [0, 1] activations');

$cntInvUsers = $conn->prepare('SELECT COUNT(*) AS c FROM users WHERE email = ?');
$cntInvUsers->bind_param('s', $invRaceEmail);
$cntInvUsers->execute();
assertTrue((int)$cntInvUsers->get_result()->fetch_assoc()['c'] === 1, 'Exactly one teacher user created from raced invitation');

$dInv1 = $conn->prepare('DELETE FROM teacher_invitations WHERE invite_id = ?');
$dInv1->bind_param('i', $invRaceId);
$dInv1->execute();
$dInv2 = $conn->prepare('DELETE FROM users WHERE email = ?');
$dInv2->bind_param('s', $invRaceEmail);
$dInv2->execute();

echo "\nUnit test summary: PASSED=$passed FAILED=$failed\n";
exit($failed > 0 ? 1 : 0);
