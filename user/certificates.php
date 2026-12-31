<?php
require_once __DIR__ . '/../includes/bootstrap.php';

$authUser = require_auth($pdo, 'student', $basePath);
$userId = (int)$authUser['id'];

$certificates = [];
try {
    $stmt = $pdo->prepare(
        "SELECT e.class_id, e.enrollment_date, c.class_name, c.class_img, c.year,
                cert.certificate_id, cert.issue_date
         FROM enrollments e
         JOIN classes c ON c.class_id = e.class_id
         LEFT JOIN certificates cert ON cert.user_id = e.user_id AND cert.class_id = e.class_id
         WHERE e.user_id = ?
           AND LOWER(COALESCE(e.transaction_status, 'pending')) = 'approved'
         ORDER BY e.enrollment_date DESC"
    );
    $stmt->execute([$userId]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (is_certificate_eligible($pdo, $userId, (int)$row['class_id'])) {
            $certificates[] = $row;
        }
    }
} catch (PDOException $ex) {
    error_log('Certificates fetch failed: ' . $ex->getMessage());
}

$missingNotice = isset($_GET['missing']);
include __DIR__ . '/header.php';
?>

<section class="bg-gray-50 py-20 px-6 min-h-screen">
    <div class="max-w-6xl mx-auto">
        <div class="text-center mb-12">
            <h1 class="text-4xl md:text-5xl font-bold text-gray-800 mb-4">My Certificates</h1>
            <p class="text-gray-600 text-lg md:text-xl max-w-3xl mx-auto">
                Download certificates for approved classes where all assignments are graded with a passing score (50+).
            </p>
        </div>

        <?php if ($missingNotice): ?>
            <div class="mb-6 bg-yellow-50 border border-yellow-200 text-yellow-800 rounded-xl px-4 py-3 text-sm text-center">
                That certificate is not available yet. Make sure your enrollment is approved and all assignments are graded at 50 or higher.
            </div>
        <?php endif; ?>

        <?php if (!empty($certificates)): ?>
            <div class="grid gap-6 sm:grid-cols-2 md:grid-cols-3">
                <?php foreach ($certificates as $cert):
                    $img = safe_url($cert['class_img'] ?? null, $basePath, true)
                        ?? 'https://images.unsplash.com/photo-1498050108023-c5249f4df085?auto=format&fit=crop&w=600&q=80';
                    $issueDate = !empty($cert['issue_date']) ? (string)$cert['issue_date'] : (string)$cert['enrollment_date'];
                    $certificateId = !empty($cert['certificate_id']) ? (string)$cert['certificate_id'] : ('LM-' . $userId . '-' . $cert['class_id']);
                ?>
                    <div class="bg-white rounded-2xl shadow hover:shadow-lg transition p-5 flex flex-col">
                        <img src="<?php echo e($img); ?>" alt="<?php echo e($cert['class_name']); ?>" class="rounded-lg mb-4 w-full h-48 object-cover">
                        <div class="mb-2">
                            <h3 class="text-lg font-semibold text-gray-800"><?php echo e($cert['class_name']); ?></h3>
                            <p class="text-gray-500 text-sm">Year <?php echo e($cert['year']); ?></p>
                        </div>
                        <div class="text-gray-500 text-sm mb-3">
                            Certificate ID: <?php echo e($certificateId); ?>
                        </div>
                        <div class="text-gray-400 text-xs mb-4">
                            Issued on <?php echo e(date('M d, Y', strtotime($issueDate))); ?>
                        </div>
                        <div class="mt-auto">
                            <a class="block text-center bg-indigo-600 text-white px-4 py-2 rounded-lg hover:bg-indigo-700 transition" href="<?php echo e($basePath . '/user/certificate.php?class_id=' . urlencode((string)$cert['class_id'])); ?>">View / Print PDF</a>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <div class="bg-white rounded-2xl shadow p-6 text-center text-gray-600">
                No certificates yet. Certificates appear after enrollment is approved and all assignments in a class are graded at 50 or higher.
            </div>
        <?php endif; ?>
    </div>
</section>

<?php include __DIR__ . '/footer.php'; ?>
