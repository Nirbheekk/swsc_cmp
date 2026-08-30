<?php
include 'includes/db.php';
$pageTitle = "Forgot Password";

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $email = $conn->real_escape_string($_POST['email']);
    $result = $conn->query("SELECT * FROM users WHERE email='$email'");
    
    if ($result->num_rows == 1) {
        $token = bin2hex(random_bytes(32));
        $expires = date('Y-m-d H:i:s', strtotime('+1 hour'));
        $conn->query("UPDATE users SET reset_token='$token', reset_expires='$expires' WHERE email='$email'");
        
        $resetLink = "http://localhost/swsc_cmp/reset_password.php?token=$token";
        $subject = "Password Reset - SWSC Complaint Portal";
        $body = "
        <h3>Password Reset Request</h3>
        <p>You requested a password reset. Click the link below:</p>
        <a href='$resetLink' style='padding:10px 20px;background:#0d6efd;color:white;text-decoration:none;border-radius:5px;'>Reset Password</a>
        <p>This link expires in 1 hour.</p>
        ";
        sendEmail($email, $subject, $body);
        $success = "Password reset link sent to your email!";
    } else {
        $error = "Email not found!";
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title><?php echo $pageTitle; ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="css/style.css">
</head>
<body class="auth-bg">
<div class="container">
  <div class="row justify-content-center">
    <div class="col-md-5">
      <div class="card p-4 shadow">
        <h4 class="text-center text-primary">Forgot Password?</h4>
        <?php if(isset($success)): ?><div class="alert alert-success"><?php echo $success; ?></div><?php endif; ?>
        <?php if(isset($error)): ?><div class="alert alert-danger"><?php echo $error; ?></div><?php endif; ?>
        <form method="POST">
          <div class="mb-3">
            <label>Enter your email</label>
            <input type="email" name="email" class="form-control" required>
          </div>
          <button type="submit" class="btn btn-primary w-100">Send Reset Link</button>
        </form>
        <p class="text-center mt-3"><a href="login.php">Back to Login</a></p>
      </div>
    </div>
  </div>
</div>
</body>
</html>