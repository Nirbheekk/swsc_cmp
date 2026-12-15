<?php
require_once __DIR__ . '/../includes/db.php';
checkRole('admin');
csrfCheck();

$filters = buildComplaintFilters($_POST);
$where = $filters['where'];
$types = $filters['types'];
$params = $filters['params'];

$sql = "SELECT c.tracking_id, c.title, c.description, COALESCE(cat.category_name, 'Uncategorized') AS category_name,
               c.priority, c.status,
               CASE WHEN c.is_anonymous = 1 THEN 'Anonymous' ELSE COALESCE(u.full_name, 'Unknown') END AS submitted_by,
               CASE WHEN c.is_anonymous = 1 THEN '' ELSE COALESCE(u.email, '') END AS email,
               c.created_at,
               COALESCE(c.resolution_remarks, '') AS internal_remarks,
               COALESCE(c.public_resolution_message, '') AS public_message,
               COALESCE(c.resolved_at, '') AS resolved_at
        FROM complaints c
        LEFT JOIN users u ON c.user_id = u.user_id
        LEFT JOIN categories cat ON c.category_id = cat.category_id
        WHERE $where
        ORDER BY c.created_at DESC, c.complaint_id DESC";
$stmt = $conn->prepare($sql);
if ($types !== '') {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$result = $stmt->get_result();

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="complaints_report_' . date('Ymd_His') . '.csv"');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

$out = fopen('php://output', 'w');
// UTF-8 BOM for Excel compatibility
fwrite($out, "\xEF\xBB\xBF");
fputcsv($out, [
    'Tracking ID',
    'Title',
    'Description',
    'Category',
    'Priority',
    'Status',
    'Submitted By',
    'Email',
    'Submitted At',
    'Internal Admin Remarks',
    'Public Resolution Message',
    'Resolved At',
], ',', '"', '');

while ($row = $result->fetch_assoc()) {
    $safeRow = array_map('sanitizeCsvCell', array_values($row));
    fputcsv($out, $safeRow, ',', '"', '');
}

fclose($out);
exit();
