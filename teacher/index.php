<?php
require_once __DIR__ . '/_common.php';

$assignedClasses = $totalStudents = $pendingEnroll = 0;
$classRows = $assignments = $quizzes = $materials = $lessons = $announcements = [];
$loadError = '';

try {
    $stmt = $pdo->prepare(
        "SELECT
            (SELECT COUNT(*) FROM classes WHERE main_teacher_id = :t1) AS classes,
            (SELECT COUNT(DISTINCT e.user_id)
             FROM classes c
             JOIN enrollments e ON e.class_id = c.class_id
             WHERE c.main_teacher_id = :t2
               AND LOWER(COALESCE(e.transaction_status, 'pending')) = 'approved') AS students,
            (SELECT COUNT(*)
             FROM classes c
             JOIN enrollments e ON e.class_id = c.class_id
             WHERE c.main_teacher_id = :t3
               AND LOWER(COALESCE(e.transaction_status, 'pending')) = 'pending') AS pending_enroll"
    );
    $stmt->execute([':t1' => $teacherId, ':t2' => $teacherId, ':t3' => $teacherId]);
    $summary = $stmt->fetch(PDO::FETCH_ASSOC);
    $assignedClasses = (int)($summary['classes'] ?? 0);
    $totalStudents = (int)($summary['students'] ?? 0);
    $pendingEnroll = (int)($summary['pending_enroll'] ?? 0);

    $stmt = $pdo->prepare(
        "SELECT c.class_id, c.class_name, COUNT(e.enrollment_id) AS student_count
         FROM classes c
         LEFT JOIN enrollments e
           ON e.class_id = c.class_id
          AND LOWER(COALESCE(e.transaction_status, 'pending')) = 'approved'
         WHERE c.main_teacher_id = ?
         GROUP BY c.class_id, c.class_name
         ORDER BY c.class_name ASC"
    );
    $stmt->execute([$teacherId]);
    $classRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare(
        'SELECT a.assignment_id, a.title, a.due_date, c.class_id, c.class_name
         FROM assignments a
         JOIN classes c ON c.class_id = a.class_id
         WHERE c.main_teacher_id = ?
         ORDER BY a.due_date IS NULL, a.due_date ASC, a.assignment_id DESC
         LIMIT 6'
    );
    $stmt->execute([$teacherId]);
    $assignments = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare(
        'SELECT q.quiz_id, q.title, q.due_date, c.class_name
         FROM quizzes q
         JOIN classes c ON c.class_id = q.class_id
         WHERE c.main_teacher_id = ?
         ORDER BY q.due_date IS NULL, q.due_date ASC, q.quiz_id DESC
         LIMIT 6'
    );
    $stmt->execute([$teacherId]);
    $quizzes = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare(
        'SELECT m.material_id, m.title, m.material_type, m.upload_date, c.class_name
         FROM learning_materials m
         JOIN classes c ON c.class_id = m.class_id
         WHERE c.main_teacher_id = ?
         ORDER BY m.material_id DESC
         LIMIT 6'
    );
    $stmt->execute([$teacherId]);
    $materials = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare(
        'SELECT l.lesson_id, l.lesson_title, l.lesson_date, c.class_name
         FROM lessons l
         JOIN classes c ON c.class_id = l.class_id
         WHERE c.main_teacher_id = ?
         ORDER BY l.lesson_date IS NULL, l.lesson_date ASC, l.lesson_id DESC
         LIMIT 6'
    );
    $stmt->execute([$teacherId]);
    $lessons = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare(
        'SELECT a.announcement_id, a.announcement_text, a.post_date, c.class_name
         FROM announcements a
         JOIN classes c ON c.class_id = a.class_id
         WHERE c.main_teacher_id = ?
         ORDER BY a.announcement_id DESC
         LIMIT 6'
    );
    $stmt->execute([$teacherId]);
    $announcements = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $ex) {
    error_log('Teacher dashboard failed: ' . $ex->getMessage());
    $loadError = 'Unable to load dashboard data right now.';
}

