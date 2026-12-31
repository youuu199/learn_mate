<?php
require_once __DIR__ . '/_common.php';

$pageTitle = 'Reports';

$loadError = '';
$range = strtolower((string)($_GET['range'] ?? 'month'));
$dateInput = (string)($_GET['date'] ?? date('Y-m-d'));
$validRanges = ['day', 'month', 'year'];
if (!in_array($range, $validRanges, true)) {
    $range = 'month';
}
$filterDate = is_valid_date($dateInput) ? DateTimeImmutable::createFromFormat('Y-m-d', $dateInput) : new DateTimeImmutable();

if ($range === 'day') {
    $filterStart = $filterDate->setTime(0, 0, 0);
    $filterEnd = $filterStart->modify('+1 day');
} elseif ($range === 'year') {
    $filterStart = $filterDate->setDate((int)$filterDate->format('Y'), 1, 1)->setTime(0, 0, 0);
    $filterEnd = $filterStart->modify('+1 year');
} else {
    $filterStart = $filterDate->setDate((int)$filterDate->format('Y'), (int)$filterDate->format('m'), 1)->setTime(0, 0, 0);
    $filterEnd = $filterStart->modify('+1 month');
}

// Streaming, formula-safe CSV exports
$exportType = (string)($_GET['export'] ?? '');
if (in_array($exportType, ['users', 'classes', 'enrollments'], true)) {
    try {
        if ($exportType === 'users') {
            $stmt = $pdo->query('SELECT user_id, full_name, email, role, phone, created_at FROM users ORDER BY user_id DESC');
            stream_csv_download(
                'users.csv',
                ['user_id', 'full_name', 'email', 'role', 'phone', 'created_at'],
                $stmt,
                static fn(array $r): array => [
                    $r['user_id'],
                    $r['full_name'] ?? '',
                    $r['email'] ?? '',
                    $r['role'] ?? '',
                    $r['phone'] ?? '',
                    $r['created_at'] ?? '',
                ]
            );
        } elseif ($exportType === 'classes') {
            $stmt = $pdo->query(
                'SELECT c.class_id, c.class_name, c.year, c.class_price, u.full_name AS teacher,
                        COUNT(e.enrollment_id) AS students
                 FROM classes c
                 LEFT JOIN users u ON u.user_id = c.main_teacher_id
                 LEFT JOIN enrollments e ON e.class_id = c.class_id
                 GROUP BY c.class_id, c.class_name, c.year, c.class_price, u.full_name
                 ORDER BY c.class_id DESC'
            );
            stream_csv_download(
                'classes.csv',
                ['class_id', 'class_name', 'year', 'price', 'teacher', 'students'],
                $stmt,
                static fn(array $r): array => [
                    $r['class_id'],
                    $r['class_name'] ?? '',
                    $r['year'] ?? '',
                    $r['class_price'] ?? 0,
                    $r['teacher'] ?? '',
                    $r['students'] ?? 0,
                ]
            );
        } else {
            $stmt = $pdo->prepare(
                'SELECT e.enrollment_id, e.user_id, u.full_name, e.class_id, c.class_name, e.transaction_status, e.enrollment_date
                 FROM enrollments e
                 LEFT JOIN users u ON u.user_id = e.user_id
                 LEFT JOIN classes c ON c.class_id = e.class_id
                 WHERE e.enrollment_date >= ? AND e.enrollment_date < ?
                 ORDER BY e.enrollment_id DESC'
            );
            $stmt->execute([$filterStart->format('Y-m-d H:i:s'), $filterEnd->format('Y-m-d H:i:s')]);
            stream_csv_download(
                'enrollments_' . $filterStart->format('Y-m-d') . '_' . $range . '.csv',
                ['enrollment_id', 'user_id', 'full_name', 'class_id', 'class_name', 'status', 'enrollment_date'],
                $stmt,
                static fn(array $r): array => [
                    $r['enrollment_id'],
                    $r['user_id'],
                    $r['full_name'] ?? '',
                    $r['class_id'],
                    $r['class_name'] ?? '',
                    $r['transaction_status'] ?? 'pending',
                    $r['enrollment_date'] ?? '',
                ]
            );
        }
    } catch (PDOException $ex) {
        error_log('Admin reports export failed: ' . $ex->getMessage());
        set_flash('error', 'Export failed.');
    }
}

