<?php
require_once __DIR__ . '/_common.php';

$classFilter = (int)($_GET['class_id'] ?? 0);
$teacherClasses = [];
$reportRows = [];
$distribution = ['A (90-100)' => 0, 'B (80-89)' => 0, 'C (70-79)' => 0, 'D (50-69)' => 0, 'F (<50)' => 0];
$totalGraded = 0;

try {
    $cStmt = $pdo->prepare('SELECT class_id, class_name, year FROM classes WHERE main_teacher_id = ? ORDER BY class_name ASC');
    $cStmt->execute([$teacherId]);
    $teacherClasses = $cStmt->fetchAll(PDO::FETCH_ASSOC);

    $ownedIds = array_column($teacherClasses, 'class_id');
    if ($classFilter > 0 && !in_array($classFilter, $ownedIds, true)) {
        $classFilter = 0;
    }

    $whereClass = 'c.main_teacher_id = ?';
    $params = [$teacherId];
    if ($classFilter > 0) {
        $whereClass .= ' AND c.class_id = ?';
        $params[] = $classFilter;
    }

    $stmt = $pdo->prepare(
        "SELECT
            c.class_id,
            c.class_name,
            c.year,
            (SELECT COUNT(*) FROM enrollments e
             WHERE e.class_id = c.class_id AND LOWER(COALESCE(e.transaction_status, 'pending')) = 'approved') AS students,
            (SELECT COUNT(*) FROM assignments a WHERE a.class_id = c.class_id) AS assignments,
            (SELECT COUNT(*) FROM assignment_submissions s
             JOIN assignments a ON a.assignment_id = s.assignment_id
             WHERE a.class_id = c.class_id AND s.grade IS NOT NULL) AS graded_submissions,
            (SELECT COUNT(*) FROM assignment_submissions s
             JOIN assignments a ON a.assignment_id = s.assignment_id
             WHERE a.class_id = c.class_id AND s.grade IS NULL) AS pending_submissions,
            (SELECT ROUND(AVG(s.grade), 1) FROM assignment_submissions s
             JOIN assignments a ON a.assignment_id = s.assignment_id
             WHERE a.class_id = c.class_id AND s.grade IS NOT NULL) AS avg_assignment_grade,
            (SELECT COUNT(*) FROM quizzes q WHERE q.class_id = c.class_id) AS quizzes,
            (SELECT COUNT(*) FROM quiz_submissions qs
             JOIN quizzes q ON q.quiz_id = qs.quiz_id
             WHERE q.class_id = c.class_id) AS quiz_submissions,
            (SELECT ROUND(AVG(qs.score), 1) FROM quiz_submissions qs
             JOIN quizzes q ON q.quiz_id = qs.quiz_id
             WHERE q.class_id = c.class_id AND qs.score IS NOT NULL) AS avg_quiz_score
         FROM classes c
         WHERE {$whereClass}
         ORDER BY c.class_name ASC"
    );
    $stmt->execute($params);
    $reportRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $dStmt = $pdo->prepare(
        "SELECT s.grade
         FROM assignment_submissions s
         JOIN assignments a ON a.assignment_id = s.assignment_id
         JOIN classes c ON c.class_id = a.class_id
         WHERE {$whereClass} AND s.grade IS NOT NULL"
    );
    $dStmt->execute($params);
    foreach ($dStmt->fetchAll(PDO::FETCH_COLUMN) as $g) {
        $val = (float)$g;
        $totalGraded++;
        if ($val >= 90) $distribution['A (90-100)']++;
        elseif ($val >= 80) $distribution['B (80-89)']++;
        elseif ($val >= 70) $distribution['C (70-79)']++;
        elseif ($val >= 50) $distribution['D (50-69)']++;
        else $distribution['F (<50)']++;
    }
} catch (PDOException $ex) {
    error_log('Teacher reports fetch failed: ' . $ex->getMessage());
}

