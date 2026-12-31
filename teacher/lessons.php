<?php
require_once __DIR__ . '/_common.php';

$filterClassId = isset($_GET['class_id']) ? (int)$_GET['class_id'] : 0;
$search = trim((string)($_GET['search'] ?? ''));
$page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$perPage = 8;
$totalRows = 0;
$totalPages = 1;

$lessonUrl = static function (array $params = []) use ($basePath, $filterClassId, $search, $page): string {
    $q = array_filter(array_merge([
        'page' => $page > 1 ? $page : null,
        'class_id' => $filterClassId > 0 ? $filterClassId : null,
        'search' => $search !== '' ? $search : null,
    ], $params), static fn($v) => $v !== null && $v !== '');
    return $basePath . '/teacher/lessons.php' . ($q ? '?' . http_build_query($q) : '');
};

$classOptions = [];
try {
    $stmt = $pdo->prepare('SELECT class_id, class_name, year FROM classes WHERE main_teacher_id = ? ORDER BY class_name');
    $stmt->execute([$teacherId]);
    $classOptions = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $ex) {
    error_log('Teacher lessons class options failed: ' . $ex->getMessage());
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $returnPage = max(1, (int)($_POST['return_page'] ?? $page));
    $returnClass = (int)($_POST['return_class_id'] ?? $filterClassId);
    $returnSearch = trim((string)($_POST['return_search'] ?? $search));
    $backUrl = $lessonUrl(['page' => $returnPage, 'class_id' => $returnClass > 0 ? $returnClass : null, 'search' => $returnSearch !== '' ? $returnSearch : null]);

    if (!verify_csrf((string)($_POST['csrf_token'] ?? ''))) {
        set_flash('error', 'Invalid or expired security token. Please try again.');
        redirect_to($backUrl);
    }

    if ($action === 'create' || $action === 'update') {
        $lessonId = (int)($_POST['lesson_id'] ?? 0);
        $title = trim((string)($_POST['lesson_title'] ?? ''));
        $description = trim((string)($_POST['lesson_description'] ?? ''));
        $lessonDate = trim((string)($_POST['lesson_date'] ?? ''));
        $classId = (int)($_POST['class_id'] ?? 0);
        $youtubeLink = trim((string)($_POST['youtube_link'] ?? ''));
        $pdfUrl = trim((string)($_POST['pdf_url'] ?? ''));
        $imageUrl = trim((string)($_POST['image_url'] ?? ''));

        if ($title === '' || !is_valid_date($lessonDate) || $classId <= 0 || ($action === 'update' && $lessonId <= 0)) {
            set_flash('error', 'Title, valid date (YYYY-MM-DD), and class are required.');
            redirect_to($backUrl);
        }
        foreach (['YouTube link' => $youtubeLink, 'PDF URL' => $pdfUrl, 'Image URL' => $imageUrl] as $label => $u) {
            if ($u !== '' && !is_valid_external_url($u)) {
                set_flash('error', $label . ' must be a valid http(s) URL.');
                redirect_to($backUrl);
            }
        }

        try {
            $check = $pdo->prepare('SELECT 1 FROM classes WHERE class_id = ? AND main_teacher_id = ? LIMIT 1');
            $check->execute([$classId, $teacherId]);
            if (!$check->fetchColumn()) {
                set_flash('error', 'Invalid class selection.');
                redirect_to($backUrl);
            }

            if ($action === 'create') {
                $stmt = $pdo->prepare(
                    'INSERT INTO lessons (class_id, lesson_title, lesson_description, lesson_date, youtube_link, pdf_url, image_url, created_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $stmt->execute([
                    $classId,
                    $title,
                    $description === '' ? null : $description,
                    $lessonDate,
                    $youtubeLink === '' ? null : $youtubeLink,
                    $pdfUrl === '' ? null : $pdfUrl,
                    $imageUrl === '' ? null : $imageUrl,
                    $teacherId,
                ]);
                set_flash('success', 'Lesson created.');
            } else {
                $stmt = $pdo->prepare(
                    'UPDATE lessons l
                     JOIN classes c ON c.class_id = l.class_id
                     SET l.lesson_title = ?, l.lesson_description = ?, l.lesson_date = ?, l.class_id = ?,
                         l.youtube_link = ?, l.pdf_url = ?, l.image_url = ?
                     WHERE l.lesson_id = ? AND c.main_teacher_id = ?'
                );
                $stmt->execute([
                    $title,
                    $description === '' ? null : $description,
                    $lessonDate,
                    $classId,
                    $youtubeLink === '' ? null : $youtubeLink,
                    $pdfUrl === '' ? null : $pdfUrl,
                    $imageUrl === '' ? null : $imageUrl,
                    $lessonId,
                    $teacherId,
                ]);
                set_flash('success', 'Lesson updated.');
            }
        } catch (PDOException $ex) {
            error_log('Teacher lesson save failed: ' . $ex->getMessage());
            set_flash('error', 'Unable to save lesson.');
        }
        redirect_to($backUrl);
    }

    if ($action === 'delete') {
        $lessonId = (int)($_POST['lesson_id'] ?? 0);
        if ($lessonId > 0) {
            try {
                $pdo->beginTransaction();
                if (table_exists($pdo, 'lesson_progress')) {
                    $pdo->prepare(
                        'DELETE lp FROM lesson_progress lp
                         JOIN lessons l ON l.lesson_id = lp.lesson_id
                         JOIN classes c ON c.class_id = l.class_id
                         WHERE l.lesson_id = ? AND c.main_teacher_id = ?'
                    )->execute([$lessonId, $teacherId]);
                }
                $stmt = $pdo->prepare(
                    'DELETE l FROM lessons l JOIN classes c ON c.class_id = l.class_id
                     WHERE l.lesson_id = ? AND c.main_teacher_id = ?'
                );
                $stmt->execute([$lessonId, $teacherId]);
                $pdo->commit();
                set_flash('success', 'Lesson deleted.');
            } catch (PDOException $ex) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Teacher lesson delete failed: ' . $ex->getMessage());
                set_flash('error', 'Unable to delete lesson.');
            }
        }
        redirect_to($backUrl);
    }
}

