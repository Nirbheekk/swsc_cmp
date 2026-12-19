<?php
require_once __DIR__ . '/includes/db.php';
$pageTitle = 'Login - SWSC Portal';

if (isset($_SESSION['user_id']) && isset($_SESSION['role']) && isValidRole((string)$_SESSION['role'])) {
    if (!empty($_SESSION['must_change_password'])) {
        safeRedirect('change_password.php');
    }
    redirectByRole((string)$_SESSION['role']);
}

$error = null;
if (isset($_SESSION['auth_error'])) {
    $error = (string)$_SESSION['auth_error'];
    unset($_SESSION['auth_error']);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrfCheck();
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    $password = (string)($_POST['password'] ?? '');
    $ip = getClientIp();

    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
        $error = 'Invalid email or password.';
    } else {
        try {
            if (isLoginRateLimited($conn, $email, $ip)) {
                http_response_code(429);
                $error = 'Too many failed login attempts. Please wait 15 minutes before trying again.';
            } else {
                $stmt = $conn->prepare('SELECT user_id, full_name, email, password, role, session_version, is_active FROM users WHERE email = ? LIMIT 1');
                $stmt->bind_param('s', $email);
                $stmt->execute();
                $result = $stmt->get_result();

                $authenticated = false;
                if ($result->num_rows === 1) {
                    $user = $result->fetch_assoc();
                    if ((int)$user['is_active'] === 1 && verifyPassword($password, (string)$user['password'], (int)$user['user_id'], $conn)) {
                        $authenticated = true;
                        clearFailedLogins($conn, $email, $ip);
                        session_regenerate_id(true);
                        $_SESSION['user_id'] = (int)$user['user_id'];
                        $_SESSION['full_name'] = (string)$user['full_name'];
                        $_SESSION['role'] = (string)$user['role'];
                        $_SESSION['email'] = (string)$user['email'];
                        $_SESSION['session_version'] = (int)$user['session_version'];
                        $_SESSION['last_activity'] = time();
                        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                        $mustRotate = ((string)$user['role'] === 'admin' && isDefaultAdminPasswordHash((string)$user['password']));
                        $_SESSION['must_change_password'] = $mustRotate;
                        if ($mustRotate) {
                            logSecurityEvent('DEFAULT_ADMIN_PASSWORD_ROTATION_REQUIRED', 'user_id=' . (int)$user['user_id']);
                            safeRedirect('change_password.php');
                        }
                        redirectByRole((string)$user['role']);
                    }
                }
                if (!$authenticated) {
                    recordFailedLogin($conn, $email, $ip);
                    $error = 'Invalid email or password.';
                }
            }
        } catch (RateLimitUnavailableException $e) {
            http_response_code(503);
            $error = 'Authentication is temporarily unavailable. Please try again shortly.';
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
        <h3 class="text-center text-primary"><i class="bi bi-shield-check"></i> SWSC Portal</h3>
        <h5 class="text-center mb-4">Login to Your Account</h5>
        <?php if ($error !== null): ?>
          <div class="alert alert-danger" role="alert" data-testid="login-error"><?php echo e($error); ?></div>
        <?php endif; ?>
        <form method="POST" novalidate>
          <?php echo csrfField(); ?>
          <div class="mb-3">
            <label for="login-email" class="form-label">Email</label>
            <input id="login-email" type="email" name="email" class="form-control" value="<?php echo e($_POST['email'] ?? ''); ?>" required autocomplete="email">
          </div>
          <div class="mb-3">
            <label for="login-password" class="form-label">Password</label>
            <input id="login-password" type="password" name="password" class="form-control" required autocomplete="current-password">
          </div>
          <button type="submit" class="btn btn-primary w-100" data-testid="login-submit">Login</button>
        </form>
        <p class="text-center mt-3 mb-1"><a href="forgot_password.php" class="text-muted small">Forgot Password?</a></p>
        <p class="text-center mt-2 mb-1">Don't have an account? <a href="register.php">Register</a></p>
        <p class="text-center mb-0"><a href="track.php" class="text-muted small">Track complaint without login</a></p>
      </div>
    </div>
  </div>
</div>
<?php echo renderFooterScripts(''); ?>
</body>
</html>
