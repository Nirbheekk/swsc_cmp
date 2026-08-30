<?php
define('DB_HOST', 'localhost');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_NAME', 'swsc_cmp_db');

require_once __DIR__ . '/mail_config.php';
if (file_exists(__DIR__ . '/mail_config.php')) {
    require_once __DIR__ . '/mail_config.php';
} else {
    // Fresh installs fall back to the placeholder template (no secrets committed)
    require_once __DIR__ . '/mail_config.example.php';
}

// Set mysqli to throw exceptions on errors so bad SQL fails loudly
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}
$conn->set_charset('utf8mb4');
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// ============================================================
// HELPER FUNCTIONS
// ============================================================

/** Escape output safely for HTML (prevents XSS) */
function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/** Hash a password using bcrypt */
function hashPassword($password) {
    return password_hash($password, PASSWORD_DEFAULT);
}

/**
 * Verify a password.
 * Supports both new bcrypt hashes and legacy MD5 hashes from the old system.
 * When an MD5 hash is verified, it is transparently upgraded to bcrypt.
 */
function verifyPassword($password, $storedHash, $userId = null, $conn = null) {
    if (password_verify($password, $storedHash)) {
        return true;
    }
    // Legacy MD5 support (auto-migration to bcrypt)
    if (strlen($storedHash) === 32 && ctype_xdigit($storedHash) && md5($password) === $storedHash) {
        if ($userId && $conn) {
            $newHash = hashPassword($password);
            $stmt = $conn->prepare("UPDATE users SET password = ? WHERE user_id = ?");
            $stmt->bind_param('si', $newHash, $userId);
            $stmt->execute();
        }
        return true;
    }
    return false;
}

function generateTrackingId($conn) {
    $prefix = 'CMP-';
    for ($i = 0; $i < 5; $i++) {
        $stmt = $conn->prepare("SELECT MAX(complaint_id) as max_id FROM complaints");
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $next = (int)$row['max_id'] + 1;
        $tracking = $prefix . str_pad($next, 3, '0', STR_PAD_LEFT);

        // Guard against collisions (e.g. after deletions)
        $check = $conn->prepare("SELECT complaint_id FROM complaints WHERE tracking_id = ?");
        $check->bind_param('s', $tracking);
        $check->execute();
        if ($check->get_result()->num_rows === 0) {
            return $tracking;
        }
    }
    // Extreme fallback (should never happen) - random unique suffix
    return $prefix . strtoupper(substr(uniqid(), -6));
}

function getStatusBadge($status) {
    $badges = [
        'Pending' => 'warning',
        'Under Review' => 'info',
        'In Progress' => 'primary',
        'Resolved' => 'success',
        'Rejected' => 'danger'
    ];
    return '<span class="badge bg-' . ($badges[$status] ?? 'secondary') . '">' . e($status) . '</span>';
}

function getPriorityBadge($priority) {
    $badges = ['High' => 'danger', 'Medium' => 'warning', 'Low' => 'success'];
    return '<span class="badge bg-' . ($badges[$priority] ?? 'secondary') . '">' . e($priority) . '</span>';
}

function redirectByRole($role) {
    switch($role) {
        case 'admin': header("Location: admin/dashboard.php"); break;
        case 'student': header("Location: student/dashboard.php"); break;
        case 'teacher': header("Location: teacher/dashboard.php"); break;
        default: header("Location: index.php");
    }
    exit();
}

function checkRole($allowedRoles) {
    if (!isset($_SESSION['user_id']) || !isset($_SESSION['role'])) {
        header("Location: ../login.php");
        exit();
    }
    if (!in_array($_SESSION['role'], (array)$allowedRoles)) {
        header("Location: ../index.php");
        exit();
    }
}

// ============================================================
// CSRF PROTECTION
// ============================================================

/** Get (and lazily create) the session CSRF token */
function csrfToken() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/** Print a hidden CSRF field to embed in forms */
function csrfField() {
    return '<input type="hidden" name="csrf_token" value="' . e(csrfToken()) . '">';
}

