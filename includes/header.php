<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $pageTitle ?? 'SWSC Complaint Portal'; ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <link rel="stylesheet" href="../css/style.css">
</head>
<body>
<nav class="navbar navbar-expand-lg navbar-dark bg-primary">
  <div class="container">
    <a class="navbar-brand" href="../index.php">
      <i class="bi bi-shield-check"></i> SWSC Complaint Portal
    </a>
    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navMenu">
      <span class="navbar-toggler-icon"></span>
    </button>
    <div class="collapse navbar-collapse" id="navMenu">
      <ul class="navbar-nav ms-auto">
        <li class="nav-item"><a class="nav-link" href="../index.php">Home</a></li>
        <li class="nav-item"><a class="nav-link" href="../track.php">Track Complaint</a></li>
        <?php if(isset($_SESSION['user_id']) && isset($_SESSION['role'])): ?>
          <li class="nav-item">
            <a class="nav-link" href="../<?php echo $_SESSION['role']; ?>/dashboard.php"><i class="bi bi-speedometer2"></i> Dashboard</a>
          </li>
          <li class="nav-item"><a class="nav-link" href="../logout.php">Logout (<?php echo e($_SESSION['full_name']); ?>)</a></li>
        <?php else: ?>
          <li class="nav-item"><a class="nav-link" href="../login.php">Login</a></li>
          <li class="nav-item"><a class="nav-link" href="../register.php">Register</a></li>
        <?php endif; ?>
      </ul>
    </div>
  </div>
</nav>
<div class="container py-4">