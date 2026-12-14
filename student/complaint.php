<?php
require_once __DIR__ . '/../includes/db.php';
checkRole('student');
$pageTitle = 'Submit Complaint';

$error = null;
$createdTrackingId = $_SESSION['flash_tracking_id'] ?? null;
$createdTrackingToken = $_SESSION['flash_tracking_token'] ?? null;
$mailNote = $_SESSION['flash_mail_note'] ?? null;
unset($_SESSION['flash_tracking_id'], $_SESSION['flash_tracking_token'], $_SESSION['flash_mail_note']);
if ($createdTrackingToken !== null) {
    sendNoStoreHeaders();
}

$formValues = [
    'category_id'  => (int)($_POST['category_id'] ?? 0),
    'title'        => trim((string)($_POST['title'] ?? '')),
    'description'  => trim((string)($_POST['description'] ?? '')),
    'priority'     => (string)($_POST['priority'] ?? 'Medium'),
    'is_anonymous' => isset($_POST['is_anonymous']) ? 1 : 0,
];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrfCheck();
    $cat = $formValues['category_id'];
    $title = $formValues['title'];
    $desc = $formValues['description'];
    $priority = in_array($formValues['priority'], ['Low', 'Medium', 'High'], true) ? $formValues['priority'] : 'Medium';
    $anonymous = $formValues['is_anonymous'];
    $uid = (int)$_SESSION['user_id'];

    if (!validateCategoryExists($conn, $cat)) {
        $error = 'Please select a valid category.';
    } elseif ($title === '' || mb_strlen($title) > 200) {
        $error = 'Title is required and must be 200 characters or fewer.';
    } elseif ($desc === '' || mb_strlen($desc) > 5000) {
        $error = 'Description is required and must be 5000 characters or fewer.';
    } else {
        $upload = handleImageUpload('image');
        if ($upload['status'] === 'error') {
            $error = $upload['error'];
        } else {
            $imgPath = $upload['path'];
            try {
                $created = createComplaintRecord($conn, $uid, $cat, $title, $desc, $imgPath, $priority, $anonymous);
                $tracking = $created['tracking_id'];
                $trackingToken = $created['tracking_token'];

                $mailOk = true;
                if (!$anonymous && !empty($_SESSION['email'])) {
                    $catStmt = $conn->prepare('SELECT category_name FROM categories WHERE category_id = ? LIMIT 1');
                    $catStmt->bind_param('i', $cat);
                    $catStmt->execute();
                    $catRow = $catStmt->get_result()->fetch_assoc();
                    $catName = (string)($catRow['category_name'] ?? '');
                    $mailOk = notifyUserNewComplaint((string)$_SESSION['email'], (string)$_SESSION['full_name'], $tracking, $title, $priority, $catName, $trackingToken);
                }

                if (!notifyAdminNewComplaint($tracking, $title, $priority)) {
                    $mailOk = false;
                }

                $_SESSION['flash_tracking_id'] = $tracking;
                $_SESSION['flash_tracking_token'] = $trackingToken;
                if (!$mailOk) {
                    $_SESSION['flash_mail_note'] = 'Your complaint was saved, but the email notification could not be sent right now.';
                }
                safeRedirect('complaint.php');
            } catch (\Throwable $e) {
                if ($imgPath !== null) {
                    deleteStoredUpload($imgPath);
                }
                logAppError('STUDENT_CREATE_COMPLAINT', $e->getMessage());
                $error = 'Unable to submit your complaint right now. Please try again.';
            }
        }
    }
}

$cats = $conn->query('SELECT category_id, category_name FROM categories ORDER BY category_name ASC');
include __DIR__ . '/../includes/header.php';
?>

<h3><i class="bi bi-plus-circle"></i> Submit New Complaint</h3>

<?php if ($createdTrackingId !== null): ?>
  <div class="alert alert-success" role="alert" data-testid="complaint-success">
    <p class="mb-1">Complaint submitted! Reference ID: <strong data-testid="created-tracking-id"><?php echo e($createdTrackingId); ?></strong></p>
    <?php if ($createdTrackingToken !== null): ?>
      <p class="mb-1">
        Private Tracking Token:
        <code id="created-token-code" class="token-code" data-testid="created-tracking-token"><?php echo e($createdTrackingToken); ?></code>
        <button type="button" class="btn btn-sm btn-outline-success ms-2" data-copy-target="#created-token-code">Copy Token</button>
      </p>
      <small class="d-block text-muted">Keep this Private Tracking Token confidential. You need it to check status on the public tracking page (the short Reference ID is for college reference only).</small>
    <?php endif; ?>
  </div>
<?php endif; ?>
<?php if ($mailNote !== null): ?>
  <div class="alert alert-warning" role="alert"><i class="bi bi-envelope-exclamation"></i> <?php echo e($mailNote); ?></div>
<?php endif; ?>
<?php if ($error !== null): ?>
  <div class="alert alert-danger" role="alert" data-testid="complaint-error"><?php echo e($error); ?></div>
<?php endif; ?>

<div class="card p-4 mt-3">
  <form method="POST" enctype="multipart/form-data" novalidate>
    <?php echo csrfField(); ?>
    <div class="mb-3">
      <label for="stu-category" class="form-label">Category</label>
      <select id="stu-category" name="category_id" class="form-select" required>
        <?php while ($c = $cats->fetch_assoc()): ?>
          <option value="<?php echo (int)$c['category_id']; ?>" <?php echo ($formValues['category_id'] === (int)$c['category_id']) ? 'selected' : ''; ?>>
            <?php echo e($c['category_name']); ?>
          </option>
        <?php endwhile; ?>
      </select>
    </div>
    <div class="mb-3">
      <label for="stu-title" class="form-label">Title</label>
      <input id="stu-title" type="text" name="title" class="form-control" required maxlength="200" value="<?php echo e($formValues['title']); ?>" placeholder="e.g. Projector not working in Room 301">
    </div>
    <div class="mb-3">
      <label for="stu-description" class="form-label">Description</label>
      <textarea id="stu-description" name="description" class="form-control" rows="4" required maxlength="5000"><?php echo e($formValues['description']); ?></textarea>
    </div>
    <div class="mb-3">
      <label for="stu-priority" class="form-label">Priority</label>
      <select id="stu-priority" name="priority" class="form-select">
        <option value="Low" <?php echo ($formValues['priority'] === 'Low') ? 'selected' : ''; ?>>Low</option>
        <option value="Medium" <?php echo ($formValues['priority'] === 'Medium') ? 'selected' : ''; ?>>Medium</option>
        <option value="High" <?php echo ($formValues['priority'] === 'High') ? 'selected' : ''; ?>>High</option>
      </select>
    </div>
    <div class="mb-3">
      <label for="stu-image" class="form-label">Upload Image (Optional, JPEG/PNG/GIF/WebP up to 2 MB)</label>
      <input id="stu-image" type="file" name="image" class="form-control" accept="image/jpeg,image/png,image/gif,image/webp">
    </div>
    <div class="mb-3 form-check">
      <input type="checkbox" name="is_anonymous" class="form-check-input" id="anon" <?php echo $formValues['is_anonymous'] ? 'checked' : ''; ?>>
      <label class="form-check-label" for="anon">Submit Anonymously <small class="text-muted">(no confirmation email will be sent)</small></label>
    </div>
    <div class="d-flex flex-wrap gap-2">
      <button type="submit" class="btn btn-primary" data-testid="complaint-submit">Submit Complaint</button>
      <a href="dashboard.php" class="btn btn-secondary">Cancel</a>
    </div>
  </form>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