$flash = get_flash();

$stats = [
    'users' => 0, 'admins' => 0, 'teachers' => 0, 'students' => 0,
    'classes' => 0, 'enrollments' => 0, 'pending_enrollments' => 0,
    'lessons' => 0, 'assignments' => 0, 'quizzes' => 0, 'materials' => 0, 'announcements' => 0,
    'assignment_submissions' => 0, 'quiz_submissions' => 0, 'messages' => 0, 'contact' => 0,
];
$topClasses = [];
$enrollmentsSeries = [];
$recentEnrollments = [];
$recentSubmissions = [];

try {
    $uStats = $pdo->query(
        "SELECT COUNT(*) AS total,
                COALESCE(SUM(role = 'admin'), 0) AS admins,
                COALESCE(SUM(role = 'teacher'), 0) AS teachers,
                COALESCE(SUM(role = 'student'), 0) AS students
         FROM users"
    )->fetch(PDO::FETCH_ASSOC);
    $stats['users'] = (int)($uStats['total'] ?? 0);
    $stats['admins'] = (int)($uStats['admins'] ?? 0);
    $stats['teachers'] = (int)($uStats['teachers'] ?? 0);
    $stats['students'] = (int)($uStats['students'] ?? 0);

    $eStats = $pdo->query(
        "SELECT COUNT(*) AS total,
                COALESCE(SUM(LOWER(COALESCE(transaction_status, 'pending')) = 'pending'), 0) AS pending
         FROM enrollments"
    )->fetch(PDO::FETCH_ASSOC);
    $stats['enrollments'] = (int)($eStats['total'] ?? 0);
    $stats['pending_enrollments'] = (int)($eStats['pending'] ?? 0);

    $misc = $pdo->query(
        "SELECT
            (SELECT COUNT(*) FROM classes) AS classes,
            (SELECT COUNT(*) FROM lessons) AS lessons,
            (SELECT COUNT(*) FROM assignments) AS assignments,
            (SELECT COUNT(*) FROM quizzes) AS quizzes,
            (SELECT COUNT(*) FROM learning_materials) AS materials,
            (SELECT COUNT(*) FROM announcements) AS announcements,
            (SELECT COUNT(*) FROM assignment_submissions) AS assignment_submissions,
            (SELECT COUNT(*) FROM quiz_submissions) AS quiz_submissions,
            (SELECT COUNT(*) FROM messages) AS messages,
            (SELECT COUNT(*) FROM contact) AS contact"
    )->fetch(PDO::FETCH_ASSOC);
    foreach ($misc as $k => $v) {
        $stats[$k] = (int)$v;
    }

    $topClasses = $pdo->query(
        'SELECT c.class_id, c.class_name, c.year, COUNT(e.enrollment_id) AS students
         FROM classes c
         LEFT JOIN enrollments e ON e.class_id = c.class_id
         GROUP BY c.class_id, c.class_name, c.year
         ORDER BY students DESC, c.class_name ASC
         LIMIT 5'
    )->fetchAll(PDO::FETCH_ASSOC);

    if ($range === 'day') {
        $stmt = $pdo->prepare(
            'SELECT HOUR(enrollment_date) AS bucket, COUNT(*) AS total
             FROM enrollments
             WHERE enrollment_date >= ? AND enrollment_date < ?
             GROUP BY bucket ORDER BY bucket ASC'
        );
        $stmt->execute([$filterStart->format('Y-m-d H:i:s'), $filterEnd->format('Y-m-d H:i:s')]);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[(int)$row['bucket']] = (int)$row['total'];
        }
        for ($i = 0; $i < 24; $i++) {
            $enrollmentsSeries[] = ['label' => str_pad((string)$i, 2, '0', STR_PAD_LEFT) . ':00', 'value' => $map[$i] ?? 0];
        }
    } elseif ($range === 'year') {
        $stmt = $pdo->prepare(
            "SELECT DATE_FORMAT(enrollment_date, '%Y-%m') AS bucket, COUNT(*) AS total
             FROM enrollments
             WHERE enrollment_date >= ? AND enrollment_date < ?
             GROUP BY bucket ORDER BY bucket ASC"
        );
        $stmt->execute([$filterStart->format('Y-m-d H:i:s'), $filterEnd->format('Y-m-d H:i:s')]);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[(string)$row['bucket']] = (int)$row['total'];
        }
        for ($m = 1; $m <= 12; $m++) {
            $key = $filterStart->format('Y') . '-' . str_pad((string)$m, 2, '0', STR_PAD_LEFT);
            $enrollmentsSeries[] = ['label' => date('M', strtotime($key . '-01')), 'value' => $map[$key] ?? 0];
        }
    } else {
        $stmt = $pdo->prepare(
            'SELECT DATE(enrollment_date) AS bucket, COUNT(*) AS total
             FROM enrollments
             WHERE enrollment_date >= ? AND enrollment_date < ?
             GROUP BY bucket ORDER BY bucket ASC'
        );
        $stmt->execute([$filterStart->format('Y-m-d H:i:s'), $filterEnd->format('Y-m-d H:i:s')]);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[(string)$row['bucket']] = (int)$row['total'];
        }
        $daysInMonth = (int)$filterStart->format('t');
        for ($d = 1; $d <= $daysInMonth; $d++) {
            $key = $filterStart->format('Y-m') . '-' . str_pad((string)$d, 2, '0', STR_PAD_LEFT);
            $enrollmentsSeries[] = ['label' => (string)$d, 'value' => $map[$key] ?? 0];
        }
    }

    $stmt = $pdo->prepare(
        'SELECT e.enrollment_id, u.full_name, c.class_name, e.transaction_status, e.enrollment_date
         FROM enrollments e
         LEFT JOIN users u ON u.user_id = e.user_id
         LEFT JOIN classes c ON c.class_id = e.class_id
         WHERE e.enrollment_date >= ? AND e.enrollment_date < ?
         ORDER BY e.enrollment_id DESC
         LIMIT 8'
    );
    $stmt->execute([$filterStart->format('Y-m-d H:i:s'), $filterEnd->format('Y-m-d H:i:s')]);
    $recentEnrollments = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare(
        'SELECT s.submission_id, a.title AS assignment_title, u.full_name, s.submission_date, s.grade
         FROM assignment_submissions s
         LEFT JOIN assignments a ON a.assignment_id = s.assignment_id
         LEFT JOIN users u ON u.user_id = s.user_id
         WHERE s.submission_date >= ? AND s.submission_date < ?
         ORDER BY s.submission_id DESC
         LIMIT 8'
    );
    $stmt->execute([$filterStart->format('Y-m-d H:i:s'), $filterEnd->format('Y-m-d H:i:s')]);
    $recentSubmissions = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $ex) {
    error_log('Admin reports load failed: ' . $ex->getMessage());
    $loadError = 'Unable to load reports right now.';
}

