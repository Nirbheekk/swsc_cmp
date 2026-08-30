<?php
define('DB_HOST', 'localhost');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_NAME', 'swsc_cmp_db');

$conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}
session_start();

function generateTrackingId($conn) {
    $prefix = 'CMP-';
    $sql = "SELECT COUNT(*) as total FROM complaints";
    $result = $conn->query($sql);
    $row = $result->fetch_assoc();
    $next = $row['total'] + 1;
    return $prefix . str_pad($next, 3, '0', STR_PAD_LEFT);
}

function getStatusBadge($status) {
    $badges = [
        'Pending' => 'warning',
        'Under Review' => 'info',
        'In Progress' => 'primary',
        'Resolved' => 'success',
        'Rejected' => 'danger'
    ];
    return '<span class="badge bg-' . ($badges[$status] ?? 'secondary') . '">' . $status . '</span>';
}

function getPriorityBadge($priority) {
    $badges = ['High' => 'danger', 'Medium' => 'warning', 'Low' => 'success'];
    return '<span class="badge bg-' . ($badges[$priority] ?? 'secondary') . '">' . $priority . '</span>';
}

function redirectByRole($role) {
    switch($role) {
        case 'admin': header("Location: admin/dashboard.php"); break;
        case 'student': header("Location: student/dashboard.php"); break;
        case 'teacher': header("Location: teacher/dashboard.php"); break;
        default: header("Location: index.php");
    }
    exit();
}

function checkRole($allowedRoles) {
    if (!isset($_SESSION['user_id']) || !isset($_SESSION['role'])) {
        header("Location: ../login.php");
        exit();
    }
    if (!in_array($_SESSION['role'], (array)$allowedRoles)) {
        header("Location: ../index.php");
        exit();
    }
}

function sendEmail($to, $subject, $body) {
    $headers = "MIME-Version: 1.0" . "\r\n";
    $headers .= "Content-type:text/html;charset=UTF-8" . "\r\n";
    $headers .= "From: SWSC Complaint Portal <noreply@swsc.edu.np>" . "\r\n";
    @mail($to, $subject, $body, $headers);
}

function notifyAdminNewComplaint($trackingId, $title, $priority) {
    $subject = "New Complaint Submitted - $trackingId";
    $body = "
    <h3>New Complaint Received</h3>
    <p><strong>Tracking ID:</strong> $trackingId</p>
    <p><strong>Title:</strong> $title</p>
    <p><strong>Priority:</strong> $priority</p>
    <p>Please login to the admin panel to review.</p>
    <a href='http://localhost/swsc_cmp/admin/dashboard.php'>Go to Dashboard</a>
    ";
    sendEmail('admin@swsc.edu.np', $subject, $body);
}

function notifyUserStatusChange($email, $trackingId, $title, $status, $remarks) {
    $subject = "Complaint Status Updated - $trackingId";
    $body = "
    <h3>Your Complaint Status Has Been Updated</h3>
    <p><strong>Tracking ID:</strong> $trackingId</p>
    <p><strong>Title:</strong> $title</p>
    <p><strong>New Status:</strong> <span style='color:#0d6efd;font-weight:bold;'>$status</span></p>
    " . ($remarks ? "<p><strong>Remarks:</strong> $remarks</p>" : "") . "
    <p>Track your complaint: <a href='http://localhost/swsc_cmp/track.php'>Click Here</a></p>
    ";
    sendEmail($email, $subject, $body);
}
?>