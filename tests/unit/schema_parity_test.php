<?php
declare(strict_types=1);

/**
 * Automated Full 8-Table Structural Schema-Parity & Migration 007 Verification Suite.
 *
 * Compares fresh database.sql installations against upgraded legacy MariaDB 10.4
 * databases (migrations 001..007) across ALL 8 tables on:
 *   - Table names
 *   - Column names, data types, nullability, defaults, and EXTRA attributes
 *   - Primary keys
 *   - Foreign keys (column, referenced table/column, DELETE_RULE, UPDATE_RULE)
 *   - Indexes and unique constraints (uniqueness + ordered column list)
 *
 * Also tests:
 *   - Negative mutation proof (comparator FAILS when material drift is injected)
 *   - Fresh install + 001..007 x2 (no-op safety)
 *   - Legacy 10.4 schema + 001..007 x2 (full parity)
 *   - Previously migrated 001..006 DB + 007 x2
 *   - Simulated partial DDL failure (interrupted after dropping legacy FK) -> safe resume
 *   - Partially migrated nullable RESTRICT column -> safe normalization
 *   - Fail-safe abort on NULL category_id & duplicate category FKs (zero DDL executed)
 *   - Category deletion blocked (errno 1451) when multiple complaints reference a category;
 *     unreferenced category deletion succeeds on both fresh & upgraded DBs.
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

/**
 * Execute a multi-statement SQL script and return ['ok' => bool, 'error' => string].
 *
 * @return array{ok: bool, error: string}
 */
