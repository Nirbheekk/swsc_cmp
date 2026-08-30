<?php
include '../includes/db.php';
checkRole('student');
$pageTitle = "My Complaints";

// Show success/error messages
$success = isset($_SESSION['success']) ? $_SESSION['success'] : null;
$error = isset($_SESSION['error']) ? $_SESSION['error'] : null;
unset($_SESSION['success'], $_SESSION['error']);

$uid = $_SESSION['user_id'];
$result = $conn->query("SELECT c.*, cat.category_name FROM complaints c 
                      LEFT JOIN categories cat ON c.category_id = cat.category_id 
                      WHERE c.user_id=$uid ORDER BY c.created_at DESC");
?>
<?php include '../includes/header.php'; ?>

<h3><i class="bi bi-list-check"></i> My Complaints</h3>
<a href="complaint.php" class="btn btn-primary btn-sm mb-3"><i class="bi bi-plus"></i> New Complaint</a>

<?php if($success): ?><div class="alert alert-success"><?php echo $success; ?></div><?php endif; ?>
<?php if($error): ?><div class="alert alert-danger"><?php echo $error; ?></div><?php endif; ?>

<table class="table table-bordered table-hover bg-white">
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
    <?php while($row = $result->fetch_assoc()): ?>
    <tr>
      <td><strong><?php echo $row['tracking_id']; ?></strong></td>
      <td><?php echo e($row['title']); ?></td>
      <td><?php echo e($row['category_name']); ?></td>
      <td><?php echo getPriorityBadge($row['priority']); ?></td>
      <td><?php echo getStatusBadge($row['status']); ?></td>
      <td><?php echo date('d M Y', strtotime($row['created_at'])); ?></td>
      <td><?php echo $row['is_anonymous'] ? '<span class="badge bg-dark">Yes</span>' : '<span class="badge bg-light text-dark">No</span>'; ?></td>
            <td>
        <a href="../complaint_detail.php?id=<?php echo $row['complaint_id']; ?>" class="btn btn-sm btn-info mb-1"><i class="bi bi-eye"></i> Detail</a>
        <?php if($row['status'] == 'Pending'): ?>
          <a href="../edit_complaint.php?id=<?php echo $row['complaint_id']; ?>" 
             class="btn btn-sm btn-warning mb-1">
            <i class="bi bi-pencil"></i> Edit
          </a>
          <form method="POST" action="../delete_complaint.php" class="d-inline" onsubmit="return confirm('Are you sure you want to delete this complaint?')">
            <?php echo csrfField(); ?>
            <input type="hidden" name="id" value="<?php echo $row['complaint_id']; ?>">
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

<?php include '../includes/footer.php'; ?>