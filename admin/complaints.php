<?php
require_once __DIR__ . '/../includes/db.php';
checkRole('admin');
$pageTitle = 'All Complaints';

$filters = buildComplaintFilters($_GET);
$where = $filters['where'];
$types = $filters['types'];
$params = $filters['params'];
$active = $filters['active'];

$perPage = 20;
$page = max(1, (int)($_GET['page'] ?? 1));

$countSql = "SELECT COUNT(*) AS cnt
             FROM complaints c
             LEFT JOIN users u ON c.user_id = u.user_id
             WHERE $where";
$countStmt = $conn->prepare($countSql);
if ($types !== '') {
    $countStmt->bind_param($types, ...$params);
}
$countStmt->execute();
$totalRows = (int)$countStmt->get_result()->fetch_assoc()['cnt'];
$totalPages = max(1, (int)ceil($totalRows / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

$sql = "SELECT c.*, u.full_name, u.role, cat.category_name
        FROM complaints c
        LEFT JOIN users u ON c.user_id = u.user_id
        LEFT JOIN categories cat ON c.category_id = cat.category_id
        WHERE $where
        ORDER BY c.created_at DESC, c.complaint_id DESC
        LIMIT ? OFFSET ?";
$stmt = $conn->prepare($sql);
$listTypes = $types . 'ii';
$listParams = array_merge($params, [$perPage, $offset]);
$stmt->bind_param($listTypes, ...$listParams);
$stmt->execute();
$result = $stmt->get_result();

include __DIR__ . '/../includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h3 class="mb-0"><i class="bi bi-list"></i> All Complaints <span class="badge bg-secondary fs-6"><?php echo $totalRows; ?></span></h3>
  <form method="POST" action="export.php" class="m-0">
    <?php echo csrfField(); ?>
    <?php foreach ($active as $k => $v): ?>
      <input type="hidden" name="<?php echo e($k); ?>" value="<?php echo e($v); ?>">
    <?php endforeach; ?>
    <button type="submit" class="btn btn-outline-success btn-sm" data-testid="export-csv-btn">
      <i class="bi bi-download"></i> Export CSV
    </button>
  </form>
</div>

<form method="GET" class="card p-3 mb-3">
  <div class="row g-2">
    <div class="col-12 col-sm-6 col-md-2">
      <label for="filter-status" class="form-label small mb-1">Status</label>
      <select id="filter-status" name="status" class="form-select form-select-sm" data-testid="filter-status">
        <option value="">All Status</option>
        <?php foreach (['Pending', 'Under Review', 'In Progress', 'Resolved', 'Rejected'] as $st): ?>
          <option value="<?php echo e($st); ?>" <?php echo (($active['status'] ?? '') === $st) ? 'selected' : ''; ?>><?php echo e($st); ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-12 col-sm-6 col-md-2">
      <label for="filter-priority" class="form-label small mb-1">Priority</label>
      <select id="filter-priority" name="priority" class="form-select form-select-sm" data-testid="filter-priority">
        <option value="">All Priority</option>
        <?php foreach (['High', 'Medium', 'Low'] as $pr): ?>
          <option value="<?php echo e($pr); ?>" <?php echo (($active['priority'] ?? '') === $pr) ? 'selected' : ''; ?>><?php echo e($pr); ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-12 col-sm-6 col-md-2">
      <label for="filter-role" class="form-label small mb-1">Role</label>
      <select id="filter-role" name="role" class="form-select form-select-sm" data-testid="filter-role">
        <option value="">All Roles</option>
        <option value="student" <?php echo (($active['role'] ?? '') === 'student') ? 'selected' : ''; ?>>Student</option>
        <option value="teacher" <?php echo (($active['role'] ?? '') === 'teacher') ? 'selected' : ''; ?>>Teacher</option>
      </select>
    </div>
    <div class="col-6 col-md-2">
      <label for="filter-from" class="form-label small mb-1">From</label>
      <input id="filter-from" type="date" name="date_from" class="form-control form-control-sm" value="<?php echo e($active['date_from'] ?? ''); ?>">
    </div>
    <div class="col-6 col-md-2">
      <label for="filter-to" class="form-label small mb-1">To</label>
      <input id="filter-to" type="date" name="date_to" class="form-control form-control-sm" value="<?php echo e($active['date_to'] ?? ''); ?>">
    </div>
    <div class="col-12 col-md-2">
      <label for="filter-q" class="form-label small mb-1">Search</label>
      <input id="filter-q" type="text" name="q" class="form-control form-control-sm" placeholder="ID or title" value="<?php echo e($active['q'] ?? ''); ?>">
    </div>
  </div>
  <div class="mt-2 d-flex flex-wrap gap-2">
    <button type="submit" class="btn btn-primary btn-sm" data-testid="filter-submit"><i class="bi bi-funnel"></i> Filter</button>
    <a href="complaints.php" class="btn btn-secondary btn-sm">Reset</a>
  </div>
</form>

<div class="table-responsive">
  <table class="table table-bordered table-hover bg-white align-middle" data-testid="admin-complaints-table">
    <thead class="table-dark">
      <tr>
        <th>Tracking ID</th>
        <th>Title</th>
        <th>Submitted By</th>
        <th>Category</th>
        <th>Priority</th>
        <th>Status</th>
        <th>Date</th>
        <th>Action</th>
      </tr>
    </thead>
    <tbody>
      <?php if ($result->num_rows === 0): ?>
        <tr><td colspan="8" class="text-center text-muted py-4">No complaints found.</td></tr>
      <?php endif; ?>
      <?php while ($row = $result->fetch_assoc()): ?>
      <tr data-testid="admin-complaint-row-<?php echo (int)$row['complaint_id']; ?>">
        <td><strong><?php echo e($row['tracking_id']); ?></strong></td>
        <td><?php echo e($row['title']); ?></td>
        <td>
          <?php if ((int)$row['is_anonymous'] === 1): ?>
            <span class="badge bg-dark">Anonymous</span>
          <?php else: ?>
            <?php echo e($row['full_name'] ?? 'Unknown'); ?> <span class="badge bg-secondary"><?php echo e(ucfirst((string)($row['role'] ?? ''))); ?></span>
          <?php endif; ?>
        </td>
        <td><?php echo e($row['category_name'] ?? 'Uncategorized'); ?></td>
        <td><?php echo getPriorityBadge((string)$row['priority']); ?></td>
        <td><?php echo getStatusBadge((string)$row['status']); ?></td>
        <td><?php echo e(date('d M Y', strtotime((string)$row['created_at']))); ?></td>
        <td class="text-nowrap"><a href="view_complaint.php?id=<?php echo (int)$row['complaint_id']; ?>" class="btn btn-sm btn-info"><i class="bi bi-eye"></i> View</a></td>
      </tr>
      <?php endwhile; ?>
    </tbody>
  </table>
</div>

<?php if ($totalPages > 1): ?>
  <nav aria-label="Complaints pagination">
    <ul class="pagination justify-content-center">
      <?php
      $prevQuery = http_build_query(array_merge($active, ['page' => $page - 1]));
      $nextQuery = http_build_query(array_merge($active, ['page' => $page + 1]));
      ?>
      <li class="page-item <?php echo ($page <= 1) ? 'disabled' : ''; ?>">
        <a class="page-link" href="?<?php echo e($prevQuery); ?>">Previous</a>
      </li>
      <?php for ($p = 1; $p <= $totalPages; $p++): ?>
        <?php $pQuery = http_build_query(array_merge($active, ['page' => $p])); ?>
        <li class="page-item <?php echo ($p === $page) ? 'active' : ''; ?>">
          <a class="page-link" href="?<?php echo e($pQuery); ?>"><?php echo $p; ?></a>
        </li>
      <?php endfor; ?>
      <li class="page-item <?php echo ($page >= $totalPages) ? 'disabled' : ''; ?>">
        <a class="page-link" href="?<?php echo e($nextQuery); ?>">Next</a>
      </li>
    </ul>
  </nav>
<?php endif; ?>

<?php include __DIR__ . '/../includes/footer.php'; ?>
