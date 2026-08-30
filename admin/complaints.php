<?php
include '../includes/db.php';
checkRole('admin');
$pageTitle = "All Complaints";

$where = "1=1";
if (isset($_GET['status']) && $_GET['status']) $where .= " AND c.status='".$conn->real_escape_string($_GET['status'])."'";
if (isset($_GET['priority']) && $_GET['priority']) $where .= " AND c.priority='".$conn->real_escape_string($_GET['priority'])."'";
if (isset($_GET['role']) && $_GET['role']) $where .= " AND u.role='".$conn->real_escape_string($_GET['role'])."'";

$sql = "SELECT c.*, u.full_name, u.role, u.email, cat.category_name FROM complaints c 
        LEFT JOIN users u ON c.user_id = u.user_id 
        LEFT JOIN categories cat ON c.category_id = cat.category_id 
        WHERE $where ORDER BY c.created_at DESC";
$result = $conn->query($sql);
?>
<?php include '../includes/header.php'; ?>

<h3><i class="bi bi-list"></i> All Complaints</h3>

<form method="GET" class="row g-2 mb-3">
  <div class="col-md-3">
    <select name="status" class="form-select">
      <option value="">All Status</option>
      <option value="Pending" <?php echo ($_GET['status']??'')=='Pending'?'selected':''; ?>>Pending</option>
      <option value="Under Review" <?php echo ($_GET['status']??'')=='Under Review'?'selected':''; ?>>Under Review</option>
      <option value="In Progress" <?php echo ($_GET['status']??'')=='In Progress'?'selected':''; ?>>In Progress</option>
      <option value="Resolved" <?php echo ($_GET['status']??'')=='Resolved'?'selected':''; ?>>Resolved</option>
      <option value="Rejected" <?php echo ($_GET['status']??'')=='Rejected'?'selected':''; ?>>Rejected</option>
    </select>
  </div>
  <div class="col-md-3">
    <select name="priority" class="form-select">
      <option value="">All Priority</option>
      <option value="High" <?php echo ($_GET['priority']??'')=='High'?'selected':''; ?>>High</option>
      <option value="Medium" <?php echo ($_GET['priority']??'')=='Medium'?'selected':''; ?>>Medium</option>
      <option value="Low" <?php echo ($_GET['priority']??'')=='Low'?'selected':''; ?>>Low</option>
    </select>
  </div>
  <div class="col-md-3">
    <select name="role" class="form-select">
      <option value="">All Roles</option>
      <option value="student" <?php echo ($_GET['role']??'')=='student'?'selected':''; ?>>Student</option>
      <option value="teacher" <?php echo ($_GET['role']??'')=='teacher'?'selected':''; ?>>Teacher</option>
    </select>
  </div>
  <div class="col-md-3">
    <button type="submit" class="btn btn-primary"><i class="bi bi-funnel"></i> Filter</button>
    <a href="complaints.php" class="btn btn-secondary">Reset</a>
  </div>
</form>

<table class="table table-bordered table-hover bg-white">
  <thead class="table-dark">
    <tr>
      <th>Tracking ID</th>
      <th>Title</th>
      <th>Submitted By</th>
      <th>Category</th>
      <th>Priority</th>
      <th>Status</th>
      <th>Date</th>
      <th>Action</th>
    </tr>
  </thead>
  <tbody>
    <?php while($row = $result->fetch_assoc()): ?>
    <tr>
      <td><?php echo e($row['tracking_id']); ?></td>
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