<?php
declare(strict_types=1);

/**
 * Automated PHP unit tests for core security primitives and fail-safe rate limiting.
 * Runs exclusively against SWSC_DB_NAME=swsc_cmp_test_db (never the live database).
 */

$targetDb = (string)(getenv('SWSC_DB_NAME') ?: 'swsc_cmp_test_db');
$protectedDbs = ['swsc_cmp_db', 'swsc_cmp_db_restore_test', 'swsc_cmp_db_app_test'];
if (in_array(strtolower(trim($targetDb)), $protectedDbs, true)) {
    fwrite(STDERR, "REFUSING TO RUN UNIT TESTS AGAINST PROTECTED DATABASE " . $targetDb . "\n");
    exit(1);
}

putenv('SWSC_DB_NAME=' . $targetDb);
putenv('SWSC_MAIL_MODE=log');

require_once __DIR__ . '/../../includes/db.php';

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
$brokenConn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT);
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
    'putenv("SWSC_DB_NAME=%s"); putenv("SWSC_DB_PORT=%d"); require %s; ' .
    '$h = hashPassword("RaceNewPass9"); $uid = %d; $th = %s; ' .
    '$conn->begin_transaction(); ' .
    '$u = $conn->prepare("UPDATE users SET password = ?, reset_token = NULL, reset_expires = NULL, session_version = session_version + 1 WHERE user_id = ? AND reset_token = ? AND reset_expires > NOW() AND is_active = 1"); ' .
    '$u->bind_param("sis", $h, $uid, $th); $u->execute(); $aff = $u->affected_rows; ' .
    'if ($aff === 1) { $conn->commit(); } else { $conn->rollback(); } echo "AFFECTED=" . $aff;',
    DB_NAME,
    DB_PORT,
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
    'putenv("SWSC_DB_NAME=%s"); putenv("SWSC_DB_PORT=%d"); require %s; ' .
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
    DB_PORT,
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

// 11. Password-reset delivery state machine:
//     - repeated requests preserve delivered unexpired token
//     - SMTP failure clears token & marks 'failed', retry succeeds
//     - expired 'sent' token is cleanly replaced
//     - post-SMTP DB failure returns 'sent_state_unconfirmed' (never false 'sent')
//     - parallel public & admin reset requests race cleanly with exactly 1 claim & 1 email
$smEmail = 'unit.reset.sm.' . bin2hex(random_bytes(4)) . '@test.swsc.local';
$smPw = hashPassword('StatePass1');
$insSm = $conn->prepare("INSERT INTO users (full_name, email, password, phone, role, session_version, is_active) VALUES ('State Machine User', ?, ?, '9841007777', 'student', 1, 1)");
$insSm->bind_param('ss', $smEmail, $smPw);
$insSm->execute();
$smUid = (int)$insSm->insert_id;

// 11a. SMTP failure -> mail_failed, token cleared, state='failed', then retry succeeds -> 'sent'
$failCalls = 0;
$failOut = issuePasswordResetWithDeliveryState($conn, $smUid, $smEmail, 'State Machine User', true, function () use (&$failCalls): bool {
    $failCalls++;
    return false;
});
assertTrue($failOut['status'] === 'mail_failed' && $failCalls === 1, 'SMTP failure returns mail_failed after 1 mailer call');
$rowFail = $conn->query("SELECT reset_token, reset_email_sent, reset_delivery_state, session_version FROM users WHERE user_id = $smUid")->fetch_assoc();
assertTrue($rowFail['reset_token'] === null && (int)$rowFail['reset_email_sent'] === 0 && $rowFail['reset_delivery_state'] === 'failed' && (int)$rowFail['session_version'] === 2, 'SMTP failure clears undelivered token, sets reset_delivery_state=failed, and keeps session_version incremented');

