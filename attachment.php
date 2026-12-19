<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/db.php';

// Reject any user-controlled filename/path parameters to prevent traversal attempts
foreach (['file', 'path', 'name', 'filename', 'src'] as $forbiddenParam) {
    if (isset($_GET[$forbiddenParam]) || isset($_POST[$forbiddenParam])) {
        http_response_code(400);
        header('Content-Type: text/plain; charset=UTF-8');
        exit('Invalid attachment request.');
    }
}

// Require an authenticated, active session (session_version & idle timeout already enforced by db.php)
if (!isset($_SESSION['user_id']) || !isset($_SESSION['role']) || !isValidRole((string)$_SESSION['role'])) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Authentication required.');
}
if (!empty($_SESSION['must_change_password'])) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Password rotation required.');
}

$rawId = (string)($_GET['id'] ?? '');
if ($rawId === '' || !ctype_digit($rawId) || (int)$rawId <= 0) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Invalid attachment request.');
}

$complaintId = (int)$rawId;
$uid = (int)$_SESSION['user_id'];
$role = (string)$_SESSION['role'];

$stmt = $conn->prepare('SELECT complaint_id, user_id, image_path FROM complaints WHERE complaint_id = ? LIMIT 1');
$stmt->bind_param('i', $complaintId);
$stmt->execute();
$comp = $stmt->get_result()->fetch_assoc();

if (!$comp) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Attachment not found.');
}

// Enforce role and ownership authorization
$isOwner = ($comp['user_id'] !== null && (int)$comp['user_id'] === $uid);
$isAdmin = ($role === 'admin');
if (!$isAdmin && !$isOwner) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Access denied.');
}

if (empty($comp['image_path'])) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Attachment not found.');
}

$filePath = resolveStoredAttachmentPath((string)$comp['image_path']);
if ($filePath === null || !is_file($filePath) || !is_readable($filePath)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Attachment not found.');
}

// Revalidate actual file MIME type and image structure on disk before serving
$allowedMimes = [
    'image/jpeg' => ['ext' => 'jpg',  'type' => IMAGETYPE_JPEG],
    'image/png'  => ['ext' => 'png',  'type' => IMAGETYPE_PNG],
    'image/gif'  => ['ext' => 'gif',  'type' => IMAGETYPE_GIF],
    'image/webp' => ['ext' => 'webp', 'type' => IMAGETYPE_WEBP],
];

$finfo = new \finfo(FILEINFO_MIME_TYPE);
$mime = (string)$finfo->file($filePath);
$imgInfo = @getimagesize($filePath);

if (
    !isset($allowedMimes[$mime]) ||
    $imgInfo === false ||
    (int)($imgInfo[0] ?? 0) <= 0 ||
    (int)($imgInfo[1] ?? 0) <= 0 ||
    (int)($imgInfo[2] ?? 0) !== $allowedMimes[$mime]['type']
) {
    http_response_code(415);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Unsupported attachment media type.');
}

$downloadExt = $allowedMimes[$mime]['ext'];
$fileSize = filesize($filePath);

header('Content-Type: ' . $mime);
header('Content-Disposition: inline; filename="complaint_' . $complaintId . '.' . $downloadExt . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
if ($fileSize !== false) {
    header('Content-Length: ' . $fileSize);
}

readfile($filePath);
exit();
