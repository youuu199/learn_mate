<?php
require_once __DIR__ . '/../includes/bootstrap.php';

$filterTeacherId = isset($_GET['teacher_id']) ? (int)$_GET['teacher_id'] : 0;
$filterCategory = trim((string)($_GET['cat'] ?? ''));
$searchTerm = trim((string)($_GET['q'] ?? ''));
$filterTeacherName = '';

$page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$perPage = 6;
$totalCourses = 0;
$totalPages = 1;

if ($filterTeacherId > 0) {
    try {
        $stmt = $pdo->prepare("SELECT full_name FROM users WHERE user_id = ? AND role = 'teacher' LIMIT 1");
        $stmt->execute([$filterTeacherId]);
        $filterTeacherName = (string)($stmt->fetchColumn() ?: '');
    } catch (PDOException $ex) {
        error_log('Teacher lookup failed: ' . $ex->getMessage());
    }
}

$categories = [];
try {
    if ($filterTeacherId > 0) {
        $stmt = $pdo->prepare(
            "SELECT DISTINCT categories FROM classes
             WHERE main_teacher_id = ? AND categories IS NOT NULL AND categories <> ''
             ORDER BY categories"
        );
        $stmt->execute([$filterTeacherId]);
    } else {
        $stmt = $pdo->query(
            "SELECT DISTINCT categories FROM classes
             WHERE categories IS NOT NULL AND categories <> ''
             ORDER BY categories"
        );
    }
    $categories = $stmt ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [];
} catch (PDOException $ex) {
    error_log('Courses categories fetch failed: ' . $ex->getMessage());
}