$okCalls = 0;
$capturedRaw1 = '';
$okOut = issuePasswordResetWithDeliveryState($conn, $smUid, $smEmail, 'State Machine User', false, function (string $e, string $n, string $tok) use (&$okCalls, &$capturedRaw1): bool {
    $okCalls++;
    $capturedRaw1 = $tok;
    return true;
});
assertTrue($okOut['status'] === 'sent' && $okCalls === 1, 'Retry after SMTP failure succeeds and returns sent');
$rowSent = $conn->query("SELECT reset_token, reset_email_sent, reset_delivery_state FROM users WHERE user_id = $smUid")->fetch_assoc();
assertTrue($rowSent['reset_token'] === hashResetToken($capturedRaw1) && (int)$rowSent['reset_email_sent'] === 1 && $rowSent['reset_delivery_state'] === 'sent', 'Successful delivery stores SHA-256 hash, reset_email_sent=1, reset_delivery_state=sent');

// 11b. Repeated request while valid delivered token exists must NOT overwrite token or invoke mailer
$repeatCalls = 0;
$repOut = issuePasswordResetWithDeliveryState($conn, $smUid, $smEmail, 'State Machine User', false, function () use (&$repeatCalls): bool {
    $repeatCalls++;
    return true;
});
assertTrue($repOut['status'] === 'already_active' && $repeatCalls === 0, 'Repeated request while unexpired delivered token exists returns already_active with 0 mailer calls');
$rowAfterRep = $conn->query("SELECT reset_token FROM users WHERE user_id = $smUid")->fetch_assoc();
assertTrue($rowAfterRep['reset_token'] === hashResetToken($capturedRaw1), 'Original delivered reset_token remains unchanged after repeated request');

// 11c. Expired 'sent' token is cleanly replaced
$conn->query("UPDATE users SET reset_expires = DATE_SUB(NOW(), INTERVAL 5 MINUTE) WHERE user_id = $smUid");
$capturedRaw2 = '';
$expOut = issuePasswordResetWithDeliveryState($conn, $smUid, $smEmail, 'State Machine User', false, function (string $e, string $n, string $tok) use (&$capturedRaw2): bool {
    $capturedRaw2 = $tok;
    return true;
});
assertTrue($expOut['status'] === 'sent' && $capturedRaw2 !== '' && $capturedRaw2 !== $capturedRaw1, 'Expired delivered token is cleanly replaced with a fresh token');

// 11d. Email delivery success followed by DB state update failure -> sent_state_unconfirmed (never false 'sent')
//      AND a second request afterward MUST preserve the original token (even after >2 minutes!)
$conn->query("UPDATE users SET reset_token = NULL, reset_expires = NULL, reset_email_sent = 0, reset_delivery_state = 'none', reset_requested_at = NULL WHERE user_id = $smUid");
$closedPostConn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT);
$closedPostConn->close();
$unconfRaw = '';
$unconfOut = issuePasswordResetWithDeliveryState($conn, $smUid, $smEmail, 'State Machine User', false, function (string $e, string $n, string $tok) use (&$unconfRaw): array {
    $unconfRaw = $tok;
    return ['outcome' => 'accepted', 'reason' => null];
}, $closedPostConn);
assertTrue($unconfOut['status'] === 'sent_state_unconfirmed', 'Post-SMTP DB failure returns sent_state_unconfirmed instead of false sent');
$rowUnconf = $conn->query("SELECT reset_token, reset_delivery_state FROM users WHERE user_id = $smUid")->fetch_assoc();
assertTrue($rowUnconf['reset_token'] === hashResetToken($unconfRaw) && $rowUnconf['reset_delivery_state'] === 'pending', 'Post-SMTP DB failure preserves delivered reset_token without claiming state=sent');

// Second request right after failed finalization preserves original token
$afterUnconfCalls = 0;
$afterUnconfOut = issuePasswordResetWithDeliveryState($conn, $smUid, $smEmail, 'State Machine User', false, function () use (&$afterUnconfCalls): array {
    $afterUnconfCalls++;
    return ['outcome' => 'accepted', 'reason' => null];
});
assertTrue($afterUnconfOut['status'] === 'already_active' && $afterUnconfCalls === 0, 'Second request after failed DB finalization preserves original token with 0 mailer calls');

