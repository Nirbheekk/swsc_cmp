<?php
declare(strict_types=1);

/**
 * Safe, non-destructive migration helper to copy existing complaint attachments
 * from legacy PROJECT_ROOT/uploads/ to private storage outside the public web root
 * (SWSC_UPLOAD_STORAGE_DIR) and update complaints.image_path to private/<filename>.
 *
 * Safety guarantees:
 *   - CLI-only (HTTP access returns 403).
 *   - Verifies SHA-256 checksums before and after copying; removes any partial/corrupt copy.
 *   - Handles destination filename collisions safely: identical SHA-256 resumes idempotently;
 *     different SHA-256 allocates a fresh random filename without overwriting existing files.
 *   - Original files in uploads/ are NEVER deleted or overwritten automatically.
 *
 * Usage (CLI only):
 *   php scripts/migrate_uploads_to_private.php [--dry-run] [--legacy-dir=/path/to/legacy/uploads]
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

$dryRun = false;
$customLegacyDir = null;
foreach (array_slice($argv ?? [], 1) as $arg) {
    if ($arg === '--dry-run') {
        $dryRun = true;
    } elseif (strpos($arg, '--legacy-dir=') === 0) {
        $customLegacyDir = substr($arg, strlen('--legacy-dir='));
    }
}

require_once __DIR__ . '/../includes/db.php';

$privateDir = getPrivateUploadDir(true);
if ($privateDir === null) {
    fwrite(STDERR, "ERROR: Private upload storage directory is unavailable or inside the public web root.\n");
    exit(1);
}

$legacyCandidate = $customLegacyDir !== null && $customLegacyDir !== ''
    ? $customLegacyDir
    : (PROJECT_ROOT . DIRECTORY_SEPARATOR . 'uploads');
$legacyDir = realpath($legacyCandidate);
if ($legacyDir === false || !is_dir($legacyDir)) {
    echo "No legacy uploads directory found. Nothing to migrate.\n";
    exit(0);
}

$res = $conn->query("SELECT complaint_id, image_path FROM complaints WHERE image_path IS NOT NULL AND image_path <> ''");
$migrated = 0;
$resumed = 0;
$collisionsResolved = 0;
$skipped = 0;
$missing = 0;
$errors = 0;

while ($row = $res->fetch_assoc()) {
    $cid = (int)$row['complaint_id'];
    $rawPath = (string)$row['image_path'];

    if (strpos(str_replace('\\', '/', $rawPath), 'private/') === 0) {
        $skipped++;
        continue;
    }

    $filename = normalizeAttachmentFilename($rawPath);
    if ($filename === null) {
        fwrite(STDERR, "SKIP complaint_id=$cid: invalid stored path format.\n");
        $skipped++;
        continue;
    }

    $src = realpath($legacyDir . DIRECTORY_SEPARATOR . $filename);
    if ($src === false || !isPathInsideDirectory($src, $legacyDir) || !is_file($src) || !is_readable($src)) {
        fwrite(STDERR, "MISSING complaint_id=$cid: file not found in legacy uploads.\n");
        $missing++;
        continue;
    }

    $srcHash = hash_file('sha256', $src);
    if ($srcHash === false) {
        fwrite(STDERR, "ERROR complaint_id=$cid: unable to hash source file.\n");
        $errors++;
        continue;
    }

    $targetName = $filename;
    $dst = $privateDir . DIRECTORY_SEPARATOR . $targetName;
    $action = 'copy';

    if (file_exists($dst)) {
        $dstHash = is_file($dst) ? hash_file('sha256', $dst) : false;
        if ($dstHash !== false && hash_equals($srcHash, $dstHash)) {
            // Identical file already present in private storage -> safe idempotent resume
            $action = 'resume';
        } else {
            // Destination collision with different content -> allocate a fresh unique filename
            $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            if ($ext === 'jpeg') {
                $ext = 'jpg';
            }
            $targetName = time() . '_' . bin2hex(random_bytes(10)) . '.' . $ext;
            $dst = $privateDir . DIRECTORY_SEPARATOR . $targetName;
            $action = 'collision_copy';
        }
    }

    $newDbPath = 'private/' . $targetName;

    if ($dryRun) {
        echo "[DRY-RUN] complaint_id=$cid action=$action target=$newDbPath sha256_prefix=" . substr($srcHash, 0, 12) . "\n";
        if ($action === 'resume') {
            $resumed++;
        } else {
            $migrated++;
            if ($action === 'collision_copy') {
                $collisionsResolved++;
            }
        }
        continue;
    }

    if ($action === 'copy' || $action === 'collision_copy') {
        if (!copy($src, $dst)) {
            fwrite(STDERR, "ERROR complaint_id=$cid: failed to copy attachment to private storage.\n");
            $errors++;
            continue;
        }
        $copiedHash = hash_file('sha256', $dst);
        if ($copiedHash === false || !hash_equals($srcHash, $copiedHash)) {
            @unlink($dst);
            fwrite(STDERR, "ERROR complaint_id=$cid: SHA-256 verification failed after copy; partial copy removed.\n");
            $errors++;
            continue;
        }
        @chmod($dst, 0640);
    }

    $upd = $conn->prepare('UPDATE complaints SET image_path = ? WHERE complaint_id = ?');
    $upd->bind_param('si', $newDbPath, $cid);
    if (!$upd->execute()) {
        fwrite(STDERR, "ERROR complaint_id=$cid: failed to update database image_path.\n");
        $errors++;
        continue;
    }

    if ($action === 'resume') {
        $resumed++;
    } else {
        $migrated++;
        if ($action === 'collision_copy') {
            $collisionsResolved++;
        }
    }
}

echo sprintf(
    "Migration complete (dry_run=%s): migrated=%d resumed=%d collisions_resolved=%d skipped=%d missing=%d errors=%d\n",
    $dryRun ? 'yes' : 'no',
    $migrated,
    $resumed,
    $collisionsResolved,
    $skipped,
    $missing,
    $errors
);
echo "Original files in legacy uploads were preserved. After verifying attachments load via attachment.php, archive/remove legacy copies manually.\n";
exit($errors > 0 ? 1 : 0);
