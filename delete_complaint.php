<?php
include 'includes/db.php';

// Must be logged in
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

$uid = $_SESSION['user_id'];
$role = $_SESSION['role'];
$id = (int)$_GET['id'];

// Get the complaint
$sql = "SELECT * FROM complaints WHERE complaint_id=$id AND user_id=$uid";
$result = $conn->query($sql);

if ($result->num_rows != 1) {
    $_SESSION['error'] = "Complaint not found or you don't have permission!";
    redirectBack($role);
}

$comp = $result->fetch_assoc();

// Only allow delete if status is Pending
if ($comp['status'] != 'Pending') {
    $_SESSION['error'] = "You can only delete complaints with 'Pending' status!";
    redirectBack($role);
}

// Delete image file from server if exists
if ($comp['image_path'] && file_exists($comp['image_path'])) {
    unlink($comp['image_path']);
}

// Delete from database
$conn->query("DELETE FROM complaints WHERE complaint_id=$id");

$_SESSION['success'] = "Complaint deleted successfully!";
redirectBack($role);

function redirectBack($role) {
    if ($role == 'student') header("Location: student/view.php");
    elseif ($role == 'teacher') header("Location: teacher/view.php");
    else header("Location: index.php");
    exit();
}
?>