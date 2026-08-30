<?php
include '../includes/db.php';
checkRole('admin');
$pageTitle = "Admin Dashboard";

$total = $conn->query("SELECT COUNT(*) as c FROM complaints")->fetch_assoc()['c'];
$pending = $conn->query("SELECT COUNT(*) as c FROM complaints WHERE status='Pending'")->fetch_assoc()['c'];
$resolved = $conn->query("SELECT COUNT(*) as c FROM complaints WHERE status='Resolved'")->fetch_assoc()['c'];
$high = $conn->query("SELECT COUNT(*) as c FROM complaints WHERE priority='High' AND status!='Resolved'")->fetch_assoc()['c'];

$recent = $conn->query("SELECT c.*, u.full_name, u.role, u.email, cat.category_name FROM complaints c 
                        LEFT JOIN users u ON c.user_id = u.user_id 
                        LEFT JOIN categories cat ON c.category_id = cat.category_id 
                        ORDER BY c.created_at DESC LIMIT 10");
?>
<?php include '../includes/header.php'; ?>

<!-- Dashboard Header with College Background -->
<div class="dashboard-header admin">
  <h3 class="m-0"><i class="bi bi-speedometer2"></i> Admin Dashboard 
    <span class="badge bg-danger">Admin</span>
  </h3>
  <p class="m-0 opacity-75">Southwestern State College Complaint Portal</p>
</div>

<div class="row g-3">
  <div class="col-md-3">
    <div class="card stat-card p-3">
      <div class="d-flex justify-content-between align-items-center">
        <div><h6 class="text-muted mb-1">Total</h6><h2 class="m-0 text-primary"><?php echo $total; ?></h2></div>
        <i class="bi bi-files fs-1 text-primary opacity-25"></i>
      </div>
    </div>
  </div>
  <div class="col-md-3">
    <div class="card stat-card warning p-3">
      <div class="d-flex justify-content-between align-items-center">
        <div><h6 class="text-muted mb-1">Pending</h6><h2 class="m-0 text-warning"><?php echo $pending; ?></h2></div>
        <i class="bi bi-hourglass-split fs-1 text-warning opacity-25"></i>
      </div>
    </div>
  </div>
  <div class="col-md-3">
    <div class="card stat-card danger p-3">
      <div class="d-flex justify-content-between align-items-center">
        <div><h6 class="text-muted mb-1">High Priority</h6><h2 class="m-0 text-danger"><?php echo $high; ?></h2></div>
        <i class="bi bi-exclamation-triangle fs-1 text-danger opacity-25"></i>
      </div>
    </div>
  </div>
  <div class="col-md-3">
    <div class="card stat-card success p-3">
      <div class="d-flex justify-content-between align-items-center">
        <div><h6 class="text-muted mb-1">Resolved</h6><h2 class="m-0 text-success"><?php echo $resolved; ?></h2></div>
        <i class="bi bi-check-circle fs-1 text-success opacity-25"></i>
      </div>
    </div>
  </div>
</div>

<div class="mt-4">
  <a href="complaints.php" class="btn btn-dark"><i class="bi bi-list"></i> Manage All Complaints</a>
  <a href="mail_test.php" class="btn btn-outline-primary"><i class="bi bi-envelope"></i> Email Settings</a>
</div>

<h5 class="mt-4">Recent Complaints</h5>
<table class="table table-bordered table-hover bg-white">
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
    <?php while($row = $recent->fetch_assoc()): ?>
    <tr>
      <td><?php echo $row['tracking_id']; ?></td>
      <td><?php echo e($row['title']); ?></td>
      <td>
        <?php 
        if($row['is_anonymous']) {
            echo '<span class="badge bg-dark">Anonymous</span>';
        } else {
            echo e($row['full_name']) . ' <span class="badge bg-secondary">' . ucfirst(e($row['role'])) . '</span>';
        }
        ?>
      </td>
      <td><?php echo e($row['category_name']); ?></td>
      <td><?php echo getPriorityBadge($row['priority']); ?></td>
      <td><?php echo getStatusBadge($row['status']); ?></td>
      <td><?php echo date('d M Y', strtotime($row['created_at'])); ?></td>
      <td><a href="view_complaint.php?id=<?php echo $row['complaint_id']; ?>" class="btn btn-sm btn-info"><i class="bi bi-eye"></i> View</a></td>
    </tr>
    <?php endwhile; ?>
  </tbody>
</table>

<?php include '../includes/footer.php'; ?>