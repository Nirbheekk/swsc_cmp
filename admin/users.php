<?php
require_once __DIR__ . '/../includes/db.php';
checkRole('admin');
$pageTitle = 'Manage Users & Teacher Invitations';

$success = $_SESSION['admin_users_success'] ?? null;
$warning = $_SESSION['admin_users_warning'] ?? null;
$retryUserId = isset($_SESSION['admin_reset_retry_user_id']) ? (int)$_SESSION['admin_reset_retry_user_id'] : null;
$error = $_SESSION['admin_users_error'] ?? null;
unset($_SESSION['admin_users_success'], $_SESSION['admin_users_warning'], $_SESSION['admin_reset_retry_user_id'], $_SESSION['admin_users_error']);

$adminId = (int)$_SESSION['user_id'];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrfCheck();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'invite_teacher') {
        $fullName = trim((string)($_POST['full_name'] ?? ''));
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $phone = trim((string)($_POST['phone'] ?? ''));

        if ($fullName === '' || mb_strlen($fullName) < 2 || mb_strlen($fullName) > 100) {
            $_SESSION['admin_users_error'] = 'Please enter the teacher\'s full name (2 to 100 characters).';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100) {
            $_SESSION['admin_users_error'] = 'Please enter a valid teacher email address.';
        } elseif ($phone !== '' && (strlen($phone) > 20 || !preg_match('/^[0-9+\-\s()]{6,20}$/', $phone))) {
            $_SESSION['admin_users_error'] = 'Please enter a valid phone number or leave it blank.';
        } else {
            $exists = $conn->prepare('SELECT user_id FROM users WHERE email = ? LIMIT 1');
            $exists->bind_param('s', $email);
            $exists->execute();
            if ($exists->get_result()->num_rows > 0) {
                $_SESSION['admin_users_error'] = 'A user account with that email already exists.';
            } else {
                $rawToken = bin2hex(random_bytes(32));
                $tokenHash = hashResetToken($rawToken);

                // Invalidate any prior unused invitations for this email before issuing a fresh single-use link
                $conn->begin_transaction();
                try {
                    $expireOld = $conn->prepare('UPDATE teacher_invitations SET used_at = NOW() WHERE email = ? AND used_at IS NULL');
                    $expireOld->bind_param('s', $email);
                    $expireOld->execute();

                    $ins = $conn->prepare(
                        'INSERT INTO teacher_invitations (full_name, email, phone, token_hash, invited_by, expires_at) VALUES (?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 24 HOUR))'
                    );
                    $ins->bind_param('ssssi', $fullName, $email, $phone, $tokenHash, $adminId);
                    $ins->execute();
                    $inviteId = (int)$ins->insert_id;

                    $conn->commit();

                    $mailOk = notifyTeacherInvitation($email, $fullName, $rawToken);
                    logSecurityEvent('TEACHER_INVITATION_CREATED', 'invite_id=' . $inviteId . ' invited_by=' . $adminId . ' mail_sent=' . ($mailOk ? 'yes' : 'no'));

                    if ($mailOk) {
                        $_SESSION['admin_users_success'] = 'Teacher invitation sent to ' . $email . ' (valid for 24 hours, single-use).';
                    } else {
                        $_SESSION['admin_users_success'] = 'Teacher invitation created for ' . $email . ', but the email could not be delivered. Check Email Settings.';
                    }
                } catch (\Throwable $e) {
                    $conn->rollback();
                    logAppError('ADMIN_INVITE_TEACHER', $e->getMessage());
                    $_SESSION['admin_users_error'] = 'Unable to create teacher invitation right now.';
                }
            }
        }
        safeRedirect('users.php');
    } elseif ($action === 'admin_reset_password' || $action === 'admin_retry_reset_password') {
        $targetId = (int)($_POST['target_user_id'] ?? 0);
        if ($targetId <= 0 || $targetId === $adminId) {
            $_SESSION['admin_users_error'] = 'Invalid target user for administrative password reset.';
        } else {
            $stmt = $conn->prepare(
                'SELECT user_id, full_name, email, is_active, reset_token, reset_expires, reset_email_sent
                 FROM users
                 WHERE user_id = ?
                 LIMIT 1'
            );
            $stmt->bind_param('i', $targetId);
            $stmt->execute();
            $target = $stmt->get_result()->fetch_assoc();

            if (!$target || (int)$target['is_active'] !== 1) {
                $_SESSION['admin_users_error'] = 'Active target user not found.';
            } elseif (!filter_var((string)$target['email'], FILTER_VALIDATE_EMAIL)) {
                $_SESSION['admin_users_error'] = 'Cannot send password reset email: target user does not have a valid email address.';
                logSecurityEvent('ADMIN_FORCE_PASSWORD_RESET_INVALID_EMAIL', 'admin_id=' . $adminId . ' target_user_id=' . $targetId);
            } else {
                // Prevent accidentally invalidating an already-delivered unexpired reset link on repeat clicks/retries
                $hasActiveDeliveredLink = !empty($target['reset_token'])
                    && !empty($target['reset_expires'])
                    && strtotime((string)$target['reset_expires']) > time()
                    && (int)$target['reset_email_sent'] === 1;

                if ($hasActiveDeliveredLink) {
                    // Still ensure sessions are invalidated if not already, without replacing the valid delivered link
                    $_SESSION['admin_users_warning'] = 'An active password reset link was already delivered to ' . (string)$target['email'] . ' and is still valid. No new token was generated so the existing link remains usable.';
                    logSecurityEvent('ADMIN_FORCE_PASSWORD_RESET_SKIPPED_ACTIVE', 'admin_id=' . $adminId . ' target_user_id=' . $targetId);
                } else {
                    $rawToken = bin2hex(random_bytes(32));
                    $tokenHash = hashResetToken($rawToken);

                    $upd = $conn->prepare(
                        'UPDATE users
                         SET reset_token = ?,
                             reset_expires = DATE_ADD(NOW(), INTERVAL 1 HOUR),
                             reset_email_sent = 0,
                             session_version = session_version + 1
                         WHERE user_id = ? AND is_active = 1'
                    );
                    $upd->bind_param('si', $tokenHash, $targetId);
                    $upd->execute();

                    $mailOk = notifyPasswordReset((string)$target['email'], (string)$target['full_name'], $rawToken);
                    if ($mailOk) {
                        $markSent = $conn->prepare('UPDATE users SET reset_email_sent = 1 WHERE user_id = ? AND reset_token = ?');
                        $markSent->bind_param('is', $targetId, $tokenHash);
                        $markSent->execute();

                        logSecurityEvent('ADMIN_FORCE_PASSWORD_RESET', 'admin_id=' . $adminId . ' target_user_id=' . $targetId . ' mail_sent=yes');
                        $_SESSION['admin_users_success'] = 'Active sessions invalidated and password reset link sent to ' . (string)$target['email'] . '.';
                    } else {
                        // Clear undelivered token so no orphaned secret remains while keeping session_version incremented
                        $clearUndelivered = $conn->prepare(
                            'UPDATE users SET reset_token = NULL, reset_expires = NULL, reset_email_sent = 0 WHERE user_id = ? AND reset_token = ?'
                        );
                        $clearUndelivered->bind_param('is', $targetId, $tokenHash);
                        $clearUndelivered->execute();

                        logAppError('ADMIN_RESET_MAIL_FAILED', 'Password reset email delivery failed for target_user_id=' . $targetId);
                        logSecurityEvent('ADMIN_FORCE_PASSWORD_RESET', 'admin_id=' . $adminId . ' target_user_id=' . $targetId . ' mail_sent=no');
                        $_SESSION['admin_users_warning'] = 'Active sessions for ' . (string)$target['email'] . ' were invalidated, but the password reset email could not be delivered. Check Email Settings and retry sending once mail is available.';
                        $_SESSION['admin_reset_retry_user_id'] = $targetId;
                    }
                }
            }
        }
        safeRedirect('users.php');
    } elseif ($action === 'deactivate_scrub_user' || $action === 'anonymize_user') {
        $targetId = (int)($_POST['target_user_id'] ?? 0);
        if ($targetId <= 0 || $targetId === $adminId) {
            $_SESSION['admin_users_error'] = 'You cannot deactivate your own administrator account.';
        } else {
            $stmt = $conn->prepare("SELECT user_id, role, is_active FROM users WHERE user_id = ? AND role <> 'admin' LIMIT 1");
            $stmt->bind_param('i', $targetId);
            $stmt->execute();
            $target = $stmt->get_result()->fetch_assoc();

            if (!$target || (int)$target['is_active'] !== 1) {
                $_SESSION['admin_users_error'] = 'Only active student or teacher accounts can be deactivated and have their profile scrubbed.';
            } else {
                $scrubbedName = 'Former User #' . $targetId;
                $scrubbedEmail = 'deactivated_' . $targetId . '_' . bin2hex(random_bytes(4)) . '@removed.local';
                $lockedPass = hashPassword(bin2hex(random_bytes(24)));

                $upd = $conn->prepare(
                    'UPDATE users SET full_name = ?, email = ?, phone = NULL, password = ?, reset_token = NULL, reset_expires = NULL, is_active = 0, anonymized_at = NOW(), session_version = session_version + 1 WHERE user_id = ?'
                );
                $upd->bind_param('sssi', $scrubbedName, $scrubbedEmail, $lockedPass, $targetId);
                $upd->execute();

                logSecurityEvent('ADMIN_DEACTIVATE_SCRUB_USER', 'admin_id=' . $adminId . ' target_user_id=' . $targetId);
                $_SESSION['admin_users_success'] = 'User #' . $targetId . ' account has been deactivated and profile contact fields scrubbed. Institutional complaint records, remarks, status history, and attachments remain preserved (review those manually if full personal-data redaction is required).';
            }
        }
        safeRedirect('users.php');
    } else {
        http_response_code(400);
        $_SESSION['admin_users_error'] = 'Unknown user management action.';
        safeRedirect('users.php');
    }
}