$flash = get_flash();
$lessons = [];
try {
    $where = ' WHERE c.main_teacher_id = :teacher_id ';
    $params = [':teacher_id' => $teacherId];
    if ($filterClassId > 0) {
        $where .= ' AND c.class_id = :class_id ';
        $params[':class_id'] = $filterClassId;
    }
    if ($search !== '') {
        $where .= ' AND (l.lesson_title LIKE :s1 OR COALESCE(l.lesson_description, "") LIKE :s2) ';
        $like = '%' . $search . '%';
        $params[':s1'] = $like;
        $params[':s2'] = $like;
    }

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM lessons l JOIN classes c ON c.class_id = l.class_id {$where}");
    foreach ($params as $key => $val) {
        $countStmt->bindValue($key, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $countStmt->execute();
    $totalRows = (int)$countStmt->fetchColumn();
    $totalPages = max(1, (int)ceil($totalRows / $perPage));
    $page = clamp_page($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    $stmt = $pdo->prepare(
        "SELECT l.lesson_id, l.lesson_title, l.lesson_description, l.lesson_date,
                l.youtube_link, l.pdf_url, l.image_url, c.class_id, c.class_name, c.year
         FROM lessons l
         JOIN classes c ON c.class_id = l.class_id
         {$where}
         ORDER BY l.lesson_id DESC
         LIMIT :limit OFFSET :offset"
    );
    foreach ($params as $key => $val) {
        $stmt->bindValue($key, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $lessons = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $ex) {
    error_log('Teacher lessons list failed: ' . $ex->getMessage());
}

$pageTitle = 'Lessons';
include __DIR__ . '/layout/header.php';
include __DIR__ . '/layout/sidebar.php';
?>
    <main>
        <div style="display:flex; align-items:center; gap:12px; justify-content:space-between; flex-wrap:wrap; margin-bottom:12px;">
            <div>
                <div class="muted" style="font-size:13px; margin-bottom:4px;">Classes / Lessons</div>
                <h1 style="margin:0;">Lessons</h1>
            </div>
            <a class="button" href="<?php echo e($basePath . '/teacher/manage-class.php'); ?>">Back to Classes</a>
        </div>

        <?php if ($flash): ?>
            <div class="flash <?php echo $flash['type'] === 'success' ? 'flash-success' : 'flash-error'; ?>" data-flash>
                <?php echo e($flash['message']); ?>
            </div>
        <?php endif; ?>

        <div class="card" style="margin-bottom:14px;">
            <h2 style="margin-top:0;">Create Lesson</h2>
            <form method="post" action="<?php echo e($lessonUrl()); ?>" style="display:grid; gap:10px; max-width:640px;">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="create">
                <input type="hidden" name="return_page" value="<?php echo (int)$page; ?>">
                <input type="hidden" name="return_class_id" value="<?php echo (int)$filterClassId; ?>">
                <input type="hidden" name="return_search" value="<?php echo e($search); ?>">
                <div>
                    <label class="muted" style="font-size:12px;">Lesson Title</label>
                    <input name="lesson_title" type="text" required style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;">
                </div>
                <div>
                    <label class="muted" style="font-size:12px;">Description (optional)</label>
                    <textarea name="lesson_description" rows="3" style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;"></textarea>
                </div>
                <div style="display:grid; gap:10px; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));">
                    <div>
                        <label class="muted" style="font-size:12px;">Lesson Date</label>
                        <input name="lesson_date" type="date" required style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;">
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
                <div style="display:grid; gap:10px; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));">
                    <div>
                        <label class="muted" style="font-size:12px;">YouTube Link (optional, http/https)</label>
                        <input name="youtube_link" type="url" placeholder="https://" style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;">
                    </div>
                    <div>
                        <label class="muted" style="font-size:12px;">PDF URL (optional, http/https)</label>
                        <input name="pdf_url" type="url" placeholder="https://" style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;">
                    </div>
                </div>
                <div>
                    <label class="muted" style="font-size:12px;">Image URL (optional, http/https)</label>
                    <input name="image_url" type="url" placeholder="https://" style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;">
                </div>
                <button type="submit" class="button" style="width:max-content;">Create</button>
            </form>
        </div>

        <div class="card" style="margin-bottom:14px;">
            <h2 style="margin-top:0;">My Lessons</h2>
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
                    <a class="button" href="<?php echo e($basePath . '/teacher/lessons.php'); ?>" style="background:#6b7280;">Reset</a>
                </div>
            </form>
            <?php if (!empty($lessons)): ?>
                <div style="overflow-x:auto;">
                    <table>
                        <thead><tr><th>Lesson</th><th>Class</th><th>Date</th><th>Links</th><th>Actions</th></tr></thead>
                        <tbody>
                            <?php foreach ($lessons as $l): ?>
                                <?php
                                    $ytHref = safe_url($l['youtube_link'] ?? null, $basePath, false);
                                    $pdfHref = safe_url($l['pdf_url'] ?? null, $basePath, true);
                                    $imgHref = safe_url($l['image_url'] ?? null, $basePath, true);
                                ?>
                                <tr>
                                    <td>
                                        <strong><?php echo e($l['lesson_title']); ?></strong><br>
                                        <span class="muted"><?php echo e($l['lesson_description'] ?: '-'); ?></span>
                                    </td>
                                    <td><?php echo e($l['class_name'] . ' - Year ' . $l['year']); ?></td>
                                    <td><?php echo e($l['lesson_date']); ?></td>
                                    <td>
                                        <?php $linksRendered = []; ?>
                                        <?php if ($ytHref !== null) $linksRendered[] = '<a href="' . e($ytHref) . '" target="_blank" rel="noopener">YouTube</a>'; ?>
                                        <?php if ($pdfHref !== null) $linksRendered[] = '<a href="' . e($pdfHref) . '" target="_blank" rel="noopener">PDF</a>'; ?>
                                        <?php if ($imgHref !== null) $linksRendered[] = '<a href="' . e($imgHref) . '" target="_blank" rel="noopener">Image</a>'; ?>
                                        <?php echo $linksRendered ? implode(' | ', $linksRendered) : '<span class="muted">-</span>'; ?>
                                    </td>
                                    <td style="white-space:nowrap;">
                                        <button
                                            type="button"
                                            class="button js-edit-lesson"
                                            style="padding:6px 10px; background:#0ea5e9;"
                                            data-id="<?php echo (int)$l['lesson_id']; ?>"
                                            data-title="<?php echo e($l['lesson_title']); ?>"
                                            data-description="<?php echo e($l['lesson_description'] ?? ''); ?>"
                                            data-date="<?php echo e($l['lesson_date']); ?>"
                                            data-class-id="<?php echo (int)$l['class_id']; ?>"
                                            data-youtube="<?php echo e($l['youtube_link'] ?? ''); ?>"
                                            data-pdf="<?php echo e($l['pdf_url'] ?? ''); ?>"
                                            data-image="<?php echo e($l['image_url'] ?? ''); ?>"
                                        >Edit</button>
                                        <form method="post" action="<?php echo e($lessonUrl()); ?>" style="display:inline;" onsubmit="return confirm('Delete this lesson?');">
                                            <?php echo csrf_field(); ?>
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="lesson_id" value="<?php echo (int)$l['lesson_id']; ?>">
                                            <input type="hidden" name="return_page" value="<?php echo (int)$page; ?>">
                                            <input type="hidden" name="return_class_id" value="<?php echo (int)$filterClassId; ?>">
                                            <input type="hidden" name="return_search" value="<?php echo e($search); ?>">
                                            <button type="submit" class="button button-danger" style="padding:6px 10px;">Delete</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <p class="muted" style="margin:0;">No lessons yet.</p>
            <?php endif; ?>
        </div>

        <?php if ($totalPages > 1): ?>
            <div class="card" style="margin-top:14px;">
                <?php
                    echo render_pagination($page, $totalPages, static function (int $p) use ($lessonUrl): string {
                        return $lessonUrl(['page' => $p]);
                    });
                ?>
            </div>
        <?php endif; ?>
    </main>

    <div id="editLessonModal" style="position:fixed; inset:0; background:rgba(15,23,42,0.55); display:none; align-items:center; justify-content:center; padding:20px; z-index:60;">
        <div class="card" style="width:min(680px, 100%);">
            <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:8px;">
                <h3 style="margin:0;">Edit Lesson</h3>
                <button type="button" class="button js-close-lesson-modal" style="background:#6b7280;">Close</button>
            </div>
            <form method="post" action="<?php echo e($lessonUrl()); ?>" style="display:grid; gap:10px;">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="update">
                <input type="hidden" name="lesson_id" id="edit-lesson-id" value="">
                <input type="hidden" name="return_page" value="<?php echo (int)$page; ?>">
                <input type="hidden" name="return_class_id" value="<?php echo (int)$filterClassId; ?>">
                <input type="hidden" name="return_search" value="<?php echo e($search); ?>">
                <div>
                    <label class="muted" style="font-size:12px;">Lesson Title</label>
                    <input name="lesson_title" id="edit-lesson-title" type="text" required style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;">
                </div>
                <div>
                    <label class="muted" style="font-size:12px;">Description (optional)</label>
                    <textarea name="lesson_description" id="edit-lesson-description" rows="3" style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;"></textarea>
                </div>
                <div style="display:grid; gap:10px; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));">
                    <div>
                        <label class="muted" style="font-size:12px;">Lesson Date</label>
                        <input name="lesson_date" id="edit-lesson-date" type="date" required style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;">
                    </div>
                    <div>
                        <label class="muted" style="font-size:12px;">Class</label>
                        <select name="class_id" id="edit-lesson-class" required style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;">
                            <option value="">Select a class</option>
                            <?php foreach ($classOptions as $opt): ?>
                                <option value="<?php echo (int)$opt['class_id']; ?>">
                                    <?php echo e($opt['class_name'] . ' - Year ' . $opt['year']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div style="display:grid; gap:10px; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));">
                    <div>
                        <label class="muted" style="font-size:12px;">YouTube Link (optional)</label>
                        <input name="youtube_link" id="edit-lesson-youtube" type="url" placeholder="https://" style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;">
                    </div>
                    <div>
                        <label class="muted" style="font-size:12px;">PDF URL (optional)</label>
                        <input name="pdf_url" id="edit-lesson-pdf" type="url" placeholder="https://" style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;">
                    </div>
                </div>
                <div>
                    <label class="muted" style="font-size:12px;">Image URL (optional)</label>
                    <input name="image_url" id="edit-lesson-image" type="url" placeholder="https://" style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;">
                </div>
                <div style="display:flex; gap:8px;">
                    <button type="submit" class="button">Save</button>
                    <button type="button" class="button js-close-lesson-modal" style="background:#6b7280;">Cancel</button>
                </div>
            </form>
        </div>
    </div>
    <script>
    (function(){
        var modal = document.getElementById('editLessonModal');
        var closeBtns = Array.prototype.slice.call(document.querySelectorAll('.js-close-lesson-modal'));
        var editButtons = Array.prototype.slice.call(document.querySelectorAll('.js-edit-lesson'));
        function openModal(data){
            if (!modal) return;
            document.getElementById('edit-lesson-id').value = data.id || '';
            document.getElementById('edit-lesson-title').value = data.title || '';
            document.getElementById('edit-lesson-description').value = data.description || '';
            document.getElementById('edit-lesson-date').value = data.date || '';
            document.getElementById('edit-lesson-class').value = data.classId || '';
            document.getElementById('edit-lesson-youtube').value = data.youtube || '';
            document.getElementById('edit-lesson-pdf').value = data.pdf || '';
            document.getElementById('edit-lesson-image').value = data.image || '';
            modal.style.display = 'flex';
        }
        function closeModal(){ if (modal) modal.style.display = 'none'; }
        editButtons.forEach(function(btn){
            btn.addEventListener('click', function(){
                openModal({
                    id: btn.getAttribute('data-id'),
                    title: btn.getAttribute('data-title'),
                    description: btn.getAttribute('data-description'),
                    date: btn.getAttribute('data-date'),
                    classId: btn.getAttribute('data-class-id'),
                    youtube: btn.getAttribute('data-youtube'),
                    pdf: btn.getAttribute('data-pdf'),
                    image: btn.getAttribute('data-image')
                });
            });
        });
        closeBtns.forEach(function(btn){ btn.addEventListener('click', closeModal); });
        if (modal) modal.addEventListener('click', function(evt){ if (evt.target === modal) closeModal(); });
    })();
    </script>
<?php include __DIR__ . '/layout/footer.php'; ?>
