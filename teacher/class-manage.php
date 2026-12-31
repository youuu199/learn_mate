<?php
require_once __DIR__ . '/_common.php';

$classId = (int)($_GET['class_id'] ?? $_POST['class_id'] ?? 0);
if ($classId <= 0) {
    redirect_to($basePath . '/teacher/manage-class.php');
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $redirectUrl = $basePath . '/teacher/class-manage.php?class_id=' . $classId;

    if (!verify_csrf((string)($_POST['csrf_token'] ?? ''))) {
        set_flash('error', 'Invalid or expired security token. Please try again.');
        redirect_to($redirectUrl);
    }

    $action = (string)($_POST['action'] ?? '');

    if ($action === 'update_class') {
        $name = trim((string)($_POST['class_name'] ?? ''));
        $categories = trim((string)($_POST['categories'] ?? ''));
        $year = (int)($_POST['year'] ?? 0);

        if ($name === '' || $categories === '' || $year < 2000 || $year > 2100) {
            set_flash('error', 'Class name, category, and a valid year (2000-2100) are required.');
            redirect_to($redirectUrl);
        }
        if (mb_strlen($categories) > 50) {
            set_flash('error', 'Category must be 50 characters or fewer.');
            redirect_to($redirectUrl);
        }
        try {
            $stmt = $pdo->prepare(
                'UPDATE classes SET class_name = ?, categories = ?, year = ? WHERE class_id = ? AND main_teacher_id = ?'
            );
            $stmt->execute([$name, $categories, $year, $classId, $teacherId]);
            set_flash('success', 'Class details updated.');
        } catch (PDOException $ex) {
            error_log('Teacher class update failed: ' . $ex->getMessage());
            set_flash('error', 'Could not update class details.');
        }
        redirect_to($redirectUrl);
    }

    if ($action === 'update_class_image') {
        try {
            $imgStmt = $pdo->prepare('SELECT class_img FROM classes WHERE class_id = ? AND main_teacher_id = ? LIMIT 1');
            $imgStmt->execute([$classId, $teacherId]);
            $currentImg = $imgStmt->fetchColumn();
            if ($currentImg === false) {
                set_flash('error', 'Class not found.');
                redirect_to($basePath . '/teacher/manage-class.php');
            }
        } catch (PDOException $ex) {
            error_log('Teacher class image lookup failed: ' . $ex->getMessage());
            set_flash('error', 'Could not update class image right now.');
            redirect_to($redirectUrl);
        }

        if (empty($_FILES['class_image'])) {
            set_flash('error', 'Please choose an image to upload.');
            redirect_to($redirectUrl);
        }

        $upload = handle_secure_upload(
            $_FILES['class_image'],
            'classes',
            ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'],
            3 * 1024 * 1024,
            'class_' . $classId
        );
        if (!$upload['ok']) {
            set_flash('error', (string)($upload['error'] ?? 'Invalid image. Use JPG, PNG, or WebP up to 3MB.'));
            redirect_to($redirectUrl);
        }

        try {
            $updateImg = $pdo->prepare('UPDATE classes SET class_img = ? WHERE class_id = ? AND main_teacher_id = ?');
            $updateImg->execute([$upload['path'], $classId, $teacherId]);
            if ($currentImg) {
                delete_upload_file((string)$currentImg, 'classes');
            }
            set_flash('success', 'Class image updated.');
        } catch (PDOException $ex) {
            error_log('Teacher class image update failed: ' . $ex->getMessage());
            delete_upload_file($upload['path'], 'classes');
            set_flash('error', 'Could not update class image right now.');
        }
        redirect_to($redirectUrl);
    }
}

$class = null;
try {
    $stmt = $pdo->prepare(
        "SELECT c.class_id, c.class_name, c.categories, c.year, c.class_img,
                COUNT(e.enrollment_id) AS student_count
         FROM classes c
         LEFT JOIN enrollments e
           ON e.class_id = c.class_id
          AND LOWER(COALESCE(e.transaction_status, 'pending')) = 'approved'
         WHERE c.class_id = ? AND c.main_teacher_id = ?
         GROUP BY c.class_id, c.class_name, c.categories, c.year, c.class_img
         LIMIT 1"
    );
    $stmt->execute([$classId, $teacherId]);
    $class = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
} catch (PDOException $ex) {
    error_log('Teacher class fetch failed: ' . $ex->getMessage());
}

if (!$class) {
    set_flash('error', 'Class not found or you do not have access to it.');
    redirect_to($basePath . '/teacher/manage-class.php');
}

