<?php
require_once __DIR__ . '/includes/db.php';

function redirectAfterDelete(string $role): void {
    if ($role === 'student') {
        safeRedirect('student/view.php');
    } elseif ($role === 'teacher') {
        safeRedirect('teacher/view.php');
    } else {
        safeRedirect('index.php');
    }
}

if (!isset($_SESSION['user_id']) || !isset($_SESSION['role']) || !in_array($_SESSION['role'], ['student', 'teacher'], true)) {
    if (!isset($_SESSION['user_id'])) {
        safeRedirect('login.php');
    }
    if (!empty($_SESSION['must_change_password'])) {
        safeRedirect('change_password.php');
    }
    safeRedirect(dashboardPathForRole((string)$_SESSION['role']));
}

$uid = (int)$_SESSION['user_id'];
$role = (string)$_SESSION['role'];

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    redirectAfterDelete($role);
}
csrfCheck();

$id = (int)($_POST['id'] ?? 0);
if ($id <= 0) {
    $_SESSION['error'] = 'Invalid complaint ID.';
    redirectAfterDelete($role);
}

$stmt = $conn->prepare('SELECT complaint_id, status, image_path FROM complaints WHERE complaint_id = ? AND user_id = ? LIMIT 1');
$stmt->bind_param('ii', $id, $uid);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows !== 1) {
    $_SESSION['error'] = "Complaint not found or you don't have permission to delete it.";
    redirectAfterDelete($role);
}

$comp = $result->fetch_assoc();

if ($comp['status'] !== 'Pending') {
    $_SESSION['error'] = "You can only delete complaints with 'Pending' status.";
    redirectAfterDelete($role);
}

$del = $conn->prepare("DELETE FROM complaints WHERE complaint_id = ? AND user_id = ? AND status = 'Pending'");
$del->bind_param('ii', $id, $uid);
$del->execute();

if ($del->affected_rows === 1) {
    // Only remove uploaded file after the database record is confirmed deleted
    deleteStoredUpload($comp['image_path'] ?? null);
    $_SESSION['success'] = 'Complaint deleted successfully!';
} else {
    $_SESSION['error'] = "Complaint could not be deleted (it may no longer be in 'Pending' status).";
}

redirectAfterDelete($role);
