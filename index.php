<?php
require_once __DIR__ . '/includes/db.php';
$navRole = isset($_SESSION['role']) && isValidRole((string)$_SESSION['role']) ? (string)$_SESSION['role'] : null;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>SWSC Complaint Portal - Southwestern State College</title>
    <link rel="icon" type="image/svg+xml" href="favicon.svg">
    <link rel="alternate icon" href="favicon.ico">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <link rel="stylesheet" href="css/style.css">
</head>
<body class="d-flex flex-column min-vh-100">
<nav class="navbar navbar-expand-lg navbar-dark bg-primary">
  <div class="container">
    <a class="navbar-brand" href="index.php"><i class="bi bi-shield-check"></i> SWSC Complaint Portal</a>
    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#homeNav" aria-controls="homeNav" aria-expanded="false" aria-label="Toggle navigation">
      <span class="navbar-toggler-icon"></span>
    </button>
    <div class="collapse navbar-collapse" id="homeNav">
      <ul class="navbar-nav ms-auto align-items-lg-center">
        <li class="nav-item"><a class="nav-link" href="track.php">Track Complaint</a></li>
        <?php if (isset($_SESSION['user_id']) && $navRole !== null): ?>
          <li class="nav-item">
            <a class="nav-link" href="<?php echo e(dashboardPathForRole($navRole)); ?>"><i class="bi bi-speedometer2"></i> Dashboard</a>
          </li>
          <li class="nav-item">
            <form method="POST" action="logout.php" class="d-inline m-0">
              <?php echo csrfField(); ?>
              <button type="submit" class="nav-link btn btn-link border-0 bg-transparent text-start" data-testid="logout-btn">
                <i class="bi bi-box-arrow-right"></i> Logout (<?php echo e($_SESSION['full_name'] ?? ''); ?>)
              </button>
            </form>
          </li>
        <?php else: ?>
          <li class="nav-item"><a class="nav-link" href="login.php">Login</a></li>
          <li class="nav-item"><a class="nav-link" href="register.php">Register</a></li>
        <?php endif; ?>
      </ul>
    </div>
  </div>
</nav>

<main class="flex-grow-1">
<!-- HERO SECTION -->
<div class="hero-bg text-center">
  <div class="container">
    <h1 class="display-5 fw-bold">Complaint Management Portal</h1>
    <h4 class="mb-3 fw-light">Southwestern State College, Kathmandu</h4>
    <p class="lead mb-4">Register complaints, upload evidence, track status &mdash; all in one place.</p>
    <div class="d-flex flex-wrap justify-content-center gap-2">
      <?php if (isset($_SESSION['user_id']) && $navRole !== null): ?>
        <a href="<?php echo e(dashboardPathForRole($navRole)); ?>" class="btn btn-light btn-lg fw-bold"><i class="bi bi-speedometer2"></i> Go to Dashboard</a>
      <?php else: ?>
        <a href="register.php" class="btn btn-light btn-lg fw-bold"><i class="bi bi-person-plus"></i> Get Started</a>
      <?php endif; ?>
      <a href="track.php" class="btn btn-outline-light btn-lg fw-bold"><i class="bi bi-search"></i> Track Complaint</a>
    </div>
  </div>
</div>

<div class="container py-5">
  <div class="row g-4">
    <div class="col-md-4"><div class="card p-4 text-center h-100"><i class="bi bi-person-badge fs-1 text-primary"></i><h5 class="mt-2">Students</h5><p class="text-muted small mb-0">Report classroom, Wi-Fi, faculty &amp; exam issues</p></div></div>
    <div class="col-md-4"><div class="card p-4 text-center h-100"><i class="bi bi-person-workspace fs-1 text-success"></i><h5 class="mt-2">Teachers</h5><p class="text-muted small mb-0">Report staff room, lab &amp; student discipline issues</p></div></div>
    <div class="col-md-4"><div class="card p-4 text-center h-100"><i class="bi bi-shield-lock fs-1 text-danger"></i><h5 class="mt-2">Admin</h5><p class="text-muted small mb-0">Manage all complaints, filter, resolve &amp; generate reports</p></div></div>
  </div>

  <div class="row mt-5">
    <div class="col-md-12 text-center">
      <h3>How It Works</h3>
      <div class="row mt-4 g-3">
        <div class="col-6 col-md-3"><div class="p-3"><i class="bi bi-1-circle fs-2 text-primary"></i><p class="mt-2 fw-bold mb-0">Register / Login</p></div></div>
        <div class="col-6 col-md-3"><div class="p-3"><i class="bi bi-2-circle fs-2 text-primary"></i><p class="mt-2 fw-bold mb-0">Submit Complaint + Image</p></div></div>
        <div class="col-6 col-md-3"><div class="p-3"><i class="bi bi-3-circle fs-2 text-primary"></i><p class="mt-2 fw-bold mb-0">Get Tracking ID</p></div></div>
        <div class="col-6 col-md-3"><div class="p-3"><i class="bi bi-4-circle fs-2 text-primary"></i><p class="mt-2 fw-bold mb-0">Track Status</p></div></div>
      </div>
    </div>
  </div>
</div>
</main>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
