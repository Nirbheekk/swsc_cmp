<?php
declare(strict_types=1);

/**
 * SWSC Complaint Management Portal - Production Preflight & Staging SMTP Checker
 *
 * Read-only CLI diagnostic tool. Never modifies configuration, never alters DB records,
 * and never prints passwords, SMTP credentials, reset tokens, or other secrets.
 *
 * Usage (CLI only):
 *   php scripts/preflight.php
 *   php scripts/preflight.php --strict-production
 *   php scripts/preflight.php --db-policy=runtime|migration
 *   php scripts/preflight.php --send-test-email=approved-test@example.com
 *   php scripts/preflight.php --strict-production --check-php-version=8.5.13
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('CLI only.');
}

$strictProd = false;
$dbPolicy = 'runtime';
$testEmailRecipient = null;
$checkPhpVersionOnly = null;
foreach (array_slice($argv ?? [], 1) as $arg) {
    if ($arg === '--strict-production') {
        $strictProd = true;
    } elseif (strpos($arg, '--db-policy=') === 0) {
        $val = strtolower(trim(substr($arg, strlen('--db-policy='))));
        if (in_array($val, ['runtime', 'migration'], true)) {
            $dbPolicy = $val;
        }
    } elseif (strpos($arg, '--send-test-email=') === 0) {
        $testEmailRecipient = trim(substr($arg, strlen('--send-test-email=')));
    } elseif (strpos($arg, '--check-php-version=') === 0) {
        $checkPhpVersionOnly = substr($arg, strlen('--check-php-version='));
    }
}

$counts = ['PASS' => 0, 'FAIL' => 0, 'WARNING' => 0, 'NOT VERIFIED' => 0, 'NOT TESTED' => 0];

function reportCheck(string $status, string $name, string $detail): void {
    global $counts;
    if (!isset($counts[$status])) {
        $status = 'FAIL';
    }
    $counts[$status]++;
    printf("[%s] %-36s %s\n", str_pad($status, 12), $name, $detail);
}

require_once __DIR__ . '/../includes/php_version_policy.php';

// Standalone PHP version policy check mode (never spoofs or runs full production preflight)
if ($checkPhpVersionOnly !== null) {
    $res = evaluatePhpVersionPolicy($checkPhpVersionOnly, $strictProd);
    reportCheck($res['status'], 'PHP Version (Policy Check Only)', $res['detail']);
    exit($res['status'] === 'FAIL' ? 1 : 0);
}

echo "========================================================================\n";
echo "SWSC CMP Production Preflight Checker (" . ($strictProd ? 'STRICT PRODUCTION' : 'STANDARD') . ", DB Policy: " . strtoupper($dbPolicy) . ")\n";
echo "========================================================================\n";

// 1. PHP Version (semantic policy: PHP 8.5.x recommended or PHP 8.6.x stable GA)
$phpPolicyRes = evaluatePhpVersionPolicy(PHP_VERSION, $strictProd);
reportCheck($phpPolicyRes['status'], 'PHP Version', $phpPolicyRes['detail']);

// 2. Required PHP Extensions (matching actual runtime usage: mysqli, finfo, PHPMailer TLS/OpenSSL, mbstring, json, session, getimagesize)
$requiredExts = ['mysqli', 'fileinfo', 'openssl', 'mbstring', 'json', 'session', 'ctype', 'filter'];
$missingExts = array_values(array_filter($requiredExts, fn(string $ext): bool => !extension_loaded($ext)));
if (count($missingExts) === 0 && function_exists('getimagesize')) {
    reportCheck('PASS', 'Required PHP Extensions', implode(', ', $requiredExts) . ', getimagesize()');
} else {
    $detail = count($missingExts) > 0 ? 'Missing: ' . implode(', ', $missingExts) : 'getimagesize() unavailable';
    reportCheck('FAIL', 'Required PHP Extensions', $detail);
}

// 3. Core runtime files
$projectRoot = realpath(__DIR__ . '/..') ?: dirname(__DIR__);
$requiredFiles = [
    'index.php',
    'login.php',
    'register.php',
    'logout.php',
    'forgot_password.php',
    'reset_password.php',
    'change_password.php',
    'accept_invite.php',
    'track.php',
    'attachment.php',
    'complaint_detail.php',
    'edit_complaint.php',
    'delete_complaint.php',
    'includes/db.php',
    'includes/db_privilege_policy.php',
    'includes/php_version_policy.php',
    'includes/header.php',
    'includes/footer.php',
    'includes/mail_config.example.php',
    'includes/.htaccess',
    'admin/dashboard.php',
    'admin/complaints.php',
    'admin/view_complaint.php',
    'admin/users.php',
    'admin/export.php',
    'admin/mail_test.php',
    'student/dashboard.php',
    'student/complaint.php',
    'student/view.php',
    'teacher/dashboard.php',
    'teacher/complaint.php',
    'teacher/view.php',
    'mailer/PHPMailer.php',
    'mailer/SMTP.php',
    'mailer/Exception.php',
    'css/style.css',
    'js/app.js',
    '.htaccess',
    'logs/.htaccess',
    'uploads/.htaccess',
    'migrations/.htaccess',
    'scripts/.htaccess',
];
$missingFiles = [];
foreach ($requiredFiles as $rel) {
    if (!is_file($projectRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel))) {
        $missingFiles[] = $rel;
    }
}
if (count($missingFiles) === 0) {
    reportCheck('PASS', 'Required Application Files', count($requiredFiles) . ' core files present');
} else {
    reportCheck('FAIL', 'Required Application Files', 'Missing: ' . implode(', ', $missingFiles));
}

// 4. Load application bootstrap & verify DB connectivity (read-only)
$dbConnected = false;
$conn = null;
try {
    require_once $projectRoot . '/includes/db.php';
    $dbConnected = ($conn instanceof mysqli && $conn->query('SELECT 1') !== false);
    if ($dbConnected) {
        reportCheck('PASS', 'Database Connectivity', 'Connected to DB "' . DB_NAME . '" on port ' . DB_PORT . ' (' . $conn->server_info . ')');
    } else {
        reportCheck('FAIL', 'Database Connectivity', 'Database connectivity probe (SELECT 1) failed.');
    }
} catch (\Throwable $e) {
    reportCheck('FAIL', 'Database Connectivity', 'Unable to connect (check SWSC_DB_* settings).');
}

// 5. Database credential & least-privilege check
if ($dbConnected && $conn instanceof mysqli) {
    $isRoot = (strtolower(DB_USER) === 'root');
    $emptyPass = (DB_PASS === '');
    if ($isRoot || $emptyPass) {
        $msg = 'DB user is "' . DB_USER . '"' . ($emptyPass ? ' with empty password' : '') . '; use a dedicated least-privilege DB user with a strong password in production.';
        reportCheck($strictProd ? 'FAIL' : 'WARNING', 'Database Credentials', $msg);
    } else {
        reportCheck('PASS', 'Database Credentials', 'Non-root DB user "' . DB_USER . '" with non-empty password.');
    }

    require_once $projectRoot . '/includes/db_privilege_policy.php';
    $privReport = inspectDatabasePrivileges($conn, DB_NAME, $dbPolicy);
    $acctLabel = $privReport['current_user'] !== '' ? $privReport['current_user'] : DB_USER;
    $engineLabel = $privReport['engine'] . ' ' . $privReport['server_version'];

    reportCheck(
        'PASS',
        'Database Server & Identity',
        $engineLabel . ' | authenticated as ' . $acctLabel . ' | policy=' . $dbPolicy
    );

    if ($privReport['status'] === 'PASS') {
        $dbPrivs = implode(', ', $privReport['evaluation']['target_db_privileges']);
        reportCheck(
            'PASS',
            'Database Privileges (' . $dbPolicy . ')',
            'Least-privilege verified on `' . DB_NAME . '`.* (' . $dbPrivs . '); no excessive global or schema grants.'
        );
    } elseif ($privReport['status'] === 'NOT VERIFIED') {
        reportCheck(
            'NOT VERIFIED',
            'Database Privileges (' . $dbPolicy . ')',
            'Grant inspection incomplete (never treated as PASS). Run manually as DBA: ' . $privReport['manual_sql']
        );
    } else {
        $violations = $privReport['evaluation']['violations'];
        $summary = implode(' | ', array_slice($violations, 0, 4));
        if (count($violations) > 4) {
            $summary .= ' (+' . (count($violations) - 4) . ' more)';
        }
        reportCheck(
            'FAIL',
            'Database Privileges (' . $dbPolicy . ')',
            $summary
        );
        echo "  Remediation (use placeholders, keep runtime and migration accounts separate):\n";
        foreach (explode("\n", formatSafeDbRemediation(DB_NAME)) as $remLine) {
            echo "    " . $remLine . "\n";
        }
    }

    // 6. Schema & migrations 001-007 check
    $expectedTables = [
        'users',
        'categories',
        'complaints',
        'complaint_status_history',
        'login_attempts',
        'teacher_invitations',
        'password_reset_requests',
        'tracking_rate_limits',
    ];
    $tblRes = $conn->prepare('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?');
    $dbNameVal = DB_NAME;
    $tblRes->bind_param('s', $dbNameVal);
    $tblRes->execute();
    $foundTables = [];
    $r = $tblRes->get_result();
    while ($tr = $r->fetch_assoc()) {
        $foundTables[] = (string)$tr['TABLE_NAME'];
    }
    $missingTables = array_values(array_diff($expectedTables, $foundTables));

    $expectedCols = [
        ['users', 'session_version'],
        ['users', 'is_active'],
        ['users', 'anonymized_at'],
        ['users', 'reset_email_sent'],
        ['users', 'reset_delivery_state'],
        ['users', 'reset_requested_at'],
        ['categories', 'category_id'],
        ['complaints', 'tracking_token'],
        ['complaints', 'category_id'],
        ['complaints', 'public_resolution_message'],
        ['complaint_status_history', 'public_message'],
    ];
    $colStmt = $conn->prepare(
        'SELECT IS_NULLABLE, DATA_TYPE, COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?'
    );
    $missingCols = [];
    $tokenNullable = false;
    $categoryNullable = false;
    $categoryTypeIssues = [];
    foreach ($expectedCols as [$tbl, $col]) {
        $colStmt->bind_param('sss', $dbNameVal, $tbl, $col);
        $colStmt->execute();
        $cr = $colStmt->get_result()->fetch_assoc();
        if (!$cr) {
            $missingCols[] = "$tbl.$col";
        } else {
            if ($tbl === 'complaints' && $col === 'tracking_token' && strtoupper((string)$cr['IS_NULLABLE']) === 'YES') {
                $tokenNullable = true;
            }
            if ($tbl === 'complaints' && $col === 'category_id' && strtoupper((string)$cr['IS_NULLABLE']) === 'YES') {
                $categoryNullable = true;
            }
            if (($tbl === 'categories' || $tbl === 'complaints') && $col === 'category_id') {
                $dt = strtolower((string)$cr['DATA_TYPE']);
                $ct = strtolower((string)$cr['COLUMN_TYPE']);
                if (!in_array($dt, ['int', 'integer'], true) || strpos($ct, 'unsigned') !== false) {
                    $categoryTypeIssues[] = "{$tbl}.{$col} is {$ct} (expected signed int)";
                }
            }
        }
    }

    $fkStmt = $conn->prepare(
        "SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = ? AND TABLE_NAME = 'complaints' AND REFERENCED_TABLE_NAME = 'users' LIMIT 1"
    );
    $fkStmt->bind_param('s', $dbNameVal);
    $fkStmt->execute();
    $fkRow = $fkStmt->get_result()->fetch_assoc();
    $fkRule = strtoupper((string)($fkRow['DELETE_RULE'] ?? 'MISSING'));

    $catKcuStmt = $conn->prepare(
        "SELECT CONSTRAINT_NAME
         FROM information_schema.KEY_COLUMN_USAGE
         WHERE TABLE_SCHEMA = ?
           AND TABLE_NAME = 'complaints'
           AND COLUMN_NAME = 'category_id'
           AND REFERENCED_TABLE_NAME = 'categories'
           AND REFERENCED_COLUMN_NAME = 'category_id'"
    );
    $catKcuStmt->bind_param('s', $dbNameVal);
    $catKcuStmt->execute();
    $catKcuRes = $catKcuStmt->get_result();
    $catFkNames = [];
    while ($ck = $catKcuRes->fetch_assoc()) {
        $catFkNames[] = (string)$ck['CONSTRAINT_NAME'];
    }
    $catFkNames = array_values(array_unique($catFkNames));
    $catFkRule = 'MISSING';
    $catFkUpdateRule = 'MISSING';
    if (count($catFkNames) === 1) {
        $catFkStmt = $conn->prepare(
            "SELECT DELETE_RULE, UPDATE_RULE
             FROM information_schema.REFERENTIAL_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = ? AND TABLE_NAME = 'complaints' AND CONSTRAINT_NAME = ? LIMIT 1"
        );
        $catFkNameSingle = $catFkNames[0];
        $catFkStmt->bind_param('ss', $dbNameVal, $catFkNameSingle);
        $catFkStmt->execute();
        $catFkRow = $catFkStmt->get_result()->fetch_assoc();
        $catFkRule = strtoupper((string)($catFkRow['DELETE_RULE'] ?? 'MISSING'));
        $catFkUpdateRule = strtoupper((string)($catFkRow['UPDATE_RULE'] ?? 'MISSING'));
    } elseif (count($catFkNames) > 1) {
        $catFkRule = 'DUPLICATE(' . count($catFkNames) . ')';
    }

    if (
        count($missingTables) === 0
        && count($missingCols) === 0
        && count($categoryTypeIssues) === 0
        && !$tokenNullable
        && !$categoryNullable
        && $fkRule === 'SET NULL'
        && $catFkRule === 'RESTRICT'
        && $catFkUpdateRule === 'RESTRICT'
    ) {
        reportCheck(
            'PASS',
            'Database Migrations (001-007)',
            'All 8 tables, required columns, canonical signed INT category_id, NOT NULL tracking_token & category_id, users FK SET NULL, and categories.category_id FK RESTRICT/RESTRICT verified.'
        );
    } else {
        $issues = [];
        if (count($missingTables) > 0) {
            $issues[] = 'missing tables: ' . implode(', ', $missingTables);
        }
        if (count($missingCols) > 0) {
            $issues[] = 'missing columns: ' . implode(', ', $missingCols);
        }
        if (count($categoryTypeIssues) > 0) {
            $issues[] = implode('; ', $categoryTypeIssues);
        }
        if ($tokenNullable) {
            $issues[] = 'complaints.tracking_token is still nullable';
        }
        if ($categoryNullable) {
            $issues[] = 'complaints.category_id is still nullable (apply migration 007)';
        }
        if ($fkRule !== 'SET NULL') {
            $issues[] = 'complaints->users FK DELETE_RULE is ' . $fkRule . ' (expected SET NULL)';
        }
        if ($catFkRule !== 'RESTRICT' || $catFkUpdateRule !== 'RESTRICT') {
            $issues[] = 'complaints.category_id->categories.category_id FK rules are DELETE=' . $catFkRule . '/UPDATE=' . $catFkUpdateRule . ' (expected RESTRICT/RESTRICT; apply migration 007)';
        }
        reportCheck('FAIL', 'Database Migrations (001-007)', implode('; ', $issues));
    }

    // 7. Unsafe default admin password check (read-only in-memory verification, never prints hashes)
    $admRes = $conn->query("SELECT user_id, email, password FROM users WHERE role = 'admin' AND is_active = 1");
    $weakAdmins = [];
    $legacyAdmins = [];
    while ($adm = $admRes->fetch_assoc()) {
        $h = (string)$adm['password'];
        if (password_verify('admin123', $h) || (strlen($h) === 32 && ctype_xdigit($h) && hash_equals(strtolower($h), md5('admin123')))) {
            $weakAdmins[] = 'user_id=' . (int)$adm['user_id'];
        }
        if (strlen($h) === 32 && ctype_xdigit($h)) {
            $legacyAdmins[] = 'user_id=' . (int)$adm['user_id'];
        }
    }
    if (count($weakAdmins) > 0) {
        reportCheck('FAIL', 'Default Admin Password', 'Active admin account still uses default password admin123 (' . implode(', ', $weakAdmins) . '). Change immediately before deployment.');
    } elseif (count($legacyAdmins) > 0) {
        reportCheck('WARNING', 'Default Admin Password', 'Active admin uses legacy MD5 hash (' . implode(', ', $legacyAdmins) . '); log in or reset password to upgrade to bcrypt.');
    } else {
        reportCheck('PASS', 'Default Admin Password', 'No active admin account uses default password admin123.');
    }
}

// 8. PHP runtime security settings
$displayErrors = filter_var((string)ini_get('display_errors'), FILTER_VALIDATE_BOOLEAN);
$logErrors = filter_var((string)ini_get('log_errors'), FILTER_VALIDATE_BOOLEAN);
$exposePhp = filter_var((string)ini_get('expose_php'), FILTER_VALIDATE_BOOLEAN);
if (!$displayErrors && $logErrors && !$exposePhp) {
    reportCheck('PASS', 'PHP Error & Exposure Settings', 'display_errors=Off, log_errors=On, expose_php=Off');
} else {
    $flags = [];
    if ($displayErrors) {
        $flags[] = 'display_errors=On (set Off in prod)';
    }
    if (!$logErrors) {
        $flags[] = 'log_errors=Off (set On in prod)';
    }
    if ($exposePhp) {
        $flags[] = 'expose_php=On (set Off in prod)';
    }
    reportCheck($strictProd ? 'FAIL' : 'WARNING', 'PHP Error & Exposure Settings', implode('; ', $flags));
}

$uploadMax = (string)ini_get('upload_max_filesize');
$postMax = (string)ini_get('post_max_size');
$memLimit = (string)ini_get('memory_limit');
reportCheck('PASS', 'PHP Resource Limits', "upload_max_filesize=$uploadMax, post_max_size=$postMax, memory_limit=$memLimit");

// 9. HTTPS, Base URL & Session Cookie Configuration
$baseUrl = function_exists('getBaseUrl') ? getBaseUrl() : '';
$isHttpsBase = (stripos($baseUrl, 'https://') === 0);
$cookieSecureEnv = getenv('SWSC_SESSION_COOKIE_SECURE');
$cookiePath = function_exists('getAppConfig') ? (string)getAppConfig('SESSION_COOKIE_PATH', '/') : '/';
if ($isHttpsBase) {
    reportCheck('PASS', 'HTTPS & Base URL', 'BASE_URL uses HTTPS (' . $baseUrl . '), cookie_path=' . $cookiePath);
} else {
    reportCheck(
        $strictProd ? 'FAIL' : 'WARNING',
        'HTTPS & Base URL',
        'BASE_URL is "' . $baseUrl . '" (not HTTPS). Set SWSC_BASE_URL=https://... and enable HTTPS before production.'
    );
}

if ($cookieSecureEnv !== false && filter_var($cookieSecureEnv, FILTER_VALIDATE_BOOLEAN)) {
    reportCheck('PASS', 'Session Cookie Secure Flag', 'SWSC_SESSION_COOKIE_SECURE=true (HttpOnly=true, SameSite=Lax)');
} else {
    reportCheck(
        $strictProd && !$isHttpsBase ? 'FAIL' : 'WARNING',
        'Session Cookie Secure Flag',
        'Automatic based on HTTPS request detection (HttpOnly=true, SameSite=Lax). Set SWSC_SESSION_COOKIE_SECURE=true behind HTTPS.'
    );
}

// 10. Private Upload Storage (outside web root, readable & writable)
$privateDir = function_exists('getPrivateUploadDir') ? getPrivateUploadDir(false) : null;
if ($privateDir !== null && is_dir($privateDir) && is_readable($privateDir) && is_writable($privateDir)) {
    $insideRoot = function_exists('isPathInsideDirectory') && isPathInsideDirectory($privateDir, $projectRoot);
    if ($insideRoot) {
        reportCheck('FAIL', 'Private Upload Storage', 'Storage directory resolves inside public web root.');
    } else {
        reportCheck('PASS', 'Private Upload Storage', 'Outside web root, readable & writable (' . $privateDir . ')');
    }
} else {
    reportCheck('FAIL', 'Private Upload Storage', 'Private upload storage directory does not exist, is not writable, or points inside the web root. Set SWSC_UPLOAD_STORAGE_DIR.');
}

// Check legacy uploads/ for any un-migrated files
$legacyUploads = $projectRoot . DIRECTORY_SEPARATOR . 'uploads';
if (is_dir($legacyUploads)) {
    $legacyFiles = array_values(array_filter(
        scandir($legacyUploads) ?: [],
        fn(string $f): bool => !in_array($f, ['.', '..', '.htaccess', '.gitkeep'], true)
    ));
    if (count($legacyFiles) > 0) {
        reportCheck('WARNING', 'Legacy Public Uploads', count($legacyFiles) . ' file(s) still present in legacy uploads/; run scripts/migrate_uploads_to_private.php.');
    } else {
        reportCheck('PASS', 'Legacy Public Uploads', 'No un-migrated user files in legacy uploads/ directory.');
    }
}

// 11. Writable logs directory
$logsDir = $projectRoot . DIRECTORY_SEPARATOR . 'logs';
if (is_dir($logsDir) && is_writable($logsDir)) {
    reportCheck('PASS', 'Logs Directory', 'Writable and protected by logs/.htaccess');
} else {
    reportCheck('FAIL', 'Logs Directory', 'logs/ directory missing or not writable.');
}

// 12. SMTP configuration presence (NEVER prints secrets)
$mailMode = strtolower((string)(function_exists('getAppConfig') ? getAppConfig('MAIL_MODE', 'smtp') : 'smtp'));
$mailHost = trim((string)(function_exists('getAppConfig') ? getAppConfig('MAIL_HOST', '') : ''));
$mailPort = (int)(function_exists('getAppConfig') ? getAppConfig('MAIL_PORT', 587) : 587);
$mailEnc = function_exists('getMailEncryption') ? getMailEncryption() : 'tls';
$mailUserSet = trim((string)(function_exists('getAppConfig') ? getAppConfig('MAIL_USERNAME', '') : '')) !== ''
    && trim((string)getAppConfig('MAIL_USERNAME', '')) !== 'your-email@example.com';
$mailPassSet = trim((string)(function_exists('getAppConfig') ? getAppConfig('MAIL_PASSWORD', '') : '')) !== '';
$mailFromVal = function_exists('getMailFromAddress') ? getMailFromAddress('') : trim((string)(function_exists('getAppConfig') ? getAppConfig('MAIL_FROM', '') : ''));
$mailFromSet = $mailFromVal !== '' && $mailFromVal !== 'your-email@example.com';
$envPasswordUsed = (getenv('SWSC_MAIL_PASSWORD') !== false && trim((string)getenv('SWSC_MAIL_PASSWORD')) !== '');
$localConfigPresent = is_file($projectRoot . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'mail_config.php');

$smtpSummary = sprintf(
    'mode=%s, host=%s, port=%d, enc=%s, user=%s, password=%s (via_env=%s), from=%s',
    $mailMode,
    $mailHost !== '' ? $mailHost : 'NOT SET',
    $mailPort,
    $mailEnc,
    $mailUserSet ? 'SET' : 'NOT SET',
    $mailPassSet ? 'SET' : 'NOT SET',
    $envPasswordUsed ? 'yes' : 'no',
    $mailFromSet ? 'SET' : 'NOT SET'
);

if ($mailMode === 'smtp' && $mailHost !== '' && $mailUserSet && $mailPassSet && $mailFromSet) {
    if ($strictProd && !$envPasswordUsed && $localConfigPresent) {
        reportCheck('WARNING', 'SMTP Configuration', $smtpSummary . ' (prefer SWSC_MAIL_* env vars over local mail_config.php in production)');
    } else {
        reportCheck('PASS', 'SMTP Configuration', $smtpSummary);
    }
} elseif ($mailMode === 'log') {
    reportCheck($strictProd ? 'FAIL' : 'WARNING', 'SMTP Configuration', $smtpSummary . ' (log mode is for local/automated testing only)');
} else {
    reportCheck($strictProd ? 'FAIL' : 'WARNING', 'SMTP Configuration', $smtpSummary . ' (incomplete SMTP configuration)');
}

// 13. Explicit Staging SMTP Delivery Verification (opt-in ONLY)
if ($testEmailRecipient === null) {
    reportCheck('NOT TESTED', 'Live SMTP Delivery Test', 'Skipped by default. Run with --send-test-email=<approved-test-inbox> on staging to verify real delivery.');
} else {
    if (!filter_var($testEmailRecipient, FILTER_VALIDATE_EMAIL)) {
        reportCheck('FAIL', 'Live SMTP Delivery Test', 'Invalid --send-test-email recipient format.');
    } elseif ($mailMode !== 'smtp') {
        reportCheck('FAIL', 'Live SMTP Delivery Test', 'Refusing live SMTP test because SWSC_MAIL_MODE=' . $mailMode . ' (must be smtp).');
    } else {
        $subject = 'SWSC CMP Staging SMTP Preflight Test';
        $body = emailTemplate(
            'Staging SMTP Preflight Test',
            'Automated staging connectivity check.',
            '<p>This single test message confirms PHPMailer SMTP authentication and TLS/SSL transport succeeded from the SWSC CMP preflight script.</p>'
        );
        $sent = sendEmail($testEmailRecipient, $subject, $body);
        if ($sent) {
            reportCheck('PASS', 'Live SMTP Delivery Test', 'SMTP accepted test email for designated test mailbox.');
        } else {
            reportCheck('FAIL', 'Live SMTP Delivery Test', 'SMTP delivery failed. Inspect logs/mail_errors.log (secrets are redacted).');
        }
    }
}

echo "------------------------------------------------------------------------\n";
printf(
    "SUMMARY: PASS=%d  FAIL=%d  WARNING=%d  NOT VERIFIED=%d  NOT TESTED=%d\n",
    $counts['PASS'],
    $counts['FAIL'],
    $counts['WARNING'],
    $counts['NOT VERIFIED'],
    $counts['NOT TESTED']
);
echo "========================================================================\n";

$exitFail = ($counts['FAIL'] > 0) || ($strictProd && $counts['NOT VERIFIED'] > 0);
exit($exitFail ? 1 : 0);
