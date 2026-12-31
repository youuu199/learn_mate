<?php
require_once __DIR__ . '/_common.php';

$totalUsers = $totalStudents = $totalTeachers = $totalAdmins = 0;
$totalClasses = $pendingEnrollments = $totalEnrollments = 0;
$totalAssignments = $totalQuizzes = $totalMaterials = $totalAnnouncements = $totalLessons = $pendingFeedback = 0;
$recentEnrollments = $recentClasses = $recentUsers = [];
$loadError = '';

try {
    $userCounts = $pdo->query(
        "SELECT
            COUNT(*) AS total,
            COALESCE(SUM(role = 'student'), 0) AS students,
            COALESCE(SUM(role = 'teacher'), 0) AS teachers,
            COALESCE(SUM(role = 'admin'), 0) AS admins
         FROM users"
    )->fetch(PDO::FETCH_ASSOC);
    $totalUsers = (int)($userCounts['total'] ?? 0);
    $totalStudents = (int)($userCounts['students'] ?? 0);
    $totalTeachers = (int)($userCounts['teachers'] ?? 0);
    $totalAdmins = (int)($userCounts['admins'] ?? 0);

    $totalClasses = (int)$pdo->query('SELECT COUNT(*) FROM classes')->fetchColumn();

    $enrollCounts = $pdo->query(
        "SELECT
            COUNT(*) AS total,
            COALESCE(SUM(LOWER(COALESCE(transaction_status, 'pending')) = 'pending'), 0) AS pending
         FROM enrollments"
    )->fetch(PDO::FETCH_ASSOC);
    $totalEnrollments = (int)($enrollCounts['total'] ?? 0);
    $pendingEnrollments = (int)($enrollCounts['pending'] ?? 0);

    $contentCounts = $pdo->query(
        "SELECT
            (SELECT COUNT(*) FROM assignments) AS assignments,
            (SELECT COUNT(*) FROM quizzes) AS quizzes,
            (SELECT COUNT(*) FROM learning_materials) AS materials,
            (SELECT COUNT(*) FROM announcements) AS announcements,
            (SELECT COUNT(*) FROM lessons) AS lessons,
            (SELECT COUNT(*) FROM feedback WHERE status = 'pending') AS pending_feedback"
    )->fetch(PDO::FETCH_ASSOC);
    $totalAssignments = (int)($contentCounts['assignments'] ?? 0);
    $totalQuizzes = (int)($contentCounts['quizzes'] ?? 0);
    $totalMaterials = (int)($contentCounts['materials'] ?? 0);
    $totalAnnouncements = (int)($contentCounts['announcements'] ?? 0);
    $totalLessons = (int)($contentCounts['lessons'] ?? 0);
    $pendingFeedback = (int)($contentCounts['pending_feedback'] ?? 0);

    $stmt = $pdo->query(
        "SELECT e.enrollment_id, e.enrollment_date, e.transaction_status,
                u.user_id, u.full_name, c.class_name, c.year
         FROM enrollments e
         JOIN classes c ON c.class_id = e.class_id
         LEFT JOIN users u ON u.user_id = e.user_id
         ORDER BY (LOWER(COALESCE(e.transaction_status, 'pending')) = 'pending') DESC, e.enrollment_id DESC
         LIMIT 6"
    );
    $recentEnrollments = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->query(
        "SELECT c.class_id, c.class_name, c.year, COUNT(e.enrollment_id) AS students
         FROM classes c
         LEFT JOIN enrollments e ON e.class_id = c.class_id
         GROUP BY c.class_id, c.class_name, c.year
         ORDER BY c.class_id DESC
         LIMIT 6"
    );
    $recentClasses = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->query(
        "SELECT user_id, full_name, role, created_at
         FROM users
         ORDER BY created_at DESC, user_id DESC
         LIMIT 6"
    );
    $recentUsers = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $ex) {
    error_log('Admin dashboard stats failed: ' . $ex->getMessage());
    $loadError = 'Unable to load dashboard statistics right now.';
}

