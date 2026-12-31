<?php
require_once __DIR__ . '/_common.php';

$editId = (int)($_GET['edit'] ?? 0);
$editAssignment = null;
$filterClassId = isset($_GET['class_id']) ? (int)$_GET['class_id'] : 0;
$search = trim((string)($_GET['search'] ?? ''));
$page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$perPage = 8;
$totalRows = 0;
$totalPages = 1;

$redirectList = static function (array $extra = []) use ($basePath, $filterClassId, $search, $page): string {
    $q = array_filter(array_merge([
        'class_id' => $filterClassId > 0 ? $filterClassId : null,
        'search' => $search !== '' ? $search : null,
        'page' => $page > 1 ? $page : null,
    ], $extra), static fn($v) => $v !== null && $v !== '');
    return $basePath . '/teacher/assignments.php' . ($q ? '?' . http_build_query($q) : '');
};

$classOptions = [];
try {
    $stmt = $pdo->prepare('SELECT class_id, class_name, year FROM classes WHERE main_teacher_id = ? ORDER BY class_name');
    $stmt->execute([$teacherId]);
    $classOptions = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $ex) {
    error_log('Teacher assignment class options failed: ' . $ex->getMessage());
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if (!verify_csrf((string)($_POST['csrf_token'] ?? ''))) {
        set_flash('error', 'Invalid or expired security token. Please try again.');
        redirect_to($redirectList());
    }

    if ($action === 'update') {
        $assignmentId = (int)($_POST['assignment_id'] ?? 0);
        $title = trim((string)($_POST['title'] ?? ''));
        $description = trim((string)($_POST['description'] ?? ''));
        $dueDate = trim((string)($_POST['due_date'] ?? ''));
        $classId = (int)($_POST['class_id'] ?? 0);

        if ($assignmentId <= 0 || $title === '' || $classId <= 0) {
            set_flash('error', 'Title and class are required.');
            redirect_to($redirectList(['edit' => $assignmentId]));
        }
        if ($dueDate !== '' && !is_valid_date($dueDate)) {
            set_flash('error', 'Due date must be a valid YYYY-MM-DD date.');
            redirect_to($redirectList(['edit' => $assignmentId]));
        }

        try {
            $check = $pdo->prepare(
                'SELECT 1
                 FROM assignments a
                 JOIN classes c ON c.class_id = a.class_id
                 WHERE a.assignment_id = ? AND c.main_teacher_id = ?
                   AND EXISTS (SELECT 1 FROM classes c2 WHERE c2.class_id = ? AND c2.main_teacher_id = ?)
                 LIMIT 1'
            );
            $check->execute([$assignmentId, $teacherId, $classId, $teacherId]);
            if (!$check->fetchColumn()) {
                set_flash('error', 'Invalid assignment or class selection.');
            } else {
                $stmt = $pdo->prepare(
                    'UPDATE assignments SET title = ?, description = ?, due_date = ?, class_id = ? WHERE assignment_id = ?'
                );
                $stmt->execute([$title, $description === '' ? null : $description, $dueDate === '' ? null : $dueDate, $classId, $assignmentId]);
                set_flash('success', 'Assignment updated.');
            }
        } catch (PDOException $ex) {
            error_log('Teacher assignment update failed: ' . $ex->getMessage());
            set_flash('error', 'Unable to update assignment.');
        }
        redirect_to($redirectList());
    }

    if ($action === 'create') {
        $title = trim((string)($_POST['title'] ?? ''));
        $description = trim((string)($_POST['description'] ?? ''));
        $dueDate = trim((string)($_POST['due_date'] ?? ''));
        $classId = (int)($_POST['class_id'] ?? 0);

        if ($title === '' || $classId <= 0) {
            set_flash('error', 'Title and class are required.');
            redirect_to($redirectList());
        }
        if ($dueDate !== '' && !is_valid_date($dueDate)) {
            set_flash('error', 'Due date must be a valid YYYY-MM-DD date.');
            redirect_to($redirectList());
        }

        try {
            $check = $pdo->prepare('SELECT 1 FROM classes WHERE class_id = ? AND main_teacher_id = ? LIMIT 1');
            $check->execute([$classId, $teacherId]);
            if (!$check->fetchColumn()) {
                set_flash('error', 'Invalid class selection.');
            } else {
                $stmt = $pdo->prepare('INSERT INTO assignments (class_id, title, description, due_date) VALUES (?, ?, ?, ?)');
                $stmt->execute([$classId, $title, $description === '' ? null : $description, $dueDate === '' ? null : $dueDate]);
                set_flash('success', 'Assignment created.');
            }
        } catch (PDOException $ex) {
            error_log('Teacher assignment create failed: ' . $ex->getMessage());
            set_flash('error', 'Unable to create assignment.');
        }
        redirect_to($redirectList(['page' => 1]));
    }

    if ($action === 'delete') {
        $assignmentId = (int)($_POST['assignment_id'] ?? 0);
        if ($assignmentId <= 0) {
            set_flash('error', 'Invalid assignment.');
            redirect_to($redirectList());
        }
        try {
            $own = $pdo->prepare(
                'SELECT 1 FROM assignments a JOIN classes c ON c.class_id = a.class_id
                 WHERE a.assignment_id = ? AND c.main_teacher_id = ? LIMIT 1'
            );
            $own->execute([$assignmentId, $teacherId]);
            if (!$own->fetchColumn()) {
                set_flash('error', 'Invalid assignment.');
                redirect_to($redirectList());
            }

            $fileCols = 'feedback' . (table_has_column($pdo, 'assignment_submissions', 'file_path') ? ', file_path' : '');
            $fStmt = $pdo->prepare("SELECT {$fileCols} FROM assignment_submissions WHERE assignment_id = ?");
            $fStmt->execute([$assignmentId]);
            $subRows = $fStmt->fetchAll(PDO::FETCH_ASSOC);

            $pdo->beginTransaction();
            $pdo->prepare('DELETE FROM assignment_submissions WHERE assignment_id = ?')->execute([$assignmentId]);
            $pdo->prepare('DELETE FROM assignments WHERE assignment_id = ?')->execute([$assignmentId]);
            $pdo->commit();

            foreach ($subRows as $sr) {
                $parts = get_submission_parts($sr);
                delete_upload_file($parts['file_path'], 'assignments');
            }
            set_flash('success', 'Assignment deleted.');
        } catch (PDOException $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Teacher assignment delete failed: ' . $ex->getMessage());
            set_flash('error', 'Unable to delete assignment.');
        }
        redirect_to($redirectList());
    }
}