/** Validate the submitted CSRF token against the session token */
function csrfCheck() {
    $token = $_POST['csrf_token'] ?? ($_GET['csrf_token'] ?? '');
    if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], (string)$token)) {
        http_response_code(403);
        die('Invalid security token. Please go back, reload the page and try again.');
    }
    return true;
}

// ============================================================
// IMAGE UPLOAD HANDLING
// ============================================================

/**
 * Validate and store an uploaded image.
 * Returns the stored path on success, null if no file uploaded, false on rejection.
 */
function saveUploadedImage($fileKey, $destDir) {
    if (empty($_FILES[$fileKey]['name']) || ($_FILES[$fileKey]['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        return null;
    }
    $file = $_FILES[$fileKey];

    if ($file['size'] > 2 * 1024 * 1024) {
        return false; // bigger than 2MB
    }

    $allowed = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp'];
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);

    if (!isset($allowed[$ext]) || $allowed[$ext] !== $mime) {
        return false; // not an allowed image type
    }

    $destDir = rtrim($destDir, '/');
    if (!is_dir($destDir)) {
        mkdir($destDir, 0775, true);
    }
    $target = $destDir . '/' . time() . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
    return move_uploaded_file($file['tmp_name'], $target) ? $target : false;
}

// ============================================================
// EMAIL FUNCTIONS (PHPMailer + SMTP, Gmail by default)
// ============================================================

/**
 * Positional placeholder replacement like PHP's strtr but flexible for email bodies.
 * Replaces {key} tokens in an HTML email template.
 */
function emailTemplate($title, $intro, $bodyHtml, $buttonText = '', $buttonUrl = '') {
    $button = '';
    if ($buttonText && $buttonUrl) {
        $button = "<p style='text-align:center;margin:30px 0;'>
            <a href='" . e($buttonUrl) . "' style='background:#0d6efd;color:#ffffff;text-decoration:none;padding:12px 28px;border-radius:6px;font-weight:bold;display:inline-block;'>$buttonText</a>
        </p>";
    }
    return "
    <!DOCTYPE html>
    <html>
    <body style='margin:0;padding:0;background:#f5f6f8;font-family:Arial,Helvetica,sans-serif;'>
      <table role='presentation' width='100%' cellpadding='0' cellspacing='0' style='background:#f5f6f8;padding:20px;'>
        <tr><td align='center'>
          <table role='presentation' width='600' cellpadding='0' cellspacing='0' style='max-width:600px;width:100%;background:#ffffff;border-radius:10px;overflow:hidden;'>
            <tr>
              <td style='background:#0d6efd;padding:22px 30px;'>
                <h2 style='color:#ffffff;margin:0;font-size:20px;'>&#128737; SWSC Complaint Portal</h2>
              </td>
            </tr>
            <tr>
              <td style='padding:30px;'>
                <h3 style='color:#1a1a2e;margin:0 0 6px;'>$title</h3>
                <p style='color:#666;font-size:13px;margin:0 0 20px;'>$intro</p>
                <div style='background:#f8f9fa;border-left:4px solid #0d6efd;padding:16px 20px;border-radius:4px;font-size:14px;line-height:1.7;color:#333;'>
                  $bodyHtml
                </div>
                $button
                <p style='color:#999;font-size:12px;line-height:1.6;margin:24px 0 0;'>
                  Southwestern State College, Kathmandu.<br>
                  This is an automated message. Please do not reply to this email.
                </p>
              </td>
            </tr>
          </table>
        </td></tr>
      </table>
    </body>
    </html>";
}

/**
 * Core email sender using PHPMailer + SMTP.
 * Falls back to PHP mail() if PHPMailer is unavailable or SMTP fails.
 * Every failure is written to logs/mail_errors.log for diagnosis.
 */
function sendEmail($to, $subject, $body) {
    require_once __DIR__ . '/../mailer/PHPMailer.php';
    require_once __DIR__ . '/../mailer/SMTP.php';
    require_once __DIR__ . '/../mailer/Exception.php';

    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host       = MAIL_HOST;
        $mail->SMTPAuth   = MAIL_SMTP_AUTH;
        $mail->Username   = MAIL_USERNAME;
        $mail->Password   = MAIL_PASSWORD;
        $mail->SMTPSecure = MAIL_SMTP_SECURE;
        $mail->Port       = MAIL_PORT;

        $mail->setFrom(MAIL_FROM, MAIL_FROM_NAME);

        $recipients = array_map('trim', explode(',', $to));
        foreach ($recipients as $r) {
            if (filter_var($r, FILTER_VALIDATE_EMAIL)) {
                $mail->addAddress($r);
            }
        }
        if (count($mail->getToAddresses()) === 0) {
            logMailFailure($to, $subject, 'No valid recipient addresses.');
            return false;
        }

        $mail->isHTML(true);
        $mail->CharSet = 'UTF-8';
        $mail->Subject = $subject;
        $mail->Body    = $body;
        $mail->AltBody = preg_replace('/<[^>]+>/', '', $body);

        if (!$mail->send()) {
            logMailFailure($to, $subject, $mail->ErrorInfo ?: 'send() returned false');
            return false;
        }
        return true;
    } catch (\PHPMailer\PHPMailer\Exception $e) {
        $err = $mail->ErrorInfo ?: $e->getMessage();
        logMailFailure($to, $subject, $err);

        // SMTP unavailable -> fall back to PHP mail() (requires local sendmail config)
        $headers = "MIME-Version: 1.0" . "\r\n";
        $headers .= "Content-type:text/html;charset=UTF-8" . "\r\n";
        $headers .= "From: " . MAIL_FROM_NAME . " <" . MAIL_FROM . ">" . "\r\n";
        $sent = @mail($to, $subject, $body, $headers);
        if (!$sent) {
            logMailFailure($to, $subject, 'PHP mail() fallback also failed (no sendmail configured).');
            return false;
        }
        return true;
    }
}

