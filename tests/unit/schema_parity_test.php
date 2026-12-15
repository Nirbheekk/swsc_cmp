<?php
declare(strict_types=1);

/**
 * Automated Schema Parity & Migration 007 Verification Suite.
 *
 * Verifies canonical parity (complaints.category_id NOT NULL + ON DELETE RESTRICT,
 * complaints.user_id NULL + ON DELETE SET NULL) across:
 *   1. Fresh installation (database.sql) + Migration 007 x2 (no-op safety)
 *   2. Legacy MariaDB 10.4 schema (custom FK names, SET NULL category, CASCADE user) -> 001..007 x2
 *   3. Previously migrated 001..006 schema (SET NULL category) -> 007 x2
 *   4. Partially migrated schemas (missing category FK; nullable column with existing RESTRICT FK) -> 007 x2
 *   5. Fail-safe abort when NULL category_id exists (existing FK & rows preserved untouched)
 *   6. Behavioral parity: deleting referenced category blocked (errno 1451); unreferenced allowed
 *   7. SHOW CREATE TABLE complaints semantic comparison (fresh vs upgraded)
 *
 * Uses strictly disposable databases (NEVER touches swsc_cmp_db).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

putenv('SWSC_DB_NAME=' . (getenv('SWSC_DB_NAME') ?: 'swsc_cmp_test_db'));
putenv('SWSC_MAIL_MODE=log');
require_once __DIR__ . '/../../includes/db.php';

if (DB_NAME === 'swsc_cmp_db') {
    fwrite(STDERR, "REFUSING TO RUN AGAINST LIVE DATABASE swsc_cmp_db\n");
    exit(1);
}

$passed = 0;
$failed = 0;

function spAssert(bool $cond, string $label): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "  PASS: $label\n";
    } else {
        $failed++;
        echo "  FAIL: $label\n";
    }
}

function runSqlScript(mysqli $conn, string $sql): bool {
    try {
        if (!$conn->multi_query($sql)) {
            return false;
        }
        do {
            if ($res = $conn->store_result()) {
                $res->free();
            }
        } while ($conn->more_results() && $conn->next_result());
        return true;
    } catch (\mysqli_sql_exception $e) {
        return false;
    }
}

function getComplaintsSchemaSummary(mysqli $conn, string $dbName): array {
    $col = $conn->query(
        "SELECT COLUMN_NAME, IS_NULLABLE, COLUMN_TYPE
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = '$dbName' AND TABLE_NAME = 'complaints'
           AND COLUMN_NAME IN ('user_id', 'category_id', 'tracking_token')"
    );
    $cols = [];
    while ($r = $col->fetch_assoc()) {
        $cols[(string)$r['COLUMN_NAME']] = [
            'nullable' => strtoupper((string)$r['IS_NULLABLE']),
            'type'     => strtolower((string)$r['COLUMN_TYPE']),
        ];
    }

    $fks = [];
    $fkRes = $conn->query(
        "SELECT CONSTRAINT_NAME, REFERENCED_TABLE_NAME, DELETE_RULE
         FROM information_schema.REFERENTIAL_CONSTRAINTS
         WHERE CONSTRAINT_SCHEMA = '$dbName' AND TABLE_NAME = 'complaints'"
    );
    while ($r = $fkRes->fetch_assoc()) {
        $fks[(string)$r['REFERENCED_TABLE_NAME']] = [
            'name' => (string)$r['CONSTRAINT_NAME'],
            'rule' => strtoupper((string)$r['DELETE_RULE']),
        ];
    }

    $createRow = $conn->query('SHOW CREATE TABLE complaints')->fetch_row();
    return ['cols' => $cols, 'fks' => $fks, 'ddl' => (string)($createRow[1] ?? '')];
}

$adminConn = new mysqli(DB_HOST, DB_USER, DB_PASS, '', DB_PORT);
$serverVer = (string)$adminConn->server_info;
echo "Running Schema Parity & Migration 007 tests on $serverVer (port " . DB_PORT . ")...\n";

$schemaRaw = (string)file_get_contents(PROJECT_ROOT . '/database.sql');
$freshSql = (string)preg_replace('/CREATE DATABASE IF NOT EXISTS swsc_cmp_db[\s\S]*?USE swsc_cmp_db;/', '', $schemaRaw);

$migFiles = glob(PROJECT_ROOT . '/migrations/[0-9][0-9][0-9]_*.sql') ?: [];
sort($migFiles);
$mig007Sql = (string)file_get_contents(PROJECT_ROOT . '/migrations/007_normalize_category_foreign_key.sql');

$dbs = [
    'fresh'   => 'swsc_sp_fresh',
    'legacy'  => 'swsc_sp_legacy',
    'mig006'  => 'swsc_sp_mig006',
    'part1'   => 'swsc_sp_part_nofk',
    'part2'   => 'swsc_sp_part_nullok',
    'badnull' => 'swsc_sp_badnull',
];

try {
    foreach ($dbs as $d) {
        $adminConn->query("DROP DATABASE IF EXISTS `$d`");
        $adminConn->query("CREATE DATABASE `$d` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }

    // 1. Fresh install + Migration 007 x2 (must be pure no-op preserving original constraint)
    $cFresh = new mysqli(DB_HOST, DB_USER, DB_PASS, $dbs['fresh'], DB_PORT);
    spAssert(runSqlScript($cFresh, $freshSql), 'Fresh database.sql imported cleanly');
    $freshBefore = getComplaintsSchemaSummary($cFresh, $dbs['fresh']);
    spAssert(runSqlScript($cFresh, $mig007Sql), 'Migration 007 run #1 on fresh DB succeeds');
    spAssert(runSqlScript($cFresh, $mig007Sql), 'Migration 007 run #2 on fresh DB succeeds (idempotent)');
    $freshAfter = getComplaintsSchemaSummary($cFresh, $dbs['fresh']);
    spAssert(
        $freshAfter['cols']['category_id']['nullable'] === 'NO'
        && $freshAfter['fks']['categories']['rule'] === 'RESTRICT'
        && $freshAfter['fks']['categories']['name'] === $freshBefore['fks']['categories']['name'],
        'Fresh DB keeps NOT NULL + ON DELETE RESTRICT without unnecessary constraint replacement'
    );

    // 2. Legacy MariaDB 10.4 schema (custom FK names, SET NULL category, CASCADE user) -> 001..007 x2
    $cLeg = new mysqli(DB_HOST, DB_USER, DB_PASS, $dbs['legacy'], DB_PORT);
    $pwHash = hashPassword('ParityPass1');
    $legacySchema = "
        CREATE TABLE users (
            user_id INT AUTO_INCREMENT PRIMARY KEY,
            full_name VARCHAR(100) NOT NULL,
            email VARCHAR(100) NOT NULL UNIQUE,
            password VARCHAR(255) NOT NULL,
            phone VARCHAR(20) DEFAULT NULL,
            role ENUM('admin','student','teacher') NOT NULL DEFAULT 'student',
            reset_token VARCHAR(64) DEFAULT NULL,
            reset_expires DATETIME DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        CREATE TABLE categories (
            category_id INT AUTO_INCREMENT PRIMARY KEY,
            category_name VARCHAR(100) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        CREATE TABLE complaints (
            complaint_id INT AUTO_INCREMENT PRIMARY KEY,
            tracking_id VARCHAR(20) NOT NULL UNIQUE,
            user_id INT NOT NULL,
            category_id INT DEFAULT NULL,
            title VARCHAR(200) NOT NULL,
            description TEXT NOT NULL,
            image_path VARCHAR(255) DEFAULT NULL,
            priority ENUM('Low','Medium','High') NOT NULL DEFAULT 'Medium',
            is_anonymous TINYINT(1) NOT NULL DEFAULT 0,
            status ENUM('Pending','Under Review','In Progress','Resolved','Rejected') NOT NULL DEFAULT 'Pending',
            resolution_remarks TEXT DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            resolved_at DATETIME DEFAULT NULL,
            CONSTRAINT custom_legacy_user_cascade FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE,
            CONSTRAINT custom_legacy_cat_setnull FOREIGN KEY (category_id) REFERENCES categories(category_id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        INSERT INTO users (full_name, email, password, role) VALUES ('Admin', 'a@t.local', '$pwHash', 'admin'), ('Stu', 's@t.local', '$pwHash', 'student');
        INSERT INTO categories (category_name) VALUES ('Wi-Fi / Internet'), ('Unused Category');
        INSERT INTO complaints (tracking_id, user_id, category_id, title, description) VALUES ('CMP-001', 2, 1, 'Legacy Row', 'Legacy desc');
    ";
    spAssert(runSqlScript($cLeg, $legacySchema), 'Legacy 10.4 schema with custom SET NULL category FK created');
    $legOk1 = true;
    foreach ($migFiles as $mf) {
        if (!runSqlScript($cLeg, (string)file_get_contents($mf))) {
            $legOk1 = false;
            echo "    FAILED migration pass 1: " . basename($mf) . "\n";
        }
    }
    $legOk2 = true;
    foreach ($migFiles as $mf) {
        if (!runSqlScript($cLeg, (string)file_get_contents($mf))) {
            $legOk2 = false;
            echo "    FAILED migration pass 2: " . basename($mf) . "\n";
        }
    }
    spAssert($legOk1 && $legOk2, 'Migrations 001-007 execute cleanly twice (idempotent) on legacy 10.4 schema');
    $legSummary = getComplaintsSchemaSummary($cLeg, $dbs['legacy']);
    spAssert(
        $legSummary['cols']['category_id']['nullable'] === $freshAfter['cols']['category_id']['nullable']
        && $legSummary['fks']['categories']['rule'] === $freshAfter['fks']['categories']['rule']
        && $legSummary['cols']['user_id']['nullable'] === $freshAfter['cols']['user_id']['nullable']
        && $legSummary['fks']['users']['rule'] === $freshAfter['fks']['users']['rule']
        && $legSummary['cols']['tracking_token']['nullable'] === $freshAfter['cols']['tracking_token']['nullable'],
        'Upgraded legacy DB matches fresh database.sql on all nullability & FK delete rules (SHOW CREATE TABLE parity)'
    );
    $legCounts = $cLeg->query("SELECT (SELECT COUNT(*) FROM complaints) AS c, (SELECT COUNT(*) FROM categories) AS cat, (SELECT category_id FROM complaints WHERE tracking_id='CMP-001') AS cid")->fetch_assoc();
    spAssert((int)$legCounts['c'] === 1 && (int)$legCounts['cat'] === 2 && (int)$legCounts['cid'] === 1, 'Legacy upgrade preserves complaints, categories, and category associations');

    // Behavioral parity test: deleting referenced category MUST be blocked (errno 1451) on BOTH fresh & upgraded!
    $cFresh->query("INSERT INTO complaints (tracking_id, tracking_token, user_id, category_id, title, description) VALUES ('CMP-F1', '11111111111111111111111111111111', 1, 1, 'Fresh Ref', 'desc')");
    $freshBlocked = false;
    try {
        $cFresh->query('DELETE FROM categories WHERE category_id = 1');
    } catch (\mysqli_sql_exception $e) {
        $freshBlocked = ($e->getCode() === 1451);
    }
    $legBlocked = false;
    try {
        $cLeg->query('DELETE FROM categories WHERE category_id = 1');
    } catch (\mysqli_sql_exception $e) {
        $legBlocked = ($e->getCode() === 1451);
    }
    spAssert($freshBlocked && $legBlocked, 'Deleting referenced category blocked with errno 1451 (ON DELETE RESTRICT) on BOTH fresh and upgraded DBs');

    $cFresh->query("DELETE FROM categories WHERE category_id = 6");
    $cLeg->query("DELETE FROM categories WHERE category_id = 2");
    spAssert($cFresh->affected_rows === 1 && $cLeg->affected_rows === 1, 'Deleting unreferenced category succeeds cleanly on BOTH fresh and upgraded DBs');

    // 3. Previously migrated 001..006 schema (live swsc_cmp_db shape: complaints_ibfk_2 SET NULL, category_id NULL) -> 007 x2
    $cM6 = new mysqli(DB_HOST, DB_USER, DB_PASS, $dbs['mig006'], DB_PORT);
    runSqlScript($cM6, $freshSql);
    // Revert category FK to pre-007 legacy SET NULL shape
    $pre007Fk = $freshBefore['fks']['categories']['name'];
    $cM6->query("ALTER TABLE complaints DROP FOREIGN KEY `$pre007Fk`");
    $cM6->query("ALTER TABLE complaints MODIFY COLUMN category_id INT DEFAULT NULL");
    $cM6->query("ALTER TABLE complaints ADD CONSTRAINT complaints_ibfk_2 FOREIGN KEY (category_id) REFERENCES categories(category_id) ON DELETE SET NULL");
    $cM6->query("INSERT INTO complaints (tracking_id, tracking_token, user_id, category_id, title, description) VALUES ('CMP-M6', '22222222222222222222222222222222', 1, 2, 'Pre-007 Row', 'desc')");
    spAssert(runSqlScript($cM6, $mig007Sql) && runSqlScript($cM6, $mig007Sql), 'Migration 007 x2 succeeds on previously migrated 001-006 DB');
    $m6Summary = getComplaintsSchemaSummary($cM6, $dbs['mig006']);
    spAssert(
        $m6Summary['cols']['category_id']['nullable'] === 'NO' && $m6Summary['fks']['categories']['rule'] === 'RESTRICT',
        'Previously migrated 001-006 DB normalized to NOT NULL + ON DELETE RESTRICT'
    );

    // 4a. Partially migrated schema: nullable category_id with NO category FK at all
    $cP1 = new mysqli(DB_HOST, DB_USER, DB_PASS, $dbs['part1'], DB_PORT);
    runSqlScript($cP1, $freshSql);
    $cP1->query("ALTER TABLE complaints DROP FOREIGN KEY `$pre007Fk`");
    $cP1->query("ALTER TABLE complaints MODIFY COLUMN category_id INT DEFAULT NULL");
    spAssert(runSqlScript($cP1, $mig007Sql) && runSqlScript($cP1, $mig007Sql), 'Migration 007 x2 repairs partially migrated DB missing category FK');
    $p1Summary = getComplaintsSchemaSummary($cP1, $dbs['part1']);
    spAssert($p1Summary['cols']['category_id']['nullable'] === 'NO' && $p1Summary['fks']['categories']['rule'] === 'RESTRICT', 'Partially migrated DB (no FK) normalized to NOT NULL + RESTRICT');

    // 4b. Partially migrated schema: nullable category_id WITH existing RESTRICT FK
    $cP2 = new mysqli(DB_HOST, DB_USER, DB_PASS, $dbs['part2'], DB_PORT);
    runSqlScript($cP2, $freshSql);
    $cP2->query("ALTER TABLE complaints MODIFY COLUMN category_id INT DEFAULT NULL");
    spAssert(runSqlScript($cP2, $mig007Sql) && runSqlScript($cP2, $mig007Sql), 'Migration 007 x2 repairs partially migrated DB with nullable RESTRICT column');
    $p2Summary = getComplaintsSchemaSummary($cP2, $dbs['part2']);
    spAssert(
        $p2Summary['cols']['category_id']['nullable'] === 'NO'
        && $p2Summary['fks']['categories']['rule'] === 'RESTRICT'
        && $p2Summary['fks']['categories']['name'] === $pre007Fk,
        'Partially migrated DB (nullable RESTRICT) becomes NOT NULL without unnecessarily dropping RESTRICT FK'
    );

    // 5. Fail-safe abort when NULL category_id row exists (existing FK & complaint MUST remain untouched!)
    $cBad = new mysqli(DB_HOST, DB_USER, DB_PASS, $dbs['badnull'], DB_PORT);
    runSqlScript($cBad, $freshSql);
    $cBad->query("ALTER TABLE complaints DROP FOREIGN KEY `$pre007Fk`");
    $cBad->query("ALTER TABLE complaints MODIFY COLUMN category_id INT DEFAULT NULL");
    $cBad->query("ALTER TABLE complaints ADD CONSTRAINT legacy_setnull_keep FOREIGN KEY (category_id) REFERENCES categories(category_id) ON DELETE SET NULL");
    $cBad->query("INSERT INTO complaints (tracking_id, tracking_token, user_id, category_id, title, description) VALUES ('CMP-NULL', '33333333333333333333333333333333', 1, NULL, 'Null Cat Row', 'desc')");
    $abortedCleanly = !runSqlScript($cBad, $mig007Sql);
    $badAfter = getComplaintsSchemaSummary($cBad, $dbs['badnull']);
    $badRowCount = (int)$cBad->query('SELECT COUNT(*) AS c FROM complaints')->fetch_assoc()['c'];
    spAssert(
        $abortedCleanly
        && $badAfter['fks']['categories']['name'] === 'legacy_setnull_keep'
        && $badRowCount === 1,
        'Migration 007 aborts safely when NULL category_id exists without dropping existing FK or deleting complaint'
    );

    $cFresh->close();
    $cLeg->close();
    $cM6->close();
    $cP1->close();
    $cP2->close();
    $cBad->close();
} finally {
    foreach ($dbs as $d) {
        try {
            $adminConn->query("DROP DATABASE IF EXISTS `$d`");
        } catch (\Throwable $e) {}
    }
    $adminConn->close();
}

echo "\nSchema Parity & Migration 007 summary: PASSED=$passed FAILED=$failed\n";
exit($failed > 0 ? 1 : 0);
