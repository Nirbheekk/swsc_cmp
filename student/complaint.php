<?php
include '../includes/db.php';
checkRole('student');
$pageTitle = "Submit Complaint";

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    csrfCheck();
    $cat = (int)($_POST['category_id'] ?? 0);
    $title = trim($_POST['title'] ?? '');
    $desc = trim($_POST['description'] ?? '');
    $priority = $_POST['priority'] ?? 'Medium';
    $anonymous = isset($_POST['is_anonymous']) ? 1 : 0;
    $tracking = generateTrackingId($conn);
    $uid = $_SESSION['user_id'];

    if (!in_array($priority, ['Low', 'Medium', 'High'])) $priority = 'Medium';

    $imgPath = saveUploadedImage('image', '../uploads');
    if ($imgPath === false) {
        $error = "Invalid file. Upload a JPEG, PNG, GIF or WebP image up to 2MB.";
    } else {
        $stmt = $conn->prepare("INSERT INTO complaints (tracking_id, user_id, category_id, title, description, image_path, priority, is_anonymous) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->bind_param('siissssi', $tracking, $uid, $cat, $title, $desc, $imgPath, $priority, $anonymous);

        if ($stmt->execute()) {
            $success = "Complaint submitted! Your Tracking ID is: <strong>" . e($tracking) . "</strong>";

            // Notify the submitter (unless anonymous) with confirmation
            $mailOk = true;
            if (!$anonymous) {
                $catName = '';
                $catRes = $conn->query("SELECT category_name FROM categories WHERE category_id=$cat");
                if ($catRes && $catRes->num_rows) $catName = $catRes->fetch_assoc()['category_name'];
                $mailOk = notifyUserNewComplaint($_SESSION['email'], $_SESSION['full_name'], $tracking, $title, $priority, $catName);
            }

            if (!notifyAdminNewComplaint($tracking, $title, $priority)) {
                $mailOk = false;
            }
            if (!$mailOk) {
                $mailNote = "Your complaint was saved, but the notification email could not be sent. Check the mail settings in <code>includes/mail_config.php</code>.";
            }
        } else {
            $error = "Error: " . $conn->error;
        }
    }
}

$cats = $conn->query("SELECT * FROM categories");
?>
<?php include '../includes/header.php'; ?>

<h3><i class="bi bi-plus-circle"></i> Submit New Complaint</h3>

<?php if(isset($success)): ?><div class="alert alert-success"><?php echo $success; ?></div><?php endif; ?>
<?php if(isset($mailNote)): ?><div class="alert alert-warning"><i class="bi bi-envelope-exclamation"></i> <?php echo $mailNote; ?></div><?php endif; ?>
<?php if(isset($error)): ?><div class="alert alert-danger"><?php echo $error; ?></div><?php endif; ?>

<div class="card p-4 mt-3">
  <form method="POST" enctype="multipart/form-data">
    <?php echo csrfField(); ?>
    <div class="mb-3">
      <label>Category</label>
      <select name="category_id" class="form-select" required>
        <?php while($c = $cats->fetch_assoc()): ?>
          <option value="<?php echo $c['category_id']; ?>"><?php echo e($c['category_name']); ?></option>
        <?php endwhile; ?>
      </select>
    </div>
    <div class="mb-3">
      <label>Title</label>
      <input type="text" name="title" class="form-control" required placeholder="e.g. Projector not working in Room 301">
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
      <label>Upload Image (Optional)</label>
      <input type="file" name="image" class="form-control" accept="image/*">
    </div>
    <div class="mb-3 form-check">
      <input type="checkbox" name="is_anonymous" class="form-check-input" id="anon">
      <label class="form-check-label" for="anon">Submit Anonymously <small class="text-muted">(no confirmation email will be sent)</small></label>
    </div>
    <button type="submit" class="btn btn-primary">Submit Complaint</button>
    <a href="dashboard.php" class="btn btn-secondary">Cancel</a>
  </form>
</div>

<?php include '../includes/footer.php'; ?>