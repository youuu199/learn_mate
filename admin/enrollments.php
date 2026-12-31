<?php
require_once __DIR__ . '/_common.php';

$pageTitle = 'Enrollments';

$statusFilter = strtolower((string)($_GET['status'] ?? ''));
if (!in_array($statusFilter, ['', 'pending', 'approved', 'rejected'], true)) {
    $statusFilter = '';
}
$search = trim((string)($_GET['search'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 10;
$loadError = '';

$redirectUrl = $basePath . '/admin/enrollments.php?' . http_build_query([
    'status' => $statusFilter,
    'search' => $search,
    'page' => $page,
]);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'update_status') {
    if (!verify_csrf((string)($_POST['csrf_token'] ?? ''))) {
        set_flash('error', 'Invalid or expired security token. Please try again.');
        redirect_to($redirectUrl);
    }

    $enrollmentId = (int)($_POST['enrollment_id'] ?? 0);
    $decision = strtolower((string)($_POST['decision'] ?? ''));
    $map = [
        'approve' => 'approved',
        'approved' => 'approved',
        'reject' => 'rejected',
        'rejected' => 'rejected',
        'pending' => 'pending',
    ];
    if ($enrollmentId > 0 && isset($map[$decision])) {
        try {
            $stmt = $pdo->prepare('UPDATE enrollments SET transaction_status = ? WHERE enrollment_id = ?');
            $stmt->execute([$map[$decision], $enrollmentId]);
            if ($stmt->rowCount() > 0) {
                set_flash('success', 'Enrollment status updated to ' . $map[$decision] . '.');
            } else {
                set_flash('error', 'Enrollment not found or status unchanged.');
            }
        } catch (PDOException $ex) {
            error_log('Admin enrollment update failed: ' . $ex->getMessage());
            set_flash('error', 'Unable to update enrollment status.');
        }
    } else {
        set_flash('error', 'Invalid request.');
    }
    redirect_to($redirectUrl);
}

$flash = get_flash();

$pendingCount = $totalCount = 0;
try {
    $counts = $pdo->query(
        "SELECT
            COUNT(*) AS total,
            COALESCE(SUM(LOWER(COALESCE(transaction_status, 'pending')) = 'pending'), 0) AS pending
         FROM enrollments"
    )->fetch(PDO::FETCH_ASSOC);
    $totalCount = (int)($counts['total'] ?? 0);
    $pendingCount = (int)($counts['pending'] ?? 0);
} catch (PDOException $ex) {
    error_log('Admin enrollment count failed: ' . $ex->getMessage());
}

$rows = [];
$totalRows = 0;
$totalPages = 1;
try {
    $where = [];
    $params = [];
    if ($statusFilter !== '') {
        $where[] = "LOWER(COALESCE(e.transaction_status, 'pending')) = :status";
        $params[':status'] = $statusFilter;
    }
    if ($search !== '') {
        $where[] = '(COALESCE(u.full_name, "") LIKE :s1 OR COALESCE(u.email, "") LIKE :s2 OR c.class_name LIKE :s3)';
        $like = '%' . $search . '%';
        $params[':s1'] = $like;
        $params[':s2'] = $like;
        $params[':s3'] = $like;
    }
    $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

    $countStmt = $pdo->prepare(
        "SELECT COUNT(*)
         FROM enrollments e
         JOIN classes c ON c.class_id = e.class_id
         LEFT JOIN users u ON u.user_id = e.user_id
         {$whereSql}"
    );
    foreach ($params as $key => $val) {
        $countStmt->bindValue($key, $val, PDO::PARAM_STR);
    }
    $countStmt->execute();
    $totalRows = (int)$countStmt->fetchColumn();
    $totalPages = max(1, (int)ceil($totalRows / $perPage));
    $page = clamp_page($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    $stmt = $pdo->prepare(
        "SELECT e.enrollment_id, e.enrollment_date, e.transaction_status, e.transaction_screenshot,
                u.full_name, u.email, c.class_name, c.year
         FROM enrollments e
         JOIN classes c ON c.class_id = e.class_id
         LEFT JOIN users u ON u.user_id = e.user_id
         {$whereSql}
         ORDER BY (LOWER(COALESCE(e.transaction_status, 'pending')) = 'pending') DESC, e.enrollment_id DESC
         LIMIT :limit OFFSET :offset"
    );
    foreach ($params as $key => $val) {
        $stmt->bindValue($key, $val, PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $ex) {
    error_log('Admin enrollments fetch failed: ' . $ex->getMessage());
    $loadError = 'Unable to load enrollments right now.';
}

include __DIR__ . '/layout/header.php';
include __DIR__ . '/layout/sidebar.php';
?>
    <main>
        <div style="margin-bottom:12px;">
            <p class="muted" style="margin:0;">Admin / Enrollments</p>
            <h1 style="margin:0;">Enrollment Oversight</h1>
        </div>

        <div class="grid cards-3" style="margin-bottom:14px;">
            <div class="card">
                <p class="muted" style="margin:0;">Total enrollments</p>
                <h2 style="margin:4px 0 0;"><?php echo e($totalCount); ?></h2>
            </div>
            <div class="card">
                <p class="muted" style="margin:0;">Pending</p>
                <h2 style="margin:4px 0 0;"><?php echo e($pendingCount); ?></h2>
            </div>
        </div>

        <?php if ($flash): ?>
            <div class="flash <?php echo $flash['type'] === 'success' ? 'flash-success' : 'flash-error'; ?>" data-flash>
                <?php echo e($flash['message']); ?>
            </div>
        <?php endif; ?>

        <div class="card" style="margin-bottom:14px;">
            <form method="get" style="display:flex; gap:10px; align-items:flex-end; flex-wrap:wrap;">
                <div style="display:flex; flex-direction:column; gap:4px; min-width:160px;">
                    <label class="muted" style="font-size:12px;">Status</label>
                    <select name="status" style="padding:8px 10px; border:1px solid #d1d5db; border-radius:8px;">
                        <option value="">All</option>
                        <option value="pending" <?php echo $statusFilter === 'pending' ? 'selected' : ''; ?>>Pending</option>
                        <option value="approved" <?php echo $statusFilter === 'approved' ? 'selected' : ''; ?>>Approved</option>
                        <option value="rejected" <?php echo $statusFilter === 'rejected' ? 'selected' : ''; ?>>Rejected</option>
                    </select>
                </div>
                <div style="display:flex; flex-direction:column; gap:4px; flex:1; min-width:220px;">
                    <label class="muted" style="font-size:12px;">Search (student/class)</label>
                    <input type="text" name="search" value="<?php echo e($search); ?>" placeholder="Search..." style="padding:8px 10px; border:1px solid #d1d5db; border-radius:8px;">
                </div>
                <div style="display:flex; gap:8px; align-items:center;">
                    <button class="button" type="submit">Filter</button>
                    <a class="button" style="background:#6b7280;" href="<?php echo e($basePath . '/admin/enrollments.php'); ?>">Reset</a>
                </div>
            </form>
        </div>

        <div class="card">
            <div class="row" style="margin-bottom:8px;">
                <h3 style="margin:0;">Enrollment Requests</h3>
                <span class="muted"><?php echo e($totalRows); ?> total</span>
            </div>
            <?php if ($loadError !== ''): ?>
                <p class="muted" style="margin:0; color:#b91c1c;"><?php echo e($loadError); ?></p>
            <?php elseif ($rows): ?>
                <div style="overflow-x:auto;">
                    <table>
                        <thead>
                            <tr>
                                <th>Student</th>
                                <th>Email</th>
                                <th>Class</th>
                                <th>Status</th>
                                <th>Receipt</th>
                                <th>Date</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($rows as $r): ?>
                                <?php
                                    $status = strtolower((string)($r['transaction_status'] ?? 'pending'));
                                    $label = ucfirst($status);
                                    $pillClass = 'pill';
                                    if ($status === 'pending') $pillClass = 'pill pill-red';
                                    elseif ($status === 'approved') $pillClass = 'pill pill-green';
                                    elseif ($status === 'rejected') $pillClass = 'pill pill-yellow';
                                    $receiptHref = safe_url($r['transaction_screenshot'] ?? null, $basePath, true);
                                    $dateText = !empty($r['enrollment_date']) ? date('M d, Y', strtotime((string)$r['enrollment_date'])) : '-';
                                ?>
                                <tr>
                                    <td><?php echo e($r['full_name'] ?: 'Student'); ?></td>
                                    <td><?php echo e($r['email'] ?? ''); ?></td>
                                    <td><?php echo e($r['class_name'] . ' - Year ' . $r['year']); ?></td>
                                    <td><span class="<?php echo e($pillClass); ?>"><?php echo e($label); ?></span></td>
                                    <td>
                                        <?php if ($receiptHref !== null): ?>
                                            <a class="button" style="background:#0ea5e9;" href="<?php echo e($receiptHref); ?>" target="_blank" rel="noopener">View</a>
                                        <?php else: ?>
                                            <span class="muted">None</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo e($dateText); ?></td>
                                    <td style="display:flex; gap:6px; flex-wrap:wrap;">
                                        <form method="post" action="<?php echo e($redirectUrl); ?>" style="margin:0;">
                                            <?php echo csrf_field(); ?>
                                            <input type="hidden" name="action" value="update_status">
                                            <input type="hidden" name="enrollment_id" value="<?php echo (int)$r['enrollment_id']; ?>">
                                            <input type="hidden" name="decision" value="approve">
                                            <button type="submit" class="button" style="background:#10b981;">Approve</button>
                                        </form>
                                        <form method="post" action="<?php echo e($redirectUrl); ?>" style="margin:0;">
                                            <?php echo csrf_field(); ?>
                                            <input type="hidden" name="action" value="update_status">
                                            <input type="hidden" name="enrollment_id" value="<?php echo (int)$r['enrollment_id']; ?>">
                                            <input type="hidden" name="decision" value="reject">
                                            <button type="submit" class="button button-danger">Reject</button>
                                        </form>
                                        <form method="post" action="<?php echo e($redirectUrl); ?>" style="margin:0;">
                                            <?php echo csrf_field(); ?>
                                            <input type="hidden" name="action" value="update_status">
                                            <input type="hidden" name="enrollment_id" value="<?php echo (int)$r['enrollment_id']; ?>">
                                            <input type="hidden" name="decision" value="pending">
                                            <button type="submit" class="button" style="background:#6b7280;">Mark Pending</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php
                    echo render_pagination($page, $totalPages, static function (int $p) use ($basePath, $statusFilter, $search): string {
                        return $basePath . '/admin/enrollments.php?' . http_build_query([
                            'status' => $statusFilter,
                            'search' => $search,
                            'page' => $p,
                        ]);
                    });
                ?>
            <?php else: ?>
                <p class="muted" style="margin:0;">No enrollments match this filter.</p>
            <?php endif; ?>
        </div>
    </main>
<?php include __DIR__ . '/layout/footer.php'; ?>
