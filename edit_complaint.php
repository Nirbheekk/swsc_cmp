<?php
require_once __DIR__ . '/includes/db.php';

function redirectOwnerBack(string $role): void {
    if ($role === 'student') {
        safeRedirect('student/view.php');
    } elseif ($role === 'teacher') {
        safeRedirect('teacher/view.php');
    } else {
        safeRedirect('index.php');
    }
}

if (!isset($_SESSION['user_id']) || !isset($_SESSION['role']) || !in_array($_SESSION['role'], ['student', 'teacher'], true)) {
    if (!isset($_SESSION['user_id'])) {
        safeRedirect('login.php');
    }
    if (!empty($_SESSION['must_change_password'])) {
        safeRedirect('change_password.php');
    }
    safeRedirect(dashboardPathForRole((string)$_SESSION['role']));
}

$uid = (int)$_SESSION['user_id'];
$role = (string)$_SESSION['role'];
$id = (int)($_GET['id'] ?? 0);

if ($id <= 0) {
    $_SESSION['error'] = 'Invalid complaint ID.';
    redirectOwnerBack($role);
}

$stmt = $conn->prepare(
    'SELECT c.*, cat.category_name
     FROM complaints c
     LEFT JOIN categories cat ON c.category_id = cat.category_id
     WHERE c.complaint_id = ? AND c.user_id = ?
     LIMIT 1'
);
$stmt->bind_param('ii', $id, $uid);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows !== 1) {
    $_SESSION['error'] = "Complaint not found or you don't have permission to edit it.";
    redirectOwnerBack($role);
}

$comp = $result->fetch_assoc();

if ($comp['status'] !== 'Pending') {
    $_SESSION['error'] = "You can only edit complaints with 'Pending' status.";
    redirectOwnerBack($role);
}

$error = null;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrfCheck();
    $cat = (int)($_POST['category_id'] ?? 0);
    $title = trim((string)($_POST['title'] ?? ''));
    $desc = trim((string)($_POST['description'] ?? ''));
    $priority = (string)($_POST['priority'] ?? 'Medium');
    $anonymous = isset($_POST['is_anonymous']) ? 1 : 0;

    if (!in_array($priority, ['Low', 'Medium', 'High'], true)) {
        $priority = 'Medium';
    }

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
            $oldImagePath = $comp['image_path'] ?? null;
            $newUploadedPath = ($upload['status'] === 'ok') ? $upload['path'] : null;
            $finalImagePath = $newUploadedPath ?? normalizeUploadPath($oldImagePath);

            try {
                $upd = $conn->prepare(
                    "UPDATE complaints
                     SET category_id = ?, title = ?, description = ?, priority = ?, is_anonymous = ?, image_path = ?
                     WHERE complaint_id = ? AND user_id = ? AND status = 'Pending'"
                );
                $upd->bind_param('isssisii', $cat, $title, $desc, $priority, $anonymous, $finalImagePath, $id, $uid);
                $upd->execute();

                // Verify the record is still Pending (guards against concurrent admin status change)
                $verifyStmt = $conn->prepare('SELECT status FROM complaints WHERE complaint_id = ? AND user_id = ? LIMIT 1');
                $verifyStmt->bind_param('ii', $id, $uid);
                $verifyStmt->execute();
                $verifyRow = $verifyStmt->get_result()->fetch_assoc();
                if (!$verifyRow || $verifyRow['status'] !== 'Pending') {
                    if ($newUploadedPath !== null) {
                        deleteStoredUpload($newUploadedPath);
                    }
                    $_SESSION['error'] = "Complaint can no longer be edited because its status changed.";
                    redirectOwnerBack($role);
                }

                // Only remove the old file after the database update has committed successfully
                if ($newUploadedPath !== null && !empty($oldImagePath) && normalizeUploadPath($oldImagePath) !== $newUploadedPath) {
                    deleteStoredUpload($oldImagePath);
                }

                if (!$anonymous && !empty($_SESSION['email'])) {
                    notifyUserComplaintUpdated((string)$_SESSION['email'], (string)$_SESSION['full_name'], (string)$comp['tracking_id'], $title);
                }

                $_SESSION['success'] = 'Complaint updated successfully!';
                redirectOwnerBack($role);
            } catch (\Throwable $e) {
                if ($newUploadedPath !== null) {
                    deleteStoredUpload($newUploadedPath);
                }
                logAppError('EDIT_COMPLAINT', $e->getMessage());
                $error = 'Unable to update complaint right now. Please try again.';
            }
        }
    }

    // Preserve user input on error
    $comp['category_id'] = $cat;
    $comp['title'] = $title;
    $comp['description'] = $desc;
    $comp['priority'] = $priority;
    $comp['is_anonymous'] = $anonymous;
}

