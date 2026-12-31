<?php
require_once __DIR__ . '/_common.php';

$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 10;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $returnPage = max(1, (int)($_POST['return_page'] ?? $page));
    $redirectUrl = $basePath . '/teacher/enroll-requests.php?page=' . $returnPage;

    if (!verify_csrf((string)($_POST['csrf_token'] ?? ''))) {
        set_flash('error', 'Invalid or expired security token. Please try again.');
        redirect_to($redirectUrl);
    }

    $decision = strtolower((string)($_POST['decision'] ?? ''));
    $enrollmentId = (int)($_POST['enrollment_id'] ?? 0);
    $statusMap = [
        'approve' => 'approved',
        'approved' => 'approved',
        'reject' => 'rejected',
        'rejected' => 'rejected',
        'pending' => 'pending',
    ];
    if (isset($statusMap[$decision]) && $enrollmentId > 0) {
        try {
            $stmt = $pdo->prepare(
                'UPDATE enrollments e
                 JOIN classes c ON c.class_id = e.class_id
                 SET e.transaction_status = ?
                 WHERE e.enrollment_id = ? AND c.main_teacher_id = ?'
            );
            $stmt->execute([$statusMap[$decision], $enrollmentId, $teacherId]);
            if ($stmt->rowCount() > 0) {
                set_flash('success', 'Enrollment status updated to ' . $statusMap[$decision] . '.');
            } else {
                set_flash('error', 'Enrollment not found or status unchanged.');
            }
        } catch (PDOException $ex) {
            error_log('Teacher enrollment decision failed: ' . $ex->getMessage());
            set_flash('error', 'Unable to update enrollment status.');
        }
    } else {
        set_flash('error', 'Invalid enrollment request.');
    }
    redirect_to($redirectUrl);
}

$flash = get_flash();
$requests = [];
$totalRows = 0;
$pendingCount = 0;
$totalPages = 1;