$usersRes = $conn->query(
    'SELECT u.user_id, u.full_name, u.email, u.phone, u.role, u.is_active, u.anonymized_at, u.created_at,
            (SELECT COUNT(*) FROM complaints c WHERE c.user_id = u.user_id) AS complaint_count
     FROM users u
     ORDER BY FIELD(u.role, "admin", "teacher", "student"), u.created_at DESC'
);

$invitesRes = $conn->query(
    'SELECT i.invite_id, i.full_name, i.email, i.expires_at, i.used_at, i.created_at, u.full_name AS inviter_name
     FROM teacher_invitations i
     LEFT JOIN users u ON i.invited_by = u.user_id
     ORDER BY i.created_at DESC
     LIMIT 20'
);

include __DIR__ . '/../includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h3 class="mb-0"><i class="bi bi-people"></i> User Management &amp; Teacher Invitations</h3>
  <a href="dashboard.php" class="btn btn-secondary btn-sm"><i class="bi bi-arrow-left"></i> Back to Dashboard</a>
</div>

<?php if ($success !== null): ?><div class="alert alert-success" role="alert" data-testid="admin-users-success"><?php echo e($success); ?></div><?php endif; ?>
<?php if ($warning !== null): ?>
  <div class="alert alert-warning d-flex flex-wrap justify-content-between align-items-center gap-2" role="alert" data-testid="admin-users-warning">
    <div><i class="bi bi-exclamation-triangle"></i> <?php echo e($warning); ?></div>
    <?php if ($retryUserId !== null && $retryUserId > 0): ?>
      <form method="POST" class="m-0">
        <?php echo csrfField(); ?>
        <input type="hidden" name="action" value="admin_retry_reset_password">
        <input type="hidden" name="target_user_id" value="<?php echo $retryUserId; ?>">
        <button type="submit" class="btn btn-sm btn-warning" data-testid="admin-reset-retry-btn">
          <i class="bi bi-arrow-repeat"></i> Retry Sending Reset Email
        </button>
      </form>
    <?php endif; ?>
  </div>
