<?php
include '../includes/db.php';
checkRole('teacher');
$pageTitle = "Teacher Dashboard";

$uid = $_SESSION['user_id'];
$total = $conn->query("SELECT COUNT(*) as c FROM complaints WHERE user_id=$uid")->fetch_assoc()['c'];
$pending = $conn->query("SELECT COUNT(*) as c FROM complaints WHERE user_id=$uid AND status='Pending'")->fetch_assoc()['c'];
$resolved = $conn->query("SELECT COUNT(*) as c FROM complaints WHERE user_id=$uid AND status='Resolved'")->fetch_assoc()['c'];
?>
<?php include '../includes/header.php'; ?>

<!-- Dashboard Header with College Background -->
<div class="dashboard-header teacher">
  <h3 class="m-0"><i class="bi bi-person-workspace"></i> Welcome, <?php echo e($_SESSION['full_name']); ?> 
    <span class="badge bg-light text-success">Teacher</span>
  </h3>
  <p class="m-0 opacity-75">Southwestern State College Complaint Portal</p>
</div>

<div class="row g-3">
  <div class="col-md-4">
    <div class="card stat-card p-3">
      <div class="d-flex justify-content-between align-items-center">
        <div><h6 class="text-muted mb-1">My Complaints</h6><h2 class="m-0 text-primary"><?php echo $total; ?></h2></div>
        <i class="bi bi-file-text fs-1 text-primary opacity-25"></i>
      </div>
    </div>
  </div>
  <div class="col-md-4">
    <div class="card stat-card warning p-3">
      <div class="d-flex justify-content-between align-items-center">
        <div><h6 class="text-muted mb-1">Pending</h6><h2 class="m-0 text-warning"><?php echo $pending; ?></h2></div>
        <i class="bi bi-hourglass-split fs-1 text-warning opacity-25"></i>
      </div>
    </div>
  </div>
  <div class="col-md-4">
    <div class="card stat-card success p-3">
      <div class="d-flex justify-content-between align-items-center">
        <div><h6 class="text-muted mb-1">Resolved</h6><h2 class="m-0 text-success"><?php echo $resolved; ?></h2></div>
        <i class="bi bi-check-circle fs-1 text-success opacity-25"></i>
      </div>
    </div>
  </div>
</div>

<div class="mt-4">
  <a href="complaint.php" class="btn btn-success"><i class="bi bi-plus-circle"></i> Submit Complaint</a>
  <a href="view.php" class="btn btn-outline-success"><i class="bi bi-list"></i> View My Complaints</a>
</div>

<?php include '../includes/footer.php'; ?>