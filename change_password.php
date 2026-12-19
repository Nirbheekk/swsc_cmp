<?php
require_once __DIR__ . '/includes/db.php';
sendNoStoreHeaders();

if (!isset($_SESSION['user_id']) || !isset($_SESSION['role']) || !isValidRole((string)$_SESSION['role'])) {
    safeRedirect('login.php');
}

$pageTitle = 'Change Password - SWSC Portal';
$uid = (int)$_SESSION['user_id'];
$role = (string)$_SESSION['role'];
$isForced = !empty($_SESSION['must_change_password']);
$error = null;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrfCheck();
    $currentPassword = (string)($_POST['current_password'] ?? '');
    $newPassword     = (string)($_POST['new_password'] ?? '');
    $confirmPassword = (string)($_POST['confirm_password'] ?? '');

    $stmt = $conn->prepare('SELECT password, session_version, is_active FROM users WHERE user_id = ? LIMIT 1');
    $stmt->bind_param('i', $uid);
    $stmt->execute();
    $userRow = $stmt->get_result()->fetch_assoc();

    if (!$userRow || (int)$userRow['is_active'] !== 1) {
        destroyUserSession();
        safeRedirect('login.php');
    }

    $storedHash = (string)$userRow['password'];
    $strengthErr = validatePasswordStrength($newPassword);

    if ($currentPassword === '' || !verifyPassword($currentPassword, $storedHash, $uid, $conn)) {
        $error = 'Current password is incorrect.';
    } elseif ($strengthErr !== null) {
        $error = $strengthErr;
    } elseif ($newPassword !== $confirmPassword) {
        $error = 'New password and confirmation do not match.';
    } elseif (isForbiddenDefaultPassword($newPassword)) {
        $error = 'Default or predictable administrator passwords are not permitted.';
    } elseif (password_verify($newPassword, $storedHash) || hash_equals($currentPassword, $newPassword)) {
        $error = 'New password must be different from your current password.';
    } else {
        $newHash = hashPassword($newPassword);
        $upd = $conn->prepare(
            "UPDATE users
             SET password = ?,
                 session_version = session_version + 1,
                 reset_token = NULL,
                 reset_expires = NULL,
                 reset_email_sent = 0,
                 reset_delivery_state = 'none',
                 reset_requested_at = NULL
             WHERE user_id = ? AND is_active = 1"
        );
        $upd->bind_param('si', $newHash, $uid);
        $upd->execute();

        if ($upd->affected_rows === 1) {
            session_regenerate_id(true);
            $_SESSION['session_version'] = (int)$userRow['session_version'] + 1;
            $_SESSION['must_change_password'] = false;
            $_SESSION['last_activity'] = time();
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
            logSecurityEvent('PASSWORD_CHANGED', 'user_id=' . $uid . ' forced=' . ($isForced ? '1' : '0'));
            redirectByRole($role);
        } else {
            $error = 'Unable to update password. Please try again.';
        }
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
    <div class="col-12 col-sm-10 col-md-6 col-lg-5">
      <div class="card p-4 shadow">
        <h3 class="text-center text-primary"><i class="bi bi-shield-lock"></i> SWSC Portal</h3>
        <h5 class="text-center mb-3"><?php echo $isForced ? 'Administrator Password Change Required' : 'Change Password'; ?></h5>
        <?php if ($isForced): ?>
          <div class="alert alert-warning" role="alert" data-testid="forced-password-banner">
            Your administrator account is using the seeded default password. You must set a strong, unique password before accessing the portal.
          </div>
        <?php endif; ?>
        <?php if ($error !== null): ?>
          <div class="alert alert-danger" role="alert" data-testid="change-password-error"><?php echo e($error); ?></div>
        <?php endif; ?>
        <form method="POST" novalidate>
          <?php echo csrfField(); ?>
          <div class="mb-3">
            <label for="current-password" class="form-label">Current Password</label>
            <input id="current-password" type="password" name="current_password" class="form-control" required autocomplete="current-password">
          </div>
          <div class="mb-3">
            <label for="new-password" class="form-label">New Password</label>
            <input id="new-password" type="password" name="new_password" class="form-control" required minlength="8" autocomplete="new-password">
            <div class="form-text">Minimum 8 characters with letters and numbers. Must differ from default/current password.</div>
          </div>
          <div class="mb-3">
            <label for="confirm-password" class="form-label">Confirm New Password</label>
            <input id="confirm-password" type="password" name="confirm_password" class="form-control" required minlength="8" autocomplete="new-password">
          </div>
          <button type="submit" class="btn btn-primary w-100" data-testid="change-password-submit">Update Password</button>
        </form>
        <div class="d-flex justify-content-between align-items-center mt-3">
          <?php if (!$isForced): ?>
            <a href="<?php echo e(dashboardPathForRole($role)); ?>" class="small text-muted">Back to Dashboard</a>
          <?php else: ?>
            <span class="small text-muted">Signed in as <?php echo e($_SESSION['email'] ?? ''); ?></span>
          <?php endif; ?>
          <form method="POST" action="logout.php" class="d-inline">
            <?php echo csrfField(); ?>
            <button type="submit" class="btn btn-link btn-sm text-danger p-0">Logout</button>
          </form>
        </div>
      </div>
    </div>
  </div>
</div>
<?php echo renderFooterScripts(''); ?>
</body>
</html>
