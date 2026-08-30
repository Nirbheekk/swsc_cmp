<?php
include 'includes/db.php';
$pageTitle = "Register - SWSC Portal";

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $name = trim($_POST['full_name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $role = $_POST['role'] ?? 'student';
    $password = $_POST['password'] ?? '';

    if ($role !== 'student' && $role !== 'teacher') {
        $role = 'student';
    }

    if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 6) {
        $error = "Please fill all fields correctly (password must be at least 6 characters).";
    } else {
        $check = $conn->prepare("SELECT user_id FROM users WHERE email = ?");
        $check->bind_param('s', $email);
        $check->execute();
        if ($check->get_result()->num_rows > 0) {
            $error = "An account with this email already exists. <a href='login.php'>Login here</a>";
        } else {
            $hashed = hashPassword($password);
            $stmt = $conn->prepare("INSERT INTO users (full_name, email, password, phone, role) VALUES (?, ?, ?, ?, ?)");
            $stmt->bind_param('sssss', $name, $email, $hashed, $phone, $role);

            if ($stmt->execute()) {
                $newId = $stmt->insert_id;
                sendWelcomeEmail($email, $name);

                // Auto-login the new user
                $_SESSION['user_id'] = $newId;
                $_SESSION['full_name'] = $name;
                $_SESSION['role'] = $role;
                $_SESSION['email'] = $email;
                redirectByRole($role);
            } else {
                $error = "Error: " . $conn->error;
            }
        }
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
    <div class="col-md-6">
      <div class="card p-4 shadow">
        <h3 class="text-center text-primary">Create Account</h3>
        <?php if(isset($success)): ?><div class="alert alert-success"><?php echo $success; ?></div><?php endif; ?>
        <?php if(isset($error)): ?><div class="alert alert-danger"><?php echo $error; ?></div><?php endif; ?>
        <form method="POST">
          <?php echo csrfField(); ?>
          <div class="mb-3">
            <label>Full Name</label>
            <input type="text" name="full_name" class="form-control" value="<?php echo e($_POST['full_name'] ?? ''); ?>" required>
          </div>
          <div class="mb-3">
            <label>Email</label>
            <input type="email" name="email" class="form-control" value="<?php echo e($_POST['email'] ?? ''); ?>" required>
          </div>
          <div class="mb-3">
            <label>Phone</label>
            <input type="text" name="phone" class="form-control" value="<?php echo e($_POST['phone'] ?? ''); ?>" required>
          </div>
          <div class="mb-3">
            <label>I am a</label>
            <select name="role" class="form-select" required>
              <option value="student" <?php echo (($_POST['role'] ?? '')=='student')?'selected':''; ?>>Student</option>
              <option value="teacher" <?php echo (($_POST['role'] ?? '')=='teacher')?'selected':''; ?>>Teacher</option>
            </select>
          </div>
          <div class="mb-3">
            <label>Password</label>
            <input type="password" name="password" class="form-control" required minlength="6">
            <small class="text-muted">Minimum 6 characters.</small>
          </div>
          <button type="submit" class="btn btn-primary w-100">Register</button>
        </form>
        <p class="text-center mt-3">Already have an account? <a href="login.php">Login</a></p>
      </div>
    </div>
  </div>
</div>
</body>
</html>