/** Append a failed-send line to logs/mail_errors.log */
function logMailFailure($to, $subject, $error) {
    $dir = __DIR__ . '/../logs';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $line = '[' . date('Y-m-d H:i:s') . "] To: $to | Subject: $subject | Error: $error" . PHP_EOL;
    @file_put_contents($dir . '/mail_errors.log', $line, FILE_APPEND);
}

/** Return the most recent mail error log lines (for the admin test page) */
function lastMailErrors($lines = 20) {
    $file = __DIR__ . '/../logs/mail_errors.log';
    if (!is_file($file)) {
        return [];
    }
    $content = file_get_contents($file);
    $arr = array_filter(array_map('trim', explode(PHP_EOL, $content)));
    return array_slice($arr, -$lines);
}

/** Send welcome email after account registration */
function sendWelcomeEmail($email, $fullName) {
    $subject = "Welcome to SWSC Complaint Portal";
    $bodyHtml = "<p>Dear <strong>" . e($fullName) . "</strong>,</p>
        <p>Your account has been created successfully on the SWSC Complaint Portal.</p>
        <p>You can now login and submit complaints about classroom, Wi-Fi, faculty, examination or any other college-related issues. Every complaint receives a <strong>Tracking ID</strong> so you can follow its progress.</p>";
    $body = emailTemplate('Welcome to SWSC Complaint Portal', 'Thanks for registering.', $bodyHtml, 'Login to Your Account', BASE_URL . '/login.php');
    return sendEmail($email, $subject, $body);
}

/** Send the submitter a confirmation email with their Tracking ID */
function notifyUserNewComplaint($email, $fullName, $trackingId, $title, $priority, $category) {
    $subject = "Complaint Received - $trackingId";
    $bodyHtml = "<p>Dear <strong>" . e($fullName) . "</strong>,</p>
        <p>Your complaint has been submitted successfully. Please keep your <strong>Tracking ID</strong> safe &mdash; you will need it to check the status.</p>
        <table style='font-size:14px;'>
            <tr><td style='padding:4px 12px 4px 0;color:#666;'>Tracking ID</td><td style='padding:4px 0;'><strong>" . e($trackingId) . "</strong></td></tr>
            <tr><td style='padding:4px 12px 4px 0;color:#666;'>Title</td><td style='padding:4px 0;'>" . e($title) . "</td></tr>
            <tr><td style='padding:4px 12px 4px 0;color:#666;'>Category</td><td style='padding:4px 0;'>" . e($category) . "</td></tr>
            <tr><td style='padding:4px 12px 4px 0;color:#666;'>Priority</td><td style='padding:4px 0;'>" . e($priority) . "</td></tr>
            <tr><td style='padding:4px 12px 4px 0;color:#666;'>Status</td><td style='padding:4px 0;'>Pending</td></tr>
        </table>";
    $body = emailTemplate('Complaint Received', 'Your complaint is now in the queue.', $bodyHtml, 'Track My Complaint', BASE_URL . '/track.php');
    return sendEmail($email, $subject, $body);
}

