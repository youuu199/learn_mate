<?php
require_once __DIR__ . '/_common.php';

$filterClassId = isset($_GET['class_id']) ? (int)$_GET['class_id'] : 0;
$filterAssignmentId = isset($_GET['assignment_id']) ? (int)$_GET['assignment_id'] : 0;
$search = trim((string)($_GET['search'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 15;
$totalRows = 0;
$totalPages = 1;

$redirectUrl = $basePath . '/teacher/assignment-requests.php' . (
    ($q = http_build_query(array_filter([
        'class_id' => $filterClassId > 0 ? $filterClassId : null,
        'assignment_id' => $filterAssignmentId > 0 ? $filterAssignmentId : null,
        'search' => $search !== '' ? $search : null,
        'page' => $page > 1 ? $page : null,
    ]))) !== '' ? '?' . $q : ''
);

$hasStructuredCols = table_has_column($pdo, 'assignment_submissions', 'teacher_feedback')
    && table_has_column($pdo, 'assignment_submissions', 'file_path')
    && table_has_column($pdo, 'assignment_submissions', 'student_note');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'save_grade') {
    if (!verify_csrf((string)($_POST['csrf_token'] ?? ''))) {
        set_flash('error', 'Invalid or expired security token. Please try again.');
        redirect_to($redirectUrl);
    }

    $studentId = (int)($_POST['student_id'] ?? 0);
    $assignmentId = (int)($_POST['assignment_id'] ?? 0);
    $classId = (int)($_POST['class_id'] ?? 0);
    $gradeRaw = trim((string)($_POST['grade'] ?? ''));
    $feedbackVal = trim((string)($_POST['feedback'] ?? ''));

    if ($assignmentId <= 0 || $studentId <= 0 || $classId <= 0) {
        set_flash('error', 'Assignment and student are required.');
        redirect_to($redirectUrl);
    }

    $gradeToSave = null;
    if ($gradeRaw !== '') {
        if (!is_numeric($gradeRaw)) {
            set_flash('error', 'Grade must be a number between 0 and 100.');
            redirect_to($redirectUrl);
        }
        $gradeNum = (float)$gradeRaw;
        if ($gradeNum < 0 || $gradeNum > 100) {
            set_flash('error', 'Grade must be between 0 and 100.');
            redirect_to($redirectUrl);
        }
        $gradeToSave = round($gradeNum, 2);
    }

    try {
        $stmt = $pdo->prepare(
            "SELECT 1
             FROM assignments a
             JOIN classes c ON c.class_id = a.class_id
             JOIN enrollments e ON e.class_id = c.class_id AND e.user_id = ?
             WHERE a.assignment_id = ? AND a.class_id = ? AND c.main_teacher_id = ?
               AND LOWER(COALESCE(e.transaction_status, 'pending')) = 'approved'
             LIMIT 1"
        );
        $stmt->execute([$studentId, $assignmentId, $classId, $teacherId]);
        if (!$stmt->fetchColumn()) {
            set_flash('error', 'Invalid assignment or student is not approved in this class.');
            redirect_to($redirectUrl);
        }

        $selectCols = 'submission_id, feedback' . ($hasStructuredCols ? ', file_path, student_note, teacher_feedback' : '');
        $stmt = $pdo->prepare("SELECT {$selectCols} FROM assignment_submissions WHERE assignment_id = ? AND user_id = ? LIMIT 1");
        $stmt->execute([$assignmentId, $studentId]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);

        $parts = $existing ? get_submission_parts($existing) : ['file_path' => null, 'student_note' => '', 'teacher_feedback' => ''];
        $legacyLines = [];
        if ($parts['student_note'] !== '') {
            $legacyLines[] = 'Note: ' . $parts['student_note'];
        }
        if ($parts['file_path'] !== null) {
            $legacyLines[] = 'File: ' . $parts['file_path'];
        }
        if ($feedbackVal !== '') {
            $legacyLines[] = 'Teacher feedback: ' . $feedbackVal;
        }
        $legacyFeedback = implode("\n", $legacyLines);

        if ($existing) {
            if ($hasStructuredCols) {
                $stmt = $pdo->prepare(
                    'UPDATE assignment_submissions SET grade = ?, teacher_feedback = ?, feedback = ? WHERE submission_id = ?'
                );
                $stmt->execute([
                    $gradeToSave,
                    $feedbackVal === '' ? null : $feedbackVal,
                    $legacyFeedback === '' ? null : $legacyFeedback,
                    $existing['submission_id'],
                ]);
            } else {
                $stmt = $pdo->prepare('UPDATE assignment_submissions SET grade = ?, feedback = ? WHERE submission_id = ?');
                $stmt->execute([$gradeToSave, $legacyFeedback === '' ? null : $legacyFeedback, $existing['submission_id']]);
            }
        } else {
            if ($hasStructuredCols) {
                $stmt = $pdo->prepare(
                    'INSERT INTO assignment_submissions (assignment_id, user_id, grade, teacher_feedback, feedback) VALUES (?, ?, ?, ?, ?)'
                );
                $stmt->execute([
                    $assignmentId,
                    $studentId,
                    $gradeToSave,
                    $feedbackVal === '' ? null : $feedbackVal,
                    $legacyFeedback === '' ? null : $legacyFeedback,
                ]);
            } else {
                $stmt = $pdo->prepare('INSERT INTO assignment_submissions (assignment_id, user_id, grade, feedback) VALUES (?, ?, ?, ?)');
                $stmt->execute([$assignmentId, $studentId, $gradeToSave, $legacyFeedback === '' ? null : $legacyFeedback]);
            }
        }

        set_flash('success', 'Saved grade and feedback.');
    } catch (PDOException $ex) {
        error_log('Save grade failed: ' . $ex->getMessage());
        set_flash('error', 'Could not save grade.');
    }
    redirect_to($redirectUrl);
}

$flash = get_flash();

$classOptions = [];
try {
    $stmt = $pdo->prepare('SELECT class_id, class_name, year FROM classes WHERE main_teacher_id = ? ORDER BY class_name');
    $stmt->execute([$teacherId]);
    $classOptions = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $ex) {
    error_log('Teacher classes for assignments failed: ' . $ex->getMessage());
}

$assignmentOptions = [];
try {
    $sql = 'SELECT a.assignment_id, a.title, a.class_id FROM assignments a JOIN classes c ON c.class_id = a.class_id WHERE c.main_teacher_id = ?';
    $params = [$teacherId];
    if ($filterClassId > 0) {
        $sql .= ' AND a.class_id = ?';
        $params[] = $filterClassId;
    }
    $sql .= ' ORDER BY a.assignment_id DESC';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $assignmentOptions = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $ex) {
    error_log('Teacher assignment options failed: ' . $ex->getMessage());
}

$submissions = [];
try {
    $where = " WHERE c.main_teacher_id = :teacher_id AND LOWER(COALESCE(e.transaction_status, 'pending')) = 'approved' ";
    $params = [':teacher_id' => $teacherId];
    if ($filterClassId > 0) {
        $where .= ' AND c.class_id = :class_id ';
        $params[':class_id'] = $filterClassId;
    }
    if ($filterAssignmentId > 0) {
        $where .= ' AND a.assignment_id = :assignment_id ';
        $params[':assignment_id'] = $filterAssignmentId;
    }
    if ($search !== '') {
        $where .= ' AND (COALESCE(u.full_name, "") LIKE :s1 OR a.title LIKE :s2) ';
        $like = '%' . $search . '%';
        $params[':s1'] = $like;
        $params[':s2'] = $like;
    }

    $countStmt = $pdo->prepare(
        "SELECT COUNT(*)
         FROM assignment_submissions s
         JOIN assignments a ON a.assignment_id = s.assignment_id
         JOIN classes c ON c.class_id = a.class_id
         JOIN enrollments e ON e.class_id = c.class_id AND e.user_id = s.user_id
         LEFT JOIN users u ON u.user_id = s.user_id
         {$where}"
    );
    foreach ($params as $key => $val) {
        $countStmt->bindValue($key, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $countStmt->execute();
    $totalRows = (int)$countStmt->fetchColumn();
    $totalPages = max(1, (int)ceil($totalRows / $perPage));
    $page = clamp_page($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    $extraCols = $hasStructuredCols ? 's.file_path, s.student_note, s.teacher_feedback,' : '';
    $stmt = $pdo->prepare(
        "SELECT s.submission_id, s.user_id, s.feedback, {$extraCols} s.submission_date, s.grade,
                u.full_name, a.assignment_id, a.title AS assignment_title,
                c.class_id, c.class_name, c.year
         FROM assignment_submissions s
         JOIN assignments a ON a.assignment_id = s.assignment_id
         JOIN classes c ON c.class_id = a.class_id
         JOIN enrollments e ON e.class_id = c.class_id AND e.user_id = s.user_id
         LEFT JOIN users u ON u.user_id = s.user_id
         {$where}
         ORDER BY s.submission_date DESC, s.submission_id DESC
         LIMIT :limit OFFSET :offset"
    );
    foreach ($params as $key => $val) {
        $stmt->bindValue($key, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $submissions = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $ex) {
    error_log('Assignment submissions fetch failed: ' . $ex->getMessage());
}

$pageTitle = 'Assignment Submissions';
include __DIR__ . '/layout/header.php';
include __DIR__ . '/layout/sidebar.php';
?>
    <main>
        <div style="display:flex; align-items:center; gap:12px; justify-content:space-between; flex-wrap:wrap; margin-bottom:12px;">
            <div>
                <div class="muted" style="font-size:13px; margin-bottom:4px;">Assignments / Submissions</div>
                <h1 style="margin:0;">Assignment Submissions</h1>
                <p class="muted" style="margin:4px 0 0;">Review approved students&rsquo; submissions and add grades (0&ndash;100) or feedback.</p>
            </div>
            <a class="button" href="<?php echo e($basePath . '/teacher/assignments.php'); ?>">Back to Assignments</a>
        </div>

        <?php if ($flash): ?>
            <div class="flash <?php echo $flash['type'] === 'success' ? 'flash-success' : 'flash-error'; ?>" data-flash>
                <?php echo e($flash['message']); ?>
            </div>
        <?php endif; ?>

        <div class="card" style="margin-bottom:14px;">
            <form method="get" style="display:grid; gap:10px; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); align-items:end;">
                <div>
                    <label class="muted" style="font-size:12px;">Class</label>
                    <select name="class_id" style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px;">
                        <option value="">All classes</option>
                        <?php foreach ($classOptions as $opt): ?>
                            <option value="<?php echo (int)$opt['class_id']; ?>" <?php echo $filterClassId === (int)$opt['class_id'] ? 'selected' : ''; ?>>
                                <?php echo e($opt['class_name'] . ' - Year ' . $opt['year']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="muted" style="font-size:12px;">Assignment</label>
                    <select name="assignment_id" style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px;">
                        <option value="">All assignments</option>
                        <?php foreach ($assignmentOptions as $opt): ?>
                            <option value="<?php echo (int)$opt['assignment_id']; ?>" <?php echo $filterAssignmentId === (int)$opt['assignment_id'] ? 'selected' : ''; ?>>
                                <?php echo e($opt['title']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="muted" style="font-size:12px;">Search</label>
                    <input type="text" name="search" value="<?php echo e($search); ?>" placeholder="Student or assignment" style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px;">
                </div>
                <div style="display:flex; gap:8px; align-items:center;">
                    <button type="submit" class="button">Apply</button>
                    <a class="button" href="<?php echo e($basePath . '/teacher/assignment-requests.php'); ?>" style="background:#6b7280;">Reset</a>
                </div>
            </form>
        </div>

        <div class="card">
            <div class="row" style="margin-bottom:8px;">
                <h2 style="margin:0;">Submissions</h2>
                <span class="muted"><?php echo e($totalRows); ?> total</span>
            </div>
            <?php if (empty($submissions)): ?>
                <p class="muted" style="margin:0;">No submissions yet.</p>
            <?php else: ?>
                <div style="overflow-x:auto;">
                    <table>
                        <thead>
                            <tr>
                                <th>Student</th>
                                <th>Class</th>
                                <th>Assignment</th>
                                <th>Submitted</th>
                                <th>File</th>
                                <th>Grade / Feedback</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($submissions as $sub): ?>
                                <?php
                                    $parts = get_submission_parts($sub);
                                    $fileHref = $parts['file_path'] !== null ? safe_url($parts['file_path'], $basePath, true) : null;
                                    $grade = $sub['grade'] !== null ? (string)$sub['grade'] : '';
                                ?>
                                <tr>
                                    <td><?php echo e($sub['full_name'] ?: 'Student #' . $sub['user_id']); ?></td>
                                    <td><?php echo e($sub['class_name'] . ' - Year ' . $sub['year']); ?></td>
                                    <td><?php echo e($sub['assignment_title']); ?></td>
                                    <td><?php echo e($sub['submission_date']); ?></td>
                                    <td>
                                        <?php if ($fileHref !== null): ?>
                                            <a class="button" style="background:#0ea5e9;" href="<?php echo e($fileHref); ?>" target="_blank" rel="noopener">Download</a>
                                        <?php else: ?>
                                            <span class="muted">No file</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div style="display:grid; gap:6px; min-width:220px;">
                                            <form method="post" action="<?php echo e($redirectUrl); ?>" style="display:grid; gap:6px;">
                                                <?php echo csrf_field(); ?>
                                                <input type="hidden" name="action" value="save_grade">
                                                <input type="hidden" name="class_id" value="<?php echo (int)$sub['class_id']; ?>">
                                                <input type="hidden" name="assignment_id" value="<?php echo (int)$sub['assignment_id']; ?>">
                                                <input type="hidden" name="student_id" value="<?php echo (int)$sub['user_id']; ?>">
                                                <input name="grade" type="number" step="0.01" min="0" max="100" placeholder="Grade (0-100)" value="<?php echo e($grade); ?>" style="padding:6px 8px; border:1px solid #d1d5db; border-radius:6px; font-size:13px;">
                                                <textarea name="feedback" rows="2" placeholder="Feedback" style="padding:6px 8px; border:1px solid #d1d5db; border-radius:6px; font-size:13px;"><?php echo e($parts['teacher_feedback']); ?></textarea>
                                                <button type="submit" class="button" style="padding:6px 8px; font-size:13px;">Save</button>
                                            </form>
                                            <div class="muted" style="font-size:12px;">
                                                <?php if ($parts['student_note'] !== ''): ?>
                                                    Student note: <?php echo nl2br(e($parts['student_note'])); ?>
                                                <?php else: ?>
                                                    No student note.
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php
                    echo render_pagination($page, $totalPages, static function (int $p) use ($basePath, $filterClassId, $filterAssignmentId, $search): string {
                        return $basePath . '/teacher/assignment-requests.php?' . http_build_query(array_filter([
                            'class_id' => $filterClassId > 0 ? $filterClassId : null,
                            'assignment_id' => $filterAssignmentId > 0 ? $filterAssignmentId : null,
                            'search' => $search !== '' ? $search : null,
                            'page' => $p,
                        ]));
                    });
                ?>
            <?php endif; ?>
        </div>
    </main>
<?php include __DIR__ . '/layout/footer.php'; ?>
