<?php
require_once __DIR__ . '/../includes/bootstrap.php';

$searchTerm = trim((string)($_GET['q'] ?? ''));
$page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$perPage = 6;
$total = 0;
$totalPages = 1;
$instructors = [];

try {
    $where = "WHERE role = 'teacher'";
    $params = [];
    if ($searchTerm !== '') {
        $where .= ' AND full_name LIKE :q';
        $params[':q'] = '%' . $searchTerm . '%';
    }

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM users {$where}");
    foreach ($params as $key => $val) {
        $countStmt->bindValue($key, $val, PDO::PARAM_STR);
    }
    $countStmt->execute();
    $total = (int)$countStmt->fetchColumn();
    $totalPages = max(1, (int)ceil($total / $perPage));
    $page = clamp_page($page, $totalPages);

    $stmt = $pdo->prepare(
        "SELECT u.user_id, u.full_name, COUNT(c.class_id) AS class_count
         FROM users u
         LEFT JOIN classes c ON c.main_teacher_id = u.user_id
         {$where}
         GROUP BY u.user_id, u.full_name
         ORDER BY u.user_id DESC
         LIMIT :limit OFFSET :offset"
    );
    foreach ($params as $key => $val) {
        $stmt->bindValue($key, $val, PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', ($page - 1) * $perPage, PDO::PARAM_INT);
    $stmt->execute();
    $instructors = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $ex) {
    error_log('Instructors fetch failed: ' . $ex->getMessage());
}

include __DIR__ . '/header.php';
?>

<!-- Hero -->
<section class="bg-gradient-to-r from-indigo-600 via-purple-600 to-pink-600 text-white text-center py-20 px-6">
    <h1 class="text-4xl md:text-5xl font-bold mb-4">Meet Our Expert Instructors</h1>
    <p class="text-lg text-gray-100 max-w-2xl mx-auto mb-6">
        Our instructors are experienced professionals and passionate educators.
    </p>
    <form method="get" action="<?php echo e($basePath . '/user/instructors.php'); ?>" class="max-w-xl mx-auto flex items-center bg-white rounded-xl overflow-hidden shadow-md">
        <input type="text" name="q" value="<?php echo e($searchTerm); ?>" placeholder="Search by instructor name..." class="flex-grow px-4 py-3 text-gray-700 outline-none">
        <button type="submit" class="bg-indigo-600 text-white px-6 py-3 font-semibold hover:bg-indigo-700 transition">Search</button>
    </form>
</section>

<!-- Instructors Grid -->
<section class="py-16 px-6">
    <div class="max-w-6xl mx-auto">
        <?php if (!empty($instructors)): ?>
        <div class="grid gap-10 sm:grid-cols-2 lg:grid-cols-3">
            <?php foreach ($instructors as $inst):
                $name = $inst['full_name'] ?: 'Instructor';
                $classCount = (int)($inst['class_count'] ?? 0);
            ?>
            <div class="bg-white rounded-2xl shadow hover:shadow-2xl transition overflow-hidden">
                <img src="<?php echo e($basePath . '/images/profile.png'); ?>" alt="<?php echo e($name); ?>" class="w-full h-56 object-cover">
                <div class="p-6 text-center">
                    <h3 class="text-xl font-semibold mb-1"><?php echo e($name); ?></h3>
                    <p class="text-gray-500 mb-3">Instructor &bull; <?php echo e($classCount); ?> <?php echo $classCount === 1 ? 'class' : 'classes'; ?></p>
                    <div class="flex justify-center text-indigo-600 text-sm">
                        <a class="underline font-medium" href="<?php echo e($basePath . '/user/courses.php?teacher_id=' . urlencode((string)$inst['user_id'])); ?>">View classes</a>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php else: ?>
            <div class="text-center text-gray-600">No instructors match your search.</div>
        <?php endif; ?>

        <?php
            echo render_pagination($page, $totalPages, static function (int $p) use ($basePath, $searchTerm): string {
                return $basePath . '/user/instructors.php?' . http_build_query(array_filter([
                    'q' => $searchTerm !== '' ? $searchTerm : null,
                    'page' => $p,
                ]));
            }, 'tailwind');
        ?>
    </div>
</section>

<?php include __DIR__ . '/footer.php'; ?>