$pageTitle = 'Teacher Dashboard';
include __DIR__ . '/layout/header.php';
include __DIR__ . '/layout/sidebar.php';
?>
    <main>
        <div style="display:flex; justify-content:space-between; align-items:center; margin:0 0 12px; flex-wrap:wrap; gap:8px;">
            <div>
                <p class="muted" style="margin:0; letter-spacing:0.3px;">Welcome back</p>
                <h1 style="margin:0; font-size:28px; color:#0f172a;">Teacher Dashboard</h1>
            </div>
            <div style="display:flex; gap:10px;">
                <a class="button" href="<?php echo e($basePath . '/teacher/assignments.php'); ?>">New Assignment</a>
                <a class="button" href="<?php echo e($basePath . '/teacher/quizzes.php'); ?>">New Quiz</a>
            </div>
        </div>

        <?php if ($loadError !== ''): ?>
            <div class="flash flash-error"><?php echo e($loadError); ?></div>
        <?php endif; ?>

        <div class="grid cards-3">
            <div class="card" style="background:linear-gradient(135deg,#4f46e5,#0ea5e9); color:#fff;">
                <p class="muted" style="color:#e0e7ff; margin:0;">Assigned classes</p>
                <h2 style="margin:6px 0 0;"><?php echo e($assignedClasses); ?></h2>
            </div>
            <div class="card">
                <p class="muted" style="margin:0;">Approved students</p>
                <h2 style="margin:6px 0 0;"><?php echo e($totalStudents); ?></h2>
            </div>
            <div class="card">
                <p class="muted" style="margin:0;">Pending enrollments</p>
                <h2 style="margin:6px 0 0;"><?php echo e($pendingEnroll); ?></h2>
                <div style="margin-top:6px;">
                    <a class="button" style="background:<?php echo $pendingEnroll > 0 ? '#ef4444' : '#6b7280'; ?>;" href="<?php echo e($basePath . '/teacher/enroll-requests.php'); ?>">Review</a>
                </div>
            </div>
        </div>

        <div class="section card">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:12px;">
                <h2 style="margin:0;">My Classes</h2>
            </div>
            <?php if (!empty($classRows)): ?>
                <table>
                    <thead>
                        <tr>
                            <th>Class Name</th>
                            <th>Approved Students</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($classRows as $row): ?>
                            <tr>
                                <td><?php echo e($row['class_name']); ?></td>
                                <td><?php echo e($row['student_count']); ?></td>
                                <td>
                                    <a class="button" style="background:#0ea5e9;" href="<?php echo e($basePath . '/teacher/class-manage.php?class_id=' . urlencode((string)$row['class_id'])); ?>">Manage</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <p class="muted">No classes assigned yet.</p>
            <?php endif; ?>
        </div>

        <div class="section two-col">
            <div class="card">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
                    <h3 style="margin:0;">Assignments</h3>
                    <a class="button" href="<?php echo e($basePath . '/teacher/assignments.php'); ?>">Create</a>
                </div>
                <?php if (!empty($assignments)): ?>
                    <?php foreach ($assignments as $a): ?>
                        <div class="list-item" style="display:flex; align-items:center; justify-content:space-between; gap:10px;">
                            <div>
                                <div><strong><?php echo e($a['title']); ?></strong> <span class="muted">- <?php echo e($a['class_name']); ?></span></div>
                                <?php if (!empty($a['due_date'])): ?>
                                    <div class="muted">Due: <?php echo e($a['due_date']); ?></div>
                                <?php endif; ?>
                            </div>
                            <div style="display:flex; gap:6px; flex-wrap:wrap;">
                                <a class="button" style="background:#6b7280;" href="<?php echo e($basePath . '/teacher/assignments.php?edit=' . urlencode((string)$a['assignment_id'])); ?>">Edit</a>
                                <a class="button" href="<?php echo e($basePath . '/teacher/assignment-requests.php?class_id=' . urlencode((string)$a['class_id']) . '&assignment_id=' . urlencode((string)$a['assignment_id'])); ?>">Grade</a>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <p class="muted">No assignments yet.</p>
                <?php endif; ?>
            </div>

            <div class="card">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
                    <h3 style="margin:0;">Quizzes</h3>
                    <a class="button" href="<?php echo e($basePath . '/teacher/quizzes.php'); ?>">Create</a>
                </div>
                <?php if (!empty($quizzes)): ?>
                    <?php foreach ($quizzes as $q): ?>
                        <div class="list-item" style="display:flex; align-items:center; justify-content:space-between; gap:10px;">
                            <div>
                                <div><strong><?php echo e($q['title']); ?></strong> <span class="muted">- <?php echo e($q['class_name']); ?></span></div>
                                <?php if (!empty($q['due_date'])): ?>
                                    <div class="muted">Due: <?php echo e($q['due_date']); ?></div>
                                <?php endif; ?>
                            </div>
                            <a class="button" href="<?php echo e($basePath . '/teacher/quizzes.php?manage=' . urlencode((string)$q['quiz_id'])); ?>">Edit</a>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <p class="muted">No quizzes yet.</p>
                <?php endif; ?>
            </div>
        </div>

        <div class="section two-col">
            <div class="card">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
                    <h3 style="margin:0;">Learning Materials</h3>
                    <a class="button" href="<?php echo e($basePath . '/teacher/materials.php'); ?>">Upload</a>
                </div>
                <?php if (!empty($materials)): ?>
                    <?php foreach ($materials as $m): ?>
                        <div class="list-item">
                            <div><strong><?php echo e($m['title']); ?></strong> <span class="pill pill-blue"><?php echo e($m['material_type']); ?></span></div>
                            <div class="muted"><?php echo e($m['class_name']); ?> - Uploaded <?php echo e($m['upload_date']); ?></div>
                            <div style="margin-top:6px;">
                                <a class="button" href="<?php echo e($basePath . '/teacher/materials.php?edit=' . urlencode((string)$m['material_id'])); ?>">Edit</a>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <p class="muted">No materials uploaded yet.</p>
                <?php endif; ?>
            </div>

            <div class="card">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
                    <h3 style="margin:0;">Lessons</h3>
                    <a class="button" href="<?php echo e($basePath . '/teacher/lessons.php'); ?>">Create</a>
                </div>
                <?php if (!empty($lessons)): ?>
                    <?php foreach ($lessons as $l): ?>
                        <div class="list-item" style="display:flex; align-items:center; justify-content:space-between; gap:10px;">
                            <div>
                                <div><strong><?php echo e($l['lesson_title']); ?></strong> <span class="muted">- <?php echo e($l['class_name']); ?></span></div>
                                <?php if (!empty($l['lesson_date'])): ?>
                                    <div class="muted">Date: <?php echo e($l['lesson_date']); ?></div>
                                <?php endif; ?>
                            </div>
                            <a class="button" href="<?php echo e($basePath . '/teacher/lessons.php'); ?>">Manage</a>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <p class="muted">No lessons yet.</p>
                <?php endif; ?>
            </div>
        </div>

        <div class="section two-col">
            <div class="card">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
                    <h3 style="margin:0;">Announcements</h3>
                    <a class="button" href="<?php echo e($basePath . '/teacher/announcements.php'); ?>">Post</a>
                </div>
                <?php if (!empty($announcements)): ?>
                    <?php foreach ($announcements as $a): ?>
                        <div class="list-item">
                            <div><strong><?php echo e($a['class_name']); ?></strong> <span class="muted"><?php echo e($a['post_date']); ?></span></div>
                            <div class="muted"><?php echo nl2br(e($a['announcement_text'])); ?></div>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <p class="muted">No announcements yet.</p>
                <?php endif; ?>
            </div>

            <div class="card">
                <h3 style="margin:0 0 8px;">Reports &amp; Chats</h3>
                <p class="muted">Review assignment/quiz averages, grade distributions, and student messages.</p>
                <div style="display:flex; gap:8px; flex-wrap:wrap;">
                    <a class="button" href="<?php echo e($basePath . '/teacher/reports.php'); ?>">Open Reports</a>
                    <a class="button" style="background:#0ea5e9;" href="<?php echo e($basePath . '/teacher/messages.php'); ?>">Open Chats</a>
                </div>
            </div>
        </div>
    </main>
<?php include __DIR__ . '/layout/footer.php'; ?>