$exportEnrollUrl = $basePath . '/admin/reports.php?' . http_build_query([
    'export' => 'enrollments',
    'range' => $range,
    'date' => $filterDate->format('Y-m-d'),
]);

include __DIR__ . '/layout/header.php';
include __DIR__ . '/layout/sidebar.php';
?>
    <main>
        <div style="margin-bottom:12px;">
            <p class="muted" style="margin:0;">Admin / Reports</p>
            <h1 style="margin:0;">Reports &amp; Analytics</h1>
        </div>

        <?php if ($flash): ?>
            <div class="flash <?php echo $flash['type'] === 'success' ? 'flash-success' : 'flash-error'; ?>" data-flash>
                <?php echo e($flash['message']); ?>
            </div>
        <?php endif; ?>
        <?php if ($loadError !== ''): ?>
            <div class="flash flash-error"><?php echo e($loadError); ?></div>
        <?php endif; ?>

        <div class="grid cards-3" style="margin-bottom:14px;">
            <div class="card">
                <p class="muted" style="margin:0;">Users</p>
                <h2 style="margin:4px 0 0;"><?php echo e($stats['users']); ?></h2>
                <div class="muted" style="font-size:12px;">Admins: <?php echo e($stats['admins']); ?>, Teachers: <?php echo e($stats['teachers']); ?>, Students: <?php echo e($stats['students']); ?></div>
            </div>
            <div class="card">
                <p class="muted" style="margin:0;">Classes</p>
                <h2 style="margin:4px 0 0;"><?php echo e($stats['classes']); ?></h2>
                <div class="muted" style="font-size:12px;">Enrollments: <?php echo e($stats['enrollments']); ?> (Pending: <?php echo e($stats['pending_enrollments']); ?>)</div>
            </div>
            <div class="card">
                <p class="muted" style="margin:0;">Content</p>
                <h2 style="margin:4px 0 0;"><?php echo e($stats['lessons'] + $stats['assignments'] + $stats['quizzes'] + $stats['materials'] + $stats['announcements']); ?></h2>
                <div class="muted" style="font-size:12px;">Lessons: <?php echo e($stats['lessons']); ?>, Assignments: <?php echo e($stats['assignments']); ?>, Quizzes: <?php echo e($stats['quizzes']); ?>, Materials: <?php echo e($stats['materials']); ?>, Announcements: <?php echo e($stats['announcements']); ?></div>
            </div>
        </div>

        <div class="grid cards-3" style="margin-bottom:14px;">
            <div class="card">
                <p class="muted" style="margin:0;">Engagement</p>
                <h2 style="margin:4px 0 0;"><?php echo e($stats['assignment_submissions'] + $stats['quiz_submissions'] + $stats['messages'] + $stats['contact']); ?></h2>
                <div class="muted" style="font-size:12px;">Assignment submissions: <?php echo e($stats['assignment_submissions']); ?>, Quiz submissions: <?php echo e($stats['quiz_submissions']); ?>, Messages: <?php echo e($stats['messages']); ?>, Contact: <?php echo e($stats['contact']); ?></div>
            </div>
            <div class="card">
                <p class="muted" style="margin:0;">Exports</p>
                <div style="display:flex; gap:8px; flex-wrap:wrap; margin-top:6px;">
                    <a class="button" href="<?php echo e($basePath . '/admin/reports.php?export=users'); ?>">Export Users (all)</a>
                    <a class="button" href="<?php echo e($basePath . '/admin/reports.php?export=classes'); ?>">Export Classes (all)</a>
                    <a class="button" href="<?php echo e($exportEnrollUrl); ?>">Export Enrollments (<?php echo e($range); ?>)</a>
                </div>
            </div>
        </div>

        <div class="card" style="margin-bottom:14px;">
            <form method="get" style="display:flex; gap:10px; align-items:flex-end; flex-wrap:wrap;">
                <div style="display:flex; flex-direction:column; gap:4px; min-width:160px;">
                    <label class="muted" style="font-size:12px;">Range</label>
                    <select name="range" style="padding:8px 10px; border:1px solid #d1d5db; border-radius:8px;">
                        <option value="day" <?php echo $range === 'day' ? 'selected' : ''; ?>>Day</option>
                        <option value="month" <?php echo $range === 'month' ? 'selected' : ''; ?>>Month</option>
                        <option value="year" <?php echo $range === 'year' ? 'selected' : ''; ?>>Year</option>
                    </select>
                </div>
                <div style="display:flex; flex-direction:column; gap:4px; min-width:180px;">
                    <label class="muted" style="font-size:12px;">Date</label>
                    <input type="date" name="date" value="<?php echo e($filterDate->format('Y-m-d')); ?>" style="padding:8px 10px; border:1px solid #d1d5db; border-radius:8px;">
                </div>
                <div style="display:flex; gap:8px; align-items:center; margin-left:auto;">
                    <button class="button" type="submit">Apply</button>
                    <a class="button" style="background:#6b7280;" href="<?php echo e($basePath . '/admin/reports.php'); ?>">Reset</a>
                </div>
            </form>
            <div style="display:flex; gap:8px; flex-wrap:wrap; margin-top:10px;">
                <button type="button" class="button" data-report-toggle="line">Enrollments</button>
                <button type="button" class="button" data-report-toggle="top-classes">Top Classes</button>
                <button type="button" class="button" data-report-toggle="recent-enrollments">Recent Enrollments</button>
                <button type="button" class="button" data-report-toggle="recent-submissions">Recent Submissions</button>
            </div>
        </div>

        <div class="section card report-section" data-report="line">
            <h3 style="margin-top:0;">Enrollments by <?php echo e($range); ?> (<?php echo e($filterStart->format('M d, Y')); ?> &ndash; <?php echo e($filterEnd->modify('-1 day')->format('M d, Y')); ?>)</h3>
            <canvas id="enrollments-chart" width="900" height="280" style="width:100%; height:260px; display:block;"></canvas>
        </div>

        <div class="section card report-section" data-report="top-classes">
            <div class="row" style="margin-bottom:8px;">
                <h3 style="margin:0;">Top Classes (all-time by students)</h3>
                <span class="muted"><?php echo e(count($topClasses)); ?> items</span>
            </div>
            <?php if ($topClasses): ?>
                <div style="overflow-x:auto;">
                    <table>
                        <thead><tr><th>Class</th><th>Year</th><th>Students</th></tr></thead>
                        <tbody>
                            <?php foreach ($topClasses as $c): ?>
                                <tr>
                                    <td><?php echo e($c['class_name']); ?></td>
                                    <td><?php echo e($c['year']); ?></td>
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

        <div class="section card report-section" data-report="recent-enrollments">
            <div class="row" style="margin-bottom:8px;">
                <h3 style="margin:0;">Recent Enrollments (selected <?php echo e($range); ?>)</h3>
                <span class="muted"><?php echo e(count($recentEnrollments)); ?> items</span>
            </div>
            <?php if ($recentEnrollments): ?>
                <div style="overflow-x:auto;">
                    <table>
                        <thead><tr><th>Student</th><th>Class</th><th>Status</th><th>Date</th></tr></thead>
                        <tbody>
                            <?php foreach ($recentEnrollments as $en): ?>
                                <tr>
                                    <td><?php echo e($en['full_name'] ?: 'User'); ?></td>
                                    <td><?php echo e($en['class_name'] ?? '-'); ?></td>
                                    <td><?php echo e(ucfirst(strtolower((string)($en['transaction_status'] ?? 'pending')))); ?></td>
                                    <td><?php echo e($en['enrollment_date'] ?? '-'); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <p class="muted" style="margin:0;">No enrollments found.</p>
            <?php endif; ?>
        </div>

        <div class="section card report-section" data-report="recent-submissions">
            <div class="row" style="margin-bottom:8px;">
                <h3 style="margin:0;">Recent Assignment Submissions (selected <?php echo e($range); ?>)</h3>
                <span class="muted"><?php echo e(count($recentSubmissions)); ?> items</span>
            </div>
            <?php if ($recentSubmissions): ?>
                <div style="overflow-x:auto;">
                    <table>
                        <thead><tr><th>Assignment</th><th>Student</th><th>Date</th><th>Grade</th></tr></thead>
                        <tbody>
                            <?php foreach ($recentSubmissions as $s): ?>
                                <tr>
                                    <td><?php echo e($s['assignment_title'] ?? '-'); ?></td>
                                    <td><?php echo e($s['full_name'] ?? '-'); ?></td>
                                    <td><?php echo e($s['submission_date'] ?? '-'); ?></td>
                                    <td><?php echo e($s['grade'] !== null ? $s['grade'] : '—'); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <p class="muted" style="margin:0;">No submissions found.</p>
            <?php endif; ?>
        </div>
    </main>

