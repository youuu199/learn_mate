<?php
require_once __DIR__ . '/_common.php';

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
    return $basePath . '/teacher/announcements.php' . ($q ? '?' . http_build_query($q) : '');
};

$classOptions = [];
try {
    $stmt = $pdo->prepare('SELECT class_id, class_name, year FROM classes WHERE main_teacher_id = ? ORDER BY class_name');
    $stmt->execute([$teacherId]);
    $classOptions = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $ex) {
    error_log('Teacher announcements class options failed: ' . $ex->getMessage());
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    if (!verify_csrf((string)($_POST['csrf_token'] ?? ''))) {
        set_flash('error', 'Invalid or expired security token. Please try again.');
        redirect_to($redirectList());
    }

    if ($action === 'create') {
        $text = trim((string)($_POST['announcement_text'] ?? ''));
        $classId = (int)($_POST['class_id'] ?? 0);
        if ($text === '' || $classId <= 0) {
            set_flash('error', 'Announcement and class are required.');
        } else {
            try {
                $check = $pdo->prepare('SELECT 1 FROM classes WHERE class_id = ? AND main_teacher_id = ? LIMIT 1');
                $check->execute([$classId, $teacherId]);
                if ($check->fetchColumn()) {
                    $stmt = $pdo->prepare('INSERT INTO announcements (class_id, announcement_text, posted_by, post_date) VALUES (?, ?, ?, NOW())');
                    $stmt->execute([$classId, $text, $teacherId]);
                    set_flash('success', 'Announcement posted.');
                } else {
                    set_flash('error', 'Invalid class selection.');
                }
            } catch (PDOException $ex) {
                error_log('Teacher announcement create failed: ' . $ex->getMessage());
                set_flash('error', 'Unable to post announcement.');
            }
        }
        redirect_to($redirectList(['page' => 1]));
    }

    if ($action === 'update') {
        $announcementId = (int)($_POST['announcement_id'] ?? 0);
        $text = trim((string)($_POST['announcement_text'] ?? ''));
        $classId = (int)($_POST['class_id'] ?? 0);
        if ($announcementId <= 0 || $text === '' || $classId <= 0) {
            set_flash('error', 'Announcement and class are required.');
        } else {
            try {
                $check = $pdo->prepare('SELECT 1 FROM classes WHERE class_id = ? AND main_teacher_id = ? LIMIT 1');
                $check->execute([$classId, $teacherId]);
                if ($check->fetchColumn()) {
                    $stmt = $pdo->prepare(
                        'UPDATE announcements a JOIN classes c ON c.class_id = a.class_id
                         SET a.announcement_text = ?, a.class_id = ?
                         WHERE a.announcement_id = ? AND c.main_teacher_id = ?'
                    );
                    $stmt->execute([$text, $classId, $announcementId, $teacherId]);
                    set_flash('success', 'Announcement updated.');
                } else {
                    set_flash('error', 'Invalid class selection.');
                }
            } catch (PDOException $ex) {
                error_log('Teacher announcement update failed: ' . $ex->getMessage());
                set_flash('error', 'Unable to update announcement.');
            }
        }
        redirect_to($redirectList());
    }

    if ($action === 'delete') {
        $announcementId = (int)($_POST['announcement_id'] ?? 0);
        if ($announcementId > 0) {
            try {
                $stmt = $pdo->prepare(
                    'DELETE a FROM announcements a JOIN classes c ON c.class_id = a.class_id
                     WHERE a.announcement_id = ? AND c.main_teacher_id = ?'
                );
                $stmt->execute([$announcementId, $teacherId]);
                set_flash('success', 'Announcement deleted.');
            } catch (PDOException $ex) {
                error_log('Teacher announcement delete failed: ' . $ex->getMessage());
                set_flash('error', 'Unable to delete announcement.');
            }
        }
        redirect_to($redirectList());
    }
}

