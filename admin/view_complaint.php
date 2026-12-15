<?php
require_once __DIR__ . '/../includes/db.php';
checkRole('admin');
$pageTitle = 'View Complaint';

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) {
    safeRedirect('complaints.php');
}

$fetchComplaint = function (mysqli $conn, int $complaintId): ?array {
    $stmt = $conn->prepare(
        'SELECT c.*, u.full_name, u.email, u.phone, u.role, cat.category_name
         FROM complaints c
         LEFT JOIN users u ON c.user_id = u.user_id
         LEFT JOIN categories cat ON c.category_id = cat.category_id
         WHERE c.complaint_id = ?
         LIMIT 1'
    );
    $stmt->bind_param('i', $complaintId);
    $stmt->execute();
    $res = $stmt->get_result();
    return $res->num_rows === 1 ? $res->fetch_assoc() : null;
};

$comp = $fetchComplaint($conn, $id);
if ($comp === null) {
    safeRedirect('complaints.php');
}

$success = null;
$mailWarn = null;
$error = null;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrfCheck();
    $status = (string)($_POST['status'] ?? '');
    $internalRemarks = trim((string)($_POST['resolution_remarks'] ?? ''));
    $publicMessage = trim((string)($_POST['public_resolution_message'] ?? ''));
    $validStatuses = ['Pending', 'Under Review', 'In Progress', 'Resolved', 'Rejected'];

    if (!in_array($status, $validStatuses, true)) {
        $error = 'Invalid status selected.';
    } elseif (mb_strlen($internalRemarks) > 5000) {
        $error = 'Internal administrator remarks must be 5000 characters or fewer.';
    } elseif (mb_strlen($publicMessage) > 2000) {
        $error = 'Public resolution message must be 2000 characters or fewer.';
    } else {
        $oldStatus = (string)$comp['status'];
        $adminId = (int)$_SESSION['user_id'];
        $publicMessageDb = ($publicMessage !== '') ? $publicMessage : null;

        $conn->begin_transaction();
        try {
            if ($status === 'Resolved') {
                $update = $conn->prepare(
                    'UPDATE complaints SET status = ?, resolution_remarks = ?, public_resolution_message = ?, resolved_at = NOW() WHERE complaint_id = ?'
                );
            } else {
                // Explicitly clear resolved_at when transitioning away from Resolved (history preserves prior resolution)
                $update = $conn->prepare(
                    'UPDATE complaints SET status = ?, resolution_remarks = ?, public_resolution_message = ?, resolved_at = NULL WHERE complaint_id = ?'
                );
            }
            $update->bind_param('sssi', $status, $internalRemarks, $publicMessageDb, $id);
            $update->execute();

            $hist = $conn->prepare(
                'INSERT INTO complaint_status_history (complaint_id, old_status, new_status, changed_by, remarks, public_message) VALUES (?, ?, ?, ?, ?, ?)'
            );
            $hist->bind_param('ississ', $id, $oldStatus, $status, $adminId, $internalRemarks, $publicMessageDb);
            $hist->execute();

            $conn->commit();

            // Reload fresh state after update
            $comp = $fetchComplaint($conn, $id) ?? $comp;

            // Email submitter ONLY the explicit public resolution message (never internal staff remarks)
            $mailOk = true;
            if ((int)$comp['is_anonymous'] !== 1 && !empty($comp['email'])) {
                $mailOk = notifyUserStatusChange(
                    (string)$comp['email'],
                    (string)($comp['full_name'] ?? 'User'),
                    (string)$comp['tracking_id'],
                    (string)$comp['title'],
                    $status,
                    $publicMessage
                );
            }

            $success = 'Complaint updated successfully!';
            if (!$mailOk) {
                $mailWarn = 'Status updated, but the email notification could not be sent to ' . (string)$comp['email'] . '. Check logs/mail_errors.log or open Email Settings.';
            }
        } catch (\Throwable $e) {
            $conn->rollback();
            logAppError('ADMIN_UPDATE_STATUS', $e->getMessage());
            $error = 'Unable to update complaint status right now. Please try again.';
        }
    }
}

