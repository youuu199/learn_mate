<?php
require_once __DIR__ . '/_common.php';

$pageTitle = 'Classes';

$search = trim((string)($_GET['search'] ?? ''));
$yearFilter = trim((string)($_GET['year'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 10;
$loadError = '';
$editId = (int)($_GET['edit'] ?? 0);
$editClass = null;

$listQuery = static function (array $overrides = []) use ($basePath, $search, $yearFilter, $page): string {
    $params = array_merge([
        'search' => $search,
        'year' => $yearFilter,
        'page' => $page,
    ], $overrides);
    $params = array_filter($params, static fn($v) => $v !== '' && $v !== null);
    return $basePath . '/admin/classes.php' . ($params ? '?' . http_build_query($params) : '');
};

$createError = '';
$createValues = ['class_name' => '', 'categories' => '', 'year' => date('Y'), 'class_price' => '0', 'main_teacher_id' => '', 'description' => ''];
$editError = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if (!verify_csrf((string)($_POST['csrf_token'] ?? ''))) {
        set_flash('error', 'Invalid or expired security token. Please try again.');
        redirect_to($listQuery());
    }

    if ($action === 'create_class') {
        $className = trim((string)($_POST['class_name'] ?? ''));
        $categories = trim((string)($_POST['categories'] ?? ''));
        $yearInput = (int)($_POST['year'] ?? 0);
        $priceRaw = trim((string)($_POST['class_price'] ?? ''));
        $classPrice = is_numeric($priceRaw) ? (int)$priceRaw : -1;
        $teacherId = (int)($_POST['main_teacher_id'] ?? 0);
        $description = trim((string)($_POST['description'] ?? ''));

        $createValues = [
            'class_name' => $className,
            'categories' => $categories,
            'year' => (string)($_POST['year'] ?? ''),
            'class_price' => $priceRaw,
            'main_teacher_id' => (string)$teacherId,
            'description' => $description,
        ];

        if ($className === '' || $categories === '' || $yearInput < 2000 || $yearInput > 2100 || $teacherId <= 0 || $classPrice < 0) {
            $createError = 'Class name, category, valid year (2000-2100), non-negative price, and teacher are required.';
        } elseif (mb_strlen($categories) > 50) {
            $createError = 'Category must be 50 characters or fewer.';
        } elseif (mb_strlen($description) > 255) {
            $createError = 'Description must be 255 characters or fewer.';
        } else {
            try {
                $check = $pdo->prepare("SELECT COUNT(*) FROM users WHERE user_id = ? AND role = 'teacher'");
                $check->execute([$teacherId]);
                if (!(int)$check->fetchColumn()) {
                    $createError = 'Selected main teacher is invalid.';
                } else {
                    $stmt = $pdo->prepare(
                        'INSERT INTO classes (class_name, categories, year, main_teacher_id, class_price, description)
                         VALUES (?, ?, ?, ?, ?, ?)'
                    );
                    $stmt->execute([$className, $categories, $yearInput, $teacherId, $classPrice, $description === '' ? null : $description]);
                    set_flash('success', 'Class created.');
                    redirect_to($listQuery(['page' => 1]));
                }
            } catch (PDOException $ex) {
                error_log('Admin create class failed: ' . $ex->getMessage());
                $createError = 'Unable to create class.';
            }
        }
    } elseif ($action === 'delete_class') {
        $classId = (int)($_POST['class_id'] ?? 0);
        if ($classId <= 0) {
            set_flash('error', 'Invalid class.');
            redirect_to($listQuery());
        }

        try {
            $stmt = $pdo->prepare('SELECT class_img FROM classes WHERE class_id = ? LIMIT 1');
            $stmt->execute([$classId]);
            $classRow = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$classRow) {
                set_flash('error', 'Class not found.');
                redirect_to($listQuery());
            }

            // Collect files to delete after commit.
            $assignFiles = $pdo->prepare(
                'SELECT s.feedback' . (table_has_column($pdo, 'assignment_submissions', 'file_path') ? ', s.file_path' : '') . '
                 FROM assignment_submissions s
                 JOIN assignments a ON a.assignment_id = s.assignment_id
                 WHERE a.class_id = ?'
            );
            $assignFiles->execute([$classId]);
            $subFileRows = $assignFiles->fetchAll(PDO::FETCH_ASSOC);

            $matStmt = $pdo->prepare('SELECT file_url FROM learning_materials WHERE class_id = ?');
            $matStmt->execute([$classId]);
            $matFiles = $matStmt->fetchAll(PDO::FETCH_COLUMN);

            $txStmt = $pdo->prepare('SELECT transaction_screenshot FROM enrollments WHERE class_id = ?');
            $txStmt->execute([$classId]);
            $txFiles = $txStmt->fetchAll(PDO::FETCH_COLUMN);

            $certStmt = $pdo->prepare('SELECT certificate_url FROM certificates WHERE class_id = ?');
            $certStmt->execute([$classId]);
            $certFiles = $certStmt->fetchAll(PDO::FETCH_COLUMN);

            $pdo->beginTransaction();
            $pdo->prepare('DELETE FROM quiz_answers WHERE question_id IN (SELECT question_id FROM quiz_questions WHERE quiz_id IN (SELECT quiz_id FROM quizzes WHERE class_id = ?))')->execute([$classId]);
            $pdo->prepare('DELETE FROM quiz_questions WHERE quiz_id IN (SELECT quiz_id FROM quizzes WHERE class_id = ?)')->execute([$classId]);
            $pdo->prepare('DELETE FROM quiz_submissions WHERE quiz_id IN (SELECT quiz_id FROM quizzes WHERE class_id = ?)')->execute([$classId]);
            $pdo->prepare('DELETE FROM quizzes WHERE class_id = ?')->execute([$classId]);
            $pdo->prepare('DELETE FROM assignment_submissions WHERE assignment_id IN (SELECT assignment_id FROM assignments WHERE class_id = ?)')->execute([$classId]);
            $pdo->prepare('DELETE FROM assignments WHERE class_id = ?')->execute([$classId]);
            if (table_exists($pdo, 'lesson_progress')) {
                $pdo->prepare('DELETE FROM lesson_progress WHERE lesson_id IN (SELECT lesson_id FROM lessons WHERE class_id = ?)')->execute([$classId]);
            }
            $pdo->prepare('DELETE FROM lessons WHERE class_id = ?')->execute([$classId]);
            $pdo->prepare('DELETE FROM learning_materials WHERE class_id = ?')->execute([$classId]);
            $pdo->prepare('DELETE FROM announcements WHERE class_id = ?')->execute([$classId]);
            $pdo->prepare('DELETE FROM feedback WHERE class_id = ?')->execute([$classId]);
            $pdo->prepare('DELETE FROM certificates WHERE class_id = ?')->execute([$classId]);
            $pdo->prepare('DELETE FROM enrollments WHERE class_id = ?')->execute([$classId]);
            $del = $pdo->prepare('DELETE FROM classes WHERE class_id = ?');
            $del->execute([$classId]);
            $pdo->commit();

            delete_upload_file($classRow['class_img'] ?? null, 'classes');
            foreach ($subFileRows as $sr) {
                $parts = get_submission_parts($sr);
                delete_upload_file($parts['file_path'], 'assignments');
            }
            foreach ($matFiles as $mf) {
                delete_upload_file($mf, 'materials');
            }
            foreach ($txFiles as $tf) {
                delete_upload_file($tf, 'transactions');
            }
            foreach ($certFiles as $cf) {
                delete_upload_file($cf, 'certificates');
            }

            set_flash('success', 'Class deleted.');
            redirect_to($listQuery());
        } catch (PDOException $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Admin delete class failed: ' . $ex->getMessage());
            set_flash('error', 'Unable to delete class.');
            redirect_to($listQuery());
        }
    } elseif ($action === 'update_class') {
        $classId = (int)($_POST['class_id'] ?? 0);
        $className = trim((string)($_POST['class_name'] ?? ''));
        $categories = trim((string)($_POST['categories'] ?? ''));
        $yearInput = (int)($_POST['year'] ?? 0);
        $priceRaw = trim((string)($_POST['class_price'] ?? ''));
        $classPrice = is_numeric($priceRaw) ? (int)$priceRaw : -1;
        $teacherId = (int)($_POST['main_teacher_id'] ?? 0);
        $description = trim((string)($_POST['description'] ?? ''));

        $editId = $classId;
        $editClass = [
            'class_id' => $classId,
            'class_name' => $className,
            'categories' => $categories,
            'year' => $_POST['year'] ?? '',
            'class_price' => $priceRaw,
            'main_teacher_id' => $teacherId,
            'description' => $description,
        ];

        if ($classId <= 0 || $className === '' || $categories === '' || $yearInput < 2000 || $yearInput > 2100 || $teacherId <= 0 || $classPrice < 0) {
            $editError = 'Class name, category, valid year (2000-2100), non-negative price, and teacher are required.';
        } elseif (mb_strlen($categories) > 50) {
            $editError = 'Category must be 50 characters or fewer.';
        } elseif (mb_strlen($description) > 255) {
            $editError = 'Description must be 255 characters or fewer.';
        } else {
            try {
                $check = $pdo->prepare("SELECT COUNT(*) FROM users WHERE user_id = ? AND role = 'teacher'");
                $check->execute([$teacherId]);
                if (!(int)$check->fetchColumn()) {
                    $editError = 'Selected main teacher is invalid.';
                } else {
                    $stmt = $pdo->prepare(
                        'UPDATE classes
                         SET class_name = ?, categories = ?, year = ?, main_teacher_id = ?, class_price = ?, description = ?
                         WHERE class_id = ?'
                    );
                    $stmt->execute([$className, $categories, $yearInput, $teacherId, $classPrice, $description === '' ? null : $description, $classId]);
                    set_flash('success', 'Class updated.');
                    redirect_to($listQuery());
                }
            } catch (PDOException $ex) {
                error_log('Admin update class failed: ' . $ex->getMessage());
                $editError = 'Unable to update class.';
            }
        }
    }
}

$flash = get_flash();

$totalClasses = $totalEnrollments = 0;
$classes = [];
$totalRows = 0;
$totalPages = 1;
$teacherOptions = [];

try {
    $totalClasses = (int)$pdo->query('SELECT COUNT(*) FROM classes')->fetchColumn();
    $totalEnrollments = (int)$pdo->query('SELECT COUNT(*) FROM enrollments')->fetchColumn();

    $where = [];
    $params = [];
    if ($yearFilter !== '' && ctype_digit($yearFilter)) {
        $where[] = 'c.year = :year';
        $params[':year'] = (int)$yearFilter;
    }
    if ($search !== '') {
        $where[] = '(c.class_name LIKE :s1 OR c.categories LIKE :s2 OR COALESCE(u.full_name, "") LIKE :s3)';
        $like = '%' . $search . '%';
        $params[':s1'] = $like;
        $params[':s2'] = $like;
        $params[':s3'] = $like;
    }
    $whereSql = $where ? (' WHERE ' . implode(' AND ', $where)) : '';

    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM classes c LEFT JOIN users u ON u.user_id = c.main_teacher_id' . $whereSql);
    $countStmt->execute($params);
    $totalRows = (int)$countStmt->fetchColumn();
    $totalPages = max(1, (int)ceil($totalRows / $perPage));
    $page = clamp_page($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    $sql = "
        SELECT c.class_id, c.class_name, c.categories, c.year, c.class_price, c.class_img,
               u.full_name AS teacher_name, COUNT(e.enrollment_id) AS students
        FROM classes c
        LEFT JOIN users u ON u.user_id = c.main_teacher_id
        LEFT JOIN enrollments e ON e.class_id = c.class_id
        {$whereSql}
        GROUP BY c.class_id, c.class_name, c.categories, c.year, c.class_price, c.class_img, u.full_name
        ORDER BY c.class_id DESC
        LIMIT :limit OFFSET :offset
    ";
    $stmt = $pdo->prepare($sql);
    foreach ($params as $key => $val) {
        $stmt->bindValue($key, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $classes = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $teacherOptions = $pdo->query("SELECT user_id, full_name FROM users WHERE role = 'teacher' ORDER BY full_name ASC")->fetchAll(PDO::FETCH_ASSOC);

    if ($editId > 0 && $editClass === null) {
        $editStmt = $pdo->prepare(
            'SELECT class_id, class_name, categories, year, class_price, main_teacher_id, description
             FROM classes WHERE class_id = ? LIMIT 1'
        );
        $editStmt->execute([$editId]);
        $editClass = $editStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
} catch (PDOException $ex) {
    error_log('Admin classes fetch failed: ' . $ex->getMessage());
    $loadError = 'Unable to load classes right now.';
}

include __DIR__ . '/layout/header.php';
include __DIR__ . '/layout/sidebar.php';
?>
    <main>
        <div style="margin-bottom:12px;">
            <p class="muted" style="margin:0;">Admin / Classes</p>
            <h1 style="margin:0;">Class Management</h1>
        </div>

        <div class="grid cards-3" style="margin-bottom:14px;">
            <div class="card">
                <p class="muted" style="margin:0;">Total classes</p>
                <h2 style="margin:4px 0 0;"><?php echo e($totalClasses); ?></h2>
            </div>
            <div class="card">
                <p class="muted" style="margin:0;">Enrollments</p>
                <h2 style="margin:4px 0 0;"><?php echo e($totalEnrollments); ?></h2>
            </div>
            <div class="card">
                <p class="muted" style="margin:0;">Per page</p>
                <h2 style="margin:4px 0 0;"><?php echo e($perPage); ?></h2>
            </div>
        </div>

        <?php if ($loadError !== ''): ?>
            <div class="flash flash-error"><?php echo e($loadError); ?></div>
        <?php endif; ?>
        <?php if ($flash): ?>
            <div class="flash <?php echo $flash['type'] === 'success' ? 'flash-success' : 'flash-error'; ?>" data-flash>
                <?php echo e($flash['message']); ?>
            </div>
        <?php endif; ?>
        <?php if ($createError !== ''): ?>
            <div class="flash flash-error"><?php echo e($createError); ?></div>
        <?php endif; ?>

        <?php if ($editClass): ?>
            <div id="edit-modal" style="position:fixed; inset:0; background:rgba(0,0,0,0.45); display:flex; align-items:center; justify-content:center; z-index:60;">
                <div style="background:#fff; border-radius:14px; padding:16px; width:100%; max-width:680px; box-shadow:0 20px 40px rgba(0,0,0,0.25); max-height:90vh; overflow-y:auto;">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">
                        <h3 style="margin:0;">Edit Class</h3>
                        <a class="button" style="background:#6b7280;" href="<?php echo e($listQuery()); ?>">Close</a>
                    </div>
                    <?php if ($editError !== ''): ?>
                        <div class="flash flash-error"><?php echo e($editError); ?></div>
                    <?php endif; ?>
                    <form method="post" action="<?php echo e($listQuery(['edit' => $editClass['class_id']])); ?>" style="display:grid; gap:10px; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));">
                        <?php echo csrf_field(); ?>
                        <input type="hidden" name="action" value="update_class">
                        <input type="hidden" name="class_id" value="<?php echo (int)$editClass['class_id']; ?>">
                        <div>
                            <label class="muted" style="font-size:12px;">Class name</label>
                            <input type="text" name="class_name" value="<?php echo e($editClass['class_name']); ?>" required style="padding:10px; border:1px solid #d1d5db; border-radius:8px; width:100%; box-sizing:border-box;">
                        </div>
                        <div>
                            <label class="muted" style="font-size:12px;">Category</label>
                            <input type="text" name="categories" value="<?php echo e($editClass['categories'] ?? ''); ?>" maxlength="50" required style="padding:10px; border:1px solid #d1d5db; border-radius:8px; width:100%; box-sizing:border-box;">
                        </div>
                        <div>
                            <label class="muted" style="font-size:12px;">Year</label>
                            <input type="number" name="year" value="<?php echo e($editClass['year']); ?>" min="2000" max="2100" required style="padding:10px; border:1px solid #d1d5db; border-radius:8px; width:100%; box-sizing:border-box;">
                        </div>
                        <div>
                            <label class="muted" style="font-size:12px;">Price</label>
                            <input type="number" name="class_price" value="<?php echo e($editClass['class_price'] ?? 0); ?>" min="0" required style="padding:10px; border:1px solid #d1d5db; border-radius:8px; width:100%; box-sizing:border-box;">
                        </div>
                        <div>
                            <label class="muted" style="font-size:12px;">Main Teacher</label>
                            <select name="main_teacher_id" required style="padding:10px; border:1px solid #d1d5db; border-radius:8px; width:100%; box-sizing:border-box;">
                                <option value="">Select teacher</option>
                                <?php foreach ($teacherOptions as $t): ?>
                                    <option value="<?php echo (int)$t['user_id']; ?>" <?php echo ((int)$editClass['main_teacher_id'] === (int)$t['user_id']) ? 'selected' : ''; ?>>
                                        <?php echo e($t['full_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div style="grid-column:1 / -1;">
                            <label class="muted" style="font-size:12px;">Description</label>
                            <textarea name="description" rows="2" maxlength="255" style="padding:10px; border:1px solid #d1d5db; border-radius:8px; width:100%; box-sizing:border-box;"><?php echo e($editClass['description'] ?? ''); ?></textarea>
                        </div>
                        <div style="display:flex; align-items:flex-end; gap:8px;">
                            <button type="submit" class="button">Save</button>
                            <a class="button" style="background:#6b7280;" href="<?php echo e($listQuery()); ?>">Cancel</a>
                        </div>
                    </form>
                </div>
            </div>
        <?php endif; ?>

        <div class="card" style="margin-bottom:14px;">
            <h3 style="margin-top:0;">Create Class</h3>
            <form method="post" action="<?php echo e($listQuery()); ?>" style="display:grid; gap:10px; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="create_class">
                <div>
                    <label class="muted" style="font-size:12px;">Class name</label>
                    <input type="text" name="class_name" value="<?php echo e($createValues['class_name']); ?>" required style="padding:10px; border:1px solid #d1d5db; border-radius:8px; width:100%; box-sizing:border-box;">
                </div>
                <div>
                    <label class="muted" style="font-size:12px;">Category</label>
                    <input type="text" name="categories" value="<?php echo e($createValues['categories']); ?>" maxlength="50" required style="padding:10px; border:1px solid #d1d5db; border-radius:8px; width:100%; box-sizing:border-box;">
                </div>
                <div>
                    <label class="muted" style="font-size:12px;">Year</label>
                    <input type="number" name="year" value="<?php echo e($createValues['year']); ?>" min="2000" max="2100" required style="padding:10px; border:1px solid #d1d5db; border-radius:8px; width:100%; box-sizing:border-box;">
                </div>
                <div>
                    <label class="muted" style="font-size:12px;">Price</label>
                    <input type="number" name="class_price" value="<?php echo e($createValues['class_price']); ?>" min="0" required style="padding:10px; border:1px solid #d1d5db; border-radius:8px; width:100%; box-sizing:border-box;">
                </div>
                <div>
                    <label class="muted" style="font-size:12px;">Main Teacher</label>
                    <select name="main_teacher_id" required style="padding:10px; border:1px solid #d1d5db; border-radius:8px; width:100%; box-sizing:border-box;">
                        <option value="">Select teacher</option>
                        <?php foreach ($teacherOptions as $t): ?>
                            <option value="<?php echo (int)$t['user_id']; ?>" <?php echo ((string)$createValues['main_teacher_id'] === (string)$t['user_id']) ? 'selected' : ''; ?>><?php echo e($t['full_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div style="grid-column:1 / -1;">
                    <label class="muted" style="font-size:12px;">Description</label>
                    <textarea name="description" rows="2" maxlength="255" style="padding:10px; border:1px solid #d1d5db; border-radius:8px; width:100%; box-sizing:border-box;"><?php echo e($createValues['description']); ?></textarea>
                </div>
                <div style="display:flex; align-items:flex-end;">
                    <button type="submit" class="button">Create</button>
                </div>
            </form>
        </div>

        <div class="card" style="margin-bottom:14px;">
            <form method="get" style="display:flex; gap:10px; align-items:flex-end; flex-wrap:wrap;">
                <div style="display:flex; flex-direction:column; gap:4px; min-width:180px;">
                    <label class="muted" style="font-size:12px;">Year</label>
                    <input type="number" name="year" value="<?php echo e($yearFilter); ?>" placeholder="e.g. 2026" style="padding:8px 10px; border:1px solid #d1d5db; border-radius:8px;">
                </div>
                <div style="display:flex; flex-direction:column; gap:4px; flex:1; min-width:220px;">
                    <label class="muted" style="font-size:12px;">Search (class, category, or teacher)</label>
                    <input type="text" name="search" value="<?php echo e($search); ?>" placeholder="Search..." style="padding:8px 10px; border:1px solid #d1d5db; border-radius:8px;">
                </div>
                <div style="display:flex; gap:8px; align-items:center;">
                    <button class="button" type="submit">Filter</button>
                    <a class="button" style="background:#6b7280;" href="<?php echo e($basePath . '/admin/classes.php'); ?>">Reset</a>
                </div>
            </form>
        </div>

        <div class="card">
            <div class="row" style="margin-bottom:8px;">
                <h3 style="margin:0;">Classes</h3>
                <span class="muted"><?php echo e($totalRows); ?> total</span>
            </div>
            <?php if ($classes): ?>
                <div style="overflow-x:auto;">
                    <table>
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>Name</th>
                                <th>Category</th>
                                <th>Year</th>
                                <th>Price</th>
                                <th>Main Teacher</th>
                                <th>Students</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($classes as $c): ?>
                                <tr>
                                    <td><?php echo e($c['class_id']); ?></td>
                                    <td><?php echo e($c['class_name']); ?></td>
                                    <td><?php echo e($c['categories'] ?? '-'); ?></td>
                                    <td><?php echo e($c['year']); ?></td>
                                    <td><?php echo e($c['class_price'] ?? 0); ?></td>
                                    <td><?php echo e($c['teacher_name'] ?? 'N/A'); ?></td>
                                    <td><?php echo e($c['students']); ?></td>
                                    <td style="display:flex; gap:6px; flex-wrap:wrap;">
                                        <a class="button" href="<?php echo e($listQuery(['edit' => $c['class_id']])); ?>">Edit</a>
                                        <form method="post" action="<?php echo e($listQuery()); ?>" style="margin:0;" onsubmit="return confirm('Delete this class and all linked data?');">
                                            <?php echo csrf_field(); ?>
                                            <input type="hidden" name="action" value="delete_class">
                                            <input type="hidden" name="class_id" value="<?php echo (int)$c['class_id']; ?>">
                                            <button type="submit" class="button button-danger">Delete</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php
                    echo render_pagination($page, $totalPages, static function (int $p) use ($listQuery): string {
                        return $listQuery(['page' => $p]);
                    });
                ?>
            <?php else: ?>
                <p class="muted" style="margin:0;">No classes found for this filter.</p>
            <?php endif; ?>
        </div>
    </main>
<?php include __DIR__ . '/layout/footer.php'; ?>
