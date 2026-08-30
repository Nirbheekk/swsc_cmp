<?php
include '../includes/db.php';
checkRole('admin');
$pageTitle = "View Complaint";

$id = (int)($_GET['id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    csrfCheck();
    $status = $_POST['status'] ?? 'Pending';
    $remarks = trim($_POST['resolution_remarks'] ?? '');
    $validStatuses = ['Pending', 'Under Review', 'In Progress', 'Resolved', 'Rejected'];
    if (!in_array($status, $validStatuses)) $status = 'Pending';

    if ($status == 'Resolved') {
        $update = $conn->prepare("UPDATE complaints SET status = ?, resolution_remarks = ?, resolved_at = NOW() WHERE complaint_id = ?");
        $update->bind_param('ssi', $status, $remarks, $id);
    } else {
        $update = $conn->prepare("UPDATE complaints SET status = ?, resolution_remarks = ? WHERE complaint_id = ?");
        $update->bind_param('ssi', $status, $remarks, $id);
    }
    $update->execute();

    $compSql = "SELECT c.*, u.email, u.full_name FROM complaints c 
                LEFT JOIN users u ON c.user_id = u.user_id 
                WHERE c.complaint_id=$id";
    $compData = $conn->query($compSql)->fetch_assoc();

    $mailOk = true;
    if (!$compData['is_anonymous'] && !empty($compData['email'])) {
        $mailOk = notifyUserStatusChange($compData['email'], $compData['full_name'], $compData['tracking_id'], $compData['title'], $status, $remarks);
    }

    $success = "Complaint updated successfully!";
    if (!$mailOk) {
        $mailWarn = "Status updated, but the email notification could <strong>not</strong> be sent to " . e($compData['email']) . ". Check <code>logs/mail_errors.log</code> or use the <a href='mail_test.php'>Email Settings page</a>.";
    }
}

$sql = "SELECT c.*, u.full_name, u.email, u.phone, u.role, cat.category_name FROM complaints c 
        LEFT JOIN users u ON c.user_id = u.user_id 
        LEFT JOIN categories cat ON c.category_id = cat.category_id 
        WHERE c.complaint_id=$id";
$result = $conn->query($sql);
if ($result->num_rows != 1) {
    header("Location: complaints.php");
    exit();
}
$comp = $result->fetch_assoc();
?>
<?php include '../includes/header.php'; ?>

<h3><i class="bi bi-eye"></i> Complaint Details</h3>

<?php if(isset($success)): ?><div class="alert alert-success"><?php echo $success; ?></div><?php endif; ?>
<?php if(isset($mailWarn)): ?><div class="alert alert-warning"><i class="bi bi-envelope-exclamation"></i> <?php echo $mailWarn; ?></div><?php endif; ?>
<?php if(isset($comp['is_anonymous']) && $comp['is_anonymous']): ?>
  <div class="alert alert-info"><i class="bi bi-incognito"></i> This complaint was submitted <strong>anonymously</strong>, so no status email is sent to the submitter.</div>
<?php endif; ?>

<div class="card p-4">
  <div class="row">
    <div class="col-md-8">
      <h5><?php echo e($comp['title']); ?></h5>
      <p><strong>Tracking ID:</strong> <?php echo e($comp['tracking_id']); ?></p>
      <p><strong>Category:</strong> <?php echo e($comp['category_name']); ?></p>
      <p><strong>Priority:</strong> <?php echo getPriorityBadge($comp['priority']); ?></p>
      <p><strong>Status:</strong> <?php echo getStatusBadge($comp['status']); ?></p>
      <p><strong>Submitted By:</strong> 
        <?php 
        if($comp['is_anonymous']) {
            echo '<span class="badge bg-dark">Anonymous User</span>';
        } else {
            echo e($comp['full_name']) . ' <span class="badge bg-secondary">' . ucfirst(e($comp['role'])) . '</span><br>
            <small>Email: ' . e($comp['email']) . ' | Phone: ' . e($comp['phone']) . '</small>';
        }
        ?>
      </p>
      <p><strong>Date:</strong> <?php echo date('d M Y h:i A', strtotime($comp['created_at'])); ?></p>
      <hr>
      <p><strong>Description:</strong></p>
      <p><?php echo nl2br(e($comp['description'])); ?></p>
      
      <?php if($comp['resolution_remarks']): ?>
        <hr>
        <p><strong>Resolution Remarks:</strong></p>
        <p><?php echo nl2br(e($comp['resolution_remarks'])); ?></p>
      <?php endif; ?>
    </div>
    <div class="col-md-4">
      <?php if($comp['image_path']): ?>
        <p><strong>Attached Image:</strong></p>
        <img src="<?php echo e($comp['image_path']); ?>" class="img-fluid rounded border">
      <?php endif; ?>
    </div>
  </div>
  
  <hr>
  <h5>Update Status</h5>
  <form method="POST">
    <?php echo csrfField(); ?>
    <div class="row">
      <div class="col-md-4">
        <label>Status</label>
        <select name="status" class="form-select">
          <option value="Pending" <?php echo $comp['status']=='Pending'?'selected':''; ?>>Pending</option>
          <option value="Under Review" <?php echo $comp['status']=='Under Review'?'selected':''; ?>>Under Review</option>
          <option value="In Progress" <?php echo $comp['status']=='In Progress'?'selected':''; ?>>In Progress</option>
          <option value="Resolved" <?php echo $comp['status']=='Resolved'?'selected':''; ?>>Resolved</option>
          <option value="Rejected" <?php echo $comp['status']=='Rejected'?'selected':''; ?>>Rejected</option>
        </select>
      </div>
      <div class="col-md-8">
        <label>Resolution Remarks</label>
        <textarea name="resolution_remarks" class="form-control" rows="2"><?php echo e($comp['resolution_remarks']); ?></textarea>
      </div>
    </div>
    <button type="submit" class="btn btn-primary mt-3"><i class="bi bi-check-circle"></i> Update Complaint</button>
    <a href="complaints.php" class="btn btn-secondary mt-3">Back</a>
  </form>
</div>

<?php include '../includes/footer.php'; ?>