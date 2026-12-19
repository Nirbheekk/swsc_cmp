<?php
declare(strict_types=1);

/**
 * Comprehensive unit + live MariaDB disposable-account tests for
 * includes/db_privilege_policy.php and scripts/preflight.php.
 *
 * Tests actual GRANT parsing, policy evaluation (runtime vs migration),
 * MySQL 8 & MariaDB 10.4+ formats, permission-denied inspection handling,
 * and real live disposable MariaDB accounts (all cleaned up in finally).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

putenv('SWSC_DB_NAME=swsc_cmp_test_db');
putenv('SWSC_MAIL_MODE=log');

require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/db_privilege_policy.php';
require_once __DIR__ . '/../../includes/php_version_policy.php';

$passed = 0;
$failed = 0;

function pAssert(bool $cond, string $name): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "  PASS: $name\n";
    } else {
        $failed++;
        echo "  FAIL: $name\n";
    }
}

echo "=== PART 1: Grant Parser & Policy Evaluation Unit Tests ===\n";

$targetDb = 'swsc_cmp_db';

// 1. Valid runtime account (MariaDB escaped-underscore format) -> PASS
$rtValidMaria = [
    "GRANT USAGE ON *.* TO `swsc_app`@`localhost` IDENTIFIED BY PASSWORD '*ABCDEF1234567890'",
    "GRANT SELECT, INSERT, UPDATE, DELETE ON `swsc\\_cmp\\_db`.* TO `swsc_app`@`localhost`",
];
$r1 = evaluateDatabaseGrants($rtValidMaria, $targetDb, 'runtime');
pAssert($r1['status'] === 'PASS' && count($r1['violations']) === 0, 'Runtime account with DB-scoped DML only (MariaDB escaped format) -> PASS');

// Ensure password hash is redacted in parser output
$parsedWithPw = parseGrantStatement($rtValidMaria[0]);
pAssert(strpos($parsedWithPw['sanitized'], 'ABCDEF1234567890') === false, 'Parser strips IDENTIFIED BY PASSWORD hash from sanitized output');

// 2. Valid runtime account (MySQL 8 format) -> PASS
$rtValidMysql8 = [
    "GRANT USAGE ON *.* TO `swsc_app`@`127.0.0.1`",
    "GRANT SELECT, INSERT, UPDATE, DELETE ON `swsc_cmp_db`.* TO `swsc_app`@`127.0.0.1`",
];
$r2 = evaluateDatabaseGrants($rtValidMysql8, $targetDb, 'runtime');
pAssert($r2['status'] === 'PASS', 'Runtime account with DB-scoped DML only (MySQL 8 format) -> PASS');

// 3. Global SELECT -> FAIL
$rGlobSel = evaluateDatabaseGrants([
    "GRANT SELECT ON *.* TO `swsc_app`@`localhost`",
    "GRANT SELECT, INSERT, UPDATE, DELETE ON `swsc_cmp_db`.* TO `swsc_app`@`localhost`",
], $targetDb, 'runtime');
pAssert($rGlobSel['status'] === 'FAIL', 'Global SELECT on *.* -> FAIL');

// 4. Global INSERT, UPDATE, or DELETE -> FAIL
$rGlobDml = evaluateDatabaseGrants([
    "GRANT INSERT, UPDATE, DELETE ON *.* TO `swsc_app`@`localhost`",
    "GRANT SELECT, INSERT, UPDATE, DELETE ON `swsc_cmp_db`.* TO `swsc_app`@`localhost`",
], $targetDb, 'runtime');
pAssert($rGlobDml['status'] === 'FAIL', 'Global INSERT/UPDATE/DELETE on *.* -> FAIL');

// 5. Global ALL PRIVILEGES -> FAIL
$rGlobAll = evaluateDatabaseGrants([
    "GRANT ALL PRIVILEGES ON *.* TO `root`@`localhost` WITH GRANT OPTION",
], $targetDb, 'runtime');
pAssert($rGlobAll['status'] === 'FAIL' && $rGlobAll['has_grant_option'] === true, 'Global ALL PRIVILEGES + WITH GRANT OPTION -> FAIL');

// 6. SUPER / MySQL 8 dynamic admin equivalents -> FAIL
$rSuper = evaluateDatabaseGrants([
    "GRANT SUPER ON *.* TO `swsc_app`@`localhost`",
    "GRANT SELECT, INSERT, UPDATE, DELETE ON `swsc_cmp_db`.* TO `swsc_app`@`localhost`",
], $targetDb, 'runtime');
pAssert($rSuper['status'] === 'FAIL', 'Global SUPER -> FAIL');

$rMysql8Dyn = evaluateDatabaseGrants([
    "GRANT USAGE ON *.* TO `swsc_app`@`localhost`",
    "GRANT BACKUP_ADMIN, CONNECTION_ADMIN, SYSTEM_USER ON *.* TO `swsc_app`@`localhost`",
    "GRANT SELECT, INSERT, UPDATE, DELETE ON `swsc_cmp_db`.* TO `swsc_app`@`localhost`",
], $targetDb, 'runtime');
pAssert($rMysql8Dyn['status'] === 'FAIL', 'MySQL 8 dynamic global admin privileges (SYSTEM_USER, BACKUP_ADMIN) -> FAIL');

// 7. FILE -> FAIL
$rFile = evaluateDatabaseGrants([
    "GRANT FILE ON *.* TO `swsc_app`@`localhost`",
    "GRANT SELECT, INSERT, UPDATE, DELETE ON `swsc_cmp_db`.* TO `swsc_app`@`localhost`",
], $targetDb, 'runtime');
pAssert($rFile['status'] === 'FAIL', 'Global FILE privilege -> FAIL');

// 8. PROCESS -> FAIL
$rProc = evaluateDatabaseGrants([
    "GRANT PROCESS ON *.* TO `swsc_app`@`localhost`",
    "GRANT SELECT, INSERT, UPDATE, DELETE ON `swsc_cmp_db`.* TO `swsc_app`@`localhost`",
], $targetDb, 'runtime');
pAssert($rProc['status'] === 'FAIL', 'Global PROCESS privilege -> FAIL');

// 9. WITH GRANT OPTION on target DB -> FAIL
$rGrantOpt = evaluateDatabaseGrants([
    "GRANT USAGE ON *.* TO `swsc_app`@`localhost`",
    "GRANT SELECT, INSERT, UPDATE, DELETE ON `swsc_cmp_db`.* TO `swsc_app`@`localhost` WITH GRANT OPTION",
], $targetDb, 'runtime');
pAssert($rGrantOpt['status'] === 'FAIL' && $rGrantOpt['has_grant_option'] === true, 'Database-level WITH GRANT OPTION -> FAIL');

// 10. CREATE USER -> FAIL
$rCreateUser = evaluateDatabaseGrants([
    "GRANT CREATE USER ON *.* TO `swsc_app`@`localhost`",
    "GRANT SELECT, INSERT, UPDATE, DELETE ON `swsc_cmp_db`.* TO `swsc_app`@`localhost`",
], $targetDb, 'runtime');
pAssert($rCreateUser['status'] === 'FAIL', 'Global CREATE USER -> FAIL');

// 11. Global CREATE / DROP (CREATE DATABASE / DROP DATABASE) -> FAIL
$rCreateDb = evaluateDatabaseGrants([
    "GRANT CREATE, DROP ON *.* TO `swsc_app`@`localhost`",
    "GRANT SELECT, INSERT, UPDATE, DELETE ON `swsc_cmp_db`.* TO `swsc_app`@`localhost`",
], $targetDb, 'runtime');
pAssert($rCreateDb['status'] === 'FAIL', 'Global CREATE/DROP (database creation/drop) -> FAIL');

// 12. SHUTDOWN, RELOAD, REPLICATION, BINLOG MONITOR -> FAIL
$rAdminMisc = evaluateDatabaseGrants([
    "GRANT SHUTDOWN, RELOAD, REPLICATION SLAVE, REPLICATION CLIENT, BINLOG MONITOR ON *.* TO `swsc_app`@`localhost`",
    "GRANT SELECT, INSERT, UPDATE, DELETE ON `swsc_cmp_db`.* TO `swsc_app`@`localhost`",
], $targetDb, 'runtime');
pAssert($rAdminMisc['status'] === 'FAIL', 'Global SHUTDOWN/RELOAD/REPLICATION/BINLOG MONITOR -> FAIL');

// 13. Unnecessary DB-level ALTER, CREATE, DROP, TRIGGER, EVENT, ROUTINE for runtime -> FAIL
$rRuntimeDdl = evaluateDatabaseGrants([
    "GRANT USAGE ON *.* TO `swsc_app`@`localhost`",
    "GRANT SELECT, INSERT, UPDATE, DELETE, ALTER, DROP ON `swsc_cmp_db`.* TO `swsc_app`@`localhost`",
], $targetDb, 'runtime');
pAssert($rRuntimeDdl['status'] === 'FAIL', 'DB-level ALTER/DROP rejected under runtime policy -> FAIL');

$rRuntimeTrigger = evaluateDatabaseGrants([
    "GRANT USAGE ON *.* TO `swsc_app`@`localhost`",
    "GRANT SELECT, INSERT, UPDATE, DELETE, TRIGGER, EVENT, CREATE ROUTINE ON `swsc_cmp_db`.* TO `swsc_app`@`localhost`",
], $targetDb, 'runtime');
pAssert($rRuntimeTrigger['status'] === 'FAIL', 'DB-level TRIGGER/EVENT/CREATE ROUTINE rejected under runtime policy -> FAIL');

// 14. DB-scoped migration account accepted by migration policy, rejected by runtime policy
$migGrants = [
    "GRANT USAGE ON *.* TO `swsc_migrator`@`localhost`",
    "GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES, DROP ON `swsc\\_cmp\\_db`.* TO `swsc_migrator`@`localhost`",
];
$rMigAsMig = evaluateDatabaseGrants($migGrants, $targetDb, 'migration');
$rMigAsRt  = evaluateDatabaseGrants($migGrants, $targetDb, 'runtime');
pAssert($rMigAsMig['status'] === 'PASS', 'DB-scoped DDL+DML accepted under migration policy -> PASS');
pAssert($rMigAsRt['status'] === 'FAIL', 'DB-scoped DDL+DML rejected under runtime policy -> FAIL');

// 15. Cross-database grant & wildcard database grant -> FAIL
$rOtherDb = evaluateDatabaseGrants([
    "GRANT USAGE ON *.* TO `swsc_app`@`localhost`",
    "GRANT SELECT, INSERT, UPDATE, DELETE ON `swsc_cmp_db`.* TO `swsc_app`@`localhost`",
    "GRANT SELECT ON `other_app_db`.* TO `swsc_app`@`localhost`",
], $targetDb, 'runtime');
pAssert($rOtherDb['status'] === 'FAIL', 'Privileges on another database rejected -> FAIL');

$rWildDb = evaluateDatabaseGrants([
    "GRANT USAGE ON *.* TO `swsc_app`@`localhost`",
    "GRANT SELECT, INSERT, UPDATE, DELETE ON `swsc_%`.* TO `swsc_app`@`localhost`",
], $targetDb, 'runtime');
pAssert($rWildDb['status'] === 'FAIL', 'Wildcard database pattern `swsc_%`.* rejected -> FAIL');

// 16. Missing required runtime DML privilege (e.g. no DELETE) -> FAIL
$rMissingDel = evaluateDatabaseGrants([
    "GRANT USAGE ON *.* TO `swsc_app`@`localhost`",
    "GRANT SELECT, INSERT, UPDATE ON `swsc_cmp_db`.* TO `swsc_app`@`localhost`",
], $targetDb, 'runtime');
pAssert($rMissingDel['status'] === 'FAIL' && in_array('DELETE', $rMissingDel['missing_required'], true), 'Missing required DELETE privilege -> FAIL');

// 17. Unrecognized/unsupported GRANT syntax or PROXY/ROLE -> FAIL (never PASS)
$rUnrec = evaluateDatabaseGrants([
    "GRANT USAGE ON *.* TO `swsc_app`@`localhost`",
    "WEIRD FUTURE GRANT SYNTAX SOMETHING",
    "GRANT SELECT, INSERT, UPDATE, DELETE ON `swsc_cmp_db`.* TO `swsc_app`@`localhost`",
], $targetDb, 'runtime');
pAssert($rUnrec['status'] === 'FAIL' && count($rUnrec['unrecognized']) === 1, 'Unrecognized grant statement fails safely -> FAIL');

$rRole = evaluateDatabaseGrants([
    "GRANT USAGE ON *.* TO `swsc_app`@`localhost`",
    "GRANT `app_admin_role`@`%` TO `swsc_app`@`localhost`",
    "GRANT SELECT, INSERT, UPDATE, DELETE ON `swsc_cmp_db`.* TO `swsc_app`@`localhost`",
], $targetDb, 'runtime');
pAssert($rRole['status'] === 'FAIL', 'Unexpanded database ROLE grant flagged -> FAIL');

// 18. Empty grant list or permission-denied grant inspection -> NOT VERIFIED (never PASS)
$rEmpty = evaluateDatabaseGrants([], $targetDb, 'runtime');
pAssert($rEmpty['status'] === 'NOT VERIFIED', 'Empty grant output -> NOT VERIFIED (never PASS)');

$rDenied = inspectDatabasePrivileges($conn, $targetDb, 'runtime', function (): array {
    throw new \RuntimeException('Access denied; you need SHOW GRANTS privilege');
});
pAssert(
    $rDenied['status'] === 'NOT VERIFIED' && strpos($rDenied['manual_sql'], 'SHOW GRANTS FOR') !== false,
    'Permission-denied SHOW GRANTS -> NOT VERIFIED with manual SQL command (never PASS)'
);

echo "\n=== PART 2: Live MariaDB Disposable Account Verification ===\n";

$privDb = 'swsc_cmp_priv_test';
if (in_array(strtolower($privDb), ['swsc_cmp_db', 'swsc_cmp_db_restore_test', 'swsc_cmp_db_app_test'], true)) {
    fwrite(STDERR, "REFUSING TO TARGET PROTECTED DATABASE $privDb\n");
    exit(1);
}
$suffix = bin2hex(random_bytes(3));
$uRuntime = 'swsc_rt_' . $suffix;
$uGlobSel = 'swsc_gs_' . $suffix;
$uDbDdl   = 'swsc_dd_' . $suffix;
$uMig     = 'swsc_mg_' . $suffix;
$tmpPass  = 'TmpPrivTest!' . bin2hex(random_bytes(6));

$adminConn = new mysqli(DB_HOST, DB_USER, DB_PASS, '', DB_PORT);
try {
    $adminConn->query("DROP DATABASE IF EXISTS `$privDb`");
    $adminConn->query("CREATE DATABASE `$privDb` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $adminConn->query("CREATE TABLE `$privDb`.`probe` (id INT PRIMARY KEY)");

    foreach ([$uRuntime, $uGlobSel, $uDbDdl, $uMig] as $u) {
        $adminConn->query("DROP USER IF EXISTS '$u'@'localhost'");
        $adminConn->query("CREATE USER '$u'@'localhost' IDENTIFIED BY '$tmpPass'");
    }

    // 1. Valid least-privilege runtime account
    $adminConn->query("GRANT SELECT, INSERT, UPDATE, DELETE ON `$privDb`.* TO '$uRuntime'@'localhost'");

    // 2. Excessive global SELECT account
    $adminConn->query("GRANT SELECT ON *.* TO '$uGlobSel'@'localhost'");
    $adminConn->query("GRANT SELECT, INSERT, UPDATE, DELETE ON `$privDb`.* TO '$uGlobSel'@'localhost'");

    // 3. Excessive DB-level ALTER/DROP account (for runtime check)
    $adminConn->query("GRANT SELECT, INSERT, UPDATE, DELETE, ALTER, DROP ON `$privDb`.* TO '$uDbDdl'@'localhost'");

    // 4. Proper DB-scoped migration account
    $adminConn->query("GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES, DROP ON `$privDb`.* TO '$uMig'@'localhost'");
    $adminConn->query('FLUSH PRIVILEGES');

    // Test live connection 1: Valid runtime account -> PASS on runtime policy
    $cRt = new mysqli(DB_HOST, $uRuntime, $tmpPass, $privDb, DB_PORT);
    $liveRt = inspectDatabasePrivileges($cRt, $privDb, 'runtime');
    pAssert($liveRt['status'] === 'PASS' && $liveRt['engine'] === 'MariaDB', 'Live MariaDB disposable least-privilege runtime account -> PASS');
    $cRt->close();

    // Test live connection 2: Global SELECT account -> FAIL on runtime policy
    $cGs = new mysqli(DB_HOST, $uGlobSel, $tmpPass, $privDb, DB_PORT);
    $liveGs = inspectDatabasePrivileges($cGs, $privDb, 'runtime');
    pAssert($liveGs['status'] === 'FAIL', 'Live MariaDB disposable global-SELECT account -> FAIL');
    $cGs->close();

    // Test live connection 3: DB-level ALTER/DROP account -> FAIL on runtime policy
    $cDd = new mysqli(DB_HOST, $uDbDdl, $tmpPass, $privDb, DB_PORT);
    $liveDd = inspectDatabasePrivileges($cDd, $privDb, 'runtime');
    pAssert($liveDd['status'] === 'FAIL', 'Live MariaDB disposable DB-level ALTER/DROP account -> FAIL on runtime policy');
    $cDd->close();

    // Test live connection 4: DB-scoped migration account -> PASS on migration policy, FAIL on runtime policy
    $cMg = new mysqli(DB_HOST, $uMig, $tmpPass, $privDb, DB_PORT);
    $liveMgAsMig = inspectDatabasePrivileges($cMg, $privDb, 'migration');
    $liveMgAsRt  = inspectDatabasePrivileges($cMg, $privDb, 'runtime');
    pAssert($liveMgAsMig['status'] === 'PASS', 'Live MariaDB disposable migration account -> PASS on migration policy');
    pAssert($liveMgAsRt['status'] === 'FAIL', 'Live MariaDB disposable migration account -> FAIL on runtime policy');
    $cMg->close();
} finally {
    foreach ([$uRuntime, $uGlobSel, $uDbDdl, $uMig] as $u) {
        try {
            $adminConn->query("DROP USER IF EXISTS '$u'@'localhost'");
        } catch (\Throwable $e) {}
    }
    try {
        $adminConn->query("DROP DATABASE IF EXISTS `$privDb`");
        $adminConn->query('FLUSH PRIVILEGES');
    } catch (\Throwable $e) {}
    $adminConn->close();
}

echo "\n=== PART 3: Strict-Production PHP Version Policy & SemVer Parser Tests ===\n";

$phpCases = [
    // Supported stable GA + valid SemVer build metadata
    ['ver' => '8.5.0',            'strict' => 'PASS', 'dev' => 'PASS',    'label' => 'PHP 8.5.0 stable GA -> strict PASS, dev PASS'],
    ['ver' => '8.5.13',           'strict' => 'PASS', 'dev' => 'PASS',    'label' => 'PHP 8.5.13 stable GA -> strict PASS, dev PASS'],
    ['ver' => '8.6.0',            'strict' => 'PASS', 'dev' => 'PASS',    'label' => 'PHP 8.6.0 stable GA -> strict PASS, dev PASS'],
    ['ver' => '8.6.2',            'strict' => 'PASS', 'dev' => 'PASS',    'label' => 'PHP 8.6.2 stable GA -> strict PASS, dev PASS'],
    ['ver' => '8.5.13+build.1',   'strict' => 'PASS', 'dev' => 'PASS',    'label' => 'PHP 8.5.13+build.1 (valid build metadata) -> strict PASS, dev PASS'],
    ['ver' => '8.6.2+vendor.4',   'strict' => 'PASS', 'dev' => 'PASS',    'label' => 'PHP 8.6.2+vendor.4 (valid build metadata) -> strict PASS, dev PASS'],

    // Prereleases (known AND arbitrary suffixes MUST ALL fail strict production)
    ['ver' => '8.5.13-rc1',       'strict' => 'FAIL', 'dev' => 'WARNING', 'label' => 'PHP 8.5.13-rc1 (prerelease) -> strict FAIL, dev WARNING'],
    ['ver' => '8.5.13-alpha1',    'strict' => 'FAIL', 'dev' => 'WARNING', 'label' => 'PHP 8.5.13-alpha1 (prerelease) -> strict FAIL, dev WARNING'],
    ['ver' => '8.5.13-beta1',     'strict' => 'FAIL', 'dev' => 'WARNING', 'label' => 'PHP 8.5.13-beta1 (prerelease) -> strict FAIL, dev WARNING'],
    ['ver' => '8.5.13-dev',       'strict' => 'FAIL', 'dev' => 'WARNING', 'label' => 'PHP 8.5.13-dev (prerelease) -> strict FAIL, dev WARNING'],
    ['ver' => '8.5.13-foo',       'strict' => 'FAIL', 'dev' => 'WARNING', 'label' => 'PHP 8.5.13-foo (arbitrary prerelease) -> strict FAIL, dev WARNING'],
    ['ver' => '8.5.13-custom',    'strict' => 'FAIL', 'dev' => 'WARNING', 'label' => 'PHP 8.5.13-custom (arbitrary prerelease) -> strict FAIL, dev WARNING'],
    ['ver' => '8.6.2-preview',    'strict' => 'FAIL', 'dev' => 'WARNING', 'label' => 'PHP 8.6.2-preview (arbitrary prerelease) -> strict FAIL, dev WARNING'],
    ['ver' => '8.5.13-rc1+build.1','strict' => 'FAIL','dev' => 'WARNING', 'label' => 'PHP 8.5.13-rc1+build.1 (prerelease + build) -> strict FAIL, dev WARNING'],

    // Unsupported major/minor release lines
    ['ver' => '7.4.33',           'strict' => 'FAIL', 'dev' => 'FAIL',    'label' => 'PHP 7.4.33 (< 8.0) -> strict FAIL, dev FAIL'],
    ['ver' => '8.0.30',           'strict' => 'FAIL', 'dev' => 'WARNING', 'label' => 'PHP 8.0.30 -> strict FAIL, dev WARNING'],
    ['ver' => '8.1.31',           'strict' => 'FAIL', 'dev' => 'WARNING', 'label' => 'PHP 8.1.31 -> strict FAIL, dev WARNING'],
    ['ver' => '8.2.28',           'strict' => 'FAIL', 'dev' => 'WARNING', 'label' => 'PHP 8.2.28 -> strict FAIL, dev WARNING'],
    ['ver' => '8.3.19',           'strict' => 'FAIL', 'dev' => 'WARNING', 'label' => 'PHP 8.3.19 -> strict FAIL, dev WARNING'],
    ['ver' => '8.4.99',           'strict' => 'FAIL', 'dev' => 'WARNING', 'label' => 'PHP 8.4.99 -> strict FAIL, dev WARNING'],
    ['ver' => '8.7.0',            'strict' => 'FAIL', 'dev' => 'WARNING', 'label' => 'PHP 8.7.0 (unapproved future line) -> strict FAIL, dev WARNING'],
    ['ver' => '9.0.0',            'strict' => 'FAIL', 'dev' => 'WARNING', 'label' => 'PHP 9.0.0 (unapproved major) -> strict FAIL, dev WARNING'],

    // Malformed version inputs (strict FAIL & dev FAIL)
    ['ver' => 'invalid',          'strict' => 'FAIL', 'dev' => 'FAIL',    'label' => 'Malformed "invalid" -> strict FAIL, dev FAIL'],
    ['ver' => '',                 'strict' => 'FAIL', 'dev' => 'FAIL',    'label' => 'Empty string "" -> strict FAIL, dev FAIL'],
    ['ver' => '8.5',              'strict' => 'FAIL', 'dev' => 'FAIL',    'label' => 'Malformed "8.5" (missing patch) -> strict FAIL, dev FAIL'],
    ['ver' => '8.5.13.1',         'strict' => 'FAIL', 'dev' => 'FAIL',    'label' => 'Malformed "8.5.13.1" (4 parts) -> strict FAIL, dev FAIL'],
    ['ver' => '8.5.13+',          'strict' => 'FAIL', 'dev' => 'FAIL',    'label' => 'Malformed "8.5.13+" (empty build) -> strict FAIL, dev FAIL'],
    ['ver' => '8.5.13-',          'strict' => 'FAIL', 'dev' => 'FAIL',    'label' => 'Malformed "8.5.13-" (empty prerelease) -> strict FAIL, dev FAIL'],
    ['ver' => '8..13',            'strict' => 'FAIL', 'dev' => 'FAIL',    'label' => 'Malformed "8..13" -> strict FAIL, dev FAIL'],
    ['ver' => 'v8.5.13',          'strict' => 'FAIL', 'dev' => 'FAIL',    'label' => 'Malformed "v8.5.13" (leading v) -> strict FAIL, dev FAIL'],
    ['ver' => '8.5.13+bad..meta', 'strict' => 'FAIL', 'dev' => 'FAIL',    'label' => 'Malformed "8.5.13+bad..meta" -> strict FAIL, dev FAIL'],
];

foreach ($phpCases as $pc) {
    $resStrict = evaluatePhpVersionPolicy($pc['ver'], true);
    $resDev    = evaluatePhpVersionPolicy($pc['ver'], false);
    $expectedVerToken = ($pc['ver'] === '') ? '<empty>' : $pc['ver'];
    $hasMetadata = (
        strpos($resStrict['detail'], $expectedVerToken) !== false
        && strpos($resStrict['detail'], '8.5.x') !== false
        && strpos($resStrict['detail'], '8.6.x') !== false
        && strpos($resStrict['detail'], $pc['strict']) !== false
        && ($pc['strict'] === 'PASS' || $resStrict['remediation'] !== '')
    );
    pAssert(
        $resStrict['status'] === $pc['strict'] && $resDev['status'] === $pc['dev'] && $hasMetadata,
        $pc['label']
    );
}

// Verify CLI exit codes via scripts/preflight.php --strict-production --check-php-version=<ver>
echo "\n=== PART 4: Preflight CLI Exit-Code Verification ===\n";
$preflightScript = realpath(__DIR__ . '/../../scripts/preflight.php');
$cliCases = [
    ['ver' => '8.5.13',        'expectExit' => 0, 'label' => 'CLI --strict-production --check-php-version=8.5.13 -> exit 0'],
    ['ver' => '8.6.2+vendor.4','expectExit' => 0, 'label' => 'CLI --strict-production --check-php-version=8.6.2+vendor.4 -> exit 0'],
    ['ver' => '8.4.99',        'expectExit' => 1, 'label' => 'CLI --strict-production --check-php-version=8.4.99 (unsupported) -> exit 1'],
    ['ver' => '8.5.13-foo',    'expectExit' => 1, 'label' => 'CLI --strict-production --check-php-version=8.5.13-foo (arbitrary prerelease) -> exit 1'],
    ['ver' => '8.6.2-preview', 'expectExit' => 1, 'label' => 'CLI --strict-production --check-php-version=8.6.2-preview (prerelease) -> exit 1'],
    ['ver' => 'invalid',       'expectExit' => 1, 'label' => 'CLI --strict-production --check-php-version=invalid (malformed) -> exit 1'],
    ['ver' => '',              'expectExit' => 1, 'label' => 'CLI --strict-production --check-php-version="" (empty) -> exit 1'],
];
foreach ($cliCases as $cc) {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg((string)$preflightScript)
        . ' --strict-production ' . escapeshellarg('--check-php-version=' . $cc['ver']);
    $outLines = [];
    $exitCode = -1;
    exec($cmd, $outLines, $exitCode);
    $outText = implode("\n", $outLines);
    $expectedStatus = ($cc['expectExit'] === 0) ? '[PASS' : '[FAIL';
    pAssert($exitCode === $cc['expectExit'] && strpos($outText, $expectedStatus) !== false, $cc['label']);
}

echo "\nPreflight privilege & PHP version policy test summary: PASSED=$passed FAILED=$failed\n";
exit($failed > 0 ? 1 : 0);