$pageTitle = 'Admin Dashboard';
include __DIR__ . '/layout/header.php';
include __DIR__ . '/layout/sidebar.php';
?>
    <main>
        <div style="margin-bottom:16px;">
            <p class="muted" style="margin:0;">Control panel</p>
            <h1 style="margin:0;">Admin Dashboard</h1>
        </div>

        <?php if ($loadError !== ''): ?>
            <div class="flash flash-error"><?php echo e($loadError); ?></div>
        <?php endif; ?>

        <div class="grid cards-3" style="margin-bottom:16px;">
            <div class="card">
                <p class="muted" style="margin:0;">Total Users</p>
                <h2 style="margin:4px 0 0;"><?php echo e($totalUsers); ?></h2>
                <div class="muted" style="font-size:12px;">Admins: <?php echo e($totalAdmins); ?> &bull; Teachers: <?php echo e($totalTeachers); ?> &bull; Students: <?php echo e($totalStudents); ?></div>
            </div>
            <div class="card">
                <p class="muted" style="margin:0;">Classes</p>
                <h2 style="margin:4px 0 0;"><?php echo e($totalClasses); ?></h2>
                <div class="muted" style="font-size:12px;">Enrollments: <?php echo e($totalEnrollments); ?> | Pending: <?php echo e($pendingEnrollments); ?></div>
            </div>
            <div class="card">
                <p class="muted" style="margin:0;">Content</p>
                <h2 style="margin:4px 0 0;"><?php echo e($totalAssignments + $totalQuizzes + $totalMaterials + $totalAnnouncements + $totalLessons); ?></h2>
                <div class="muted" style="font-size:12px;">Lessons: <?php echo e($totalLessons); ?> &bull; Assignments: <?php echo e($totalAssignments); ?> &bull; Quizzes: <?php echo e($totalQuizzes); ?> &bull; Materials: <?php echo e($totalMaterials); ?> &bull; Announcements: <?php echo e($totalAnnouncements); ?></div>
                <?php if ($pendingFeedback > 0): ?>
                    <div style="margin-top:6px;">
                        <a class="pill pill-yellow" href="<?php echo e($basePath . '/admin/content.php?tab=feedback'); ?>"><?php echo e($pendingFeedback); ?> pending feedback</a>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="section two-col">
            <div class="card">
                <div class="row" style="margin-bottom:8px;">
                    <h3 style="margin:0;">Latest Enrollments</h3>
                    <span class="muted"><?php echo e(count($recentEnrollments)); ?> items</span>
                </div>
                <?php if ($recentEnrollments): ?>
                    <div style="overflow-x:auto;">
                        <table>
                            <thead>
                                <tr>
                                    <th>Student</th>
                                    <th>Class</th>
                                    <th>Status</th>
                                    <th>Date</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($recentEnrollments as $en): ?>
                                    <?php
                                        $status = strtolower((string)($en['transaction_status'] ?? 'pending'));
                                        $label = ucfirst($status);
                                        $pillClass = 'pill';
                                        if ($status === 'pending') $pillClass = 'pill pill-red';
                                        elseif ($status === 'approved') $pillClass = 'pill pill-green';
                                        elseif ($status === 'rejected') $pillClass = 'pill pill-yellow';
                                        $displayName = $en['full_name'] ?: ('User #' . $en['user_id']);
                                        $classText = $en['class_name'] . (!empty($en['year']) ? ' - Year ' . $en['year'] : '');
                                        $dateText = !empty($en['enrollment_date']) ? date('M d, Y', strtotime((string)$en['enrollment_date'])) : '-';
                                    ?>
                                    <tr>
                                        <td><?php echo e($displayName); ?></td>
                                        <td><?php echo e($classText); ?></td>
                                        <td><span class="<?php echo e($pillClass); ?>"><?php echo e($label); ?></span></td>
                                        <td><?php echo e($dateText); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <p class="muted" style="margin:0;">No recent enrollments.</p>
                <?php endif; ?>
            </div>

            <div class="card">
                <div class="row" style="margin-bottom:8px;">
                    <h3 style="margin:0;">Recent Classes</h3>
                    <span class="muted"><?php echo e(count($recentClasses)); ?> items</span>
                </div>
                <?php if ($recentClasses): ?>
                    <div style="overflow-x:auto;">
                        <table>
                            <thead>
                                <tr>
                                    <th>Class</th>
                                    <th>Year</th>
                                    <th>Students</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($recentClasses as $c): ?>
                                    <tr>
                                        <td><?php echo e($c['class_name']); ?></td>
                                        <td><?php echo e($c['year'] ?? '-'); ?></td>
                                        <td><?php echo e($c['students']); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <p class="muted" style="margin:0;">No classes found.</p>
                <?php endif; ?>
            </div>
        </div>

        <div class="section card">
            <div class="row" style="margin-bottom:8px;">
                <h3 style="margin:0;">Recent Users</h3>
                <span class="muted"><?php echo e(count($recentUsers)); ?> items</span>
            </div>
            <?php if ($recentUsers): ?>
                <div style="overflow-x:auto;">
                    <table>
                        <thead>
                            <tr>
                                <th>User</th>
                                <th>Role</th>
                                <th>ID</th>
                                <th>Created</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($recentUsers as $u): ?>
                                <tr>
                                    <td><?php echo e($u['full_name'] ?: ('User #' . $u['user_id'])); ?></td>
                                    <td><?php echo e(!empty($u['role']) ? ucfirst((string)$u['role']) : '-'); ?></td>
                                    <td><?php echo e($u['user_id']); ?></td>
                                    <td><?php echo e(!empty($u['created_at']) ? date('M d, Y', strtotime((string)$u['created_at'])) : '-'); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <p class="muted" style="margin:0;">No users found.</p>
            <?php endif; ?>
        </div>
    </main>
<?php include __DIR__ . '/layout/footer.php'; ?>
