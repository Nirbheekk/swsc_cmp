<?php
$navRole = isset($_SESSION['role']) && isValidRole((string)$_SESSION['role']) ? (string)$_SESSION['role'] : null;
$navPrefix = isset($assetPrefix) ? (string)$assetPrefix : '../';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e($pageTitle ?? 'SWSC Complaint Portal'); ?> - SWSC Complaint Portal</title>
    <link rel="icon" type="image/svg+xml" href="<?php echo e($navPrefix); ?>favicon.svg">
    <link rel="alternate icon" href="<?php echo e($navPrefix); ?>favicon.ico">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <link rel="stylesheet" href="<?php echo e($navPrefix); ?>css/style.css">
</head>
<body class="d-flex flex-column min-vh-100">
<nav class="navbar navbar-expand-lg navbar-dark bg-primary">
  <div class="container">
    <a class="navbar-brand" href="<?php echo e($navPrefix); ?>index.php">
      <i class="bi bi-shield-check"></i> SWSC Complaint Portal
    </a>
    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navMenu" aria-controls="navMenu" aria-expanded="false" aria-label="Toggle navigation">
      <span class="navbar-toggler-icon"></span>
    </button>
    <div class="collapse navbar-collapse" id="navMenu">
      <ul class="navbar-nav ms-auto align-items-lg-center">
        <li class="nav-item"><a class="nav-link" href="<?php echo e($navPrefix); ?>index.php">Home</a></li>
        <li class="nav-item"><a class="nav-link" href="<?php echo e($navPrefix); ?>track.php">Track Complaint</a></li>
        <?php if (isset($_SESSION['user_id']) && $navRole !== null): ?>
          <li class="nav-item">
            <a class="nav-link" href="<?php echo e(dashboardPathForRole($navRole, $navPrefix)); ?>"><i class="bi bi-speedometer2"></i> Dashboard</a>
          </li>
          <li class="nav-item">
            <form method="POST" action="<?php echo e($navPrefix); ?>logout.php" class="d-inline m-0">
              <?php echo csrfField(); ?>
              <button type="submit" class="nav-link btn btn-link border-0 bg-transparent text-start" data-testid="logout-btn">
                <i class="bi bi-box-arrow-right"></i> Logout (<?php echo e($_SESSION['full_name'] ?? ''); ?>)
              </button>
            </form>
          </li>
        <?php else: ?>
          <li class="nav-item"><a class="nav-link" href="<?php echo e($navPrefix); ?>login.php">Login</a></li>
          <li class="nav-item"><a class="nav-link" href="<?php echo e($navPrefix); ?>register.php">Register</a></li>
        <?php endif; ?>
      </ul>
    </div>
  </div>
</nav>
<main class="container py-4 flex-grow-1">
