<?php
include '../includes/db.php';
checkRole('admin');
$pageTitle = "Email Settings";

$result = null;
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    csrfCheck();
    $to = trim($_POST['test_address'] ?? '') ?: ($_SESSION['email'] ?? ADMIN_EMAILS);
    $body = emailTemplate(
        'SMTP Test Message',
        'This is a test email from the SWSC Complaint Portal.',
        '<p>If you can see this, SMTP is working correctly and notifications will be delivered.</p><p><strong>Sent from:</strong> ' . e(MAIL_USERNAME) . '</p>',
        'Open Portal',
        BASE_URL . '/index.php'
    );
    $sent = sendEmail($to, 'SWSC Notification Test - ' . date('Y-m-d H:i'), $body);
    $result = $sent ? "Test email sent successfully to <strong>" . e($to) . "</strong>." : "Test email <strong>failed</strong>. See details below.";
}

$maskedPass = MAIL_PASSWORD === '' ? '<span class="text-danger fw-bold">EMPTY - please set a Gmail App Password</span>' : str_repeat('*', strlen(MAIL_PASSWORD));
$errors = lastMailErrors(15);
?>
<?php include '../includes/header.php'; ?>

<h3><i class="bi bi-envelope-check"></i> Email Settings &amp; Test</h3>

<?php if($result): ?>
  <div class="alert <?php echo strpos($result, 'failed') !== false ? 'alert-danger' : 'alert-success'; ?>"><i class="bi bi-envelope-<?php echo strpos($result, 'failed') !== false ? 'slash' : 'check'; ?>"></i> <?php echo $result; ?></div>
<?php endif; ?>

<div class="card p-4 mb-3">
  <h5>Current SMTP Configuration</h5>
  <table class="table table-sm mb-0">
    <tr><th style="width:220px">Host</th><td><?php echo e(MAIL_HOST); ?> : <?php echo MAIL_PORT; ?> (<?php echo e(MAIL_SMTP_SECURE); ?>)</td></tr>
    <tr><th>Username</th><td><?php echo e(MAIL_USERNAME); ?></td></tr>
    <tr><th>Password (App Password)</th><td><?php echo $maskedPass; ?></td></tr>
    <tr><th>From</th><td><?php echo e(MAIL_FROM_NAME); ?> &lt;<?php echo e(MAIL_FROM); ?>&gt;</td></tr>
    <tr><th>Admin notification email</th><td><?php echo e(ADMIN_EMAILS); ?></td></tr>
    <tr><th>Base URL (email links)</th><td><?php echo e(BASE_URL); ?></td></tr>
  </table>
  <p class="text-muted small mt-3 mb-0">
    Settings live in <code>includes/mail_config.php</code>. For Gmail, set your account's 16-character
    App Password (Google Account &rarr; Security &rarr; 2-Step Verification &rarr; App passwords).
  </p>
</div>

<div class="card p-4 mb-3">
  <h5>Send a Test Email</h5>
  <form method="POST" class="row g-2 align-items-end">
    <?php echo csrfField(); ?>
    <div class="col-md-6">
      <label>Recipient (defaults to your account email)</label>
      <input type="email" name="test_address" class="form-control" value="<?php echo e($_SESSION['email'] ?? ''); ?>">
    </div>
    <div class="col-md-3">
      <button type="submit" class="btn btn-primary"><i class="bi bi-send"></i> Send Test Email</button>
    </div>
  </form>
</div>

<div class="card p-4">
  <h5>Recent Mail Errors <span class="text-muted small fw-normal">(logs/mail_errors.log)</span></h5>
  <?php if ($errors): ?>
    <pre class="bg-light p-3 rounded mb-0" style="max-height:300px;overflow:auto;"><?php echo e(implode(PHP_EOL, $errors)); ?></pre>
  <?php else: ?>
    <p class="text-muted mb-0">No mail errors logged yet.</p>
  <?php endif; ?>
</div>

<?php include '../includes/footer.php'; ?>