// Exact regression test: pending older than 2 minutes (e.g. 10 min old) MUST STILL be preserved while unexpired!
$conn->query("UPDATE users SET reset_requested_at = DATE_SUB(NOW(), INTERVAL 10 MINUTE) WHERE user_id = $smUid");
$stale2mCalls = 0;
$stale2mOut = issuePasswordResetWithDeliveryState($conn, $smUid, $smEmail, 'State Machine User', false, function () use (&$stale2mCalls): array {
    $stale2mCalls++;
    return ['outcome' => 'accepted', 'reason' => null];
});
$rowAfter2m = $conn->query("SELECT reset_token FROM users WHERE user_id = $smUid")->fetch_assoc();
assertTrue($stale2mOut['status'] === 'already_active' && $stale2mCalls === 0 && $rowAfter2m['reset_token'] === hashResetToken($unconfRaw), 'Regression: pending token older than 2 minutes (unexpired) is NEVER replaced');

// Pending requested >1 hour ago but STILL unexpired (reset_expires > NOW()) MUST STILL be preserved!
$conn->query("UPDATE users SET reset_requested_at = DATE_SUB(NOW(), INTERVAL 75 MINUTE), reset_expires = DATE_ADD(NOW(), INTERVAL 15 MINUTE) WHERE user_id = $smUid");
$stale1hCalls = 0;
$stale1hOut = issuePasswordResetWithDeliveryState($conn, $smUid, $smEmail, 'State Machine User', false, function () use (&$stale1hCalls): array {
    $stale1hCalls++;
    return ['outcome' => 'accepted', 'reason' => null];
});
$rowAfter1h = $conn->query("SELECT reset_token FROM users WHERE user_id = $smUid")->fetch_assoc();
assertTrue($stale1hOut['status'] === 'already_active' && $stale1hCalls === 0 && $rowAfter1h['reset_token'] === hashResetToken($unconfRaw), 'Pending token with reset_requested_at > 1 hour ago (still unexpired) is preserved');

// Expired pending token CAN be replaced cleanly
$conn->query("UPDATE users SET reset_expires = DATE_SUB(NOW(), INTERVAL 2 MINUTE) WHERE user_id = $smUid");
$expPendingRaw = '';
$expPendingOut = issuePasswordResetWithDeliveryState($conn, $smUid, $smEmail, 'State Machine User', false, function (string $e, string $n, string $tok) use (&$expPendingRaw): array {
    $expPendingRaw = $tok;
    return ['outcome' => 'accepted', 'reason' => null];
});
assertTrue($expPendingOut['status'] === 'sent' && $expPendingRaw !== '' && $expPendingRaw !== $unconfRaw, 'Expired pending token is cleanly replaced');

// 11e-2. SMTP outcome classification tests (definite rejection vs timeout vs post-DATA drop)
assertTrue(classifySmtpFailure('SMTP Error: Could not authenticate.', false, 535) === 'definite_failure', 'SMTP auth failure (535) classified as definite_failure');
assertTrue(classifySmtpFailure('SMTP Error: The following recipients failed: bad@example.com', false, 550) === 'definite_failure', 'SMTP recipient rejection (550) classified as definite_failure');
assertTrue(classifySmtpFailure('SMTP connect() failed: Connection refused', false, 0) === 'definite_failure', 'SMTP connection refused before connect classified as definite_failure');
assertTrue(classifySmtpFailure('SMTP Error: Data not accepted', true, 554) === 'definite_failure', 'Explicit 554 rejection at DATA stage classified as definite_failure');
assertTrue(classifySmtpFailure('SMTP read timed out after 10 seconds', false, 0) === 'uncertain', 'SMTP timeout classified conservatively as uncertain');
assertTrue(classifySmtpFailure('Connection reset by peer during DATA reply', true, 0) === 'uncertain', 'Connection interruption after transmission classified conservatively as uncertain');
assertTrue(classifySmtpFailure('SMTP Error: Data not accepted (no server code)', true, 0) === 'uncertain', 'Post-DATA failure with no 4xx/5xx server code classified conservatively as uncertain');

