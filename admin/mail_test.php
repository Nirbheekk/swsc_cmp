<?php
require_once __DIR__ . '/../includes/db.php';
checkRole('admin');
$pageTitle = 'Email Settings';

$mailHost = (string)getAppConfig('MAIL_HOST', '');
$mailPort = (int)getAppConfig('MAIL_PORT', 587);
$mailSecure = getMailEncryption();
$mailUser = (string)getAppConfig('MAIL_USERNAME', '');
$mailPass = (string)getAppConfig('MAIL_PASSWORD', '');
$mailFrom = (string)getAppConfig('MAIL_FROM', '');
$mailFromName = (string)getAppConfig('MAIL_FROM_NAME', 'SWSC Complaint Portal');
$adminEmails = (string)getAppConfig('ADMIN_EMAILS', '');
$baseUrl = getBaseUrl();
$mailMode = strtolower((string)getAppConfig('MAIL_MODE', 'smtp'));

$statusType = null;
$statusMessage = null;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrfCheck();
    $to = trim((string)($_POST['test_address'] ?? ''));
    if ($to === '') {
        $to = (string)($_SESSION['email'] ?? $adminEmails);
    }

    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        $statusType = 'danger';
        $statusMessage = 'Please enter a valid recipient email address.';
    } else {
        $body = emailTemplate(
            'SMTP Test Message',
            'This is a test email from the SWSC Complaint Portal.',
            '<p>If you can see this, email delivery is working correctly and notifications will be delivered.</p>',
            'Open Portal',
            $baseUrl . '/index.php'
        );
        $sent = sendEmail($to, 'SWSC Notification Test - ' . date('Y-m-d H:i'), $body);
        if ($sent) {
            $statusType = 'success';
            $statusMessage = 'Test email sent successfully to ' . $to . '.';
        } else {
            $statusType = 'danger';
            $statusMessage = 'Test email failed. Check the recent mail errors below for diagnostic details.';
        }
    }
}

$errors = lastMailErrors(15);
include __DIR__ . '/../includes/header.php';
?>

<h3><i class="bi bi-envelope-check"></i> Email Settings &amp; Test</h3>

<?php if ($statusMessage !== null): ?>
  <div class="alert alert-<?php echo e($statusType); ?>" role="alert" data-testid="mail-test-result">
    <i class="bi bi-envelope-<?php echo ($statusType === 'success') ? 'check' : 'slash'; ?>"></i>
    <?php echo e($statusMessage); ?>
  </div>
<?php endif; ?>

<div class="card p-4 mb-3">
  <h5>Current SMTP Configuration</h5>
  <div class="table-responsive">
    <table class="table table-sm mb-0">
      <tr><th style="width:220px">Transport Mode</th><td><span class="badge bg-secondary"><?php echo e(strtoupper($mailMode)); ?></span></td></tr>
      <tr><th>Host</th><td><?php echo e($mailHost); ?> : <?php echo $mailPort; ?> (<?php echo e($mailSecure); ?>)</td></tr>
      <tr><th>Username</th><td><?php echo e($mailUser); ?></td></tr>
      <tr><th>Password (App Password)</th><td>
        <?php if ($mailPass === ''): ?>
          <span class="text-danger fw-bold">Not configured &mdash; set SWSC_MAIL_PASSWORD or local mail_config.php</span>
        <?php else: ?>
          <span class="text-success fw-bold">Configured (hidden)</span>
        <?php endif; ?>
      </td></tr>
      <tr><th>From</th><td><?php echo e($mailFromName); ?> &lt;<?php echo e($mailFrom); ?>&gt;</td></tr>
      <tr><th>Admin notification email</th><td><?php echo e($adminEmails); ?></td></tr>
      <tr><th>Base URL (email links)</th><td><?php echo e($baseUrl); ?></td></tr>
    </table>
  </div>
  <p class="text-muted small mt-3 mb-0">
    Configure SMTP credentials via environment variables (<code>SWSC_MAIL_*</code>) or a local git-ignored <code>includes/mail_config.php</code> file. Never commit real credentials.
  </p>
</div>

<div class="card p-4 mb-3">
  <h5>Send a Test Email</h5>
  <form method="POST" class="row g-2 align-items-end">
    <?php echo csrfField(); ?>
    <div class="col-12 col-md-6">
      <label for="test-email-input" class="form-label">Recipient (defaults to your account email)</label>
      <input id="test-email-input" type="email" name="test_address" class="form-control" value="<?php echo e($_POST['test_address'] ?? $_SESSION['email'] ?? ''); ?>" required>
    </div>
    <div class="col-12 col-md-3">
      <button type="submit" class="btn btn-primary w-100" data-testid="send-test-email-btn"><i class="bi bi-send"></i> Send Test Email</button>
    </div>
  </form>
</div>

<div class="card p-4">
  <h5>Recent Mail Errors <span class="text-muted small fw-normal">(logs/mail_errors.log)</span></h5>
  <?php if (count($errors) > 0): ?>
    <pre class="bg-light p-3 rounded mb-0" style="max-height:300px;overflow:auto;" data-testid="mail-errors-log"><?php echo e(implode(PHP_EOL, $errors)); ?></pre>
  <?php else: ?>
    <p class="text-muted mb-0">No mail errors logged yet.</p>
  <?php endif; ?>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