$flash = get_flash();
$assignments = [];
try {
    $where = ' WHERE c.main_teacher_id = :teacher_id ';
    $params = [':teacher_id' => $teacherId];
    if ($filterClassId > 0) {
        $where .= ' AND c.class_id = :class_id ';
        $params[':class_id'] = $filterClassId;
    }
    if ($search !== '') {
        $where .= ' AND (a.title LIKE :s1 OR COALESCE(a.description, "") LIKE :s2) ';
        $like = '%' . $search . '%';
        $params[':s1'] = $like;
        $params[':s2'] = $like;
    }

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM assignments a JOIN classes c ON c.class_id = a.class_id {$where}");
    foreach ($params as $key => $val) {
        $countStmt->bindValue($key, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $countStmt->execute();
    $totalRows = (int)$countStmt->fetchColumn();
    $totalPages = max(1, (int)ceil($totalRows / $perPage));
    $page = clamp_page($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    $stmt = $pdo->prepare(
        "SELECT a.assignment_id, a.title, a.description, a.due_date, a.class_id, c.class_name, c.year
         FROM assignments a
         JOIN classes c ON c.class_id = a.class_id
         {$where}
         ORDER BY a.assignment_id DESC
         LIMIT :limit OFFSET :offset"
    );
    foreach ($params as $key => $val) {
        $stmt->bindValue($key, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $assignments = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $ex) {
    error_log('Teacher assignments list failed: ' . $ex->getMessage());
}

if ($editId > 0) {
    try {
        $stmt = $pdo->prepare(
            'SELECT a.assignment_id, a.title, a.description, a.due_date, a.class_id
             FROM assignments a
             JOIN classes c ON c.class_id = a.class_id
             WHERE a.assignment_id = ? AND c.main_teacher_id = ?
             LIMIT 1'
        );
        $stmt->execute([$editId, $teacherId]);
        $editAssignment = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (PDOException $ex) {
        error_log('Teacher assignment fetch failed: ' . $ex->getMessage());
    }
}

$pageTitle = 'Assignments';
include __DIR__ . '/layout/header.php';
include __DIR__ . '/layout/sidebar.php';
?>
    <main>
        <div style="display:flex; align-items:center; gap:12px; justify-content:space-between; flex-wrap:wrap; margin-bottom:12px;">
            <div>
                <div class="muted" style="font-size:13px; margin-bottom:4px;">Classes / Assignments</div>
                <h1 style="margin:0;">Assignments</h1>
            </div>
            <a class="button" href="<?php echo e($basePath . '/teacher/manage-class.php'); ?>">Back to Classes</a>
        </div>

        <?php if ($flash): ?>
            <div class="flash <?php echo $flash['type'] === 'success' ? 'flash-success' : 'flash-error'; ?>" data-flash>
                <?php echo e($flash['message']); ?>
            </div>
        <?php endif; ?>

        <div class="card" style="margin-bottom:14px;">
            <h2 style="margin-top:0;">Create Assignment</h2>
            <form method="post" action="<?php echo e($redirectList()); ?>" style="display:grid; gap:10px; max-width:520px;">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="create">
                <div>
                    <label class="muted" style="font-size:12px;">Title</label>
                    <input name="title" type="text" required style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;">
                </div>
                <div>
                    <label class="muted" style="font-size:12px;">Description (optional)</label>
                    <textarea name="description" rows="3" style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;"></textarea>
                </div>
                <div style="display:grid; gap:10px; grid-template-columns:1fr 1fr;">
                    <div>
                        <label class="muted" style="font-size:12px;">Due Date (optional)</label>
                        <input name="due_date" type="date" style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;">
                    </div>
                    <div>
                        <label class="muted" style="font-size:12px;">Class</label>
                        <select name="class_id" required style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;">
                            <option value="">Select a class</option>
                            <?php foreach ($classOptions as $opt): ?>
                                <option value="<?php echo (int)$opt['class_id']; ?>" <?php echo $filterClassId === (int)$opt['class_id'] ? 'selected' : ''; ?>>
                                    <?php echo e($opt['class_name'] . ' - Year ' . $opt['year']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <button type="submit" class="button" style="width:max-content;">Create</button>
            </form>
        </div>

        <?php if ($editAssignment): ?>
            <div id="edit-modal" style="position:fixed; inset:0; background:rgba(0,0,0,0.45); display:flex; align-items:center; justify-content:center; z-index:60;">
                <div style="background:#fff; border-radius:14px; padding:16px; width:100%; max-width:640px; box-shadow:0 20px 40px rgba(0,0,0,0.25); max-height:90vh; overflow-y:auto;">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">
                        <h2 style="margin:0;">Edit Assignment</h2>
                        <a class="button" style="background:#6b7280;" href="<?php echo e($redirectList()); ?>">Close</a>
                    </div>
                    <form method="post" action="<?php echo e($redirectList()); ?>" style="display:grid; gap:10px;">
                        <?php echo csrf_field(); ?>
                        <input type="hidden" name="action" value="update">
                        <input type="hidden" name="assignment_id" value="<?php echo (int)$editAssignment['assignment_id']; ?>">
                        <div>
                            <label class="muted" style="font-size:12px;">Title</label>
                            <input name="title" type="text" value="<?php echo e($editAssignment['title']); ?>" required style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;">
                        </div>
                        <div>
                            <label class="muted" style="font-size:12px;">Description (optional)</label>
                            <textarea name="description" rows="3" style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;"><?php echo e($editAssignment['description'] ?? ''); ?></textarea>
                        </div>
                        <div style="display:grid; gap:10px; grid-template-columns:1fr 1fr;">
                            <div>
                                <label class="muted" style="font-size:12px;">Due Date (optional)</label>
                                <input name="due_date" type="date" value="<?php echo e($editAssignment['due_date'] ?? ''); ?>" style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;">
                            </div>
                            <div>
                                <label class="muted" style="font-size:12px;">Class</label>
                                <select name="class_id" required style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;">
                                    <option value="">Select a class</option>
                                    <?php foreach ($classOptions as $opt): ?>
                                        <option value="<?php echo (int)$opt['class_id']; ?>" <?php echo ((int)$editAssignment['class_id'] === (int)$opt['class_id']) ? 'selected' : ''; ?>>
                                            <?php echo e($opt['class_name'] . ' - Year ' . $opt['year']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div style="display:flex; gap:8px;">
                            <button type="submit" class="button">Save</button>
                            <a class="button" style="background:#6b7280;" href="<?php echo e($redirectList()); ?>">Cancel</a>
                        </div>
                    </form>
                </div>
            </div>
        <?php endif; ?>

        <div class="card">
            <h2 style="margin-top:0;">My Assignments</h2>
            <form method="get" style="display:grid; gap:10px; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); align-items:end; margin-bottom:12px;">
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
                    <label class="muted" style="font-size:12px;">Search</label>
                    <input type="text" name="search" value="<?php echo e($search); ?>" placeholder="Search title or description" style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px;">
                </div>
                <div style="display:flex; gap:8px; align-items:center;">
                    <button type="submit" class="button">Apply</button>
                    <a class="button" href="<?php echo e($basePath . '/teacher/assignments.php'); ?>" style="background:#6b7280;">Reset</a>
                </div>
            </form>
            <?php if (!empty($assignments)): ?>
                <div style="overflow-x:auto;">
                    <table>
                        <thead>
                            <tr>
                                <th>Title</th>
                                <th>Class</th>
                                <th>Due Date</th>
                                <th>Description</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($assignments as $a): ?>
                                <tr>
                                    <td><?php echo e($a['title']); ?></td>
                                    <td><?php echo e($a['class_name'] . ' - Year ' . $a['year']); ?></td>
                                    <td><?php echo e($a['due_date'] ?: '—'); ?></td>
                                    <td><?php echo nl2br(e($a['description'] ?: '-')); ?></td>
                                    <td style="white-space:nowrap;">
                                        <a class="button" style="background:#0ea5e9;" href="<?php echo e($redirectList(['edit' => $a['assignment_id']])); ?>">Edit</a>
                                        <a class="button" href="<?php echo e($basePath . '/teacher/assignment-requests.php?class_id=' . urlencode((string)$a['class_id']) . '&assignment_id=' . urlencode((string)$a['assignment_id'])); ?>">Submissions</a>
                                        <form method="post" action="<?php echo e($redirectList()); ?>" style="display:inline;" onsubmit="return confirm('Delete this assignment and all its submissions?');">
                                            <?php echo csrf_field(); ?>
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="assignment_id" value="<?php echo (int)$a['assignment_id']; ?>">
                                            <button type="submit" class="button button-danger">Delete</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <p class="muted" style="margin:0;">No assignments yet.</p>
            <?php endif; ?>
        </div>

        <?php if ($totalPages > 1): ?>
            <div class="card" style="margin-top:14px;">
                <?php
                    echo render_pagination($page, $totalPages, static function (int $p) use ($redirectList): string {
                        return $redirectList(['page' => $p]);
                    });
                ?>
            </div>
        <?php endif; ?>
    </main>
<?php include __DIR__ . '/layout/footer.php'; ?>
