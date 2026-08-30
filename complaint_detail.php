<?php
include 'includes/db.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

$uid = $_SESSION['user_id'];
$role = $_SESSION['role'];
$id = (int)($_GET['id'] ?? 0);

$stmt = $conn->prepare("SELECT c.*, cat.category_name, u.full_name FROM complaints c
                        LEFT JOIN categories cat ON c.category_id = cat.category_id
                        LEFT JOIN users u ON c.user_id = u.user_id
                        WHERE c.complaint_id = ? AND c.user_id = ?");
$stmt->bind_param('ii', $id, $uid);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows != 1) {
    $_SESSION['error'] = "Complaint not found or you don't have permission!";
    header("Location: " . ($role == 'student' ? "student/view.php" : "teacher/view.php"));
    exit();
}

$comp = $result->fetch_assoc();
$pageTitle = "Complaint " . $comp['tracking_id'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e($pageTitle); ?> - SWSC Complaint Portal</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <link rel="stylesheet" href="css/style.css">
</head>
<body class="bg-light">
<nav class="navbar navbar-expand-lg navbar-dark bg-primary">
  <div class="container">
    <a class="navbar-brand" href="<?php echo $_SESSION['role']; ?>/dashboard.php">
      <i class="bi bi-shield-check"></i> SWSC Complaint Portal
    </a>
    <div class="navbar-nav ms-auto">
      <a class="nav-link" href="<?php echo $_SESSION['role']; ?>/view.php"><i class="bi bi-list"></i> My Complaints</a>
      <a class="nav-link" href="logout.php">Logout (<?php echo e($_SESSION['full_name']); ?>)</a>
    </div>
  </div>
</nav>

<div class="container py-4">
  <h3><i class="bi bi-eye"></i> Complaint Details</h3>
  <a href="<?php echo $role; ?>/view.php" class="btn btn-secondary btn-sm mb-3"><i class="bi bi-arrow-left"></i> Back</a>

  <div class="card p-4">
    <div class="d-flex justify-content-between align-items-start">
      <h5 class="mb-1"><?php echo e($comp['title']); ?></h5>
      <?php echo getStatusBadge($comp['status']); ?>
    </div>
    <p class="text-muted small mb-0">Tracking ID: <strong><?php echo e($comp['tracking_id']); ?></strong></p>

    <hr>
    <div class="row">
      <div class="col-md-8">
        <p><strong>Category:</strong> <?php echo e($comp['category_name']); ?></p>
        <p><strong>Priority:</strong> <?php echo getPriorityBadge($comp['priority']); ?></p>
        <p><strong>Submitted:</strong> <?php echo date('d M Y h:i A', strtotime($comp['created_at'])); ?></p>
        <?php if($comp['resolved_at']): ?>
          <p><strong>Resolved:</strong> <?php echo date('d M Y h:i A', strtotime($comp['resolved_at'])); ?></p>
        <?php endif; ?>
        <hr>
        <p><strong>Description:</strong></p>
        <p><?php echo nl2br(e($comp['description'])); ?></p>
      </div>
      <div class="col-md-4">
        <?php if($comp['image_path']): ?>
          <p><strong>Attached Image:</strong></p>
          <img src="<?php echo e($comp['image_path']); ?>" class="img-fluid rounded border">
        <?php endif; ?>
      </div>
    </div>

    <?php if($comp['resolution_remarks']): ?>
      <hr>
      <p><strong>Admin Remarks:</strong></p>
      <div class="alert alert-light border">
        <?php echo nl2br(e($comp['resolution_remarks'])); ?>
      </div>
    <?php endif; ?>

    <p class="text-muted small mt-3 mb-0">
      <i class="bi bi-info-circle"></i> Keep this Tracking ID to check status anytime at
      <a href="track.php?tracking_id=<?php echo e($comp['tracking_id']); ?>">track.php</a>.
    </p>
  </div>
</div>

<footer class="bg-light text-center py-3 mt-5 border-top">
  <small class="text-muted">&copy; <?php echo date('Y'); ?> Southwestern State College, Kathmandu. All rights reserved.</small>
</footer>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>