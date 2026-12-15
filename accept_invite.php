<?php
require_once __DIR__ . '/includes/db.php';
sendNoStoreHeaders();
$pageTitle = 'Activate Teacher Account - SWSC Portal';

$token = trim((string)($_GET['token'] ?? $_POST['token'] ?? ''));
$tokenHash = null;
$invite = null;
$inviteValid = false;
$success = null;
$error = null;

if ($token !== '' && preg_match('/^[a-f0-9]{64}$/i', $token)) {
    $tokenHash = hashResetToken($token);
    $stmt = $conn->prepare(
        'SELECT invite_id, full_name, email, phone, invited_by
         FROM teacher_invitations
         WHERE token_hash = ? AND used_at IS NULL AND expires_at > NOW()
         LIMIT 1'
    );
    $stmt->bind_param('s', $tokenHash);
    $stmt->execute();
    $res = $stmt->get_result();
    if ($res->num_rows === 1) {
        $invite = $res->fetch_assoc();
        $inviteValid = true;
    }
}

if (!$inviteValid && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    http_response_code(400);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrfCheck();
    if (!$inviteValid || $invite === null || $tokenHash === null) {
        http_response_code(400);
        $error = 'This teacher invitation link is invalid, already used, or expired.';
    } else {
        $password = (string)($_POST['password'] ?? '');
        $confirm = (string)($_POST['password_confirm'] ?? '');
        $pwError = validatePasswordStrength($password);

        if ($pwError !== null) {
            $error = $pwError;
        } elseif ($password !== $confirm) {
            $error = 'Passwords do not match.';
        } else {
            $conn->begin_transaction();
            try {
                // Revalidate exact token_hash, invite_id, unused state, and expiry while holding row lock
                $lockStmt = $conn->prepare(
                    'SELECT invite_id, full_name, email, phone
                     FROM teacher_invitations
                     WHERE invite_id = ?
                       AND token_hash = ?
                       AND used_at IS NULL
                       AND expires_at > NOW()
                     FOR UPDATE'
                );
                $invId = (int)$invite['invite_id'];
                $lockStmt->bind_param('is', $invId, $tokenHash);
                $lockStmt->execute();
                $locked = $lockStmt->get_result()->fetch_assoc();

                if (!$locked) {
                    $conn->rollback();
                    http_response_code(400);
                    $inviteValid = false;
                    $error = 'This invitation has already been used or expired.';
                } else {
                    $email = strtolower(trim((string)$locked['email']));
                    $fullName = (string)$locked['full_name'];
                    $phone = (string)($locked['phone'] ?? '');
                    $hashed = hashPassword($password);

                    // Atomically consume invitation with token_hash, unused, and expiry guards
                    $mark = $conn->prepare(
                        'UPDATE teacher_invitations
                         SET used_at = NOW()
                         WHERE invite_id = ?
                           AND token_hash = ?
                           AND used_at IS NULL
                           AND expires_at > NOW()'
                    );
                    $mark->bind_param('is', $invId, $tokenHash);
                    $mark->execute();

                    if ($mark->affected_rows !== 1) {
                        $conn->rollback();
                        http_response_code(400);
                        $inviteValid = false;
                        $error = 'This invitation has already been used or expired.';
                    } else {
                        $ins = $conn->prepare(
                            "INSERT INTO users (full_name, email, password, phone, role, session_version, is_active) VALUES (?, ?, ?, ?, 'teacher', 1, 1)"
                        );
                        $ins->bind_param('ssss', $fullName, $email, $hashed, $phone);
                        $ins->execute();
                        $newUserId = (int)$ins->insert_id;

                        $conn->commit();

                        logSecurityEvent('TEACHER_ACCOUNT_ACTIVATED', 'user_id=' . $newUserId . ' invite_id=' . $invId);
                        sendWelcomeEmail($email, $fullName);
                        $success = 'Your teacher account has been activated! You can now log in with your password.';
                        $inviteValid = false;
                    }
                }
            } catch (\mysqli_sql_exception $e) {
                $conn->rollback();
                logAppError('ACCEPT_TEACHER_INVITE', $e->getMessage());
                http_response_code(400);
                if ($e->getCode() === 1062) {
                    $error = 'An account with this email already exists. Please log in or contact an administrator.';
                } else {
                    $error = 'Unable to activate your account right now. Please try again.';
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
    <div class="col-12 col-sm-10 col-md-6 col-lg-5">
      <div class="card p-4 shadow">
        <h4 class="text-center text-success"><i class="bi bi-person-workspace"></i> Activate Teacher Account</h4>

        <?php if ($success !== null): ?>
          <div class="alert alert-success" role="alert" data-testid="invite-success">
            <?php echo e($success); ?> <a href="login.php" class="alert-link">Login now</a>
          </div>
        <?php elseif (!$inviteValid): ?>
          <div class="alert alert-danger" role="alert" data-testid="invite-invalid">
            <?php echo e($error ?? 'This teacher invitation link is invalid, expired, or has already been used. Please contact an administrator for a new invitation.'); ?>
          </div>
        <?php else: ?>
          <p class="text-muted small text-center">
            Welcome, <strong><?php echo e($invite['full_name']); ?></strong> (<?php echo e($invite['email']); ?>). Choose a password to activate your Teacher account.
          </p>
          <?php if ($error !== null): ?>
            <div class="alert alert-danger" role="alert" data-testid="invite-error"><?php echo e($error); ?></div>
          <?php endif; ?>
          <form method="POST" novalidate>
            <?php echo csrfField(); ?>
            <input type="hidden" name="token" value="<?php echo e($token); ?>">
            <div class="mb-3">
              <label for="invite-password" class="form-label">Choose Password</label>
              <input id="invite-password" type="password" name="password" class="form-control" required minlength="8" autocomplete="new-password">
              <small class="text-muted">Minimum 8 characters, including at least one letter and one number.</small>
            </div>
            <div class="mb-3">
              <label for="invite-confirm" class="form-label">Confirm Password</label>
              <input id="invite-confirm" type="password" name="password_confirm" class="form-control" required minlength="8" autocomplete="new-password">
            </div>
            <button type="submit" class="btn btn-success w-100" data-testid="invite-submit">Activate Teacher Account</button>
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
