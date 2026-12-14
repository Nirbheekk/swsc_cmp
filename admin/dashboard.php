<?php
require_once __DIR__ . '/../includes/db.php';
checkRole('admin');
$pageTitle = 'Admin Dashboard';

$statsRow = $conn->query(
    "SELECT COUNT(*) AS total,
            COALESCE(SUM(status = 'Pending'), 0) AS pending,
            COALESCE(SUM(status = 'Resolved'), 0) AS resolved,
            COALESCE(SUM(priority = 'High' AND status NOT IN ('Resolved', 'Rejected')), 0) AS high_open
     FROM complaints"
)->fetch_assoc();

$total = (int)($statsRow['total'] ?? 0);
$pending = (int)($statsRow['pending'] ?? 0);
$resolved = (int)($statsRow['resolved'] ?? 0);
$high = (int)($statsRow['high_open'] ?? 0);

$recent = $conn->query(
    'SELECT c.*, u.full_name, u.role, cat.category_name
     FROM complaints c
     LEFT JOIN users u ON c.user_id = u.user_id
     LEFT JOIN categories cat ON c.category_id = cat.category_id
     ORDER BY c.created_at DESC, c.complaint_id DESC
     LIMIT 10'
);

include __DIR__ . '/../includes/header.php';
?>

<div class="dashboard-header admin">
  <h3 class="m-0"><i class="bi bi-speedometer2"></i> Admin Dashboard
    <span class="badge bg-danger">Admin</span>
  </h3>
  <p class="m-0 opacity-75">Southwestern State College Complaint Portal</p>
</div>

<div class="row g-3">
  <div class="col-6 col-md-3">
    <div class="card stat-card p-3">
      <div class="d-flex justify-content-between align-items-center">
        <div><h6 class="text-muted mb-1">Total</h6><h2 class="m-0 text-primary" data-testid="stat-total"><?php echo $total; ?></h2></div>
        <i class="bi bi-files fs-1 text-primary opacity-25"></i>
      </div>
    </div>
  </div>
  <div class="col-6 col-md-3">
    <div class="card stat-card warning p-3">
      <div class="d-flex justify-content-between align-items-center">
        <div><h6 class="text-muted mb-1">Pending</h6><h2 class="m-0 text-warning" data-testid="stat-pending"><?php echo $pending; ?></h2></div>
        <i class="bi bi-hourglass-split fs-1 text-warning opacity-25"></i>
      </div>
    </div>
  </div>
  <div class="col-6 col-md-3">
    <div class="card stat-card danger p-3">
      <div class="d-flex justify-content-between align-items-center">
        <div><h6 class="text-muted mb-1">High Priority</h6><h2 class="m-0 text-danger" data-testid="stat-high"><?php echo $high; ?></h2></div>
        <i class="bi bi-exclamation-triangle fs-1 text-danger opacity-25"></i>
      </div>
    </div>
  </div>
  <div class="col-6 col-md-3">
    <div class="card stat-card success p-3">
      <div class="d-flex justify-content-between align-items-center">
        <div><h6 class="text-muted mb-1">Resolved</h6><h2 class="m-0 text-success" data-testid="stat-resolved"><?php echo $resolved; ?></h2></div>
        <i class="bi bi-check-circle fs-1 text-success opacity-25"></i>
      </div>
    </div>
  </div>
</div>

<div class="mt-4 d-flex flex-wrap gap-2">
  <a href="complaints.php" class="btn btn-dark"><i class="bi bi-list"></i> Manage All Complaints</a>
  <a href="users.php" class="btn btn-outline-success" data-testid="admin-users-link"><i class="bi bi-people"></i> Manage Users &amp; Invite Teacher</a>
  <a href="mail_test.php" class="btn btn-outline-primary"><i class="bi bi-envelope"></i> Email Settings</a>
</div>

<h5 class="mt-4">Recent Complaints</h5>
<div class="table-responsive">
  <table class="table table-bordered table-hover bg-white align-middle">
    <thead class="table-dark">
      <tr>
        <th>ID</th>
        <th>Title</th>
        <th>By</th>
        <th>Category</th>
        <th>Priority</th>
        <th>Status</th>
        <th>Date</th>
        <th>Action</th>
      </tr>
    </thead>
    <tbody>
      <?php if ($recent->num_rows === 0): ?>
        <tr><td colspan="8" class="text-center text-muted py-4">No complaints submitted yet.</td></tr>
      <?php endif; ?>
      <?php while ($row = $recent->fetch_assoc()): ?>
      <tr>
        <td><strong><?php echo e($row['tracking_id']); ?></strong></td>
        <td><?php echo e($row['title']); ?></td>
        <td>
          <?php if ((int)$row['is_anonymous'] === 1): ?>
            <span class="badge bg-dark">Anonymous</span>
          <?php else: ?>
            <?php echo e($row['full_name'] ?? 'Unknown'); ?> <span class="badge bg-secondary"><?php echo e(ucfirst((string)($row['role'] ?? ''))); ?></span>
          <?php endif; ?>
        </td>
        <td><?php echo e($row['category_name'] ?? 'Uncategorized'); ?></td>
        <td><?php echo getPriorityBadge((string)$row['priority']); ?></td>
        <td><?php echo getStatusBadge((string)$row['status']); ?></td>
        <td><?php echo e(date('d M Y', strtotime((string)$row['created_at']))); ?></td>
        <td class="text-nowrap"><a href="view_complaint.php?id=<?php echo (int)$row['complaint_id']; ?>" class="btn btn-sm btn-info"><i class="bi bi-eye"></i> View</a></td>
      </tr>
      <?php endwhile; ?>
    </tbody>
  </table>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