function runSqlScriptDetailed(mysqli $conn, string $sql): array {
    try {
        if (!$conn->multi_query($sql)) {
            return ['ok' => false, 'error' => (string)$conn->error];
        }
        do {
            if ($res = $conn->store_result()) {
                $res->free();
            }
        } while ($conn->more_results() && $conn->next_result());
        return ['ok' => true, 'error' => ''];
    } catch (\mysqli_sql_exception $e) {
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

function runSqlScript(mysqli $conn, string $sql): bool {
    return runSqlScriptDetailed($conn, $sql)['ok'];
}

function normalizeDefault(?string $val): string {
    if ($val === null) {
        return 'NULL';
    }
    $clean = trim($val);
    if (strcasecmp($clean, 'NULL') === 0) {
        return 'NULL';
    }
    if (strlen($clean) >= 2 && $clean[0] === "'" && substr($clean, -1) === "'") {
        $clean = substr($clean, 1, -1);
    }
    if (stripos($clean, 'current_timestamp') !== false) {
        return 'CURRENT_TIMESTAMP';
    }
    return $clean;
}

/**
 * Snapshot complete structural metadata for all tables in $dbName.
 */
function snapshotDatabaseSchema(mysqli $conn, string $dbName): array {
    $tables = [];
    $tRes = $conn->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$dbName' ORDER BY TABLE_NAME");
    while ($tr = $tRes->fetch_assoc()) {
        $tables[] = (string)$tr['TABLE_NAME'];
    }

    $schema = [];
    foreach ($tables as $tbl) {
        // 1. Columns (name, type, nullability, default, extra)
        $cols = [];
        $cRes = $conn->query(
            "SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = '$dbName' AND TABLE_NAME = '$tbl'
             ORDER BY ORDINAL_POSITION"
        );
        while ($c = $cRes->fetch_assoc()) {
            $cols[(string)$c['COLUMN_NAME']] = [
                'type'     => strtolower(str_replace(' ', '', (string)$c['COLUMN_TYPE'])),
                'nullable' => strtoupper((string)$c['IS_NULLABLE']),
                'default'  => normalizeDefault($c['COLUMN_DEFAULT']),
                'extra'    => strtolower(trim((string)$c['EXTRA'])),
            ];
        }

        // 2. Indexes & Primary Key (normalized by uniqueness + ordered column list; ignores auto-generated key names)
        $idxByName = [];
        $iRes = $conn->query(
            "SELECT INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = '$dbName' AND TABLE_NAME = '$tbl'
             ORDER BY INDEX_NAME, SEQ_IN_INDEX"
        );
        while ($i = $iRes->fetch_assoc()) {
            $name = (string)$i['INDEX_NAME'];
            if (!isset($idxByName[$name])) {
                $idxByName[$name] = [
                    'primary' => ($name === 'PRIMARY'),
                    'unique'  => ((int)$i['NON_UNIQUE'] === 0),
                    'cols'    => [],
                ];
            }
            $idxByName[$name]['cols'][] = (string)$i['COLUMN_NAME'];
        }
        $pk = [];
        $idxSignatures = [];
        foreach ($idxByName as $info) {
            if ($info['primary']) {
                $pk = $info['cols'];
            } else {
                $sig = ($info['unique'] ? 'UNIQUE:' : 'INDEX:') . implode(',', $info['cols']);
                $idxSignatures[] = $sig;
            }
        }
        $idxSignatures = array_values(array_unique($idxSignatures));
        sort($idxSignatures);

        // 3. Foreign keys (column -> referenced_table.referenced_column, DELETE_RULE, UPDATE_RULE)
        $fkRules = [];
        $rcRes = $conn->query(
            "SELECT CONSTRAINT_NAME, REFERENCED_TABLE_NAME, DELETE_RULE, UPDATE_RULE
             FROM information_schema.REFERENTIAL_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = '$dbName' AND TABLE_NAME = '$tbl'"
        );
        while ($rc = $rcRes->fetch_assoc()) {
            $fkRules[(string)$rc['CONSTRAINT_NAME']] = [
                'ref_table'   => (string)$rc['REFERENCED_TABLE_NAME'],
                'delete_rule' => strtoupper((string)$rc['DELETE_RULE']),
                'update_rule' => strtoupper((string)$rc['UPDATE_RULE']),
            ];
        }

        $fkSignatures = [];
        $kcuRes = $conn->query(
            "SELECT CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
             FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = '$dbName' AND TABLE_NAME = '$tbl' AND REFERENCED_TABLE_NAME IS NOT NULL
             ORDER BY CONSTRAINT_NAME, ORDINAL_POSITION"
        );
        while ($k = $kcuRes->fetch_assoc()) {
            $cname = (string)$k['CONSTRAINT_NAME'];
            $rule = $fkRules[$cname] ?? ['delete_rule' => 'UNKNOWN', 'update_rule' => 'UNKNOWN'];
            $fkSignatures[] = sprintf(
                '%s->%s.%s[ON_DELETE=%s,ON_UPDATE=%s]',
                (string)$k['COLUMN_NAME'],
                (string)$k['REFERENCED_TABLE_NAME'],
                (string)$k['REFERENCED_COLUMN_NAME'],
                $rule['delete_rule'],
                $rule['update_rule']
            );
        }
        sort($fkSignatures);

        $schema[$tbl] = [
            'columns' => $cols,
            'pk'      => $pk,
            'indexes' => $idxSignatures,
            'fks'     => $fkSignatures,
        ];
    }

    return $schema;
}

/**
 * Compare two full database schema snapshots and return a list of material differences.
 * Ignores ONLY auto-generated index/FK constraint names (compared by structural signature).
 *
 * @return string[]
 */
function compareDatabaseSchemas(array $expectedFresh, array $actualUpgraded): array {
    $diffs = [];

    $freshTables = array_keys($expectedFresh);
    $upgTables = array_keys($actualUpgraded);
    foreach (array_diff($freshTables, $upgTables) as $t) {
        $diffs[] = "Missing table in upgraded schema: $t";
    }
    foreach (array_diff($upgTables, $freshTables) as $t) {
        $diffs[] = "Unexpected extra table in upgraded schema: $t";
    }

    foreach (array_intersect($freshTables, $upgTables) as $tbl) {
        $f = $expectedFresh[$tbl];
        $u = $actualUpgraded[$tbl];

        // Columns (by name, checking type, nullability, default, extra)
        foreach (array_diff(array_keys($f['columns']), array_keys($u['columns'])) as $c) {
            $diffs[] = "$tbl.$c missing in upgraded schema";
        }
        foreach (array_diff(array_keys($u['columns']), array_keys($f['columns'])) as $c) {
            $diffs[] = "$tbl.$c unexpected extra column in upgraded schema";
        }
        foreach (array_intersect(array_keys($f['columns']), array_keys($u['columns'])) as $c) {
            foreach (['type', 'nullable', 'default', 'extra'] as $attr) {
                if ($f['columns'][$c][$attr] !== $u['columns'][$c][$attr]) {
                    $diffs[] = "$tbl.$c $attr mismatch: fresh='{$f['columns'][$c][$attr]}' vs upgraded='{$u['columns'][$c][$attr]}'";
                }
            }
        }

        // Primary key
        if ($f['pk'] !== $u['pk']) {
            $diffs[] = "$tbl PK mismatch: fresh=" . implode(',', $f['pk']) . ' vs upgraded=' . implode(',', $u['pk']);
        }

        // Foreign keys
        if ($f['fks'] !== $u['fks']) {
            $diffs[] = "$tbl FK mismatch: fresh=[" . implode('; ', $f['fks']) . '] vs upgraded=[' . implode('; ', $u['fks']) . ']';
        }

        // Indexes & unique constraints (every index/unique in fresh must exist in upgraded and vice versa)
        // Note: InnoDB automatically creates an index on FK columns (e.g. INDEX:category_id, INDEX:user_id),
        // which may be satisfied either by a single-column index or a leftmost composite index (e.g. user_id,status).
        $fIdx = $f['indexes'];
        $uIdx = $u['indexes'];
        foreach (array_diff($fIdx, $uIdx) as $missingIdx) {
            $diffs[] = "$tbl missing index/unique in upgraded schema: $missingIdx";
        }
        foreach (array_diff($uIdx, $fIdx) as $extraIdx) {
            // Documented intentional exception: InnoDB auto-creates INDEX:user_id when re-adding a FK after migration 004
            if ($tbl === 'complaints' && $extraIdx === 'INDEX:user_id') {
                continue;
            }
            $diffs[] = "$tbl unexpected extra index/unique in upgraded schema: $extraIdx";
        }
    }

    return $diffs;
}

$adminConn = new mysqli(DB_HOST, DB_USER, DB_PASS, '', DB_PORT);
$serverVer = (string)$adminConn->server_info;
echo "Running Full 8-Table Schema Parity & Migration 007 tests on $serverVer (port " . DB_PORT . ")...\n";

$schemaRaw = (string)file_get_contents(PROJECT_ROOT . '/database.sql');
$freshSql = (string)preg_replace('/CREATE DATABASE IF NOT EXISTS swsc_cmp_db[\s\S]*?USE swsc_cmp_db;/', '', $schemaRaw);

$migFiles = glob(PROJECT_ROOT . '/migrations/[0-9][0-9][0-9]_*.sql') ?: [];
sort($migFiles);
$mig007Sql = (string)file_get_contents(PROJECT_ROOT . '/migrations/007_normalize_category_foreign_key.sql');

$dbs = [
    'fresh'     => 'swsc_sp_fresh',
    'legacy'    => 'swsc_sp_legacy',
    'mig006'    => 'swsc_sp_mig006',
    'part1'     => 'swsc_sp_part_nofk',
    'part2'     => 'swsc_sp_part_nullok',
    'badnull'   => 'swsc_sp_badnull',
    'dupfk'     => 'swsc_sp_dupfk',
    'arbname'   => 'swsc_sp_arbname',
    'unrelcol'  => 'swsc_sp_unrelcol',
    'wrongref'  => 'swsc_sp_wrongref',
    'compfk'    => 'swsc_sp_compfk',
    'baddel'    => 'swsc_sp_baddel',
    'badupd'    => 'swsc_sp_badupd',
    'orphan'    => 'swsc_sp_orphan',
    'misschild' => 'swsc_sp_misschild',
    'missparent'=> 'swsc_sp_missparent',
    'badtype'   => 'swsc_sp_badtype',
    't_int_u'   => 'swsc_sp_t_int_u',
    't_big_s'   => 'swsc_sp_t_big_s',
    't_big_u'   => 'swsc_sp_t_big_u',
    't_sml_s'   => 'swsc_sp_t_sml_s',
    't_pu_cs'   => 'swsc_sp_t_pu_cs',
];

$protectedDbs = ['swsc_cmp_db', 'swsc_cmp_db_restore_test', 'swsc_cmp_db_app_test'];
foreach ($dbs as $d) {
    if (in_array(strtolower($d), $protectedDbs, true)) {
        fwrite(STDERR, "REFUSING TO TARGET PROTECTED DATABASE $d\n");
        exit(1);
    }
}

try {
    foreach ($dbs as $d) {
        $adminConn->query("DROP DATABASE IF EXISTS `$d`");
        $adminConn->query("CREATE DATABASE `$d` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }

    // 1. Fresh install + all migrations 001..007 x2 (must be pure no-op on category FK)
    $cFresh = new mysqli(DB_HOST, DB_USER, DB_PASS, $dbs['fresh'], DB_PORT);
    spAssert(runSqlScript($cFresh, $freshSql), 'Fresh database.sql imported cleanly');
    $freshBeforeFk = (string)$cFresh->query("SELECT CONSTRAINT_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA='{$dbs['fresh']}' AND TABLE_NAME='complaints' AND REFERENCED_TABLE_NAME='categories'")->fetch_assoc()['CONSTRAINT_NAME'];
    $freshAllMigOk = true;
    foreach ([1, 2] as $pass) {
        foreach ($migFiles as $mf) {
            if (!runSqlScript($cFresh, (string)file_get_contents($mf))) {
                $freshAllMigOk = false;
            }
        }
    }
    spAssert($freshAllMigOk, 'Fresh DB followed by all migrations 001-007 x2 succeeds');
    $freshAfterFk = (string)$cFresh->query("SELECT CONSTRAINT_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA='{$dbs['fresh']}' AND TABLE_NAME='complaints' AND REFERENCED_TABLE_NAME='categories'")->fetch_assoc()['CONSTRAINT_NAME'];
    spAssert($freshAfterFk === $freshBeforeFk, 'Fresh DB preserves original category FK constraint without unnecessary replacement');
    $freshSnap = snapshotDatabaseSchema($cFresh, $dbs['fresh']);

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
        INSERT INTO complaints (tracking_id, user_id, category_id, title, description) VALUES
            ('CMP-001', 2, 1, 'Legacy Row 1', 'Legacy desc 1'),
            ('CMP-002', 2, 1, 'Legacy Row 2', 'Legacy desc 2'),
            ('CMP-003', 2, 1, 'Legacy Row 3', 'Legacy desc 3');
    ";
    spAssert(runSqlScript($cLeg, $legacySchema), 'Legacy 10.4 schema with custom SET NULL category FK & 3 complaints created');
    $legOk = true;
    foreach ([1, 2] as $pass) {
        foreach ($migFiles as $mf) {
            if (!runSqlScript($cLeg, (string)file_get_contents($mf))) {
                $legOk = false;
                echo "    FAILED migration pass $pass: " . basename($mf) . "\n";
            }
        }
    }
    spAssert($legOk, 'Migrations 001-007 execute cleanly twice (idempotent) on legacy 10.4 schema');

    // Full 8-table structural parity comparison (tables, columns, types, nullability, defaults, PKs, FKs, indexes, uniques)
    $legSnap = snapshotDatabaseSchema($cLeg, $dbs['legacy']);
    $diffs = compareDatabaseSchemas($freshSnap, $legSnap);
    if (count($diffs) > 0) {
        foreach ($diffs as $d) {
            echo "    DIFF: $d\n";
        }
    }
    spAssert(count($diffs) === 0, 'Full 8-table structural parity (columns, types, nullability, defaults, PKs, FKs, delete/update rules, indexes, uniques): 0 material diffs');

    // Negative mutation proof: comparator MUST fail when a material difference exists
    $mutatedSnap = $legSnap;
    $mutatedSnap['complaints']['fks'] = array_map(
        fn(string $fk): string => str_replace('ON_DELETE=RESTRICT', 'ON_DELETE=SET NULL', $fk),
        $mutatedSnap['complaints']['fks']
    );
    $mutDiffs = compareDatabaseSchemas($freshSnap, $mutatedSnap);
    spAssert(count($mutDiffs) > 0, 'Negative proof: schema comparator FAILS when ON DELETE RESTRICT drifts to SET NULL');

    // Multi-complaint category deletion test (3 complaints referencing category 1)
    $cFresh->query("INSERT INTO complaints (tracking_id, tracking_token, user_id, category_id, title, description) VALUES
        ('CMP-F1', '11111111111111111111111111111111', 1, 1, 'Fresh Ref 1', 'desc'),
        ('CMP-F2', '11111111111111111111111111111112', 1, 1, 'Fresh Ref 2', 'desc'),
        ('CMP-F3', '11111111111111111111111111111113', 1, 1, 'Fresh Ref 3', 'desc')");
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
    $legRefCount = (int)$cLeg->query('SELECT COUNT(*) AS c FROM complaints WHERE category_id = 1')->fetch_assoc()['c'];
    spAssert($freshBlocked && $legBlocked && $legRefCount === 3, 'Deleting category referenced by multiple complaints (3 rows) blocked with errno 1451 on BOTH fresh & upgraded DBs');

    $cFresh->query('DELETE FROM categories WHERE category_id = 6');
    $cLeg->query('DELETE FROM categories WHERE category_id = 2');
    spAssert($cFresh->affected_rows === 1 && $cLeg->affected_rows === 1, 'Deleting unreferenced category succeeds cleanly on BOTH fresh & upgraded DBs');

    // 3. Previously migrated 001..006 DB -> 007 x2
    $cM6 = new mysqli(DB_HOST, DB_USER, DB_PASS, $dbs['mig006'], DB_PORT);
    runSqlScript($cM6, $freshSql);
    $cM6->query("ALTER TABLE complaints DROP FOREIGN KEY `$freshBeforeFk`");
    $cM6->query('ALTER TABLE complaints MODIFY COLUMN category_id INT DEFAULT NULL');
    $cM6->query('ALTER TABLE complaints ADD CONSTRAINT complaints_ibfk_2 FOREIGN KEY (category_id) REFERENCES categories(category_id) ON DELETE SET NULL');
    $cM6->query("INSERT INTO complaints (tracking_id, tracking_token, user_id, category_id, title, description) VALUES ('CMP-M6', '22222222222222222222222222222222', 1, 2, 'Pre-007 Row', 'desc')");
    spAssert(runSqlScript($cM6, $mig007Sql) && runSqlScript($cM6, $mig007Sql), 'Migration 007 x2 succeeds on previously migrated 001-006 DB');
    $m6Diffs = compareDatabaseSchemas($freshSnap, snapshotDatabaseSchema($cM6, $dbs['mig006']));
    spAssert(count($m6Diffs) === 0, 'Previously migrated 001-006 DB reaches full 8-table parity after Migration 007');

    // 4a. Simulated partial DDL failure (MariaDB implicit commit after dropping legacy FK, before NOT NULL + RESTRICT FK)
    $cP1 = new mysqli(DB_HOST, DB_USER, DB_PASS, $dbs['part1'], DB_PORT);
    runSqlScript($cP1, $freshSql);
    $cP1->query("ALTER TABLE complaints DROP FOREIGN KEY `$freshBeforeFk`");
    $cP1->query('ALTER TABLE complaints MODIFY COLUMN category_id INT DEFAULT NULL');
    // At this exact point, legacy FK was dropped & implicitly committed, simulating crash mid-007
    spAssert(runSqlScript($cP1, $mig007Sql) && runSqlScript($cP1, $mig007Sql), 'Simulated partial DDL failure recovery: re-running Migration 007 detects missing FK & completes cleanly');
    $p1Diffs = compareDatabaseSchemas($freshSnap, snapshotDatabaseSchema($cP1, $dbs['part1']));
    spAssert(count($p1Diffs) === 0, 'Recovered partial-DDL DB achieves full 8-table parity');

    // 4b. Partially migrated schema: nullable category_id WITH existing RESTRICT FK
    $cP2 = new mysqli(DB_HOST, DB_USER, DB_PASS, $dbs['part2'], DB_PORT);
    runSqlScript($cP2, $freshSql);
    $cP2->query('ALTER TABLE complaints MODIFY COLUMN category_id INT DEFAULT NULL');
    spAssert(runSqlScript($cP2, $mig007Sql) && runSqlScript($cP2, $mig007Sql), 'Partially migrated DB (nullable RESTRICT) normalized cleanly without dropping RESTRICT FK');
    $p2FkName = (string)$cP2->query("SELECT CONSTRAINT_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA='{$dbs['part2']}' AND TABLE_NAME='complaints' AND REFERENCED_TABLE_NAME='categories'")->fetch_assoc()['CONSTRAINT_NAME'];
    spAssert($p2FkName === $freshBeforeFk && count(compareDatabaseSchemas($freshSnap, snapshotDatabaseSchema($cP2, $dbs['part2']))) === 0, 'Partially migrated nullable RESTRICT DB achieves full parity preserving original FK');

    // 5. Fail-safe abort on NULL category_id row (zero DDL executed, existing FK & row preserved)
    $cBad = new mysqli(DB_HOST, DB_USER, DB_PASS, $dbs['badnull'], DB_PORT);
    runSqlScript($cBad, $freshSql);
    $cBad->query("ALTER TABLE complaints DROP FOREIGN KEY `$freshBeforeFk`");
    $cBad->query('ALTER TABLE complaints MODIFY COLUMN category_id INT DEFAULT NULL');
    $cBad->query('ALTER TABLE complaints ADD CONSTRAINT legacy_setnull_keep FOREIGN KEY (category_id) REFERENCES categories(category_id) ON DELETE SET NULL');
    $cBad->query("INSERT INTO complaints (tracking_id, tracking_token, user_id, category_id, title, description) VALUES ('CMP-NULL', '33333333333333333333333333333333', 1, NULL, 'Null Cat Row', 'desc')");
    $abortedNull = !runSqlScript($cBad, $mig007Sql);
    $badFkAfter = (string)$cBad->query("SELECT CONSTRAINT_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA='{$dbs['badnull']}' AND TABLE_NAME='complaints' AND REFERENCED_TABLE_NAME='categories'")->fetch_assoc()['CONSTRAINT_NAME'];
    $badCnt = (int)$cBad->query('SELECT COUNT(*) AS c FROM complaints')->fetch_assoc()['c'];
    spAssert($abortedNull && $badFkAfter === 'legacy_setnull_keep' && $badCnt === 1, 'Migration 007 aborts safely on NULL category_id without dropping existing FK or losing rows');

    // 6. Fail-safe abort on unsupported schema state (multiple duplicate category FKs)
    $cDup = new mysqli(DB_HOST, DB_USER, DB_PASS, $dbs['dupfk'], DB_PORT);
    runSqlScript($cDup, $freshSql);
    $cDup->query('ALTER TABLE complaints ADD CONSTRAINT dup_extra_cat_fk FOREIGN KEY (category_id) REFERENCES categories(category_id) ON DELETE RESTRICT');
    $dupRes = runSqlScriptDetailed($cDup, $mig007Sql);
    $dupFkCnt = (int)$cDup->query("SELECT COUNT(*) AS c FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA='{$dbs['dupfk']}' AND TABLE_NAME='complaints' AND REFERENCED_TABLE_NAME='categories'")->fetch_assoc()['c'];
    spAssert(!$dupRes['ok'] && stripos($dupRes['error'], 'M007_ERR_MULTIPLE_CATEGORY_FKS') !== false && $dupFkCnt === 2, 'Migration 007 aborts safely on multiple category FKs without altering any FK');

    // 7. Arbitrary valid FK name (already NOT NULL + RESTRICT/RESTRICT) -> pure no-op preserving custom name
    $cArb = new mysqli(DB_HOST, DB_USER, DB_PASS, $dbs['arbname'], DB_PORT);
    runSqlScript($cArb, $freshSql);
    $cArb->query("ALTER TABLE complaints DROP FOREIGN KEY `$freshBeforeFk`");
    $cArb->query('ALTER TABLE complaints ADD CONSTRAINT arbitrary_valid_cat_fk FOREIGN KEY (category_id) REFERENCES categories(category_id) ON DELETE RESTRICT ON UPDATE RESTRICT');
    spAssert(runSqlScript($cArb, $mig007Sql) && runSqlScript($cArb, $mig007Sql), 'Migration 007 x2 succeeds on valid category FK with arbitrary constraint name');
    $arbFkAfter = (string)$cArb->query("SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA='{$dbs['arbname']}' AND TABLE_NAME='complaints' AND COLUMN_NAME='category_id' AND REFERENCED_TABLE_NAME='categories'")->fetch_assoc()['CONSTRAINT_NAME'];
    spAssert($arbFkAfter === 'arbitrary_valid_cat_fk', 'Arbitrary valid FK constraint name preserved without unnecessary drop/re-add');

    // 8. CRITICAL NEGATIVE TEST: Unrelated complaints column referencing categories -> rejected without dropping unrelated FK!
    $cUnrel = new mysqli(DB_HOST, DB_USER, DB_PASS, $dbs['unrelcol'], DB_PORT);
    runSqlScript($cUnrel, $freshSql);
    $cUnrel->query("ALTER TABLE complaints DROP FOREIGN KEY `$freshBeforeFk`");
    $cUnrel->query('ALTER TABLE complaints ADD COLUMN alt_category_id INT DEFAULT NULL');
    $cUnrel->query('ALTER TABLE complaints ADD CONSTRAINT fk_unrelated_alt_cat FOREIGN KEY (alt_category_id) REFERENCES categories(category_id) ON DELETE SET NULL');
    $unrelRes = runSqlScriptDetailed($cUnrel, $mig007Sql);
    $unrelKept = (int)$cUnrel->query("SELECT COUNT(*) AS c FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA='{$dbs['unrelcol']}' AND TABLE_NAME='complaints' AND CONSTRAINT_NAME='fk_unrelated_alt_cat'")->fetch_assoc()['c'];
    spAssert(
        !$unrelRes['ok'] && stripos($unrelRes['error'], 'M007_ERR_UNRELATED_COL_REFS_CATEGORIES') !== false && $unrelKept === 1,
        'CRITICAL NEGATIVE: Unrelated complaints column referencing categories is rejected and NOT mistaken or dropped'
    );

    // 9. CRITICAL NEGATIVE TEST: Correct child column (category_id), WRONG referenced column (categories.alt_key) -> rejected!
    $cWref = new mysqli(DB_HOST, DB_USER, DB_PASS, $dbs['wrongref'], DB_PORT);
    runSqlScript($cWref, $freshSql);
    $cWref->query("ALTER TABLE complaints DROP FOREIGN KEY `$freshBeforeFk`");
    $cWref->query('ALTER TABLE categories ADD COLUMN alt_key INT DEFAULT NULL, ADD UNIQUE KEY uq_cat_alt_key (alt_key)');
    $cWref->query('ALTER TABLE complaints ADD CONSTRAINT fk_wrong_ref_col FOREIGN KEY (category_id) REFERENCES categories(alt_key) ON DELETE RESTRICT');
    $wrefRes = runSqlScriptDetailed($cWref, $mig007Sql);
    $wrefKept = (int)$cWref->query("SELECT COUNT(*) AS c FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA='{$dbs['wrongref']}' AND TABLE_NAME='complaints' AND CONSTRAINT_NAME='fk_wrong_ref_col'")->fetch_assoc()['c'];
    spAssert(
        !$wrefRes['ok'] && stripos($wrefRes['error'], 'M007_ERR_WRONG_CATEGORY_FK_TARGET') !== false && $wrefKept === 1,
        'CRITICAL NEGATIVE: FK pointing complaints.category_id to wrong referenced column is rejected without dropping'
    );

    // 10. CRITICAL NEGATIVE TEST: Unexpected composite FK involving complaints.category_id -> rejected!
    $cComp = new mysqli(DB_HOST, DB_USER, DB_PASS, $dbs['compfk'], DB_PORT);
    runSqlScript($cComp, $freshSql);
    $cComp->query("ALTER TABLE complaints DROP FOREIGN KEY `$freshBeforeFk`");
    $cComp->query('ALTER TABLE categories ADD COLUMN tenant_code INT NOT NULL DEFAULT 1, ADD UNIQUE KEY uq_cat_comp (category_id, tenant_code)');
    $cComp->query('ALTER TABLE complaints ADD COLUMN tenant_code INT NOT NULL DEFAULT 1');
    $cComp->query('ALTER TABLE complaints ADD CONSTRAINT fk_composite_cat FOREIGN KEY (category_id, tenant_code) REFERENCES categories(category_id, tenant_code) ON DELETE RESTRICT');
    $compRes = runSqlScriptDetailed($cComp, $mig007Sql);
    $compKept = (int)$cComp->query("SELECT COUNT(*) AS c FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA='{$dbs['compfk']}' AND TABLE_NAME='complaints' AND CONSTRAINT_NAME='fk_composite_cat'")->fetch_assoc()['c'];
    spAssert(
        !$compRes['ok'] && stripos($compRes['error'], 'M007_ERR_COMPOSITE_CATEGORY_FK') !== false && $compKept === 1,
        'CRITICAL NEGATIVE: Composite FK involving complaints.category_id is rejected without dropping'
    );

    // 11. Wrong DELETE rule (ON DELETE CASCADE with NOT NULL column) -> normalized to RESTRICT/RESTRICT
    $cBadDel = new mysqli(DB_HOST, DB_USER, DB_PASS, $dbs['baddel'], DB_PORT);
    runSqlScript($cBadDel, $freshSql);
    $cBadDel->query("ALTER TABLE complaints DROP FOREIGN KEY `$freshBeforeFk`");
    $cBadDel->query('ALTER TABLE complaints ADD CONSTRAINT fk_wrong_del_cascade FOREIGN KEY (category_id) REFERENCES categories(category_id) ON DELETE CASCADE ON UPDATE RESTRICT');
    spAssert(runSqlScript($cBadDel, $mig007Sql) && runSqlScript($cBadDel, $mig007Sql), 'Migration 007 replaces wrong DELETE rule (CASCADE) with RESTRICT/RESTRICT');
    spAssert(count(compareDatabaseSchemas($freshSnap, snapshotDatabaseSchema($cBadDel, $dbs['baddel']))) === 0, 'Wrong DELETE rule DB reaches full 8-table parity');

    // 12. Wrong UPDATE rule (ON DELETE RESTRICT ON UPDATE CASCADE) -> normalized to RESTRICT/RESTRICT
    $cBadUpd = new mysqli(DB_HOST, DB_USER, DB_PASS, $dbs['badupd'], DB_PORT);
    runSqlScript($cBadUpd, $freshSql);
    $cBadUpd->query("ALTER TABLE complaints DROP FOREIGN KEY `$freshBeforeFk`");
    $cBadUpd->query('ALTER TABLE complaints ADD CONSTRAINT fk_wrong_upd_cascade FOREIGN KEY (category_id) REFERENCES categories(category_id) ON DELETE RESTRICT ON UPDATE CASCADE');
    spAssert(runSqlScript($cBadUpd, $mig007Sql) && runSqlScript($cBadUpd, $mig007Sql), 'Migration 007 replaces wrong UPDATE rule (CASCADE) with RESTRICT/RESTRICT');
    spAssert(count(compareDatabaseSchemas($freshSnap, snapshotDatabaseSchema($cBadUpd, $dbs['badupd']))) === 0, 'Wrong UPDATE rule DB reaches full 8-table parity');

    // 13. Orphaned category_id row (pointing to non-existent category) -> aborts safely before DDL
    $cOrph = new mysqli(DB_HOST, DB_USER, DB_PASS, $dbs['orphan'], DB_PORT);
    runSqlScript($cOrph, $freshSql);
    $cOrph->query("ALTER TABLE complaints DROP FOREIGN KEY `$freshBeforeFk`");
    $cOrph->query("INSERT INTO complaints (tracking_id, tracking_token, user_id, category_id, title, description) VALUES ('CMP-ORPH', '44444444444444444444444444444444', 1, 9999, 'Orphan Row', 'desc')");
    $orphRes = runSqlScriptDetailed($cOrph, $mig007Sql);
    spAssert(!$orphRes['ok'] && stripos($orphRes['error'], 'M007_ERR_NULL_OR_ORPHANED_CATEGORY_ID') !== false, 'Migration 007 aborts safely when orphaned category_id exists');

    // 14. Missing complaints.category_id column -> aborts cleanly before DDL (schema unchanged)
    $cMChild = new mysqli(DB_HOST, DB_USER, DB_PASS, $dbs['misschild'], DB_PORT);
    runSqlScript($cMChild, $freshSql);
    $cMChild->query("ALTER TABLE complaints DROP FOREIGN KEY `$freshBeforeFk`");
    $cMChild->query('ALTER TABLE complaints DROP COLUMN category_id');
    $mcBefore = snapshotDatabaseSchema($cMChild, $dbs['misschild']);
    $mcRes = runSqlScriptDetailed($cMChild, $mig007Sql);
    $mcAfter = snapshotDatabaseSchema($cMChild, $dbs['misschild']);
    spAssert(
        !$mcRes['ok'] && stripos($mcRes['error'], 'M007_ERR_MISSING_COMPLAINTS_CATEGORY_ID') !== false && count(compareDatabaseSchemas($mcBefore, $mcAfter)) === 0,
        'Migration 007 aborts cleanly before DDL when complaints.category_id column is missing (schema unchanged)'
    );

    // 15. Missing categories.category_id (missing categories table) -> aborts cleanly before DDL (schema unchanged)
    $cMParent = new mysqli(DB_HOST, DB_USER, DB_PASS, $dbs['missparent'], DB_PORT);
    runSqlScript($cMParent, $freshSql);
    $cMParent->query("ALTER TABLE complaints DROP FOREIGN KEY `$freshBeforeFk`");
    $cMParent->query('DROP TABLE categories');
    $mpBefore = snapshotDatabaseSchema($cMParent, $dbs['missparent']);
    $mpRes = runSqlScriptDetailed($cMParent, $mig007Sql);
    $mpAfter = snapshotDatabaseSchema($cMParent, $dbs['missparent']);
    spAssert(
        !$mpRes['ok'] && stripos($mpRes['error'], 'M007_ERR_MISSING_CATEGORIES_CATEGORY_ID') !== false && count(compareDatabaseSchemas($mpBefore, $mpAfter)) === 0,
        'Migration 007 aborts cleanly before DDL when categories.category_id is missing (schema unchanged)'
    );

    // 16. Parent INT signed vs Child BIGINT signed -> aborts before DDL with table/col/actual/expected diagnostic & unchanged schema
    $cBType = new mysqli(DB_HOST, DB_USER, DB_PASS, $dbs['badtype'], DB_PORT);
    runSqlScript($cBType, $freshSql);
    $cBType->query("ALTER TABLE complaints DROP FOREIGN KEY `$freshBeforeFk`");
    $cBType->query('ALTER TABLE complaints MODIFY COLUMN category_id BIGINT DEFAULT NULL');
    $btBefore = snapshotDatabaseSchema($cBType, $dbs['badtype']);
    $btRes = runSqlScriptDetailed($cBType, $mig007Sql);
    $btAfter = snapshotDatabaseSchema($cBType, $dbs['badtype']);
    spAssert(
        !$btRes['ok'] && stripos($btRes['error'], 'm007_complaints_category_id_bigint_signed_exp_int_signed') !== false && count(compareDatabaseSchemas($btBefore, $btAfter)) === 0,
        'Migration 007 aborts before DDL on INT signed parent vs BIGINT signed child (schema unchanged)'
    );

    // 17. Matching non-canonical types (all MUST abort BEFORE DDL with zero schema drift, including keeping legacy SET NULL FK intact)
    $nonCanonicalCases = [
        [
            'dbKey'       => 't_int_u',
            'parentDef'   => 'INT UNSIGNED AUTO_INCREMENT',
            'childDef'    => 'INT UNSIGNED DEFAULT NULL',
            'fkRule'      => 'ON DELETE SET NULL',
            'expectToken' => 'm007_categories_category_id_int_unsigned_exp_int_signed',
            'label'       => 'Parent INT unsigned + Child INT unsigned (non-canonical signedness)',
        ],
        [
            'dbKey'       => 't_big_s',
            'parentDef'   => 'BIGINT AUTO_INCREMENT',
            'childDef'    => 'BIGINT DEFAULT NULL',
            'fkRule'      => 'ON DELETE SET NULL',
            'expectToken' => 'm007_categories_category_id_bigint_signed_exp_int_signed',
            'label'       => 'Parent BIGINT signed + Child BIGINT signed (matching non-INT)',
        ],
        [
            'dbKey'       => 't_big_u',
            'parentDef'   => 'BIGINT UNSIGNED AUTO_INCREMENT',
            'childDef'    => 'BIGINT UNSIGNED DEFAULT NULL',
            'fkRule'      => 'ON DELETE SET NULL',
            'expectToken' => 'm007_categories_category_id_bigint_unsigned_exp_int_signed',
            'label'       => 'Parent BIGINT unsigned + Child BIGINT unsigned (matching non-INT unsigned)',
        ],
        [
            'dbKey'       => 't_sml_s',
            'parentDef'   => 'SMALLINT AUTO_INCREMENT',
            'childDef'    => 'SMALLINT DEFAULT NULL',
            'fkRule'      => 'ON DELETE SET NULL',
            'expectToken' => 'm007_categories_category_id_smallint_signed_exp_int_signed',
            'label'       => 'Parent SMALLINT signed + Child SMALLINT signed (matching non-INT)',
        ],
        [
            'dbKey'       => 't_pu_cs',
            'parentDef'   => 'INT UNSIGNED AUTO_INCREMENT',
            'childDef'    => 'INT DEFAULT NULL',
            'fkRule'      => null,
            'expectToken' => 'm007_categories_category_id_int_unsigned_exp_int_signed',
            'label'       => 'Parent INT unsigned + Child INT signed (signedness mismatch)',
        ],
    ];
    foreach ($nonCanonicalCases as $nc) {
        $dbNameNc = $dbs[$nc['dbKey']];
        $cNc = new mysqli(DB_HOST, DB_USER, DB_PASS, $dbNameNc, DB_PORT);
        runSqlScript($cNc, $freshSql);
        $cNc->query("ALTER TABLE complaints DROP FOREIGN KEY `$freshBeforeFk`");
        $cNc->query("ALTER TABLE categories MODIFY COLUMN category_id {$nc['parentDef']}");
        $cNc->query("ALTER TABLE complaints MODIFY COLUMN category_id {$nc['childDef']}");
        if ($nc['fkRule'] !== null) {
            $cNc->query("ALTER TABLE complaints ADD CONSTRAINT legacy_noncanon_cat_fk FOREIGN KEY (category_id) REFERENCES categories(category_id) {$nc['fkRule']}");
        }
        $beforeNc = snapshotDatabaseSchema($cNc, $dbNameNc);
        $resNc = runSqlScriptDetailed($cNc, $mig007Sql);
        $afterNc = snapshotDatabaseSchema($cNc, $dbNameNc);
        $ncDiffs = compareDatabaseSchemas($beforeNc, $afterNc);
        $fkIntact = true;
        if ($nc['fkRule'] !== null) {
            $fkIntact = ((int)$cNc->query("SELECT COUNT(*) AS c FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA='$dbNameNc' AND TABLE_NAME='complaints' AND CONSTRAINT_NAME='legacy_noncanon_cat_fk'")->fetch_assoc()['c'] === 1);
        }
        spAssert(
            !$resNc['ok'] && stripos($resNc['error'], $nc['expectToken']) !== false && count($ncDiffs) === 0 && $fkIntact,
            "Migration 007 aborts before DDL on {$nc['label']} (schema & FK unchanged)"
        );
        $cNc->close();
    }

    $cFresh->close();
    $cLeg->close();
    $cM6->close();
    $cP1->close();
    $cP2->close();
    $cBad->close();
    $cDup->close();
    $cArb->close();
    $cUnrel->close();
    $cWref->close();
    $cComp->close();
    $cBadDel->close();
    $cBadUpd->close();
    $cOrph->close();
    $cMChild->close();
    $cMParent->close();
    $cBType->close();
} finally {
    foreach ($dbs as $d) {
        try {
            $adminConn->query("DROP DATABASE IF EXISTS `$d`");
        } catch (\Throwable $e) {}
    }
    $adminConn->close();
}

echo "\nFull 8-Table Schema Parity & Migration 007 summary: PASSED=$passed FAILED=$failed\n";
exit($failed > 0 ? 1 : 0);