<?php endif; ?>
<?php if ($error !== null): ?><div class="alert alert-danger" role="alert" data-testid="admin-users-error"><?php echo e($error); ?></div><?php endif; ?>

<div class="card p-4 mb-4">
  <h5 class="mb-2"><i class="bi bi-person-plus"></i> Invite New Teacher</h5>
  <p class="text-muted small mb-3">
    Public registration is restricted to students. Use this form to send a single-use, 24-hour teacher activation link so the invited teacher can set their own password.
  </p>
  <form method="POST" class="row g-3" novalidate>
    <?php echo csrfField(); ?>
    <input type="hidden" name="action" value="invite_teacher">
    <div class="col-12 col-md-4">
      <label for="inv-name" class="form-label">Teacher Full Name</label>
      <input id="inv-name" type="text" name="full_name" class="form-control" required maxlength="100" data-testid="invite-name-input">
    </div>
    <div class="col-12 col-md-4">
      <label for="inv-email" class="form-label">Teacher Email</label>
      <input id="inv-email" type="email" name="email" class="form-control" required maxlength="100" data-testid="invite-email-input">
    </div>
    <div class="col-12 col-md-4">
      <label for="inv-phone" class="form-label">Phone (Optional)</label>
      <input id="inv-phone" type="text" name="phone" class="form-control" maxlength="20" data-testid="invite-phone-input">
    </div>
    <div class="col-12">
      <button type="submit" class="btn btn-success" data-testid="invite-teacher-btn"><i class="bi bi-envelope-plus"></i> Send Teacher Invitation</button>
    </div>
  </form>
