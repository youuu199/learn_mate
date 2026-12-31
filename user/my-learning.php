<?php
require_once __DIR__ . '/../includes/bootstrap.php';

$authUser = require_auth($pdo, 'student', $basePath);
$userId = (int)$authUser['id'];

$enrollments = [];
try {
    $stmt = $pdo->prepare(
        'SELECT e.class_id, e.transaction_status, e.transaction_screenshot, e.enrollment_date,
                c.class_name, c.class_img, c.year, u.full_name AS teacher_name
         FROM enrollments e
         JOIN classes c ON c.class_id = e.class_id
         LEFT JOIN users u ON c.main_teacher_id = u.user_id
         WHERE e.user_id = ?
         ORDER BY e.enrollment_date DESC'
    );
    $stmt->execute([$userId]);
    $enrollments = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $ex) {
    error_log('My Learning enrollments fetch failed: ' . $ex->getMessage());
}

include __DIR__ . '/header.php';
?>

<!-- My Learning Page -->
<section class="bg-gray-50 py-20 px-6 min-h-screen">
    <div class="max-w-7xl mx-auto">
        <div class="text-center mb-12">
            <h1 class="text-4xl md:text-5xl font-bold text-gray-800 mb-4">My Learning Journey</h1>
            <p class="text-gray-600 text-lg md:text-xl max-w-3xl mx-auto">
                Track your enrollments and see their status. Approved classes show their lessons inside each course page.
            </p>
        </div>

        <h2 class="text-2xl font-semibold text-gray-800 mb-6">My Enrollments</h2>
        <?php if (!empty($enrollments)): ?>
            <div class="grid gap-6 sm:grid-cols-2 md:grid-cols-3">
                <?php foreach ($enrollments as $enroll):
                    $status = strtolower(trim((string)($enroll['transaction_status'] ?? 'pending')));
                    $labelClass = 'bg-yellow-100 text-yellow-700';
                    $labelText = 'Pending';
                    if ($status === 'approved') {
                        $labelClass = 'bg-green-100 text-green-700';
                        $labelText = 'Approved';
                    } elseif ($status === 'rejected') {
                        $labelClass = 'bg-red-100 text-red-700';
                        $labelText = 'Rejected';
                    }
                    $img = safe_url($enroll['class_img'] ?? null, $basePath, true)
                        ?? 'https://images.unsplash.com/photo-1498050108023-c5249f4df085?auto=format&fit=crop&w=600&q=80';
                    $teacher = !empty($enroll['teacher_name']) ? (string)$enroll['teacher_name'] : 'Instructor TBD';
                    $receiptUrl = safe_url($enroll['transaction_screenshot'] ?? null, $basePath, true);
                    $dateStr = !empty($enroll['enrollment_date']) ? date('M d, Y', strtotime((string)$enroll['enrollment_date'])) : '-';
                ?>
                <div class="bg-white rounded-2xl shadow hover:shadow-lg transition p-5 flex flex-col">
                    <img src="<?php echo e($img); ?>" alt="<?php echo e($enroll['class_name']); ?>" class="rounded-lg mb-4 w-full h-48 object-cover">
                    <div class="flex items-center justify-between gap-2 mb-2">
                        <h3 class="text-lg font-semibold text-gray-800"><?php echo e($enroll['class_name']); ?></h3>
                        <span class="text-xs px-2 py-1 rounded shrink-0 <?php echo e($labelClass); ?>"><?php echo e($labelText); ?></span>
                    </div>
                    <div class="text-gray-500 text-sm mb-3">Instructor: <?php echo e($teacher); ?></div>
                    <div class="text-gray-400 text-xs mb-3">Year <?php echo e($enroll['year']); ?></div>
                    <p class="text-gray-600 text-sm mb-4">Submitted on <?php echo e($dateStr); ?></p>
                    <div class="mt-auto flex items-center gap-3">
                        <a class="flex-1 text-center bg-indigo-600 text-white px-4 py-2 rounded-lg hover:bg-indigo-700 transition" href="<?php echo e($basePath . '/user/course-detail.php?class_id=' . urlencode((string)$enroll['class_id'])); ?>">View Class</a>
                        <?php if ($receiptUrl !== null): ?>
                            <a class="text-indigo-600 text-sm underline" href="<?php echo e($receiptUrl); ?>" target="_blank" rel="noopener">Receipt</a>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <div class="bg-white rounded-2xl shadow p-6 text-center text-gray-600">
                You have no enrollments yet. Explore courses and enroll to get started.
            </div>
        <?php endif; ?>
    </div>
</section>

<?php include __DIR__ . '/footer.php'; ?>
