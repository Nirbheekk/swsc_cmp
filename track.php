<?php
include 'includes/db.php';
$pageTitle = "Track Complaint";

$complaint = null;

// Accept both POST (form) and GET (?tracking_id=) for shareable links
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    csrfCheck();
    $tid = trim($_POST['tracking_id'] ?? '');
} else {
    $tid = trim($_GET['tracking_id'] ?? '');
}

if ($tid !== '') {
    $sql = "SELECT c.*, cat.category_name, u.full_name 
            FROM complaints c 
            LEFT JOIN categories cat ON c.category_id = cat.category_id
            LEFT JOIN users u ON c.user_id = u.user_id
            WHERE c.tracking_id = ?";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('s', $tid);
    $stmt->execute();
    $result = $stmt->get_result();
    $complaint = $result->fetch_assoc();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title><?php echo $pageTitle; ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="css/style.css">
</head>
<body class="auth-bg">
<div class="container">
  <div class="row justify-content-center">
    <div class="col-md-6">
      <div class="card p-4 shadow">
        <h3 class="text-center text-primary"><i class="bi bi-search"></i> Track Your Complaint</h3>
        <form method="POST" class="mt-3">
          <?php echo csrfField(); ?>
          <div class="input-group mb-3">
            <input type="text" name="tracking_id" class="form-control" placeholder="Enter Tracking ID (e.g. CMP-001)" value="<?php echo e($tid ?? ''); ?>" required>
            <button class="btn btn-primary" type="submit">Track</button>
          </div>
        </form>
        
        <?php if($complaint): ?>
          <div class="tracking-box mt-3">
            <h5><?php echo e($complaint['title']); ?></h5>
            <p><strong>Tracking ID:</strong> <?php echo e($complaint['tracking_id']); ?></p>
            <p><strong>Category:</strong> <?php echo e($complaint['category_name']); ?></p>
            <p><strong>Priority:</strong> <?php echo getPriorityBadge($complaint['priority']); ?></p>
            <p><strong>Status:</strong> <?php echo getStatusBadge($complaint['status']); ?></p>
            <p><strong>Submitted:</strong> <?php echo date('d M Y', strtotime($complaint['created_at'])); ?></p>
            <?php if($complaint['resolution_remarks']): ?>
              <p><strong>Remarks:</strong> <?php echo e($complaint['resolution_remarks']); ?></p>
            <?php endif; ?>
            <?php if($complaint['image_path']): ?>
              <img src="<?php echo e($complaint['image_path']); ?>" class="complaint-img img-fluid mt-2">
            <?php endif; ?>
          </div>
        <?php elseif($tid !== ''): ?>
          <div class="alert alert-warning">No complaint found with that Tracking ID.</div>
        <?php endif; ?>
        
        <p class="text-center mt-3"><a href="index.php">Back to Home</a></p>
      </div>
    </div>
  </div>
</div>
</body>
</html>