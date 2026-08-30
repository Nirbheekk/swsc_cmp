<?php
include 'includes/db.php';
$pageTitle = "Reset Password";

$token = isset($_GET['token']) ? $conn->real_escape_string($_GET['token']) : '';

$result = $conn->query("SELECT * FROM users WHERE reset_token='$token' AND reset_expires > NOW()");
if ($result->num_rows != 1) {
    die("<div class='container mt-5'><div class='alert alert-danger'>Invalid or expired token. <a href='forgot_password.php'>Request new link</a></div></div>");
}

$user = $result->fetch_assoc();

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $password = MD5($_POST['password']);
    $conn->query("UPDATE users SET password='$password', reset_token=NULL, reset_expires=NULL WHERE user_id=".$user['user_id']);
    $success = "Password reset successfully! <a href='login.php'>Login now</a>";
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
        <h4 class="text-center text-primary">Reset Password</h4>
        <?php if(isset($success)): ?><div class="alert alert-success"><?php echo $success; ?></div><?php endif; ?>
        <form method="POST">
          <div class="mb-3">
            <label>New Password</label>
            <input type="password" name="password" class="form-control" required minlength="6">
          </div>
          <button type="submit" class="btn btn-primary w-100">Reset Password</button>
        </form>
      </div>
    </div>
  </div>
</div>
</body>
</html>