/** Notify the submitter when their complaint is edited/updated */
function notifyUserComplaintUpdated($email, $fullName, $trackingId, $title) {
    $subject = "Complaint Updated - $trackingId";
    $bodyHtml = "<p>Dear <strong>" . e($fullName) . "</strong>,</p>
        <p>Your complaint <strong>" . e($trackingId) . "</strong> &mdash; \"" . e($title) . "\" has been updated by you.</p>
        <p>The changes are saved and the complaint remains " . getStatusBadge('Pending') . " until an admin reviews it.</p>
        <p>You can view the latest details anytime using your Tracking ID.</p>";
    $body = emailTemplate('Complaint Updated', 'Your complaint details have been changed.', $bodyHtml, 'Track My Complaint', BASE_URL . '/track.php');
    return sendEmail($email, $subject, $body);
}

/** Notify the admin team when a new complaint is submitted */
function notifyAdminNewComplaint($trackingId, $title, $priority) {
    $subject = "New Complaint Submitted - $trackingId";
    $bodyHtml = "<p>A new complaint has been submitted by a user.</p>
        <p><strong>Tracking ID:</strong> " . e($trackingId) . "<br>
        <strong>Title:</strong> " . e($title) . "<br>
        <strong>Priority:</strong> " . e($priority) . "</p>
        <p>Please login to the admin panel to review it.</p>";
    $body = emailTemplate('New Complaint Received', 'Action may be required.', $bodyHtml, 'Go to Admin Dashboard', BASE_URL . '/admin/dashboard.php');
    return sendEmail(ADMIN_EMAILS, $subject, $body);
}

/** Notify the user when an admin updates their complaint status */
function notifyUserStatusChange($email, $fullName, $trackingId, $title, $status, $remarks = '') {
    $subject = "Complaint Status Updated - $trackingId";
    $bodyHtml = "<p>Dear <strong>" . e($fullName) . "</strong>,</p>
        <p>The status of your complaint <strong>" . e($trackingId) . "</strong> has been updated.</p>
        <p><strong>Complaint:</strong> " . e($title) . "<br>
        <strong>New Status:</strong> <span style='color:#0d6efd;font-weight:bold;'>" . e($status) . "</span></p>" .
        ($remarks ? "<p><strong>Admin Remarks:</strong> " . nl2br(e($remarks)) . "</p>" : "") .
        "<p>You can track the live progress any time using your Tracking ID.</p>";
    $body = emailTemplate('Complaint Status Updated', 'Progress update on your complaint.', $bodyHtml, 'Track My Complaint', BASE_URL . '/track.php');
    return sendEmail($email, $subject, $body);
}

/** Send password reset link */
function notifyPasswordReset($email, $fullName, $token) {
    $resetLink = BASE_URL . "/reset_password.php?token=$token";
    $subject = "Password Reset - SWSC Complaint Portal";
    $bodyHtml = "<p>Dear <strong>" . e($fullName) . "</strong>,</p>
        <p>We received a request to reset your password. Click the button below to choose a new password.</p>
        <p>This link is valid for <strong>1 hour</strong>. If you did not request this, you can safely ignore this email.</p>";
    $body = emailTemplate('Password Reset Request', 'No changes until you reset it.', $bodyHtml, 'Reset Password', $resetLink);
    return sendEmail($email, $subject, $body);
}