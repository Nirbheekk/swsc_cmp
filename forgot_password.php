<?php
require_once __DIR__ . '/includes/db.php';
$pageTitle = 'Forgot Password - SWSC Portal';

$success = null;
$error = null;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrfCheck();
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    $genericInfo = 'If an account exists with that email, a password reset link has been sent.';

    if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $stmt = $conn->prepare('SELECT user_id, full_name, email FROM users WHERE email = ? LIMIT 1');
        $stmt->bind_param('s', $email);
        $stmt->execute();
        $result = $stmt->get_result();

        if ($result->num_rows === 1) {
            $user = $result->fetch_assoc();
            $rawToken = bin2hex(random_bytes(32));
            $tokenHash = hashResetToken($rawToken);

            $update = $conn->prepare('UPDATE users SET reset_token = ?, reset_expires = DATE_ADD(NOW(), INTERVAL 1 HOUR) WHERE user_id = ?');
            $uid = (int)$user['user_id'];
            $update->bind_param('si', $tokenHash, $uid);
            $update->execute();

            notifyPasswordReset((string)$user['email'], (string)$user['full_name'], $rawToken);
        }
        $success = $genericInfo;
    } else {
        $error = 'Please enter a valid email address.';
    }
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
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
