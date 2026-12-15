<?php
require_once __DIR__ . '/includes/db.php';
sendNoStoreHeaders();
$pageTitle = 'Track Complaint - SWSC Portal';

$complaint = null;
$searched = false;
$rateLimitError = null;
$queryNotice = null;
$submittedToken = '';

// Do NOT perform public lookups via GET query strings to prevent secret tokens leaking
// into web server access logs, browser history, or Referer headers.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && (isset($_GET['tracking_id']) || isset($_GET['token']))) {
    $queryNotice = 'For your privacy, public tracking requires submitting your 32-character Private Tracking Token using the form below.';
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrfCheck();
    $submittedToken = strtolower(trim((string)($_POST['tracking_token'] ?? $_POST['tracking_id'] ?? '')));
    $ip = getClientIp();
    $searched = true;

    try {
        if (isTrackingRateLimited($conn, $ip)) {
            http_response_code(429);
            logSecurityEvent('TRACKING_IP_THROTTLED', 'IP=' . $ip);
            $rateLimitError = 'Too many tracking lookup attempts. Please wait 15 minutes before trying again.';
        } else {
            // Public lookup strictly requires the 128-bit (32 hex chars) private tracking_token.
            // Short human-readable Reference IDs (e.g. CMP-XXXXXXXX) alone cannot retrieve complaints.
            if (preg_match('/^[a-f0-9]{32}$/', $submittedToken)) {
                // Public query intentionally excludes internal resolution_remarks, personal submitter fields,
                // private description, and attachment paths. Only explicit public_resolution_message is queried.
                $sql = 'SELECT c.tracking_id, c.title, c.priority, c.status, c.is_anonymous,
                               c.public_resolution_message, c.created_at, c.updated_at, c.resolved_at,
                               cat.category_name
                        FROM complaints c
                        LEFT JOIN categories cat ON c.category_id = cat.category_id
                        WHERE c.tracking_token = ?
                        LIMIT 1';
                $stmt = $conn->prepare($sql);
                $stmt->bind_param('s', $submittedToken);
                $stmt->execute();
                $result = $stmt->get_result();
                $complaint = $result->fetch_assoc() ?: null;
            }
            recordTrackingAttempt($conn, $ip, $complaint !== null);
        }
    } catch (RateLimitUnavailableException $e) {
        http_response_code(503);
        $rateLimitError = 'Public tracking is temporarily unavailable. Please try again shortly.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e($pageTitle); ?></title>
    <?php echo renderHeadAssets(''); ?>
</head>
<body class="auth-bg">
<div class="container">
  <div class="row justify-content-center">
    <div class="col-12 col-sm-10 col-md-8 col-lg-6">
      <div class="card p-4 shadow">
        <h3 class="text-center text-primary"><i class="bi bi-search"></i> Track Your Complaint</h3>
        <p class="text-muted small text-center mb-3">
          Enter your confidential <strong>32-character Private Tracking Token</strong> (provided after complaint submission or inside your dashboard). Short Reference IDs (e.g. <code>CMP-...</code>) are for college communication only and cannot look up complaints publicly.
        </p>

        <?php if ($queryNotice !== null): ?>
          <div class="alert alert-info small" role="alert" data-testid="tracking-query-notice"><?php echo e($queryNotice); ?></div>
        <?php endif; ?>

        <form method="POST" class="mt-2" autocomplete="off">
          <?php echo csrfField(); ?>
          <label for="tracking-input" class="form-label">Private Tracking Token</label>
          <div class="input-group mb-3">
            <input id="tracking-input" type="text" name="tracking_token" class="form-control token-code" placeholder="Paste 32-character private tracking token" value="" required maxlength="64" data-testid="tracking-input">
            <button class="btn btn-primary" type="submit" data-testid="tracking-submit">Track</button>
          </div>
        </form>

        <?php if ($rateLimitError !== null): ?>
          <div class="alert alert-danger mb-0" role="alert" data-testid="tracking-rate-limited"><?php echo e($rateLimitError); ?></div>
        <?php elseif ($complaint !== null): ?>
          <div class="tracking-box mt-3" data-testid="tracking-result">
            <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
              <h5 class="mb-0"><?php echo e($complaint['title']); ?></h5>
              <?php echo getStatusBadge((string)$complaint['status']); ?>
            </div>
            <hr class="my-2">
            <p class="mb-1"><strong>Reference ID:</strong> <span data-testid="tracked-id"><?php echo e($complaint['tracking_id']); ?></span></p>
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
            <?php if (!empty($complaint['public_resolution_message'])): ?>
              <div class="mt-2 pt-2 border-top">
                <strong>Public Resolution Update:</strong>
                <p class="mb-0 mt-1" data-testid="tracked-public-message"><?php echo nl2br(e($complaint['public_resolution_message'])); ?></p>
              </div>
            <?php endif; ?>
            <p class="text-muted small mt-3 mb-0">
              <i class="bi bi-lock"></i> Personal details, full description, and uploaded attachments are hidden on the public tracking page for privacy. Log in to view complete details.
            </p>
          </div>
        <?php elseif ($searched): ?>
          <div class="alert alert-warning mb-0" role="alert" data-testid="tracking-not-found">No complaint found matching the provided tracking token.</div>
        <?php endif; ?>

        <p class="text-center mt-3 mb-0"><a href="index.php">Back to Home</a></p>
      </div>
    </div>
  </div>
</div>
<?php echo renderFooterScripts(''); ?>
</body>
</html>