$flash = get_flash();
$announcements = [];
try {
    $where = ' WHERE c.main_teacher_id = :teacher_id ';
    $params = [':teacher_id' => $teacherId];
    if ($filterClassId > 0) {
        $where .= ' AND c.class_id = :class_id ';
        $params[':class_id'] = $filterClassId;
    }
    if ($search !== '') {
        $where .= ' AND (a.announcement_text LIKE :s1 OR c.class_name LIKE :s2) ';
        $like = '%' . $search . '%';
        $params[':s1'] = $like;
        $params[':s2'] = $like;
    }

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM announcements a JOIN classes c ON c.class_id = a.class_id {$where}");
    foreach ($params as $key => $val) {
        $countStmt->bindValue($key, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $countStmt->execute();
    $totalRows = (int)$countStmt->fetchColumn();
    $totalPages = max(1, (int)ceil($totalRows / $perPage));
    $page = clamp_page($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    $stmt = $pdo->prepare(
        "SELECT a.announcement_id, a.announcement_text, a.post_date, a.posted_by, c.class_id, c.class_name, c.year
         FROM announcements a
         JOIN classes c ON c.class_id = a.class_id
         {$where}
         ORDER BY a.announcement_id DESC
         LIMIT :limit OFFSET :offset"
    );
    foreach ($params as $key => $val) {
        $stmt->bindValue($key, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $announcements = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $ex) {
    error_log('Teacher announcements list failed: ' . $ex->getMessage());
}

$pageTitle = 'Announcements';
include __DIR__ . '/layout/header.php';
include __DIR__ . '/layout/sidebar.php';
?>
    <main>
        <div style="display:flex; align-items:center; gap:12px; justify-content:space-between; flex-wrap:wrap; margin-bottom:12px;">
            <div>
                <div class="muted" style="font-size:13px; margin-bottom:4px;">Classes / Announcements</div>
                <h1 style="margin:0;">Announcements</h1>
            </div>
            <a class="button" href="<?php echo e($basePath . '/teacher/manage-class.php'); ?>">Back to Classes</a>
        </div>

        <?php if ($flash): ?>
            <div class="flash <?php echo $flash['type'] === 'success' ? 'flash-success' : 'flash-error'; ?>" data-flash>
                <?php echo e($flash['message']); ?>
            </div>
        <?php endif; ?>

        <div class="card" style="margin-bottom:14px;">
            <h2 style="margin-top:0;">Post Announcement</h2>
            <form method="post" action="<?php echo e($redirectList()); ?>" style="display:grid; gap:10px; max-width:520px;">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="create">
                <div>
                    <label class="muted" style="font-size:12px;">Announcement</label>
                    <textarea name="announcement_text" rows="3" required style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;"></textarea>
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
                <button type="submit" class="button" style="width:max-content;">Post</button>
            </form>
        </div>

        <div class="card" style="margin-bottom:14px;">
            <h2 style="margin-top:0;">My Announcements</h2>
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
                    <input type="text" name="search" value="<?php echo e($search); ?>" placeholder="Search announcement or class" style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px;">
                </div>
                <div style="display:flex; gap:8px; align-items:center;">
                    <button type="submit" class="button">Apply</button>
                    <a class="button" href="<?php echo e($basePath . '/teacher/announcements.php'); ?>" style="background:#6b7280;">Reset</a>
                </div>
            </form>
            <?php if (!empty($announcements)): ?>
                <div style="overflow-x:auto;">
                    <table>
                        <thead><tr><th>Class</th><th>Posted</th><th>Announcement</th><th>Actions</th></tr></thead>
                        <tbody>
                            <?php foreach ($announcements as $a): ?>
                                <tr>
                                    <td><?php echo e($a['class_name'] . ' - Year ' . $a['year']); ?></td>
                                    <td><?php echo e($a['post_date']); ?></td>
                                    <td><?php echo nl2br(e($a['announcement_text'])); ?></td>
                                    <td style="white-space:nowrap;">
                                        <button
                                            type="button"
                                            class="button js-edit-announcement"
                                            style="padding:6px 10px; background:#0ea5e9;"
                                            data-id="<?php echo (int)$a['announcement_id']; ?>"
                                            data-text="<?php echo e($a['announcement_text']); ?>"
                                            data-class-id="<?php echo (int)$a['class_id']; ?>"
                                        >Edit</button>
                                        <form method="post" action="<?php echo e($redirectList()); ?>" style="display:inline;" onsubmit="return confirm('Delete this announcement?');">
                                            <?php echo csrf_field(); ?>
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="announcement_id" value="<?php echo (int)$a['announcement_id']; ?>">
                                            <button type="submit" class="button button-danger" style="padding:6px 10px;">Delete</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <p class="muted" style="margin:0;">No announcements yet.</p>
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

    <div id="editAnnouncementModal" style="position:fixed; inset:0; background:rgba(15,23,42,0.55); display:none; align-items:center; justify-content:center; padding:20px; z-index:60;">
        <div class="card" style="width:min(520px, 100%);">
            <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:8px;">
                <h3 style="margin:0;">Edit Announcement</h3>
                <button type="button" class="button js-close-announcement-modal" style="background:#6b7280;">Close</button>
            </div>
            <form method="post" action="<?php echo e($redirectList()); ?>" style="display:grid; gap:10px;">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="update">
                <input type="hidden" name="announcement_id" id="edit-announcement-id" value="">
                <div>
                    <label class="muted" style="font-size:12px;">Announcement</label>
                    <textarea name="announcement_text" id="edit-announcement-text" rows="4" required style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;"></textarea>
                </div>
                <div>
                    <label class="muted" style="font-size:12px;">Class</label>
                    <select name="class_id" id="edit-announcement-class" required style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;">
                        <option value="">Select a class</option>
                        <?php foreach ($classOptions as $opt): ?>
                            <option value="<?php echo (int)$opt['class_id']; ?>">
                                <?php echo e($opt['class_name'] . ' - Year ' . $opt['year']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div style="display:flex; gap:8px;">
                    <button type="submit" class="button">Save</button>
                    <button type="button" class="button js-close-announcement-modal" style="background:#6b7280;">Cancel</button>
                </div>
            </form>
        </div>
    </div>
    <script>
    (function(){
        var modal = document.getElementById('editAnnouncementModal');
        var closeBtns = Array.prototype.slice.call(document.querySelectorAll('.js-close-announcement-modal'));
        var editButtons = Array.prototype.slice.call(document.querySelectorAll('.js-edit-announcement'));
        function openModal(data){
            if (!modal) return;
            document.getElementById('edit-announcement-id').value = data.id || '';
            document.getElementById('edit-announcement-text').value = data.text || '';
            document.getElementById('edit-announcement-class').value = data.classId || '';
            modal.style.display = 'flex';
        }
        function closeModal(){ if (modal) modal.style.display = 'none'; }
        editButtons.forEach(function(btn){
            btn.addEventListener('click', function(){
                openModal({
                    id: btn.getAttribute('data-id'),
                    text: btn.getAttribute('data-text'),
                    classId: btn.getAttribute('data-class-id')
                });
            });
        });
        closeBtns.forEach(function(btn){ btn.addEventListener('click', closeModal); });
        if (modal) modal.addEventListener('click', function(evt){ if (evt.target === modal) closeModal(); });
    })();
    </script>
<?php include __DIR__ . '/layout/footer.php'; ?>