$flash = get_flash();
$classImgUrl = safe_url($class['class_img'] ?? null, $basePath, true);
$pageTitle = 'Manage Class';
include __DIR__ . '/layout/header.php';
include __DIR__ . '/layout/sidebar.php';
?>
    <main>
        <div style="display:flex; align-items:center; gap:12px; justify-content:space-between; flex-wrap:wrap; margin-bottom:12px;">
            <div>
                <div class="muted" style="font-size:13px; margin-bottom:4px;">
                    <a href="<?php echo e($basePath . '/teacher/manage-class.php'); ?>" style="color:inherit; text-decoration:underline;">Classes</a>
                    / <?php echo e($class['class_name']); ?>
                </div>
                <h1 style="margin:0 0 6px;">Manage &ldquo;<?php echo e($class['class_name']); ?>&rdquo;</h1>
                <p class="muted" style="margin:0;">Year <?php echo e($class['year']); ?> &bull; Approved Students: <?php echo e($class['student_count']); ?></p>
            </div>
            <a class="button" href="<?php echo e($basePath . '/teacher/manage-class.php'); ?>">Back to Classes</a>
        </div>

        <?php if ($flash): ?>
            <div class="flash <?php echo $flash['type'] === 'success' ? 'flash-success' : 'flash-error'; ?>" data-flash>
                <?php echo e($flash['message']); ?>
            </div>
        <?php endif; ?>

        <div class="card" style="margin-bottom:14px;">
            <h2 style="margin-top:0;">Class Image</h2>
            <div style="display:flex; gap:14px; flex-wrap:wrap; align-items:flex-start;">
                <div style="width:260px; height:150px; border:1px solid #e5e7eb; border-radius:12px; overflow:hidden; background:#f8fafc; display:flex; align-items:center; justify-content:center;">
                    <?php if ($classImgUrl !== null): ?>
                        <img src="<?php echo e($classImgUrl); ?>" alt="Class image" style="width:100%; height:100%; object-fit:cover;">
                    <?php else: ?>
                        <span class="muted" style="padding:8px; text-align:center;">No image set</span>
                    <?php endif; ?>
                </div>
                <form method="post" enctype="multipart/form-data" style="display:grid; gap:8px; flex:1; min-width:240px; max-width:420px;">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="action" value="update_class_image">
                    <input type="hidden" name="class_id" value="<?php echo (int)$class['class_id']; ?>">
                    <div style="display:flex; flex-direction:column; gap:6px;">
                        <label class="muted" style="font-size:12px;">Upload new image (JPG/PNG/WebP, max 3MB)</label>
                        <input type="file" name="class_image" accept="image/jpeg,image/png,image/webp" required style="padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px;">
                        <p class="muted" style="margin:0; font-size:12px;">Tip: Landscape images look best in listings.</p>
                    </div>
                    <button type="submit" class="button" style="width:max-content; background:#0ea5e9;">Save Image</button>
                </form>
            </div>
        </div>

        <div class="card" style="margin-bottom:14px;">
            <h2 style="margin-top:0;">Class Details</h2>
            <form method="post" style="display:grid; gap:10px; max-width:420px;">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="update_class">
                <input type="hidden" name="class_id" value="<?php echo (int)$class['class_id']; ?>">
                <div>
                    <label class="muted" style="font-size:12px;">Class Name</label>
                    <input name="class_name" type="text" value="<?php echo e($class['class_name']); ?>" required style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;">
                </div>
                <div>
                    <label class="muted" style="font-size:12px;">Category</label>
                    <input name="categories" type="text" value="<?php echo e($class['categories'] ?? ''); ?>" maxlength="50" required style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;">
                </div>
                <div style="width:140px;">
                    <label class="muted" style="font-size:12px;">Year</label>
                    <input name="year" type="number" min="2000" max="2100" value="<?php echo e($class['year']); ?>" required style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;">
                </div>
                <button type="submit" class="button" style="width:max-content;">Save Changes</button>
            </form>
        </div>

        <div class="card">
            <h2 style="margin-top:0;">Manage Content</h2>
            <p class="muted" style="margin:0 0 10px;">Add or manage materials for this class.</p>
            <div class="grid" style="grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap:10px;">
                <a class="button" style="display:block; text-align:center;" href="<?php echo e($basePath . '/teacher/assignments.php?class_id=' . urlencode((string)$class['class_id'])); ?>">Assignments</a>
                <a class="button" style="display:block; text-align:center;" href="<?php echo e($basePath . '/teacher/assignment-requests.php?class_id=' . urlencode((string)$class['class_id'])); ?>">Submissions / Grades</a>
                <a class="button" style="display:block; text-align:center;" href="<?php echo e($basePath . '/teacher/quizzes.php?class_id=' . urlencode((string)$class['class_id'])); ?>">Quizzes</a>
                <a class="button" style="display:block; text-align:center;" href="<?php echo e($basePath . '/teacher/materials.php?class_id=' . urlencode((string)$class['class_id'])); ?>">Materials</a>
                <a class="button" style="display:block; text-align:center;" href="<?php echo e($basePath . '/teacher/lessons.php?class_id=' . urlencode((string)$class['class_id'])); ?>">Lessons</a>
                <a class="button" style="display:block; text-align:center;" href="<?php echo e($basePath . '/teacher/announcements.php?class_id=' . urlencode((string)$class['class_id'])); ?>">Announcements</a>
                <a class="button" style="display:block; text-align:center;" href="<?php echo e($basePath . '/teacher/reports.php?class_id=' . urlencode((string)$class['class_id'])); ?>">Reports</a>
                <a class="button" style="display:block; text-align:center;" href="<?php echo e($basePath . '/teacher/messages.php?class_id=' . urlencode((string)$class['class_id'])); ?>">Chats</a>
            </div>
        </div>
    </main>
<?php include __DIR__ . '/layout/footer.php'; ?>
