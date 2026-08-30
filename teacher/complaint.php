<?php
include '../includes/db.php';
checkRole('teacher');
$pageTitle = "Teacher Complaint";

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $cat = (int)$_POST['category_id'];
    $title = $conn->real_escape_string($_POST['title']);
    $desc = $conn->real_escape_string($_POST['description']);
    $priority = $conn->real_escape_string($_POST['priority']);
    $anonymous = isset($_POST['is_anonymous']) ? 1 : 0;  // <-- ADDED THIS
    $tracking = generateTrackingId($conn);
    $uid = $_SESSION['user_id'];
    
    $imgPath = 'NULL';
    if (!empty($_FILES['image']['name'])) {
        $target = '../uploads/' . time() . '_' . basename($_FILES['image']['name']);
        if (move_uploaded_file($_FILES['image']['tmp_name'], $target)) {
            $imgPath = "'" . $conn->real_escape_string($target) . "'";
        }
    }
    
    $sql = "INSERT INTO complaints (tracking_id, user_id, category_id, title, description, image_path, priority, is_anonymous) 
            VALUES ('$tracking', $uid, $cat, '$title', '$desc', $imgPath, '$priority', $anonymous)";
    
    if ($conn->query($sql)) {
        $success = "Complaint submitted! Tracking ID: <strong>$tracking</strong>";
        notifyAdminNewComplaint($tracking, $title, $priority);
    } else {
        $error = "Error: " . $conn->error;
    }
}
?>
<?php include '../includes/header.php'; ?>

<h3><i class="bi bi-plus-circle"></i> Submit Complaint (Teacher)</h3>

<?php if(isset($success)): ?><div class="alert alert-success"><?php echo $success; ?></div><?php endif; ?>

<div class="card p-4 mt-3">
  <form method="POST" enctype="multipart/form-data">
    <div class="mb-3">
      <label>Category</label>
      <select name="category_id" class="form-select" required>
        <?php 
        $allCats = $conn->query("SELECT * FROM categories");
        while($c = $allCats->fetch_assoc()): 
        ?>
          <option value="<?php echo $c['category_id']; ?>"><?php echo $c['category_name']; ?></option>
        <?php endwhile; ?>
      </select>
    </div>
    <div class="mb-3">
      <label>Title</label>
      <input type="text" name="title" class="form-control" required>
    </div>
    <div class="mb-3">
      <label>Description</label>
      <textarea name="description" class="form-control" rows="4" required></textarea>
    </div>
    <div class="mb-3">
      <label>Priority</label>
      <select name="priority" class="form-select">
        <option value="Low">Low</option>
        <option value="Medium" selected>Medium</option>
        <option value="High">High</option>
      </select>
    </div>
    <div class="mb-3">
      <label>Upload Image</label>
      <input type="file" name="image" class="form-control" accept="image/*">
    </div>
    <!-- ANONYMOUS CHECKBOX ADDED FOR TEACHER -->
    <div class="mb-3 form-check">
      <input type="checkbox" name="is_anonymous" class="form-check-input" id="anon">
      <label class="form-check-label" for="anon">Submit Anonymously</label>
    </div>
    <button type="submit" class="btn btn-success">Submit</button>
    <a href="dashboard.php" class="btn btn-secondary">Cancel</a>
  </form>
</div>

<?php include '../includes/footer.php'; ?>