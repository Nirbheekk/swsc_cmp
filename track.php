<?php
require_once __DIR__ . '/includes/db.php';
$pageTitle = 'Track Complaint - SWSC Portal';

$complaint = null;
$searched = false;
$tid = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrfCheck();
    $tid = trim((string)($_POST['tracking_id'] ?? ''));
    $searched = true;
} else {
    $tid = trim((string)($_GET['tracking_id'] ?? $_GET['token'] ?? ''));
    $searched = ($tid !== '');
}

if ($tid !== '' && strlen($tid) <= 64) {
    // Public query intentionally excludes all personal submitter fields (name, email, phone) and private evidence images
    $sql = 'SELECT c.tracking_id, c.title, c.priority, c.status, c.is_anonymous,
                   c.resolution_remarks, c.created_at, c.updated_at, c.resolved_at,
                   cat.category_name
            FROM complaints c
            LEFT JOIN categories cat ON c.category_id = cat.category_id
            WHERE c.tracking_id = ? OR c.tracking_token = ?
            LIMIT 1';
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('ss', $tid, $tid);
    $stmt->execute();
    $result = $stmt->get_result();
    $complaint = $result->fetch_assoc() ?: null;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e($pageTitle); ?></title>
    <link rel="icon" type="image/svg+xml" href="favicon.svg">
    <link rel="alternate icon" href="favicon.ico">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <link rel="stylesheet" href="css/style.css">
</head>
<body class="auth-bg">
<div class="container">
  <div class="row justify-content-center">
    <div class="col-12 col-sm-10 col-md-8 col-lg-6">
      <div class="card p-4 shadow">
        <h3 class="text-center text-primary"><i class="bi bi-search"></i> Track Your Complaint</h3>
        <form method="POST" class="mt-3">
          <?php echo csrfField(); ?>
          <label for="tracking-input" class="form-label visually-hidden">Tracking ID or Token</label>
          <div class="input-group mb-3">
            <input id="tracking-input" type="text" name="tracking_id" class="form-control" placeholder="Enter Tracking ID (e.g. CMP-4F8A2B1C)" value="<?php echo e($tid); ?>" required maxlength="64" data-testid="tracking-input">
            <button class="btn btn-primary" type="submit" data-testid="tracking-submit">Track</button>
          </div>
        </form>

        <?php if ($complaint !== null): ?>
          <div class="tracking-box mt-3" data-testid="tracking-result">
            <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
              <h5 class="mb-0"><?php echo e($complaint['title']); ?></h5>
              <?php echo getStatusBadge((string)$complaint['status']); ?>
            </div>
            <hr class="my-2">
            <p class="mb-1"><strong>Tracking ID:</strong> <span data-testid="tracked-id"><?php echo e($complaint['tracking_id']); ?></span></p>
            <p class="mb-1"><strong>Category:</strong> <?php echo e($complaint['category_name'] ?? 'Uncategorized'); ?></p>
            <p class="mb-1"><strong>Priority:</strong> <?php echo getPriorityBadge((string)$complaint['priority']); ?></p>
            <p class="mb-1"><strong>Submitted By:</strong>
              <?php if ((int)$complaint['is_anonymous'] === 1): ?>
                <span class="badge bg-dark">Anonymous</span>
              <?php else: ?>
                <span class="badge bg-secondary">Verified SWSC Member (Identity Protected)</span>
              <?php endif; ?>
            </p>
            <p class="mb-1"><strong>Submitted:</strong> <?php echo e(date('d M Y, h:i A', strtotime((string)$complaint['created_at']))); ?></p>
            <?php if (!empty($complaint['updated_at'])): ?>
              <p class="mb-1"><strong>Last Updated:</strong> <?php echo e(date('d M Y, h:i A', strtotime((string)$complaint['updated_at']))); ?></p>
            <?php endif; ?>
            <?php if ($complaint['status'] === 'Resolved' && !empty($complaint['resolved_at'])): ?>
              <p class="mb-1"><strong>Resolved:</strong> <?php echo e(date('d M Y, h:i A', strtotime((string)$complaint['resolved_at']))); ?></p>
            <?php endif; ?>
            <?php if (!empty($complaint['resolution_remarks'])): ?>
              <div class="mt-2 pt-2 border-top">
                <strong>Resolution Remarks:</strong>
                <p class="mb-0 mt-1" data-testid="tracked-remarks"><?php echo nl2br(e($complaint['resolution_remarks'])); ?></p>
              </div>
            <?php endif; ?>
            <p class="text-muted small mt-3 mb-0">
              <i class="bi bi-lock"></i> Personal details and uploaded attachments are hidden on the public tracking page for privacy. Log in to view full details.
            </p>
          </div>
        <?php elseif ($searched): ?>
          <div class="alert alert-warning mb-0" role="alert" data-testid="tracking-not-found">No complaint found with that Tracking ID.</div>
        <?php endif; ?>

        <p class="text-center mt-3 mb-0"><a href="index.php">Back to Home</a></p>
      </div>
    </div>
  </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
