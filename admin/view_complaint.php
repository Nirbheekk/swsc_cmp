<?php
include '../includes/db.php';
checkRole('admin');
$pageTitle = "View Complaint";

$id = (int)$_GET['id'];

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $status = $conn->real_escape_string($_POST['status']);
    $remarks = $conn->real_escape_string($_POST['resolution_remarks']);
    $resolved = ($status == 'Resolved') ? ", resolved_at=NOW()" : "";
    
    $sql = "UPDATE complaints SET status='$status', resolution_remarks='$remarks' $resolved WHERE complaint_id=$id";
    $conn->query($sql);
    
    $compSql = "SELECT c.*, u.email, u.full_name FROM complaints c 
                LEFT JOIN users u ON c.user_id = u.user_id 
                WHERE c.complaint_id=$id";
    $compResult = $conn->query($compSql);
    $compData = $compResult->fetch_assoc();
    
    if (!$compData['is_anonymous'] && $compData['email']) {
        notifyUserStatusChange($compData['email'], $compData['tracking_id'], $compData['title'], $status, $remarks);
    }
    
    $success = "Complaint updated successfully!";
}

$sql = "SELECT c.*, u.full_name, u.email, u.phone, u.role, cat.category_name FROM complaints c 
        LEFT JOIN users u ON c.user_id = u.user_id 
        LEFT JOIN categories cat ON c.category_id = cat.category_id 
        WHERE c.complaint_id=$id";
$result = $conn->query($sql);
$comp = $result->fetch_assoc();
?>
<?php include '../includes/header.php'; ?>

<h3><i class="bi bi-eye"></i> Complaint Details</h3>

<?php if(isset($success)): ?><div class="alert alert-success"><?php echo $success; ?></div><?php endif; ?>

<div class="card p-4">
  <div class="row">
    <div class="col-md-8">
      <h5><?php echo $comp['title']; ?></h5>
      <p><strong>Tracking ID:</strong> <?php echo $comp['tracking_id']; ?></p>
      <p><strong>Category:</strong> <?php echo $comp['category_name']; ?></p>
      <p><strong>Priority:</strong> <?php echo getPriorityBadge($comp['priority']); ?></p>
      <p><strong>Status:</strong> <?php echo getStatusBadge($comp['status']); ?></p>
      <p><strong>Submitted By:</strong> 
        <?php 
        if($comp['is_anonymous']) {
            echo '<span class="badge bg-dark">Anonymous User</span>';
        } else {
            echo $comp['full_name'] . ' <span class="badge bg-secondary">' . ucfirst($comp['role']) . '</span><br>
            <small>Email: ' . $comp['email'] . ' | Phone: ' . $comp['phone'] . '</small>';
        }
        ?>
      </p>
      <p><strong>Date:</strong> <?php echo date('d M Y h:i A', strtotime($comp['created_at'])); ?></p>
      <hr>
      <p><strong>Description:</strong></p>
      <p><?php echo nl2br($comp['description']); ?></p>
      
      <?php if($comp['resolution_remarks']): ?>
        <hr>
        <p><strong>Resolution Remarks:</strong></p>
        <p><?php echo nl2br($comp['resolution_remarks']); ?></p>
      <?php endif; ?>
    </div>
    <div class="col-md-4">
      <?php if($comp['image_path']): ?>
        <p><strong>Attached Image:</strong></p>
        <img src="<?php echo $comp['image_path']; ?>" class="img-fluid rounded border">
      <?php endif; ?>
    </div>
  </div>
  
  <hr>
  <h5>Update Status</h5>
  <form method="POST">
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
        <textarea name="resolution_remarks" class="form-control" rows="2"><?php echo $comp['resolution_remarks']; ?></textarea>
      </div>
    </div>
    <button type="submit" class="btn btn-primary mt-3"><i class="bi bi-check-circle"></i> Update Complaint</button>
    <a href="complaints.php" class="btn btn-secondary mt-3">Back</a>
  </form>
</div>

<?php include '../includes/footer.php'; ?>