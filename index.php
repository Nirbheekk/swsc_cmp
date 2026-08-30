<?php include 'includes/db.php'; ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>SWSC Complaint Portal - Southwestern State College</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <link rel="stylesheet" href="css/style.css">
</head>
<body>
<nav class="navbar navbar-expand-lg navbar-dark bg-primary">
  <div class="container">
    <a class="navbar-brand" href="index.php"><i class="bi bi-shield-check"></i> SWSC Complaint Portal</a>
    <div class="collapse navbar-collapse">
      <ul class="navbar-nav ms-auto">
        <li class="nav-item"><a class="nav-link" href="track.php">Track Complaint</a></li>
        <li class="nav-item"><a class="nav-link" href="login.php">Login</a></li>
        <li class="nav-item"><a class="nav-link" href="register.php">Register</a></li>
      </ul>
    </div>
  </div>
</nav>

<!-- HERO WITH COLLEGE BACKGROUND -->
<div class="hero-bg text-center">
  <div class="container">
    <h1 class="display-4 fw-bold">Complaint Management Portal</h1>
    <h4 class="mb-3 fw-light">Southwestern State College, Kathmandu</h4>
    <p class="lead mb-4">Register complaints, upload evidence, track status — all in one place.</p>
    <a href="register.php" class="btn btn-light btn-lg me-2 fw-bold"><i class="bi bi-person-plus"></i> Get Started</a>
    <a href="track.php" class="btn btn-outline-light btn-lg fw-bold"><i class="bi bi-search"></i> Track Complaint</a>
  </div>
</div>

<div class="container py-5">
  <div class="row g-4">
    <div class="col-md-4"><div class="card p-4 text-center h-100"><i class="bi bi-person-badge fs-1 text-primary"></i><h5>Students</h5><p class="text-muted small">Report classroom, Wi-Fi, faculty & exam issues</p></div></div>
    <div class="col-md-4"><div class="card p-4 text-center h-100"><i class="bi bi-person-workspace fs-1 text-success"></i><h5>Teachers</h5><p class="text-muted small">Report staff room, lab & student discipline issues</p></div></div>
    <div class="col-md-4"><div class="card p-4 text-center h-100"><i class="bi bi-shield-lock fs-1 text-danger"></i><h5>Admin</h5><p class="text-muted small">Manage all complaints, filter, resolve & generate reports</p></div></div>
  </div>

  <div class="row mt-5">
    <div class="col-md-12 text-center">
      <h3>How It Works</h3>
      <div class="row mt-4">
        <div class="col-md-3"><div class="p-3"><i class="bi bi-1-circle fs-2 text-primary"></i><p class="mt-2 fw-bold">Register / Login</p></div></div>
        <div class="col-md-3"><div class="p-3"><i class="bi bi-2-circle fs-2 text-primary"></i><p class="mt-2 fw-bold">Submit Complaint + Image</p></div></div>
        <div class="col-md-3"><div class="p-3"><i class="bi bi-3-circle fs-2 text-primary"></i><p class="mt-2 fw-bold">Get Tracking ID</p></div></div>
        <div class="col-md-3"><div class="p-3"><i class="bi bi-4-circle fs-2 text-primary"></i><p class="mt-2 fw-bold">Track Status</p></div></div>
      </div>
    </div>
  </div>
</div>

<footer class="bg-light text-center py-3 border-top">
  <small class="text-muted">&copy; <?php echo date('Y'); ?> Southwestern State College, Kathmandu</small>
</footer>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>