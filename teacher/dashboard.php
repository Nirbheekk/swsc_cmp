<?php
require_once __DIR__ . '/../includes/db.php';
checkRole('teacher');
$pageTitle = 'Teacher Dashboard';

$uid = (int)$_SESSION['user_id'];
$stmt = $conn->prepare(
    "SELECT COUNT(*) AS total,
            COALESCE(SUM(status = 'Pending'), 0) AS pending,
            COALESCE(SUM(status = 'Resolved'), 0) AS resolved
     FROM complaints
     WHERE user_id = ?"
);
$stmt->bind_param('i', $uid);
$stmt->execute();
$stats = $stmt->get_result()->fetch_assoc();
$total = (int)($stats['total'] ?? 0);
$pending = (int)($stats['pending'] ?? 0);
$resolved = (int)($stats['resolved'] ?? 0);

include __DIR__ . '/../includes/header.php';
?>

<div class="dashboard-header teacher">
  <h3 class="m-0"><i class="bi bi-person-workspace"></i> Welcome, <?php echo e($_SESSION['full_name']); ?>
    <span class="badge bg-light text-success">Teacher</span>
  </h3>
  <p class="m-0 opacity-75">Southwestern State College Complaint Portal</p>
</div>

<div class="row g-3">
  <div class="col-12 col-md-4">
    <div class="card stat-card p-3">
      <div class="d-flex justify-content-between align-items-center">
        <div><h6 class="text-muted mb-1">My Complaints</h6><h2 class="m-0 text-primary" data-testid="stat-total"><?php echo $total; ?></h2></div>
        <i class="bi bi-file-text fs-1 text-primary opacity-25"></i>
      </div>
    </div>
  </div>
  <div class="col-12 col-md-4">
    <div class="card stat-card warning p-3">
      <div class="d-flex justify-content-between align-items-center">
        <div><h6 class="text-muted mb-1">Pending</h6><h2 class="m-0 text-warning" data-testid="stat-pending"><?php echo $pending; ?></h2></div>
        <i class="bi bi-hourglass-split fs-1 text-warning opacity-25"></i>
      </div>
    </div>
  </div>
  <div class="col-12 col-md-4">
    <div class="card stat-card success p-3">
      <div class="d-flex justify-content-between align-items-center">
        <div><h6 class="text-muted mb-1">Resolved</h6><h2 class="m-0 text-success" data-testid="stat-resolved"><?php echo $resolved; ?></h2></div>
        <i class="bi bi-check-circle fs-1 text-success opacity-25"></i>
      </div>
    </div>
  </div>
</div>

<div class="mt-4 d-flex flex-wrap gap-2">
  <a href="complaint.php" class="btn btn-success"><i class="bi bi-plus-circle"></i> Submit Complaint</a>
  <a href="view.php" class="btn btn-outline-success"><i class="bi bi-list"></i> View My Complaints</a>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
