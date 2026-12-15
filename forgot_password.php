<?php
require_once __DIR__ . '/includes/db.php';
$pageTitle = 'Forgot Password - SWSC Portal';

$success = null;
$error = null;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrfCheck();
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    $ip = getClientIp();
    $genericInfo = 'If an account exists with that email, a password reset link has been sent.';

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } else {
        try {
            $limit = checkPasswordResetRateLimit($conn, $email, $ip);
            if ($limit['ip_limited']) {
                http_response_code(429);
                logSecurityEvent('PASSWORD_RESET_IP_THROTTLED', 'IP=' . $ip);
                $error = 'Too many password reset requests from your network. Please wait and try again later.';
            } else {
                // Record request against IP/email to prevent abuse regardless of account existence
                recordPasswordResetRequest($conn, $email, $ip);

                if ($limit['account_limited']) {
                    // Return identical generic message to prevent account enumeration, while
                    // preserving any active reset token and preventing uncontrolled email delivery.
                    logSecurityEvent('PASSWORD_RESET_ACCOUNT_THROTTLED', 'Reason=' . (string)$limit['reason'] . ' IP=' . $ip);
                    $success = $genericInfo;
                } else {
                    $stmt = $conn->prepare('SELECT user_id, full_name, email FROM users WHERE email = ? AND is_active = 1 LIMIT 1');
                    $stmt->bind_param('s', $email);
                    $stmt->execute();
                    $result = $stmt->get_result();

                    if ($result->num_rows === 1) {
                        $user = $result->fetch_assoc();
                        $rawToken = bin2hex(random_bytes(32));
                        $tokenHash = hashResetToken($rawToken);

                        $update = $conn->prepare('UPDATE users SET reset_token = ?, reset_expires = DATE_ADD(NOW(), INTERVAL 1 HOUR), reset_email_sent = 0 WHERE user_id = ?');
                        $uid = (int)$user['user_id'];
                        $update->bind_param('si', $tokenHash, $uid);
                        $update->execute();

                        $mailOk = notifyPasswordReset((string)$user['email'], (string)$user['full_name'], $rawToken);
                        if ($mailOk) {
                            $markSent = $conn->prepare('UPDATE users SET reset_email_sent = 1 WHERE user_id = ? AND reset_token = ?');
                            $markSent->bind_param('is', $uid, $tokenHash);
                            $markSent->execute();
                        } else {
                            // Clear undelivered token so no unusable secret lingers
                            $clearUndelivered = $conn->prepare('UPDATE users SET reset_token = NULL, reset_expires = NULL, reset_email_sent = 0 WHERE user_id = ? AND reset_token = ?');
                            $clearUndelivered->bind_param('is', $uid, $tokenHash);
                            $clearUndelivered->execute();
                            logSecurityEvent('PASSWORD_RESET_MAIL_FAILED', 'user_id=' . $uid);
                        }
                    }
                    $success = $genericInfo;
                }
            }
        } catch (RateLimitUnavailableException $e) {
            http_response_code(503);
            $error = 'Password reset is temporarily unavailable. Please try again shortly.';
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
        <h4 class="text-center text-primary"><i class="bi bi-key"></i> Forgot Password?</h4>
        <?php if ($success !== null): ?><div class="alert alert-success" role="alert" data-testid="forgot-success"><?php echo e($success); ?></div><?php endif; ?>
        <?php if ($error !== null): ?><div class="alert alert-danger" role="alert" data-testid="forgot-error"><?php echo e($error); ?></div><?php endif; ?>
        <form method="POST" novalidate>
          <?php echo csrfField(); ?>
          <div class="mb-3">
            <label for="forgot-email" class="form-label">Enter your email</label>
            <input id="forgot-email" type="email" name="email" class="form-control" value="<?php echo e($_POST['email'] ?? ''); ?>" required autocomplete="email">
          </div>
          <button type="submit" class="btn btn-primary w-100" data-testid="forgot-submit">Send Reset Link</button>
        </form>
        <p class="text-center mt-3 mb-0"><a href="login.php">Back to Login</a></p>
      </div>
    </div>
  </div>
</div>
<?php echo renderFooterScripts(''); ?>
</body>
</html>