try {
    $countStmt = $pdo->prepare(
        "SELECT
            COUNT(*) AS total,
            COALESCE(SUM(LOWER(COALESCE(e.transaction_status, 'pending')) = 'pending'), 0) AS pending
         FROM enrollments e
         JOIN classes c ON c.class_id = e.class_id
         WHERE c.main_teacher_id = ?"
    );
    $countStmt->execute([$teacherId]);
    $counts = $countStmt->fetch(PDO::FETCH_ASSOC);
    $totalRows = (int)($counts['total'] ?? 0);
    $pendingCount = (int)($counts['pending'] ?? 0);
    $totalPages = max(1, (int)ceil($totalRows / $perPage));
    $page = clamp_page($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    $stmt = $pdo->prepare(
        "SELECT e.enrollment_id, e.enrollment_date, e.user_id, e.transaction_status,
                e.transaction_screenshot, u.full_name, c.class_id, c.class_name, c.year
         FROM enrollments e
         JOIN classes c ON c.class_id = e.class_id
         LEFT JOIN users u ON u.user_id = e.user_id
         WHERE c.main_teacher_id = :teacher_id
         ORDER BY (LOWER(COALESCE(e.transaction_status, 'pending')) = 'pending') DESC,
                  e.enrollment_date DESC,
                  e.enrollment_id DESC
         LIMIT :limit OFFSET :offset"
    );
    $stmt->bindValue(':teacher_id', $teacherId, PDO::PARAM_INT);
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $requests = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $ex) {
    error_log('Teacher enrollment requests fetch failed: ' . $ex->getMessage());
}

$pageTitle = 'Enrollment Requests';
include __DIR__ . '/layout/header.php';
include __DIR__ . '/layout/sidebar.php';
?>
    <main>
        <div style="display:flex; align-items:center; gap:12px; justify-content:space-between; flex-wrap:wrap; margin-bottom:12px;">
            <h1 style="margin:0;">Enrollment Requests</h1>
            <div style="display:flex; gap:8px; align-items:center;">
                <?php if ($pendingCount > 0): ?>
                    <span class="pill pill-red">Pending (all pages): <?php echo e($pendingCount); ?></span>
                <?php endif; ?>
                <a class="button" href="<?php echo e($basePath . '/teacher/manage-class.php'); ?>">Back to Classes</a>
            </div>
        </div>

        <?php if ($flash): ?>
            <div class="flash <?php echo $flash['type'] === 'success' ? 'flash-success' : 'flash-error'; ?>" data-flash>
                <?php echo e($flash['message']); ?>
            </div>
        <?php endif; ?>

        <div class="card">
            <?php if (!empty($requests)): ?>
                <div style="overflow-x:auto;">
                    <table>
                        <thead>
                            <tr>
                                <th>Student</th>
                                <th>Class</th>
                                <th>Year</th>
                                <th>Status</th>
                                <th>Requested On</th>
                                <th>Receipt</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($requests as $req): ?>
                                <?php
                                    $status = strtolower((string)($req['transaction_status'] ?? 'pending'));
                                    $pillClass = 'pill';
                                    $rowColor = '#fff';
                                    if ($status === 'pending') { $rowColor = '#fef2f2'; $pillClass = 'pill pill-red'; }
                                    elseif ($status === 'approved') { $rowColor = '#ecfdf3'; $pillClass = 'pill pill-green'; }
                                    elseif ($status === 'rejected') { $rowColor = '#fff7ed'; $pillClass = 'pill pill-yellow'; }
                                    $receiptUrl = safe_url($req['transaction_screenshot'] ?? null, $basePath, true);
                                    $dateText = !empty($req['enrollment_date']) ? date('M d, Y', strtotime((string)$req['enrollment_date'])) : '-';
                                ?>
                                <tr style="background:<?php echo $rowColor; ?>;">
                                    <td><?php echo e($req['full_name'] ?: 'Student #' . $req['user_id']); ?></td>
                                    <td><?php echo e($req['class_name']); ?></td>
                                    <td><?php echo e($req['year']); ?></td>
                                    <td><span class="<?php echo e($pillClass); ?>"><?php echo e(ucfirst($status)); ?></span></td>
                                    <td><?php echo e($dateText); ?></td>
                                    <td>
                                        <?php if ($receiptUrl !== null): ?>
                                            <a class="button" style="background:#0ea5e9;" href="<?php echo e($receiptUrl); ?>" target="_blank" rel="noopener">View</a>
                                        <?php else: ?>
                                            <span class="muted">None</span>
                                        <?php endif; ?>
                                    </td>
                                    <td style="display:flex; gap:6px; flex-wrap:wrap; align-items:center;">
                                        <?php if ($status === 'pending'): ?>
                                            <form method="post" style="margin:0;">
                                                <?php echo csrf_field(); ?>
                                                <input type="hidden" name="enrollment_id" value="<?php echo (int)$req['enrollment_id']; ?>">
                                                <input type="hidden" name="return_page" value="<?php echo (int)$page; ?>">
                                                <input type="hidden" name="decision" value="approve">
                                                <button type="submit" class="button" style="background:#10b981;">Approve</button>
                                            </form>
                                            <form method="post" style="margin:0;">
                                                <?php echo csrf_field(); ?>
                                                <input type="hidden" name="enrollment_id" value="<?php echo (int)$req['enrollment_id']; ?>">
                                                <input type="hidden" name="return_page" value="<?php echo (int)$page; ?>">
                                                <input type="hidden" name="decision" value="reject">
                                                <button type="submit" class="button button-danger">Reject</button>
                                            </form>
                                        <?php endif; ?>
                                        <form method="post" style="margin:0; display:flex; gap:6px; align-items:center;">
                                            <?php echo csrf_field(); ?>
                                            <input type="hidden" name="enrollment_id" value="<?php echo (int)$req['enrollment_id']; ?>">
                                            <input type="hidden" name="return_page" value="<?php echo (int)$page; ?>">
                                            <select name="decision" style="padding:8px 10px; border:1px solid #d1d5db; border-radius:8px; font-size:13px;">
                                                <option value="pending" <?php echo $status === 'pending' ? 'selected' : ''; ?>>Pending</option>
                                                <option value="approved" <?php echo $status === 'approved' ? 'selected' : ''; ?>>Approved</option>
                                                <option value="rejected" <?php echo $status === 'rejected' ? 'selected' : ''; ?>>Rejected</option>
                                            </select>
                                            <button type="submit" class="button">Update</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php
                    echo render_pagination($page, $totalPages, static function (int $p) use ($basePath): string {
                        return $basePath . '/teacher/enroll-requests.php?page=' . $p;
                    });
                ?>
            <?php else: ?>
                <p class="muted" style="margin:0;">No enrollment requests found.</p>
            <?php endif; ?>
        </div>
    </main>
<?php include __DIR__ . '/layout/footer.php'; ?>