$cats = $conn->query('SELECT category_id, category_name FROM categories ORDER BY category_name ASC');
$hasCurrentImg = !empty($comp['image_path']) && resolveStoredAttachmentPath((string)$comp['image_path']) !== null;
$currentImgUrl = $hasCurrentImg ? attachmentEndpointUrl((int)$comp['complaint_id'], '') : null;
$assetPrefix = '';
$pageTitle = 'Edit Complaint';
include __DIR__ . '/includes/header.php';
?>

<div class="row justify-content-center">
  <div class="col-12 col-lg-8">
    <div class="card p-4 shadow-sm">
      <h3 class="text-primary"><i class="bi bi-pencil-square"></i> Edit Complaint</h3>
      <p class="text-muted">Tracking ID: <strong><?php echo e($comp['tracking_id']); ?></strong></p>

      <?php if ($error !== null): ?>
        <div class="alert alert-danger" role="alert" data-testid="edit-error"><?php echo e($error); ?></div>
      <?php endif; ?>

      <form method="POST" enctype="multipart/form-data">
        <?php echo csrfField(); ?>
        <div class="mb-3">
          <label for="edit-category" class="form-label">Category</label>
          <select id="edit-category" name="category_id" class="form-select" required>
            <?php while ($c = $cats->fetch_assoc()): ?>
              <option value="<?php echo (int)$c['category_id']; ?>" <?php echo ((int)$comp['category_id'] === (int)$c['category_id']) ? 'selected' : ''; ?>>
                <?php echo e($c['category_name']); ?>
              </option>
            <?php endwhile; ?>
          </select>
        </div>
        <div class="mb-3">
          <label for="edit-title" class="form-label">Title</label>
          <input id="edit-title" type="text" name="title" class="form-control" value="<?php echo e($comp['title']); ?>" required maxlength="200">
        </div>
        <div class="mb-3">
          <label for="edit-description" class="form-label">Description</label>
          <textarea id="edit-description" name="description" class="form-control" rows="4" required maxlength="5000"><?php echo e($comp['description']); ?></textarea>
        </div>
        <div class="mb-3">
          <label for="edit-priority" class="form-label">Priority</label>
          <select id="edit-priority" name="priority" class="form-select">
            <option value="Low" <?php echo ($comp['priority'] === 'Low') ? 'selected' : ''; ?>>Low</option>
            <option value="Medium" <?php echo ($comp['priority'] === 'Medium') ? 'selected' : ''; ?>>Medium</option>
            <option value="High" <?php echo ($comp['priority'] === 'High') ? 'selected' : ''; ?>>High</option>
          </select>
        </div>
        <div class="mb-3">
          <label class="form-label d-block">Current Image</label>
          <?php if ($currentImgUrl !== null): ?>
            <img src="<?php echo e($currentImgUrl); ?>" alt="Current complaint attachment" class="complaint-img border mb-2 d-block" data-testid="edit-current-image">
          <?php else: ?>
            <p class="text-muted small">No image uploaded</p>
          <?php endif; ?>
          <label for="edit-image" class="form-label">Upload New Image (Optional, JPEG/PNG/GIF/WebP up to 2 MB)</label>
          <input id="edit-image" type="file" name="image" class="form-control" accept="image/jpeg,image/png,image/gif,image/webp">
        </div>
        <div class="mb-3 form-check">
          <input type="checkbox" name="is_anonymous" class="form-check-input" id="anon" <?php echo ((int)$comp['is_anonymous'] === 1) ? 'checked' : ''; ?>>
          <label class="form-check-label" for="anon">Submit Anonymously</label>
        </div>
        <div class="d-flex flex-wrap gap-2">
          <button type="submit" class="btn btn-primary" data-testid="edit-submit"><i class="bi bi-check-circle"></i> Update Complaint</button>
          <a href="<?php echo e($role); ?>/view.php" class="btn btn-secondary">Cancel</a>
        </div>
      </form>
    </div>
  </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
