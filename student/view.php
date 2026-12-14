<?php
require_once __DIR__ . '/../includes/db.php';
checkRole('student');
$pageTitle = 'My Complaints';

$success = $_SESSION['success'] ?? null;
$error = $_SESSION['error'] ?? null;
unset($_SESSION['success'], $_SESSION['error']);

$uid = (int)$_SESSION['user_id'];
$perPage = 15;
$page = max(1, (int)($_GET['page'] ?? 1));

$countStmt = $conn->prepare('SELECT COUNT(*) AS cnt FROM complaints WHERE user_id = ?');
$countStmt->bind_param('i', $uid);
$countStmt->execute();
$totalRows = (int)$countStmt->get_result()->fetch_assoc()['cnt'];
$totalPages = max(1, (int)ceil($totalRows / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

$stmt = $conn->prepare(
    'SELECT c.*, cat.category_name
     FROM complaints c
     LEFT JOIN categories cat ON c.category_id = cat.category_id
     WHERE c.user_id = ?
     ORDER BY c.created_at DESC, c.complaint_id DESC
     LIMIT ? OFFSET ?'
);
$stmt->bind_param('iii', $uid, $perPage, $offset);
$stmt->execute();
$result = $stmt->get_result();

include __DIR__ . '/../includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h3 class="mb-0"><i class="bi bi-list-check"></i> My Complaints</h3>
  <a href="complaint.php" class="btn btn-primary btn-sm"><i class="bi bi-plus"></i> New Complaint</a>
</div>

<?php if ($success !== null): ?><div class="alert alert-success" role="alert" data-testid="flash-success"><?php echo e($success); ?></div><?php endif; ?>
<?php if ($error !== null): ?><div class="alert alert-danger" role="alert" data-testid="flash-error"><?php echo e($error); ?></div><?php endif; ?>

<div class="table-responsive">
  <table class="table table-bordered table-hover bg-white align-middle">
    <thead class="table-primary">
      <tr>
        <th>Tracking ID</th>
        <th>Title</th>
        <th>Category</th>
        <th>Priority</th>
        <th>Status</th>
        <th>Date</th>
        <th>Anonymous</th>
        <th>Action</th>
      </tr>
    </thead>
    <tbody>
      <?php if ($result->num_rows === 0): ?>
        <tr><td colspan="8" class="text-center text-muted py-4">You haven't submitted any complaints yet. <a href="complaint.php">Submit one now</a>.</td></tr>
      <?php endif; ?>
      <?php while ($row = $result->fetch_assoc()): ?>
      <tr data-testid="complaint-row-<?php echo (int)$row['complaint_id']; ?>">
        <td><strong><?php echo e($row['tracking_id']); ?></strong></td>
        <td><?php echo e($row['title']); ?></td>
        <td><?php echo e($row['category_name'] ?? 'Uncategorized'); ?></td>
        <td><?php echo getPriorityBadge((string)$row['priority']); ?></td>
        <td><?php echo getStatusBadge((string)$row['status']); ?></td>
        <td><?php echo e(date('d M Y', strtotime((string)$row['created_at']))); ?></td>
        <td><?php echo ((int)$row['is_anonymous'] === 1) ? '<span class="badge bg-dark">Yes</span>' : '<span class="badge bg-light text-dark border">No</span>'; ?></td>
        <td class="text-nowrap">
          <a href="../complaint_detail.php?id=<?php echo (int)$row['complaint_id']; ?>" class="btn btn-sm btn-info mb-1"><i class="bi bi-eye"></i> Detail</a>
          <?php if ($row['status'] === 'Pending'): ?>
            <a href="../edit_complaint.php?id=<?php echo (int)$row['complaint_id']; ?>" class="btn btn-sm btn-warning mb-1">
              <i class="bi bi-pencil"></i> Edit
            </a>
            <form method="POST" action="../delete_complaint.php" class="d-inline" onsubmit="return confirm('Are you sure you want to delete this complaint?')">
              <?php echo csrfField(); ?>
              <input type="hidden" name="id" value="<?php echo (int)$row['complaint_id']; ?>">
              <button type="submit" class="btn btn-sm btn-danger mb-1"><i class="bi bi-trash"></i> Delete</button>
            </form>
          <?php else: ?>
            <span class="text-muted small">Locked</span>
          <?php endif; ?>
        </td>
      </tr>
      <?php endwhile; ?>
    </tbody>
  </table>
</div>

<?php if ($totalPages > 1): ?>
  <nav aria-label="My complaints pagination">
    <ul class="pagination justify-content-center">
      <li class="page-item <?php echo ($page <= 1) ? 'disabled' : ''; ?>">
        <a class="page-link" href="?page=<?php echo $page - 1; ?>">Previous</a>
      </li>
      <?php for ($p = 1; $p <= $totalPages; $p++): ?>
        <li class="page-item <?php echo ($p === $page) ? 'active' : ''; ?>">
          <a class="page-link" href="?page=<?php echo $p; ?>"><?php echo $p; ?></a>
        </li>
      <?php endfor; ?>
      <li class="page-item <?php echo ($page >= $totalPages) ? 'disabled' : ''; ?>">
        <a class="page-link" href="?page=<?php echo $page + 1; ?>">Next</a>
      </li>
    </ul>
  </nav>
<?php endif; ?>

<?php include __DIR__ . '/../includes/footer.php'; ?>