$maxBucket = max(1, max($distribution));
$pageTitle = 'Reports';
include __DIR__ . '/layout/header.php';
include __DIR__ . '/layout/sidebar.php';
?>
    <main>
        <div style="display:flex; align-items:center; gap:12px; justify-content:space-between; flex-wrap:wrap; margin-bottom:12px;">
            <div>
                <div class="muted" style="font-size:13px; margin-bottom:4px;">Classes / Reports</div>
                <h1 style="margin:0;">Reports &amp; Grade Distribution</h1>
            </div>
            <a class="button" href="<?php echo e($basePath . '/teacher/manage-class.php'); ?>">Back to Classes</a>
        </div>

        <div class="card" style="margin-bottom:14px;">
            <form method="get" style="display:flex; gap:10px; align-items:flex-end; flex-wrap:wrap;">
                <div style="display:flex; flex-direction:column; gap:4px; min-width:240px;">
                    <label class="muted" style="font-size:12px;">Filter by class</label>
                    <select name="class_id" style="padding:8px 10px; border:1px solid #d1d5db; border-radius:8px;">
                        <option value="0">All Classes</option>
                        <?php foreach ($teacherClasses as $tc): ?>
                            <option value="<?php echo (int)$tc['class_id']; ?>" <?php echo $classFilter === (int)$tc['class_id'] ? 'selected' : ''; ?>>
                                <?php echo e($tc['class_name']); ?> (<?php echo e($tc['year']); ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button type="submit" class="button">Apply</button>
                <a class="button button-secondary" href="<?php echo e($basePath . '/teacher/reports.php'); ?>">Reset</a>
            </form>
        </div>

        <div class="card" style="margin-bottom:14px;">
            <h2 style="margin-top:0;">Class Summary</h2>
            <?php if (!empty($reportRows)): ?>
                <div style="overflow-x:auto;">
                    <table>
                        <thead>
                            <tr>
                                <th>Class</th>
                                <th>Approved Students</th>
                                <th>Assignments (Graded / Pending)</th>
                                <th>Avg Assignment Grade</th>
                                <th>Quizzes (Submissions)</th>
                                <th>Avg Quiz Score</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($reportRows as $row): ?>
                                <tr>
                                    <td><?php echo e($row['class_name']); ?> <span class="muted">(<?php echo e($row['year']); ?>)</span></td>
                                    <td><?php echo e($row['students']); ?></td>
                                    <td><?php echo e($row['assignments']); ?> (<?php echo e($row['graded_submissions']); ?> / <?php echo e($row['pending_submissions']); ?>)</td>
                                    <td><?php echo e($row['avg_assignment_grade'] !== null ? $row['avg_assignment_grade'] . '%' : '—'); ?></td>
                                    <td><?php echo e($row['quizzes']); ?> (<?php echo e($row['quiz_submissions']); ?>)</td>
                                    <td><?php echo e($row['avg_quiz_score'] !== null ? $row['avg_quiz_score'] . '%' : '—'); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <p class="muted" style="margin:0;">No classes found.</p>
            <?php endif; ?>
        </div>

        <div class="card">
            <h2 style="margin-top:0;">Assignment Grade Distribution (<?php echo e($totalGraded); ?> graded)</h2>
            <?php if ($totalGraded > 0): ?>
                <div style="display:grid; gap:10px; max-width:640px;">
                    <?php foreach ($distribution as $label => $count): ?>
                        <?php $pct = (int)round(($count / $maxBucket) * 100); ?>
                        <div style="display:grid; grid-template-columns:110px 1fr 56px; gap:10px; align-items:center;">
                            <span class="muted" style="font-weight:600;"><?php echo e($label); ?></span>
                            <div style="background:#f3f4f6; border-radius:999px; height:18px; overflow:hidden;">
                                <div style="background:#4f46e5; height:100%; width:<?php echo $pct; ?>%; border-radius:999px;"></div>
                            </div>
                            <span style="text-align:right; font-size:13px; font-weight:600;"><?php echo e($count); ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <p class="muted" style="margin:0;">No graded assignment submissions yet.</p>
            <?php endif; ?>
        </div>
    </main>
<?php include __DIR__ . '/layout/footer.php'; ?>
