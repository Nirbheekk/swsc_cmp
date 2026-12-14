<?php
require_once __DIR__ . '/includes/db.php';
$pageTitle = 'Register - SWSC Portal';

if (isset($_SESSION['user_id']) && isset($_SESSION['role']) && isValidRole((string)$_SESSION['role'])) {
    redirectByRole((string)$_SESSION['role']);
}

$error = null;
$showLoginHint = false;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrfCheck();

    // Public self-registration strictly creates student accounts only.
    // Explicitly reject any crafted POST attempting to supply teacher/admin role.
    if (isset($_POST['role']) && strtolower(trim((string)$_POST['role'])) !== 'student') {
        http_response_code(400);
        logSecurityEvent('REGISTER_ROLE_TAMPER', 'Blocked public registration attempt with non-student role from IP ' . getClientIp());
        $error = 'Public registration is restricted to student accounts only. Teacher accounts are provisioned by administrators.';
    } else {
        $name = trim((string)($_POST['full_name'] ?? ''));
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $phone = trim((string)($_POST['phone'] ?? ''));
        $role = 'student';
        $password = (string)($_POST['password'] ?? '');

        $pwError = validatePasswordStrength($password);

        if ($name === '' || mb_strlen($name) < 2 || mb_strlen($name) > 100) {
            $error = 'Please enter your full name (2 to 100 characters).';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100) {
            $error = 'Please enter a valid email address.';
        } elseif ($phone === '' || strlen($phone) > 20 || !preg_match('/^[0-9+\-\s()]{6,20}$/', $phone)) {
            $error = 'Please enter a valid phone number.';
        } elseif ($pwError !== null) {
            $error = $pwError;
        } else {
            $check = $conn->prepare('SELECT user_id FROM users WHERE email = ? LIMIT 1');
            $check->bind_param('s', $email);
            $check->execute();
            if ($check->get_result()->num_rows > 0) {
                $error = 'Registration could not be completed with this email address.';
                $showLoginHint = true;
            } else {
                try {
                    $hashed = hashPassword($password);
                    $stmt = $conn->prepare("INSERT INTO users (full_name, email, password, phone, role, session_version, is_active) VALUES (?, ?, ?, ?, 'student', 1, 1)");
                    $stmt->bind_param('ssss', $name, $email, $hashed, $phone);
                    $stmt->execute();
                    $newId = (int)$stmt->insert_id;

                    sendWelcomeEmail($email, $name);

                    session_regenerate_id(true);
                    $_SESSION['user_id'] = $newId;
                    $_SESSION['full_name'] = $name;
                    $_SESSION['role'] = $role;
                    $_SESSION['email'] = $email;
                    $_SESSION['session_version'] = 1;
                    $_SESSION['last_activity'] = time();
                    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                    redirectByRole($role);
                } catch (\mysqli_sql_exception $e) {
                    logAppError('REGISTER_USER', $e->getMessage());
                    if ($e->getCode() === 1062) {
                        $error = 'Registration could not be completed with this email address.';
                        $showLoginHint = true;
                    } else {
                        $error = 'Unable to create your account right now. Please try again later.';
                    }
                }
            }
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
    <div class="col-12 col-sm-10 col-md-7 col-lg-6">
      <div class="card p-4 shadow">
        <h3 class="text-center text-primary"><i class="bi bi-person-plus"></i> Student Registration</h3>
        <p class="text-center text-muted small mb-3">Create a student account to submit and track complaints. Faculty and teacher accounts are provisioned by college administrators.</p>
        <?php if ($error !== null): ?>
          <div class="alert alert-danger" role="alert" data-testid="register-error">
            <?php echo e($error); ?>
            <?php if ($showLoginHint): ?>
              If you already have an account, <a href="login.php" class="alert-link">login here</a>.
            <?php endif; ?>
          </div>
        <?php endif; ?>
        <form method="POST" novalidate>
          <?php echo csrfField(); ?>
          <div class="mb-3">
            <label for="reg-name" class="form-label">Full Name</label>
            <input id="reg-name" type="text" name="full_name" class="form-control" value="<?php echo e($_POST['full_name'] ?? ''); ?>" required maxlength="100">
          </div>
          <div class="mb-3">
            <label for="reg-email" class="form-label">Email</label>
            <input id="reg-email" type="email" name="email" class="form-control" value="<?php echo e($_POST['email'] ?? ''); ?>" required maxlength="100" autocomplete="email">
          </div>
          <div class="mb-3">
            <label for="reg-phone" class="form-label">Phone</label>
            <input id="reg-phone" type="text" name="phone" class="form-control" value="<?php echo e($_POST['phone'] ?? ''); ?>" required maxlength="20" placeholder="e.g. 9841000000">
          </div>
          <div class="mb-3">
            <label for="reg-password" class="form-label">Password</label>
            <input id="reg-password" type="password" name="password" class="form-control" required minlength="8" autocomplete="new-password">
            <small class="text-muted">Minimum 8 characters, including at least one letter and one number.</small>
          </div>
          <button type="submit" class="btn btn-primary w-100" data-testid="register-submit">Register as Student</button>
        </form>
        <p class="text-center mt-3 mb-0">Already have an account? <a href="login.php">Login</a></p>
      </div>
    </div>
  </div>
</div>
<?php echo renderFooterScripts(''); ?>
</body>
</html>
