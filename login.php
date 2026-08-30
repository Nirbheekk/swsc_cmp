<?php
include 'includes/db.php';
$pageTitle = "Login - SWSC Portal";

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    csrfCheck();
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    $stmt = $conn->prepare("SELECT * FROM users WHERE email = ?");
    $stmt->bind_param('s', $email);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($result->num_rows == 1) {
        $user = $result->fetch_assoc();
        if (verifyPassword($password, $user['password'], $user['user_id'], $conn)) {
            session_regenerate_id(true); // prevent session fixation
            $_SESSION['user_id'] = $user['user_id'];
            $_SESSION['full_name'] = $user['full_name'];
            $_SESSION['role'] = $user['role'];
            $_SESSION['email'] = $user['email'];
            redirectByRole($user['role']);
        } else {
            $error = "Invalid email or password!";
        }
    } else {
        $error = "Invalid email or password!";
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
        <h3 class="text-center text-primary"><i class="bi bi-shield-check"></i> SWSC Portal</h3>
        <h5 class="text-center mb-4">Login to Your Account</h5>
        <?php if(isset($error)): ?><div class="alert alert-danger"><?php echo $error; ?></div><?php endif; ?>
        <form method="POST">
          <?php echo csrfField(); ?>
          <div class="mb-3">
            <label>Email</label>
            <input type="email" name="email" class="form-control" value="<?php echo e($_POST['email'] ?? ''); ?>" required>
          </div>
          <div class="mb-3">
            <label>Password</label>
            <input type="password" name="password" class="form-control" required>
          </div>
          <button type="submit" class="btn btn-primary w-100">Login</button>
        </form>
        <p class="text-center mt-2"><a href="forgot_password.php" class="text-muted small">Forgot Password?</a></p>
        <p class="text-center mt-3">Don't have an account? <a href="register.php">Register</a></p>
        <p class="text-center"><a href="track.php" class="text-muted small">Track complaint without login</a></p>
      </div>
    </div>
  </div>
</div>
</body>
</html>