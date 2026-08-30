<?php
include 'includes/db.php';
$pageTitle = "Reset Password";

$token = isset($_GET['token']) ? $_GET['token'] : '';

$stmt = $conn->prepare("SELECT user_id FROM users WHERE reset_token = ? AND reset_expires > NOW()");
$stmt->bind_param('s', $token);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows != 1) {
    die("<div class='container mt-5'><div class='alert alert-danger'>Invalid or expired token. <a href='forgot_password.php'>Request new link</a></div></div>");
}

$user = $result->fetch_assoc();

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    csrfCheck();
    $password = $_POST['password'] ?? '';
    if (strlen($password) >= 6) {
        $hashed = hashPassword($password);
        $update = $conn->prepare("UPDATE users SET password = ?, reset_token = NULL, reset_expires = NULL WHERE user_id = ?");
        $update->bind_param('si', $hashed, $user['user_id']);
        $update->execute();
        $success = "Password reset successfully! <a href='login.php'>Login now</a>";
    } else {
        $error = "Password must be at least 6 characters.";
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
        <h4 class="text-center text-primary">Reset Password</h4>
        <?php if(isset($success)): ?><div class="alert alert-success"><?php echo $success; ?></div><?php endif; ?>
        <?php if(isset($error)): ?><div class="alert alert-danger"><?php echo $error; ?></div><?php endif; ?>
        <form method="POST">
          <?php echo csrfField(); ?>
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