$courses = [];
try {
    $where = [];
    $params = [];
    if ($filterTeacherId > 0) {
        $where[] = 'c.main_teacher_id = :teacher_id';
        $params[':teacher_id'] = $filterTeacherId;
    }
    if ($filterCategory !== '' && $filterCategory !== 'all') {
        $where[] = 'c.categories = :cat';
        $params[':cat'] = $filterCategory;
    }
    if ($searchTerm !== '') {
        $where[] = '(c.class_name LIKE :q1 OR COALESCE(u.full_name, "") LIKE :q2)';
        $like = '%' . $searchTerm . '%';
        $params[':q1'] = $like;
        $params[':q2'] = $like;
    }
    $whereSql = $where ? (' WHERE ' . implode(' AND ', $where)) : '';

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM classes c LEFT JOIN users u ON c.main_teacher_id = u.user_id {$whereSql}");
    foreach ($params as $key => $val) {
        $countStmt->bindValue($key, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $countStmt->execute();
    $totalCourses = (int)$countStmt->fetchColumn();
    $totalPages = max(1, (int)ceil($totalCourses / $perPage));
    $page = clamp_page($page, $totalPages);

    $stmt = $pdo->prepare(
        "SELECT c.class_id, c.class_name, c.categories, c.year, c.class_img, c.class_price, u.full_name AS teacher_name
         FROM classes c
         LEFT JOIN users u ON c.main_teacher_id = u.user_id
         {$whereSql}
         ORDER BY c.class_id DESC
         LIMIT :limit OFFSET :offset"
    );
    foreach ($params as $key => $val) {
        $stmt->bindValue($key, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', ($page - 1) * $perPage, PDO::PARAM_INT);
    $stmt->execute();
    $courses = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $ex) {
    error_log('Courses fetch failed: ' . $ex->getMessage());
}

$placeholderImages = [
    'https://images.unsplash.com/photo-1581091215367-59ab6b9c47f2?auto=format&fit=crop&w=800&q=80',
    'https://images.unsplash.com/photo-1558655146-d09347e92766?auto=format&fit=crop&w=800&q=80',
    'https://images.unsplash.com/photo-1581092334640-39c07b0c3b76?auto=format&fit=crop&w=800&q=80',
];

$buildCourseUrl = static function (array $overrides = []) use ($basePath, $filterTeacherId, $filterCategory, $searchTerm): string {
    $q = array_filter(array_merge([
        'teacher_id' => $filterTeacherId > 0 ? $filterTeacherId : null,
        'cat' => ($filterCategory !== '' && $filterCategory !== 'all') ? $filterCategory : null,
        'q' => $searchTerm !== '' ? $searchTerm : null,
    ], $overrides), static fn($v) => $v !== null && $v !== '');
    return $basePath . '/user/courses.php' . ($q ? '?' . http_build_query($q) : '');
};

include __DIR__ . '/header.php';
?>

<!-- Hero -->
<section class="bg-gradient-to-r from-indigo-600 via-purple-600 to-pink-600 text-white text-center py-20 px-6">
    <h1 class="text-4xl md:text-5xl font-bold mb-4">Explore Our Courses</h1>
    <p class="text-lg text-gray-100 max-w-2xl mx-auto mb-8">
        Discover interactive classes taught by expert instructors.
    </p>
    <form method="get" action="<?php echo e($basePath . '/user/courses.php'); ?>" class="max-w-xl mx-auto flex items-center bg-white rounded-xl overflow-hidden shadow-md">
        <?php if ($filterTeacherId > 0): ?>
            <input type="hidden" name="teacher_id" value="<?php echo (int)$filterTeacherId; ?>">
        <?php endif; ?>
        <?php if ($filterCategory !== '' && $filterCategory !== 'all'): ?>
            <input type="hidden" name="cat" value="<?php echo e($filterCategory); ?>">
        <?php endif; ?>
        <input type="text" name="q" value="<?php echo e($searchTerm); ?>" placeholder="Search for a class or instructor..." class="flex-grow px-4 py-3 text-gray-700 outline-none">
        <button type="submit" class="bg-indigo-600 text-white px-6 py-3 font-semibold hover:bg-indigo-700 transition">Search</button>
    </form>
    <?php if ($filterTeacherId > 0): ?>
        <p class="mt-4 text-indigo-50 text-sm">
            Showing classes by <?php echo e($filterTeacherName ?: 'selected instructor'); ?>.
            <a href="<?php echo e($basePath . '/user/courses.php'); ?>" class="underline ml-2">Show all</a>
        </p>
    <?php endif; ?>
</section>

<?php if (!empty($categories)): ?>
<!-- Filter Bar -->
<section class="bg-white shadow-sm py-4 px-6 sticky top-[96px] z-40">
    <div class="max-w-6xl mx-auto flex flex-wrap justify-center gap-3">
        <?php $allActive = ($filterCategory === '' || $filterCategory === 'all'); ?>
        <a href="<?php echo e($buildCourseUrl(['cat' => null, 'page' => 1])); ?>"
           class="px-5 py-2 rounded-full font-medium transition <?php echo $allActive ? 'bg-indigo-600 text-white' : 'border border-indigo-600 text-indigo-600 hover:bg-indigo-50'; ?>">All</a>
        <?php foreach ($categories as $cat): ?>
            <?php $isActive = ($filterCategory === $cat); ?>
            <a href="<?php echo e($buildCourseUrl(['cat' => $cat, 'page' => 1])); ?>"
               class="px-5 py-2 rounded-full font-medium transition <?php echo $isActive ? 'bg-indigo-600 text-white' : 'border border-indigo-600 text-indigo-600 hover:bg-indigo-50'; ?>"><?php echo e($cat); ?></a>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>

<!-- Courses Grid -->
<section class="py-16 px-6">
    <div class="max-w-6xl mx-auto">
        <?php if (!empty($courses)): ?>
        <div class="grid gap-10 sm:grid-cols-2 lg:grid-cols-3">
            <?php foreach ($courses as $i => $course):
                $img = safe_url($course['class_img'] ?? null, $basePath, true) ?? $placeholderImages[$i % count($placeholderImages)];
                $teacher = !empty($course['teacher_name']) ? (string)$course['teacher_name'] : 'Instructor TBD';
                $cat = !empty($course['categories']) ? (string)$course['categories'] : 'Uncategorized';
            ?>
            <div class="bg-white rounded-2xl shadow hover:shadow-xl transition overflow-hidden flex flex-col">
                <img src="<?php echo e($img); ?>" alt="<?php echo e($course['class_name']); ?>" class="h-48 w-full object-cover">
                <div class="p-6 flex flex-col flex-1">
                    <span class="inline-block self-start bg-indigo-100 text-indigo-800 px-3 py-1 rounded-full text-xs font-medium mb-3"><?php echo e($cat); ?></span>
                    <h3 class="text-lg font-semibold mb-1"><?php echo e($course['class_name']); ?></h3>
                    <p class="text-gray-500 text-sm mb-2">Instructor: <?php echo e($teacher); ?></p>
                    <p class="text-gray-400 text-xs mb-4">Year <?php echo e($course['year']); ?></p>
                    <div class="mt-auto flex justify-between items-center">
                        <span class="text-indigo-600 font-bold text-sm"><?php echo e(number_format((int)($course['class_price'] ?? 0))); ?> MMK</span>
                        <a class="bg-indigo-600 text-white px-4 py-2 rounded-lg text-sm hover:bg-indigo-700 transition" href="<?php echo e($basePath . '/user/course-detail.php?class_id=' . urlencode((string)$course['class_id'])); ?>">Details</a>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php else: ?>
            <div class="text-center text-gray-600">No classes match your search or filter.</div>
        <?php endif; ?>

        <?php
            echo render_pagination($page, $totalPages, static function (int $p) use ($buildCourseUrl): string {
                return $buildCourseUrl(['page' => $p]);
            }, 'tailwind');
        ?>
    </div>
</section>

<?php include __DIR__ . '/footer.php'; ?>