// 11e-3. Uncertain SMTP delivery preserves unexpired pending token; admin retry does NOT overwrite it;
//        explicit audited adminForceInvalidateUncertainReset() clears it safely
$conn->query("UPDATE users SET reset_token = NULL, reset_expires = NULL, reset_email_sent = 0, reset_delivery_state = 'none', reset_requested_at = NULL WHERE user_id = $smUid");
$uncertainRaw = '';
$uncOut = issuePasswordResetWithDeliveryState($conn, $smUid, $smEmail, 'State Machine User', true, function (string $e, string $n, string $tok) use (&$uncertainRaw): array {
    $uncertainRaw = $tok;
    return ['outcome' => 'uncertain', 'reason' => 'smtp_timeout'];
});
assertTrue($uncOut['status'] === 'delivery_uncertain', 'Uncertain SMTP outcome returns delivery_uncertain');
$rowUnc = $conn->query("SELECT reset_token, reset_email_sent, reset_delivery_state FROM users WHERE user_id = $smUid")->fetch_assoc();
assertTrue($rowUnc['reset_token'] === hashResetToken($uncertainRaw) && (int)$rowUnc['reset_email_sent'] === 0 && $rowUnc['reset_delivery_state'] === 'pending', 'Uncertain SMTP delivery preserves token and pending state without marking sent');

$admRetryCalls = 0;
$admRetryOut = issuePasswordResetWithDeliveryState($conn, $smUid, $smEmail, 'State Machine User', true, function () use (&$admRetryCalls): array {
    $admRetryCalls++;
    return ['outcome' => 'accepted', 'reason' => null];
});
assertTrue($admRetryOut['status'] === 'already_active' && $admRetryCalls === 0, 'Admin retry during uncertain delivery preserves existing token with 0 mailer calls');

$clearedManual = adminForceInvalidateUncertainReset($conn, $smUid, 1);
$rowAfterManual = $conn->query("SELECT reset_token, reset_delivery_state FROM users WHERE user_id = $smUid")->fetch_assoc();
assertTrue($clearedManual && $rowAfterManual['reset_token'] === null && $rowAfterManual['reset_delivery_state'] === 'none', 'Explicit audited admin manual invalidation clears uncertain pending token cleanly');

// 11e. finalizePasswordResetDeliveryState with mismatched token (affected_rows === 0) returns sent_state_unconfirmed
$mismatchOutcome = finalizePasswordResetDeliveryState($conn, $smUid, str_repeat('0', 64), true);
assertTrue($mismatchOutcome === 'sent_state_unconfirmed', 'Post-SMTP finalize with 0 affected rows returns sent_state_unconfirmed');