</div>

<div class="card p-4 mb-4">
  <h5 class="mb-3">Registered Accounts</h5>
  <div class="table-responsive">
    <table class="table table-bordered table-hover bg-white align-middle" data-testid="admin-users-table">
      <thead class="table-dark">
        <tr>
          <th>ID</th>
          <th>Name</th>
          <th>Email</th>
          <th>Role</th>
          <th>Status</th>
          <th>Complaints</th>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php while ($u = $usersRes->fetch_assoc()): ?>
          <tr data-testid="user-row-<?php echo (int)$u['user_id']; ?>">
            <td><?php echo (int)$u['user_id']; ?></td>
            <td><?php echo e($u['full_name']); ?></td>
            <td><?php echo e($u['email']); ?></td>
            <td><span class="badge bg-<?php echo ($u['role'] === 'admin') ? 'danger' : (($u['role'] === 'teacher') ? 'success' : 'primary'); ?>"><?php echo e(ucfirst((string)$u['role'])); ?></span></td>
            <td>
              <?php if ((int)$u['is_active'] === 1): ?>
                <span class="badge bg-success">Active</span>
              <?php else: ?>
                <span class="badge bg-secondary">Deactivated (Profile Scrubbed)</span>
              <?php endif; ?>
            </td>
            <td><?php echo (int)$u['complaint_count']; ?></td>
            <td class="text-nowrap">
              <?php if ((int)$u['user_id'] !== $adminId && (int)$u['is_active'] === 1): ?>
                <form method="POST" class="d-inline" data-confirm="Invalidate all active sessions and send a password reset link to this user?">
                  <?php echo csrfField(); ?>
                  <input type="hidden" name="action" value="admin_reset_password">
                  <input type="hidden" name="target_user_id" value="<?php echo (int)$u['user_id']; ?>">
                  <button type="submit" class="btn btn-sm btn-outline-warning mb-1" data-testid="admin-reset-user-<?php echo (int)$u['user_id']; ?>">
                    <i class="bi bi-key"></i> Reset &amp; Sign Out
                  </button>
                </form>
                <?php if ($u['role'] !== 'admin'): ?>
                  <form method="POST" class="d-inline" data-confirm="Deactivate login and scrub profile contact fields (name, email, phone)? Existing complaint titles, descriptions, resolution remarks, status history, and attachments will be retained and may still contain personal information.">
                    <?php echo csrfField(); ?>
                    <input type="hidden" name="action" value="deactivate_scrub_user">
                    <input type="hidden" name="target_user_id" value="<?php echo (int)$u['user_id']; ?>">
                    <button type="submit" class="btn btn-sm btn-outline-danger mb-1" data-testid="admin-anonymize-user-<?php echo (int)$u['user_id']; ?>">
                      <i class="bi bi-person-x"></i> Deactivate &amp; Scrub Profile
                    </button>
                  </form>
                <?php endif; ?>
              <?php else: ?>
                <span class="text-muted small">&mdash;</span>
              <?php endif; ?>
            </td>
          </tr>
        <?php endwhile; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="card p-4">
  <h5 class="mb-3">Recent Teacher Invitations</h5>
  <div class="table-responsive">
    <table class="table table-bordered table-sm bg-white align-middle">
      <thead class="table-light">
        <tr>
          <th>Name</th>
          <th>Email</th>
          <th>Invited By</th>
          <th>Expires</th>
          <th>State</th>
        </tr>
      </thead>
      <tbody>
        <?php if ($invitesRes->num_rows === 0): ?>
          <tr><td colspan="5" class="text-center text-muted py-3">No teacher invitations issued yet.</td></tr>
        <?php endif; ?>
        <?php while ($inv = $invitesRes->fetch_assoc()): ?>
          <tr>
            <td><?php echo e($inv['full_name']); ?></td>
            <td><?php echo e($inv['email']); ?></td>
            <td><?php echo e($inv['inviter_name'] ?? 'Admin'); ?></td>
            <td><?php echo e(date('d M Y, h:i A', strtotime((string)$inv['expires_at']))); ?></td>
            <td>
              <?php if (!empty($inv['used_at'])): ?>
                <span class="badge bg-success">Used</span>
              <?php elseif (strtotime((string)$inv['expires_at']) < time()): ?>
                <span class="badge bg-secondary">Expired</span>
              <?php else: ?>
                <span class="badge bg-warning text-dark">Pending</span>
              <?php endif; ?>
            </td>
          </tr>
        <?php endwhile; ?>
      </tbody>
    </table>
  </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
