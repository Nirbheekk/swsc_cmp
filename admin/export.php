<?php
include '../includes/db.php';
checkRole('admin');

$where = "1=1";
$params = [];
$types = '';
$validStatuses = ['Pending', 'Under Review', 'In Progress', 'Resolved', 'Rejected'];
$validPriorities = ['High', 'Medium', 'Low'];
$validRoles = ['student', 'teacher'];

if (isset($_GET['status']) && in_array($_GET['status'], $validStatuses)) {
    $where .= " AND c.status=?";
    $params[] = $_GET['status'];
    $types .= 's';
}
if (isset($_GET['priority']) && in_array($_GET['priority'], $validPriorities)) {
    $where .= " AND c.priority=?";
    $params[] = $_GET['priority'];
    $types .= 's';
}
if (isset($_GET['role']) && in_array($_GET['role'], $validRoles)) {
    $where .= " AND u.role=?";
    $params[] = $_GET['role'];
    $types .= 's';
}

$sql = "SELECT c.tracking_id, c.title, c.description, cat.category_name, c.priority, c.status,
               CASE WHEN c.is_anonymous = 1 THEN 'Anonymous' ELSE COALESCE(u.full_name, 'Unknown') END AS submitted_by,
               CASE WHEN c.is_anonymous = 1 THEN '' ELSE COALESCE(u.email, '') END AS email,
               c.created_at, COALESCE(c.resolution_remarks, '') AS remarks, COALESCE(c.resolved_at, '') AS resolved_at
        FROM complaints c 
        LEFT JOIN users u ON c.user_id = u.user_id 
        LEFT JOIN categories cat ON c.category_id = cat.category_id 
        WHERE $where ORDER BY c.created_at DESC";
$stmt = $conn->prepare($sql);
if ($types !== '') {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$result = $stmt->get_result();

// Stream the CSV file for download
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="complaints_report_' . date('Ymd_His') . '.csv"');

$out = fopen('php://output', 'w');
// UTF-8 BOM so Excel opens it correctly
fwrite($out, "\xEF\xBB\xBF");
fputcsv($out, ['Tracking ID', 'Title', 'Description', 'Category', 'Priority', 'Status', 'Submitted By', 'Email', 'Submitted At', 'Resolution Remarks', 'Resolved At']);
while ($row = $result->fetch_assoc()) {
    fputcsv($out, $row);
}
fclose($out);
exit;