$histStmt = $conn->prepare(
    'SELECT h.old_status, h.new_status, h.remarks, h.public_message, h.changed_at, u.full_name AS actor_name
     FROM complaint_status_history h
     LEFT JOIN users u ON h.changed_by = u.user_id
     WHERE h.complaint_id = ?
     ORDER BY h.changed_at DESC, h.history_id DESC'
);
$histStmt->bind_param('i', $id);
$histStmt->execute();
$historyRows = $histStmt->get_result()->fetch_all(MYSQLI_ASSOC);

$hasImage = !empty($comp['image_path']) && resolveStoredAttachmentPath((string)$comp['image_path']) !== null;
$imgUrl = $hasImage ? attachmentEndpointUrl((int)$comp['complaint_id'], '../') : null;

include __DIR__ . '/../includes/header.php';
?>

<h3><i class="bi bi-eye"></i> Complaint Details</h3>

<?php if ($success !== null): ?><div class="alert alert-success" role="alert" data-testid="admin-update-success"><?php echo e($success); ?></div><?php endif; ?>
<?php if ($error !== null): ?><div class="alert alert-danger" role="alert" data-testid="admin-update-error"><?php echo e($error); ?></div><?php endif; ?>
<?php if ($mailWarn !== null): ?>
  <div class="alert alert-warning" role="alert" data-testid="admin-mail-warning">
    <i class="bi bi-envelope-exclamation"></i> <?php echo e($mailWarn); ?> <a href="mail_test.php" class="alert-link">Email Settings</a>
  </div>
<?php endif; ?>
<?php if ((int)$comp['is_anonymous'] === 1): ?>
  <div class="alert alert-info" role="alert"><i class="bi bi-incognito"></i> This complaint was submitted <strong>anonymously</strong>, so no status email is sent to the submitter.</div>
<?php endif; ?>

