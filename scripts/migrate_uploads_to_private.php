<?php
declare(strict_types=1);

/**
 * Safe, non-destructive migration helper to copy existing complaint attachments
 * from legacy PROJECT_ROOT/uploads/ to private storage outside the public web root
 * (SWSC_UPLOAD_STORAGE_DIR) and update complaints.image_path to private/<filename>.
 *
 * Usage (CLI only):
 *   php scripts/migrate_uploads_to_private.php [--dry-run]
 *
 * Original files in uploads/ are NEVER deleted or overwritten automatically.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

$dryRun = in_array('--dry-run', $argv ?? [], true);

require_once __DIR__ . '/../includes/db.php';

$privateDir = getPrivateUploadDir(true);
if ($privateDir === null) {
    fwrite(STDERR, "ERROR: Private upload storage directory is unavailable or inside the public web root.\n");
    exit(1);
}

$legacyDir = realpath(PROJECT_ROOT . DIRECTORY_SEPARATOR . 'uploads');
if ($legacyDir === false || !is_dir($legacyDir)) {
    echo "No legacy uploads directory found. Nothing to migrate.\n";
    exit(0);
}

$res = $conn->query("SELECT complaint_id, image_path FROM complaints WHERE image_path IS NOT NULL AND image_path <> ''");
$migrated = 0;
$skipped = 0;
$missing = 0;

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
    if ($src === false || !isPathInsideDirectory($src, $legacyDir) || !is_file($src)) {
        fwrite(STDERR, "MISSING complaint_id=$cid: file not found in legacy uploads.\n");
        $missing++;
        continue;
    }

    $dst = $privateDir . DIRECTORY_SEPARATOR . $filename;
    $newDbPath = 'private/' . $filename;

    if ($dryRun) {
        echo "[DRY-RUN] Would copy complaint_id=$cid ($filename) -> private storage and update DB to $newDbPath\n";
        $migrated++;
        continue;
    }

    if (!file_exists($dst)) {
        if (!copy($src, $dst)) {
            fwrite(STDERR, "ERROR complaint_id=$cid: failed to copy $filename.\n");
            continue;
        }
        @chmod($dst, 0640);
    }

    $upd = $conn->prepare('UPDATE complaints SET image_path = ? WHERE complaint_id = ?');
    $upd->bind_param('si', $newDbPath, $cid);
    $upd->execute();
    $migrated++;
}

echo "Migration complete (dry_run=" . ($dryRun ? 'yes' : 'no') . "): migrated=$migrated skipped=$skipped missing=$missing\n";
echo "Original files in uploads/ were preserved. After verifying attachments load via attachment.php, archive/remove legacy copies manually.\n";
