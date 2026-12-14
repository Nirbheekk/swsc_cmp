<?php
require_once __DIR__ . '/includes/db.php';
sendNoStoreHeaders();
$pageTitle = 'Reset Password - SWSC Portal';

$token = trim((string)($_GET['token'] ?? $_POST['token'] ?? ''));
$user = null;
$tokenValid = false;
$success = null;
$error = null;

if ($token !== '' && preg_match('/^[a-f0-9]{64}$/i', $token)) {
    $tokenHash = hashResetToken($token);
    $stmt = $conn->prepare('SELECT user_id, email FROM users WHERE reset_token = ? AND reset_expires > NOW() AND is_active = 1 LIMIT 1');
    $stmt->bind_param('s', $tokenHash);
    $stmt->execute();
    $result = $stmt->get_result();
    if ($result->num_rows === 1) {
        $user = $result->fetch_assoc();
        $tokenValid = true;
    }
}

if (!$tokenValid && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    http_response_code(400);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrfCheck();
    if (!$tokenValid || $user === null) {
        http_response_code(400);
        $error = 'Invalid or expired password reset link.';
    } else {
        $password = (string)($_POST['password'] ?? '');
        $confirm = (string)($_POST['password_confirm'] ?? $password);
        $pwError = validatePasswordStrength($password);

        if ($pwError !== null) {
            $error = $pwError;
        } elseif ($password !== $confirm) {
            $error = 'Passwords do not match.';
        } else {
            $hashed = hashPassword($password);
            $uid = (int)$user['user_id'];
            // Increment session_version to invalidate all previously active sessions for this user
            $update = $conn->prepare(
                'UPDATE users SET password = ?, reset_token = NULL, reset_expires = NULL, session_version = session_version + 1 WHERE user_id = ? AND is_active = 1'
            );
            $update->bind_param('si', $hashed, $uid);
            $update->execute();

            clearFailedLogins($conn, (string)$user['email'], getClientIp());
            logSecurityEvent('PASSWORD_RESET_COMPLETED', 'user_id=' . $uid . ' sessions_invalidated=true');

            // Clear any current browser session state and regenerate session ID
            $_SESSION = [];
            session_regenerate_id(true);

            $success = 'Password reset successfully! All previous sessions have been signed out. You can now log in with your new password.';
            $tokenValid = false;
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
        <h4 class="text-center text-primary"><i class="bi bi-shield-lock"></i> Reset Password</h4>

        <?php if ($success !== null): ?>
          <div class="alert alert-success" role="alert" data-testid="reset-success">
            <?php echo e($success); ?> <a href="login.php" class="alert-link">Login now</a>
          </div>
        <?php elseif (!$tokenValid): ?>
          <div class="alert alert-danger" role="alert" data-testid="reset-invalid">
            Invalid or expired password reset token. <a href="forgot_password.php" class="alert-link">Request a new reset link</a>.
          </div>
        <?php else: ?>
          <?php if ($error !== null): ?>
            <div class="alert alert-danger" role="alert" data-testid="reset-error"><?php echo e($error); ?></div>
          <?php endif; ?>
          <form method="POST" novalidate>
            <?php echo csrfField(); ?>
            <input type="hidden" name="token" value="<?php echo e($token); ?>">
            <div class="mb-3">
              <label for="reset-password" class="form-label">New Password</label>
              <input id="reset-password" type="password" name="password" class="form-control" required minlength="8" autocomplete="new-password">
              <small class="text-muted">Minimum 8 characters, including at least one letter and one number.</small>
            </div>
            <div class="mb-3">
              <label for="reset-confirm" class="form-label">Confirm New Password</label>
              <input id="reset-confirm" type="password" name="password_confirm" class="form-control" required minlength="8" autocomplete="new-password">
            </div>
            <button type="submit" class="btn btn-primary w-100" data-testid="reset-submit">Reset Password</button>
          </form>
        <?php endif; ?>

        <p class="text-center mt-3 mb-0"><a href="login.php">Back to Login</a></p>
      </div>
    </div>
  </div>
</div>
<?php echo renderFooterScripts(''); ?>
</body>
</html>