<div class="card p-4">
  <div class="row g-4">
    <div class="col-md-8">
      <h5><?php echo e($comp['title']); ?></h5>
      <p><strong>Reference ID:</strong> <span data-testid="admin-tracking-id"><?php echo e($comp['tracking_id']); ?></span></p>
      <p><strong>Category:</strong> <?php echo e($comp['category_name'] ?? 'Uncategorized'); ?></p>
      <p><strong>Priority:</strong> <?php echo getPriorityBadge((string)$comp['priority']); ?></p>
      <p><strong>Status:</strong> <span data-testid="admin-current-status"><?php echo getStatusBadge((string)$comp['status']); ?></span></p>
      <p><strong>Submitted By:</strong>
        <?php if ((int)$comp['is_anonymous'] === 1): ?>
          <span class="badge bg-dark">Anonymous User</span>
        <?php else: ?>
          <?php echo e($comp['full_name'] ?? 'Former / Unknown User'); ?> <span class="badge bg-secondary"><?php echo e(ucfirst((string)($comp['role'] ?? 'N/A'))); ?></span><br>
          <small>Email: <?php echo e($comp['email'] ?? ''); ?> | Phone: <?php echo e($comp['phone'] ?? ''); ?></small>
        <?php endif; ?>
      </p>
      <p><strong>Submitted:</strong> <?php echo e(date('d M Y, h:i A', strtotime((string)$comp['created_at']))); ?></p>
      <?php if (!empty($comp['updated_at'])): ?>
        <p><strong>Last Updated:</strong> <?php echo e(date('d M Y, h:i A', strtotime((string)$comp['updated_at']))); ?></p>
      <?php endif; ?>
      <p><strong>Resolved At:</strong>
        <span data-testid="admin-resolved-at">
          <?php echo !empty($comp['resolved_at']) ? e(date('d M Y, h:i A', strtotime((string)$comp['resolved_at']))) : '<span class="text-muted">Not resolved</span>'; ?>
        </span>
      </p>
      <hr>
      <p class="mb-1"><strong>Description:</strong></p>
      <p><?php echo nl2br(e($comp['description'])); ?></p>

      <?php if (!empty($comp['resolution_remarks'])): ?>
        <hr>
        <p class="mb-1"><strong>Internal Admin Remarks</strong> <span class="badge bg-secondary">Staff Only</span></p>
        <p data-testid="admin-remarks-display"><?php echo nl2br(e($comp['resolution_remarks'])); ?></p>
      <?php endif; ?>

      <?php if (!empty($comp['public_resolution_message'])): ?>
        <hr>
        <p class="mb-1"><strong>Public Resolution Message</strong> <span class="badge bg-info text-dark">Visible on Tracking &amp; to Submitter</span></p>
        <p data-testid="admin-public-message-display"><?php echo nl2br(e($comp['public_resolution_message'])); ?></p>
      <?php endif; ?>
    </div>
    <div class="col-md-4">
      <?php if ($imgUrl !== null): ?>
        <p class="mb-2"><strong>Attached Image:</strong></p>
        <img src="<?php echo e($imgUrl); ?>" alt="Complaint evidence attachment" class="img-fluid rounded border complaint-img" data-testid="admin-detail-image">
      <?php endif; ?>
    </div>
  </div>

  <hr>
  <h5>Update Status</h5>
  <form method="POST">
    <?php echo csrfField(); ?>
    <div class="row g-3">
      <div class="col-12 col-md-4">
        <label for="admin-status-select" class="form-label">Status</label>
        <select id="admin-status-select" name="status" class="form-select" data-testid="status-select">
          <?php foreach (['Pending', 'Under Review', 'In Progress', 'Resolved', 'Rejected'] as $st): ?>
            <option value="<?php echo e($st); ?>" <?php echo ($comp['status'] === $st) ? 'selected' : ''; ?>><?php echo e($st); ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-12 col-md-8">
        <label for="admin-remarks-input" class="form-label">Internal Admin Remarks <span class="badge bg-secondary">Private / Staff Only</span></label>
        <textarea id="admin-remarks-input" name="resolution_remarks" class="form-control" rows="2" maxlength="5000" data-testid="remarks-input"><?php echo e($comp['resolution_remarks'] ?? ''); ?></textarea>
        <small class="text-muted">Stored for internal college staff review only. Never displayed on the public tracking page or submitter view.</small>
      </div>
      <div class="col-12">
        <label for="admin-public-message-input" class="form-label">Public Resolution Message <span class="badge bg-info text-dark">Optional — Public &amp; Submitter Visible</span></label>
        <textarea id="admin-public-message-input" name="public_resolution_message" class="form-control" rows="2" maxlength="2000" placeholder="Optional non-sensitive update safe to share publicly and via email..." data-testid="public-message-input"><?php echo e($comp['public_resolution_message'] ?? ''); ?></textarea>
        <small class="text-muted">Leave blank if you do not want a message displayed on public tracking. Do not enter personal names, phone numbers, or sensitive internal notes here.</small>
      </div>
    </div>
    <div class="mt-3 d-flex flex-wrap gap-2">
      <button type="submit" class="btn btn-primary" data-testid="status-submit"><i class="bi bi-check-circle"></i> Update Complaint</button>
      <a href="complaints.php" class="btn btn-secondary">Back</a>
    </div>
  </form>

  <?php if (count($historyRows) > 0): ?>
    <hr>
    <h6><i class="bi bi-clock-history"></i> Status History</h6>
    <ul class="list-group list-group-flush" data-testid="status-history">
      <?php foreach ($historyRows as $h): ?>
        <li class="list-group-item px-0">
          <div class="d-flex flex-wrap justify-content-between align-items-center gap-1">
            <div>
              <?php if (!empty($h['old_status'])): ?>
                <?php echo getStatusBadge((string)$h['old_status']); ?> &rarr;
              <?php endif; ?>
              <?php echo getStatusBadge((string)$h['new_status']); ?>
              <?php if (!empty($h['actor_name'])): ?>
                <small class="text-muted ms-1">by <?php echo e($h['actor_name']); ?></small>
              <?php endif; ?>
            </div>
            <small class="text-muted"><?php echo e(date('d M Y, h:i A', strtotime((string)$h['changed_at']))); ?></small>
          </div>
          <?php if (!empty($h['remarks'])): ?>
            <div class="small text-muted mt-1"><strong>Internal:</strong> <?php echo e($h['remarks']); ?></div>
          <?php endif; ?>
          <?php if (!empty($h['public_message'])): ?>
            <div class="small text-primary mt-1"><strong>Public:</strong> <?php echo e($h['public_message']); ?></div>
          <?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