<script>
(function () {
    var toggles = Array.prototype.slice.call(document.querySelectorAll('[data-report-toggle]'));
    var sections = Array.prototype.slice.call(document.querySelectorAll('[data-report]'));
    function setActive(key) {
        sections.forEach(function (el) {
            el.style.display = (el.getAttribute('data-report') === key) ? '' : 'none';
        });
        toggles.forEach(function (btn) {
            var active = btn.getAttribute('data-report-toggle') === key;
            btn.style.background = active ? '#4f46e5' : '#e5e7eb';
            btn.style.color = active ? '#fff' : '#111827';
        });
        if (key === 'line') drawChart();
    }

    var series = <?php echo json_encode($enrollmentsSeries, JSON_HEX_TAG | JSON_HEX_AMP); ?>;
    function drawChart() {
        var canvas = document.getElementById('enrollments-chart');
        if (!canvas || !canvas.getContext) return;
        var rect = canvas.getBoundingClientRect();
        var w = Math.max(300, Math.floor(rect.width || 800));
        var h = 260;
        canvas.width = w;
        canvas.height = h;
        var ctx = canvas.getContext('2d');
        ctx.clearRect(0, 0, w, h);

        var padL = 40, padR = 16, padT = 18, padB = 34;
        var plotW = w - padL - padR;
        var plotH = h - padT - padB;
        var maxVal = 1;
        series.forEach(function (p) { if (p.value > maxVal) maxVal = p.value; });

        ctx.strokeStyle = '#e5e7eb';
        ctx.lineWidth = 1;
        ctx.font = '11px Arial, sans-serif';
        ctx.fillStyle = '#6b7280';

        for (var g = 0; g <= 4; g++) {
            var y = padT + (plotH * g / 4);
            var val = Math.round(maxVal * (4 - g) / 4);
            ctx.beginPath();
            ctx.moveTo(padL, y);
            ctx.lineTo(w - padR, y);
            ctx.stroke();
            ctx.textAlign = 'right';
            ctx.fillText(String(val), padL - 6, y + 4);
        }

        if (!series.length) return;
        var barGap = 4;
        var step = plotW / series.length;
        var barW = Math.max(4, step - barGap);
        var labelEvery = Math.max(1, Math.ceil(series.length / 12));

        series.forEach(function (p, i) {
            var bh = maxVal > 0 ? (p.value / maxVal) * plotH : 0;
            var x = padL + i * step + (step - barW) / 2;
            var y = padT + plotH - bh;
            ctx.fillStyle = '#4f46e5';
            ctx.fillRect(x, y, barW, bh);
            if (i % labelEvery === 0) {
                ctx.fillStyle = '#6b7280';
                ctx.textAlign = 'center';
                ctx.fillText(String(p.label), padL + i * step + step / 2, h - 10);
            }
        });
    }

    if (toggles.length && sections.length) {
        toggles.forEach(function (btn) {
            btn.addEventListener('click', function () {
                setActive(btn.getAttribute('data-report-toggle'));
            });
        });
        setActive(toggles[0].getAttribute('data-report-toggle'));
    }
    window.addEventListener('resize', drawChart);
})();
</script>
<?php include __DIR__ . '/layout/footer.php'; ?>
