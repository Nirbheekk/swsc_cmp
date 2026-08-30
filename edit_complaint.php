<?php
include 'includes/db.php';

// Must be logged in
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

$uid = $_SESSION['user_id'];
$role = $_SESSION['role'];
$id = (int)$_GET['id'];

// Get the complaint
$sql = "SELECT c.*, cat.category_name FROM complaints c 
        LEFT JOIN categories cat ON c.category_id = cat.category_id 
        WHERE c.complaint_id=$id AND c.user_id=$uid";
$result = $conn->query($sql);

if ($result->num_rows != 1) {
    $_SESSION['error'] = "Complaint not found or you don't have permission!";
    redirectBack($role);
}

$comp = $result->fetch_assoc();

// Only allow edit if status is Pending
if ($comp['status'] != 'Pending') {
    $_SESSION['error'] = "You can only edit complaints with 'Pending' status!";
    redirectBack($role);
}

// Handle update
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    csrfCheck();
    $cat = (int)$_POST['category_id'];
    $title = trim($_POST['title']);
    $desc = trim($_POST['description']);
    $priority = $_POST['priority'];
    $anonymous = isset($_POST['is_anonymous']) ? 1 : 0;
    if (!in_array($priority, ['Low', 'Medium', 'High'])) $priority = 'Medium';

    // Handle new image upload (keep old image by default)
    $imagePath = $comp['image_path'];
    $newImg = saveUploadedImage('image', 'uploads');
    if ($newImg === false) {
        $error = "Invalid file. Upload a JPEG, PNG, GIF or WebP image up to 2MB.";
    } else {
        if ($newImg) {
            // Delete old image
            if ($comp['image_path'] && file_exists($comp['image_path'])) {
                unlink($comp['image_path']);
            }
            $imagePath = $newImg;
        }

        $stmt = $conn->prepare("UPDATE complaints SET category_id = ?, title = ?, description = ?, priority = ?, is_anonymous = ?, image_path = ? WHERE complaint_id = ? AND user_id = ?");
        $stmt->bind_param('isssisii', $cat, $title, $desc, $priority, $anonymous, $imagePath, $id, $uid);

        if ($stmt->execute()) {
            // Notify the submitter about the update (skipped for anonymous complaints)
            if (!$anonymous) {
                notifyUserComplaintUpdated($_SESSION['email'], $_SESSION['full_name'], $comp['tracking_id'], $title);
            }
            $_SESSION['success'] = "Complaint updated successfully!";
            redirectBack($role);
        } else {
            $error = "Error: " . $conn->error;
        }
    }
}

$cats = $conn->query("SELECT * FROM categories");

$pageTitle = "Edit Complaint";
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title><?php echo $pageTitle; ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <link rel="stylesheet" href="css/style.css">
</head>
<body class="bg-light">
<div class="container mt-5">
  <div class="row justify-content-center">
    <div class="col-md-8">
      <div class="card p-4 shadow">
        <h3 class="text-primary"><i class="bi bi-pencil-square"></i> Edit Complaint</h3>
        <p class="text-muted">Tracking ID: <strong><?php echo e($comp['tracking_id']); ?></strong></p>
        
        <?php if(isset($error)): ?><div class="alert alert-danger"><?php echo $error; ?></div><?php endif; ?>
        
        <form method="POST" enctype="multipart/form-data">
          <?php echo csrfField(); ?>
          <div class="mb-3">
            <label>Category</label>
            <select name="category_id" class="form-select" required>
              <?php while($c = $cats->fetch_assoc()): ?>
                <option value="<?php echo $c['category_id']; ?>" <?php echo $comp['category_id']==$c['category_id']?'selected':''; ?>>
                  <?php echo e($c['category_name']); ?>
                </option>
              <?php endwhile; ?>
            </select>
          </div>
          <div class="mb-3">
            <label>Title</label>
            <input type="text" name="title" class="form-control" value="<?php echo e($comp['title']); ?>" required>
          </div>
          <div class="mb-3">
            <label>Description</label>
            <textarea name="description" class="form-control" rows="4" required><?php echo e($comp['description']); ?></textarea>
          </div>
          <div class="mb-3">
            <label>Priority</label>
            <select name="priority" class="form-select">
              <option value="Low" <?php echo $comp['priority']=='Low'?'selected':''; ?>>Low</option>
              <option value="Medium" <?php echo $comp['priority']=='Medium'?'selected':''; ?>>Medium</option>
              <option value="High" <?php echo $comp['priority']=='High'?'selected':''; ?>>High</option>
            </select>
          </div>
          <div class="mb-3">
            <label>Current Image</label><br>
            <?php if($comp['image_path']): ?>
              <img src="<?php echo e($comp['image_path']); ?>" class="complaint-img mb-2"><br>
            <?php else: ?>
              <p class="text-muted">No image uploaded</p>
            <?php endif; ?>
            <label>Upload New Image (Optional)</label>
            <input type="file" name="image" class="form-control" accept="image/*">
          </div>
          <div class="mb-3 form-check">
            <input type="checkbox" name="is_anonymous" class="form-check-input" id="anon" <?php echo $comp['is_anonymous']?'checked':''; ?>>
            <label class="form-check-label" for="anon">Submit Anonymously</label>
          </div>
          <button type="submit" class="btn btn-primary"><i class="bi bi-check-circle"></i> Update Complaint</button>
          <a href="<?php echo $role; ?>/view.php" class="btn btn-secondary">Cancel</a>
        </form>
      </div>
    </div>
  </div>
</div>
</body>
</html>

<?php
function redirectBack($role) {
    if ($role == 'student') header("Location: student/view.php");
    elseif ($role == 'teacher') header("Location: teacher/view.php");
    else header("Location: index.php");
    exit();
}
?>