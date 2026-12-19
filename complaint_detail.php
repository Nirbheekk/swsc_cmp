<?php
require_once __DIR__ . '/includes/db.php';
sendNoStoreHeaders();

if (!isset($_SESSION['user_id']) || !isset($_SESSION['role']) || !isValidRole((string)$_SESSION['role'])) {
    safeRedirect('login.php');
}
if (!empty($_SESSION['must_change_password'])) {
    safeRedirect('change_password.php');
}

$uid = (int)$_SESSION['user_id'];
$role = (string)$_SESSION['role'];
$id = (int)($_GET['id'] ?? 0);

if ($role === 'admin') {
    safeRedirect($id > 0 ? 'admin/view_complaint.php?id=' . $id : 'admin/complaints.php');
}

// Deliberately excludes internal resolution_remarks (staff-only)
$stmt = $conn->prepare(
    'SELECT c.complaint_id, c.tracking_id, c.tracking_token, c.user_id, c.category_id,
            c.title, c.description, c.image_path, c.priority, c.is_anonymous,
            c.status, c.public_resolution_message, c.created_at, c.updated_at, c.resolved_at,
            cat.category_name
     FROM complaints c
     LEFT JOIN categories cat ON c.category_id = cat.category_id
     WHERE c.complaint_id = ? AND c.user_id = ?
     LIMIT 1'
);
$stmt->bind_param('ii', $id, $uid);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows !== 1) {
    $_SESSION['error'] = "Complaint not found or you don't have permission to view it.";
    safeRedirect($role === 'student' ? 'student/view.php' : 'teacher/view.php');
}

$comp = $result->fetch_assoc();

// Deliberately excludes internal history remarks (staff-only); displays only explicit public_message
$histStmt = $conn->prepare(
    'SELECT h.old_status, h.new_status, h.public_message, h.changed_at
     FROM complaint_status_history h
     WHERE h.complaint_id = ?
     ORDER BY h.changed_at DESC, h.history_id DESC'
);
$histStmt->bind_param('i', $id);
$histStmt->execute();
$historyRows = $histStmt->get_result()->fetch_all(MYSQLI_ASSOC);

$hasImage = !empty($comp['image_path']) && resolveStoredAttachmentPath((string)$comp['image_path']) !== null;
$imgUrl = $hasImage ? attachmentEndpointUrl((int)$comp['complaint_id'], '') : null;
$assetPrefix = '';
$pageTitle = 'Complaint ' . (string)$comp['tracking_id'];
include __DIR__ . '/includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h3 class="mb-0"><i class="bi bi-eye"></i> Complaint Details</h3>
  <div class="d-flex gap-2">
    <a href="<?php echo e($role); ?>/view.php" class="btn btn-secondary btn-sm"><i class="bi bi-arrow-left"></i> Back to My Complaints</a>
    <?php if ($comp['status'] === 'Pending'): ?>
      <a href="edit_complaint.php?id=<?php echo (int)$comp['complaint_id']; ?>" class="btn btn-warning btn-sm"><i class="bi bi-pencil"></i> Edit</a>
    <?php endif; ?>
  </div>
</div>

<div class="card p-4" data-testid="complaint-detail-card">
  <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
    <div>
      <h5 class="mb-1" data-testid="detail-title"><?php echo e($comp['title']); ?></h5>
      <p class="text-muted small mb-0">Reference ID: <strong data-testid="detail-tracking-id"><?php echo e($comp['tracking_id']); ?></strong></p>
    </div>
    <div><?php echo getStatusBadge((string)$comp['status']); ?></div>
  </div>

  <hr>
  <div class="row g-4">
    <div class="col-md-8">
      <p><strong>Category:</strong> <?php echo e($comp['category_name'] ?? 'Uncategorized'); ?></p>
      <p><strong>Priority:</strong> <?php echo getPriorityBadge((string)$comp['priority']); ?></p>
      <p><strong>Submission Type:</strong>
        <?php echo ((int)$comp['is_anonymous'] === 1) ? '<span class="badge bg-dark">Anonymous</span>' : '<span class="badge bg-light text-dark border">Standard</span>'; ?>
      </p>
      <p><strong>Submitted:</strong> <?php echo e(date('d M Y, h:i A', strtotime((string)$comp['created_at']))); ?></p>
      <?php if (!empty($comp['updated_at'])): ?>
        <p><strong>Last Updated:</strong> <?php echo e(date('d M Y, h:i A', strtotime((string)$comp['updated_at']))); ?></p>
      <?php endif; ?>
      <?php if ($comp['status'] === 'Resolved' && !empty($comp['resolved_at'])): ?>
        <p><strong>Resolved:</strong> <?php echo e(date('d M Y, h:i A', strtotime((string)$comp['resolved_at']))); ?></p>
      <?php endif; ?>
      <hr>
      <p class="mb-1"><strong>Description:</strong></p>
      <p data-testid="detail-description"><?php echo nl2br(e($comp['description'])); ?></p>
    </div>
    <div class="col-md-4">
      <?php if ($imgUrl !== null): ?>
        <p class="mb-2"><strong>Attached Image:</strong></p>
        <img src="<?php echo e($imgUrl); ?>" alt="Complaint evidence attachment" class="img-fluid rounded border complaint-img" data-testid="detail-image">
      <?php endif; ?>
    </div>
  </div>

  <?php if (!empty($comp['public_resolution_message'])): ?>
    <hr>
    <p class="mb-2"><strong>Resolution Update:</strong></p>
    <div class="alert alert-light border mb-0" data-testid="detail-public-message">
      <?php echo nl2br(e($comp['public_resolution_message'])); ?>
    </div>
  <?php endif; ?>

  <?php if (count($historyRows) > 0): ?>
    <hr>
    <h6><i class="bi bi-clock-history"></i> Status History</h6>
    <ul class="list-group list-group-flush">
      <?php foreach ($historyRows as $h): ?>
        <li class="list-group-item px-0">
          <div class="d-flex flex-wrap justify-content-between align-items-center gap-1">
            <div>
              <?php if (!empty($h['old_status'])): ?>
                <?php echo getStatusBadge((string)$h['old_status']); ?> &rarr;
              <?php endif; ?>
              <?php echo getStatusBadge((string)$h['new_status']); ?>
            </div>
            <small class="text-muted"><?php echo e(date('d M Y, h:i A', strtotime((string)$h['changed_at']))); ?></small>
          </div>
          <?php if (!empty($h['public_message'])): ?>
            <div class="small text-muted mt-1"><?php echo e($h['public_message']); ?></div>
          <?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>

  <div class="alert alert-light border mt-3 mb-0">
    <div class="small">
      <strong>Private Tracking Token:</strong>
      <code id="detail-token-code" class="token-code" data-testid="detail-tracking-token"><?php echo e($comp['tracking_token']); ?></code>
      <button type="button" class="btn btn-sm btn-outline-secondary ms-2" data-copy-target="#detail-token-code">Copy Token</button>
    </div>
    <p class="text-muted small mt-1 mb-0">
      <i class="bi bi-lock"></i> Keep this Private Tracking Token confidential. Paste it on the <a href="track.php">Track Complaint</a> page to check status without logging in (the short Reference ID alone cannot be used publicly).
    </p>
  </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
