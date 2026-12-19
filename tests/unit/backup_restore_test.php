<?php
declare(strict_types=1);

/**
 * Automated disposable verification for:
 *   1. Database + Private Attachment Backup & Restoration Drill
 *   2. Upload Migrator (dry-run, SHA-256 verification, collision safety, resume/idempotency)
 *
 * Uses strictly disposable databases and temporary directories (NEVER touches swsc_cmp_db or live uploads).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

putenv('SWSC_DB_NAME=swsc_cmp_test_db');
putenv('SWSC_MAIL_MODE=log');
require_once __DIR__ . '/../../includes/db.php';
if (in_array(strtolower(DB_NAME), ['swsc_cmp_db', 'swsc_cmp_db_restore_test', 'swsc_cmp_db_app_test'], true)) {
    fwrite(STDERR, "REFUSING TO RUN BACKUP TEST AGAINST PROTECTED DATABASE " . DB_NAME . "\n");
    exit(1);
}

$passed = 0;
$failed = 0;

function brAssert(bool $cond, string $label): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "  PASS: $label\n";
    } else {
        $failed++;
        echo "  FAIL: $label\n";
    }
}

function rrmdir(string $dir): void {
    if (!is_dir($dir)) {
        return;
    }
    $items = scandir($dir) ?: [];
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $p = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($p)) {
            rrmdir($p);
        } else {
            @unlink($p);
        }
    }
    @rmdir($dir);
}

$mysqlBin = getenv('SWSC_MYSQL_BIN') ?: 'C:\\xampp\\mysql\\bin\\mysql.exe';
$dumpBin  = getenv('SWSC_MYSQLDUMP_BIN') ?: 'C:\\xampp\\mysql\\bin\\mysqldump.exe';
if (!is_file($mysqlBin)) {
    $mysqlBin = 'mysql';
}
if (!is_file($dumpBin)) {
    $dumpBin = 'mysqldump';
}

$tmpBase = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'swsc_cmp_drill_' . bin2hex(random_bytes(5));
mkdir($tmpBase, 0750, true);

$srcDb = 'swsc_cmp_restore_src';
$dstDb = 'swsc_cmp_restore_dst';
$migDb = 'swsc_cmp_upmig_test';

// Minimal valid 1x1 PNG (67 bytes) and slightly modified 1x1 PNG (different SHA-256)
$png1 = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
$png2 = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');

try {
    echo "=== PART 1: Disposable Backup & Restoration Drill ===\n";

    $srcPriv = $tmpBase . DIRECTORY_SEPARATOR . 'src_private';
    $bakPriv = $tmpBase . DIRECTORY_SEPARATOR . 'bak_private';
    $dstPriv = $tmpBase . DIRECTORY_SEPARATOR . 'dst_private';
    mkdir($srcPriv, 0750, true);
    mkdir($bakPriv, 0750, true);
    mkdir($dstPriv, 0750, true);

    $adminConn = new mysqli(DB_HOST, DB_USER, DB_PASS, '', DB_PORT);
    $adminConn->query("DROP DATABASE IF EXISTS `$srcDb`");
    $adminConn->query("DROP DATABASE IF EXISTS `$dstDb`");
    $adminConn->query("CREATE DATABASE `$srcDb` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $adminConn->query("CREATE DATABASE `$dstDb` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

    $schemaRaw = (string)file_get_contents(PROJECT_ROOT . '/database.sql');
    $schemaClean = preg_replace('/CREATE DATABASE IF NOT EXISTS swsc_cmp_db[\s\S]*?USE swsc_cmp_db;/', '', $schemaRaw);
    $srcConn = new mysqli(DB_HOST, DB_USER, DB_PASS, $srcDb, DB_PORT);
    $srcConn->set_charset('utf8mb4');
    $srcConn->multi_query((string)$schemaClean);
    while ($srcConn->more_results() && $srcConn->next_result()) {}

    // Seed a student user, complaint with real PNG attachment, internal remark, public message, and status history
    $pw = hashPassword('DrillPass1');
    $uStmt = $srcConn->prepare("INSERT INTO users (full_name, email, password, phone, role, session_version, is_active) VALUES ('Drill Student', 'drill.student@test.local', ?, '9841000011', 'student', 1, 1)");
    $uStmt->bind_param('s', $pw);
    $uStmt->execute();
    $studentId = (int)$uStmt->insert_id;

    $attName = 'drill_' . bin2hex(random_bytes(6)) . '.png';
    $attFullPath = $srcPriv . DIRECTORY_SEPARATOR . $attName;
    file_put_contents($attFullPath, $png1);
    $origAttHash = hash_file('sha256', $attFullPath);

    $created = createComplaintRecord($srcConn, $studentId, 1, 'Backup Drill Complaint', 'Testing end-to-end backup and restore.', 'private/' . $attName, 'High', 0);
    $cid = (int)$created['complaint_id'];

    $upd = $srcConn->prepare("UPDATE complaints SET status = 'In Progress', resolution_remarks = 'INTERNAL ONLY REMARK', public_resolution_message = 'Public update visible on tracker' WHERE complaint_id = ?");
    $upd->bind_param('i', $cid);
    $upd->execute();

    $hStmt = $srcConn->prepare("INSERT INTO complaint_status_history (complaint_id, old_status, new_status, changed_by, remarks, public_message) VALUES (?, 'Pending', 'In Progress', 1, 'INTERNAL ONLY REMARK', 'Public update visible on tracker')");
    $hStmt->bind_param('i', $cid);
    $hStmt->execute();

    // Backup DB with mysqldump / mariadb-dump
    $dumpFile = $tmpBase . DIRECTORY_SEPARATOR . 'drill_backup.sql';
    $dumpCmd = escapeshellarg($dumpBin) . ' -h ' . escapeshellarg(DB_HOST) . ' -P ' . DB_PORT . ' -u ' . escapeshellarg(DB_USER)
        . (DB_PASS !== '' ? ' -p' . escapeshellarg(DB_PASS) : '')
        . ' --single-transaction --routines --triggers ' . escapeshellarg($srcDb)
        . ' > ' . escapeshellarg($dumpFile);
    exec($dumpCmd, $dumpOut, $dumpExit);
    brAssert($dumpExit === 0 && is_file($dumpFile) && filesize($dumpFile) > 500, 'mysqldump created readable non-empty SQL backup');

    // Backup private attachment directory and restore to fresh destination directory
    brAssert(copy($attFullPath, $bakPriv . DIRECTORY_SEPARATOR . $attName), 'Private attachment copied to backup archive');
    brAssert(copy($bakPriv . DIRECTORY_SEPARATOR . $attName, $dstPriv . DIRECTORY_SEPARATOR . $attName), 'Private attachment restored to fresh destination storage');

    // Restore SQL dump into brand-new destination DB
    $restoreCmd = escapeshellarg($mysqlBin) . ' -h ' . escapeshellarg(DB_HOST) . ' -P ' . DB_PORT . ' -u ' . escapeshellarg(DB_USER)
        . (DB_PASS !== '' ? ' -p' . escapeshellarg(DB_PASS) : '')
        . ' ' . escapeshellarg($dstDb) . ' < ' . escapeshellarg($dumpFile);
    exec($restoreCmd, $resOut, $resExit);
    brAssert($resExit === 0, 'SQL backup restored cleanly into fresh disposable database');

    $dstConn = new mysqli(DB_HOST, DB_USER, DB_PASS, $dstDb, DB_PORT);
    $dstConn->set_charset('utf8mb4');

    // Verify table counts match identically
    foreach (['users', 'categories', 'complaints', 'complaint_status_history'] as $tbl) {
        $c1 = (int)$srcConn->query("SELECT COUNT(*) AS c FROM `$tbl`")->fetch_assoc()['c'];
        $c2 = (int)$dstConn->query("SELECT COUNT(*) AS c FROM `$tbl`")->fetch_assoc()['c'];
        brAssert($c1 === $c2 && $c2 > 0, "Restored table $tbl count matches source ($c2 === $c1)");
    }

    // Verify foreign key DELETE_RULE preserved
    $fkRes = $dstConn->query("SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = '$dstDb' AND TABLE_NAME = 'complaints' AND REFERENCED_TABLE_NAME = 'users'");
    $fkRow = $fkRes->fetch_assoc();
    brAssert(($fkRow['DELETE_RULE'] ?? '') === 'SET NULL', 'Restored complaints->users FK preserves ON DELETE SET NULL');

    // Verify complaint privacy separation and ownership preserved
    $restoredComp = $dstConn->query("SELECT user_id, image_path, resolution_remarks, public_resolution_message, tracking_token FROM complaints WHERE complaint_id = $cid")->fetch_assoc();
    brAssert((int)$restoredComp['user_id'] === $studentId, 'Restored complaint preserves owner user_id');
    brAssert($restoredComp['resolution_remarks'] === 'INTERNAL ONLY REMARK', 'Restored complaint preserves internal remarks');
    brAssert($restoredComp['public_resolution_message'] === 'Public update visible on tracker', 'Restored complaint preserves public resolution message');
    brAssert(strlen((string)$restoredComp['tracking_token']) === 32, 'Restored complaint preserves 128-bit tracking_token');

    // Verify restored attachment via application resolver, SHA-256, MIME, and getimagesize
    $origStorageEnv = getenv('SWSC_UPLOAD_STORAGE_DIR');
    putenv('SWSC_UPLOAD_STORAGE_DIR=' . $dstPriv);
    $resolvedPath = resolveStoredAttachmentPath((string)$restoredComp['image_path']);
    brAssert($resolvedPath !== null && is_file($resolvedPath), 'resolveStoredAttachmentPath locates restored attachment in restored private dir');
    $restoredHash = $resolvedPath !== null ? hash_file('sha256', $resolvedPath) : false;
    brAssert($restoredHash !== false && hash_equals((string)$origAttHash, $restoredHash), 'Restored attachment SHA-256 matches original byte-for-byte');
    $finfo = new \finfo(FILEINFO_MIME_TYPE);
    $mime = $resolvedPath !== null ? (string)$finfo->file($resolvedPath) : '';
    $imgInfo = $resolvedPath !== null ? @getimagesize($resolvedPath) : false;
    brAssert($mime === 'image/png' && $imgInfo !== false && $imgInfo[2] === IMAGETYPE_PNG, 'Restored attachment passes finfo MIME and getimagesize validation');

    echo "\n=== PART 2: Disposable Upload Migrator Verification ===\n";

    $migLegacy = $tmpBase . DIRECTORY_SEPARATOR . 'mig_legacy';
    $migPriv   = $tmpBase . DIRECTORY_SEPARATOR . 'mig_private';
    mkdir($migLegacy, 0750, true);
    mkdir($migPriv, 0750, true);

    $adminConn->query("DROP DATABASE IF EXISTS `$migDb`");
    $adminConn->query("CREATE DATABASE `$migDb` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $migConn = new mysqli(DB_HOST, DB_USER, DB_PASS, $migDb, DB_PORT);
    $migConn->set_charset('utf8mb4');
    $migConn->multi_query((string)$schemaClean);
    while ($migConn->more_results() && $migConn->next_result()) {}

    // Put two legacy files in mig_legacy; pre-seed a DIFFERENT file with colliding name in mig_private
    file_put_contents($migLegacy . DIRECTORY_SEPARATOR . 'img_a.png', $png1);
    file_put_contents($migLegacy . DIRECTORY_SEPARATOR . 'img_collide.png', $png2);
    file_put_contents($migPriv . DIRECTORY_SEPARATOR . 'img_collide.png', $png1);
    $preExistingCollideHash = hash_file('sha256', $migPriv . DIRECTORY_SEPARATOR . 'img_collide.png');
    $legacyCollideHash = hash_file('sha256', $migLegacy . DIRECTORY_SEPARATOR . 'img_collide.png');

    $cA = createComplaintRecord($migConn, 1, 1, 'Legacy A', 'desc A', 'uploads/img_a.png', 'Low', 0);
    $cB = createComplaintRecord($migConn, 1, 1, 'Legacy Collide', 'desc B', 'uploads/img_collide.png', 'Low', 0);

    $runMig = function (bool $dry) use ($migDb, $migPriv, $migLegacy): array {
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $args = [PHP_BINARY, PROJECT_ROOT . '/scripts/migrate_uploads_to_private.php', '--legacy-dir=' . $migLegacy];
        if ($dry) {
            $args[] = '--dry-run';
        }
        $env = array_merge($_ENV, [
            'SWSC_DB_HOST' => DB_HOST,
            'SWSC_DB_PORT' => (string)DB_PORT,
            'SWSC_DB_NAME' => $migDb,
            'SWSC_UPLOAD_STORAGE_DIR' => $migPriv,
            'SWSC_MAIL_MODE' => 'log',
        ]);
        // Pass through SystemRoot/PATH on Windows
        foreach (['SystemRoot', 'PATH', 'TEMP', 'TMP'] as $k) {
            $v = getenv($k);
            if ($v !== false) {
                $env[$k] = $v;
            }
        }
        $proc = proc_open($args, $descriptors, $pipes, PROJECT_ROOT, $env);
        fclose($pipes[0]);
        $stdout = (string)stream_get_contents($pipes[1]);
        $stderr = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr];
    };

    // Dry-run must not copy img_a.png or alter DB
    $dryRes = $runMig(true);
    brAssert($dryRes['code'] === 0 && strpos($dryRes['stdout'], 'dry_run=yes') !== false, 'Upload migrator --dry-run exits 0');
    brAssert(!file_exists($migPriv . DIRECTORY_SEPARATOR . 'img_a.png'), 'Dry-run does not copy files');
    $pathAfterDry = (string)$migConn->query('SELECT image_path FROM complaints WHERE complaint_id = ' . (int)$cA['complaint_id'])->fetch_assoc()['image_path'];
    brAssert($pathAfterDry === 'uploads/img_a.png', 'Dry-run does not alter DB image_path');

    // Live migration run on disposable data
    $liveRes = $runMig(false);
    brAssert($liveRes['code'] === 0 && strpos($liveRes['stdout'], 'migrated=2') !== false && strpos($liveRes['stdout'], 'collisions_resolved=1') !== false, 'Upload migrator copies normal + resolves collision safely');
    $pA = (string)$migConn->query('SELECT image_path FROM complaints WHERE complaint_id = ' . (int)$cA['complaint_id'])->fetch_assoc()['image_path'];
    $pB = (string)$migConn->query('SELECT image_path FROM complaints WHERE complaint_id = ' . (int)$cB['complaint_id'])->fetch_assoc()['image_path'];
    brAssert($pA === 'private/img_a.png', 'Non-colliding upload migrated to private/img_a.png');
    brAssert(strpos($pB, 'private/') === 0 && $pB !== 'private/img_collide.png', 'Colliding upload allocated a fresh unique private filename');
    // Pre-existing file at img_collide.png MUST NOT have been overwritten
    brAssert(hash_equals((string)$preExistingCollideHash, (string)hash_file('sha256', $migPriv . DIRECTORY_SEPARATOR . 'img_collide.png')), 'Collision did not overwrite pre-existing private file');
    $newBFile = $migPriv . DIRECTORY_SEPARATOR . substr($pB, strlen('private/'));
    brAssert(is_file($newBFile) && hash_equals((string)$legacyCollideHash, (string)hash_file('sha256', $newBFile)), 'Colliding upload content SHA-256 matches legacy source');
    brAssert(is_file($migLegacy . DIRECTORY_SEPARATOR . 'img_a.png') && is_file($migLegacy . DIRECTORY_SEPARATOR . 'img_collide.png'), 'Original legacy files preserved untouched');

    // Simulate interrupted migration (file already copied with matching SHA-256, DB still pointing to uploads/) -> safe resume
    $migConn->query("UPDATE complaints SET image_path = 'uploads/img_a.png' WHERE complaint_id = " . (int)$cA['complaint_id']);
    $resumeRes = $runMig(false);
    brAssert($resumeRes['code'] === 0 && strpos($resumeRes['stdout'], 'resumed=1') !== false && strpos($resumeRes['stdout'], 'errors=0') !== false, 'Interrupted migration resumes idempotently via SHA-256 match');
    $pAResumed = (string)$migConn->query('SELECT image_path FROM complaints WHERE complaint_id = ' . (int)$cA['complaint_id'])->fetch_assoc()['image_path'];
    brAssert($pAResumed === 'private/img_a.png', 'Resumed complaint DB path updated to private/img_a.png');

    if ($origStorageEnv !== false) {
        putenv('SWSC_UPLOAD_STORAGE_DIR=' . $origStorageEnv);
    } else {
        putenv('SWSC_UPLOAD_STORAGE_DIR');
    }

    $srcConn->close();
    $dstConn->close();
    $migConn->close();
    $adminConn->query("DROP DATABASE IF EXISTS `$srcDb`");
    $adminConn->query("DROP DATABASE IF EXISTS `$dstDb`");
    $adminConn->query("DROP DATABASE IF EXISTS `$migDb`");
    $adminConn->close();
} finally {
    rrmdir($tmpBase);
}

echo "\nBackup/Restore & Upload Migrator summary: PASSED=$passed FAILED=$failed\n";
exit($failed > 0 ? 1 : 0);