// 11f. Parallel two-OS-process public reset request race -> exactly 1 'sent' and 1 'already_active'
$conn->query("UPDATE users SET reset_token = NULL, reset_expires = NULL, reset_email_sent = 0, reset_delivery_state = 'none', reset_requested_at = NULL WHERE user_id = $smUid");
$pubRaceScript = sprintf(
    'putenv("SWSC_DB_NAME=%s"); putenv("SWSC_DB_PORT=%d"); putenv("SWSC_MAIL_MODE=log"); require %s; ' .
    '$res = issuePasswordResetWithDeliveryState($conn, %d, %s, "State Machine User", false, function (): bool { usleep(150000); return true; }); ' .
    'echo "STATUS=" . $res["status"];',
    DB_NAME,
    DB_PORT,
    var_export(realpath(__DIR__ . '/../../includes/db.php'), true),
    $smUid,
    var_export($smEmail, true)
);
$pProcs = [];
$pPipes = [];
for ($w = 0; $w < 2; $w++) {
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $pProcs[$w] = proc_open([$phpExe, '-r', $pubRaceScript], $descriptors, $pPipes[$w]);
    fclose($pPipes[$w][0]);
}
$pubStatuses = [];
for ($w = 0; $w < 2; $w++) {
    $out = stream_get_contents($pPipes[$w][1]);
    fclose($pPipes[$w][1]);
    fclose($pPipes[$w][2]);
    proc_close($pProcs[$w]);
    if (preg_match('/STATUS=([a-z_]+)/', (string)$out, $m)) {
        $pubStatuses[] = $m[1];
    }
}
sort($pubStatuses);
assertTrue($pubStatuses === ['already_active', 'sent'], 'Two parallel public reset processes yield exactly [already_active, sent]');

// 11g. Parallel two-OS-process admin reset request race -> exactly 1 'sent', 1 'already_active', session_version +1 once
$conn->query("UPDATE users SET reset_token = NULL, reset_expires = NULL, reset_email_sent = 0, reset_delivery_state = 'none', reset_requested_at = NULL, session_version = 10 WHERE user_id = $smUid");
$admRaceScript = sprintf(
    'putenv("SWSC_DB_NAME=%s"); putenv("SWSC_DB_PORT=%d"); putenv("SWSC_MAIL_MODE=log"); require %s; ' .
    '$res = issuePasswordResetWithDeliveryState($conn, %d, %s, "State Machine User", true, function (): bool { usleep(150000); return true; }); ' .
    'echo "STATUS=" . $res["status"];',
    DB_NAME,
    DB_PORT,
    var_export(realpath(__DIR__ . '/../../includes/db.php'), true),
    $smUid,
    var_export($smEmail, true)
);
$aProcs = [];
$aPipes = [];
for ($w = 0; $w < 2; $w++) {
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $aProcs[$w] = proc_open([$phpExe, '-r', $admRaceScript], $descriptors, $aPipes[$w]);
    fclose($aPipes[$w][0]);
}
$admStatuses = [];
for ($w = 0; $w < 2; $w++) {
    $out = stream_get_contents($aPipes[$w][1]);
    fclose($aPipes[$w][1]);
    fclose($aPipes[$w][2]);
    proc_close($aProcs[$w]);
    if (preg_match('/STATUS=([a-z_]+)/', (string)$out, $m)) {
        $admStatuses[] = $m[1];
    }
}
sort($admStatuses);
$svAfterAdmRace = (int)$conn->query("SELECT session_version FROM users WHERE user_id = $smUid")->fetch_assoc()['session_version'];
assertTrue($admStatuses === ['already_active', 'sent'] && $svAfterAdmRace === 11, 'Two parallel admin reset processes yield [already_active, sent] and increment session_version once (10 -> 11)');

$conn->query("DELETE FROM users WHERE user_id = $smUid");

// 12. Default administrator credential detection & forced-rotation guards
assertTrue(isDefaultAdminPasswordHash(hashPassword('admin123')) === true, 'Detects bcrypt hash of default admin123');
assertTrue(isDefaultAdminPasswordHash(md5('admin123')) === true, 'Detects legacy MD5 hash of default admin123');
assertTrue(isDefaultAdminPasswordHash(hashPassword('StrongUnique99!')) === false, 'Does not flag strong rotated admin password hash');
assertTrue(isForbiddenDefaultPassword('admin123') === true && isForbiddenDefaultPassword('ADMIN123') === true, 'Rejects default admin123 regardless of case');
assertTrue(isForbiddenDefaultPassword('StrongUnique99!') === false, 'Permits non-default strong admin password');

echo "\nUnit test summary: PASSED=$passed FAILED=$failed\n";
exit($failed > 0 ? 1 : 0);
