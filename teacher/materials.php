<?php
require_once __DIR__ . '/_common.php';

$editId = (int)($_GET['edit'] ?? 0);
$editMaterial = null;
$filterClassId = (int)($_GET['class_id'] ?? 0);
$filterType = trim((string)($_GET['type'] ?? ''));
$allowedTypes = ['pdf', 'video', 'note'];
if (!in_array($filterType, $allowedTypes, true)) {
    $filterType = '';
}
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 10;
$totalRows = 0;
$totalPages = 1;

$redirectList = static function (array $extra = []) use ($basePath, $filterClassId, $filterType, $page): string {
    $q = array_filter(array_merge([
        'class_id' => $filterClassId > 0 ? $filterClassId : null,
        'type' => $filterType !== '' ? $filterType : null,
        'page' => $page > 1 ? $page : null,
    ], $extra), static fn($v) => $v !== null && $v !== '');
    return $basePath . '/teacher/materials.php' . ($q ? '?' . http_build_query($q) : '');
};

$classOptions = [];
try {
    $stmt = $pdo->prepare('SELECT class_id, class_name, year FROM classes WHERE main_teacher_id = ? ORDER BY class_name');
    $stmt->execute([$teacherId]);
    $classOptions = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $ex) {
    error_log('Teacher materials class options failed: ' . $ex->getMessage());
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if (!verify_csrf((string)($_POST['csrf_token'] ?? ''))) {
        set_flash('error', 'Invalid or expired security token. Please try again.');
        redirect_to($redirectList());
    }

    if ($action === 'create') {
        $title = trim((string)($_POST['title'] ?? ''));
        $type = trim((string)($_POST['material_type'] ?? ''));
        $description = trim((string)($_POST['description'] ?? ''));
        $fileUrl = trim((string)($_POST['file_url'] ?? ''));
        $classId = (int)($_POST['class_id'] ?? 0);

        if ($title === '' || !in_array($type, $allowedTypes, true) || $classId <= 0) {
            set_flash('error', 'Title, valid type, and class are required.');
            redirect_to($redirectList());
        }

        try {
            $check = $pdo->prepare('SELECT 1 FROM classes WHERE class_id = ? AND main_teacher_id = ? LIMIT 1');
            $check->execute([$classId, $teacherId]);
            if (!$check->fetchColumn()) {
                set_flash('error', 'Invalid class selection.');
                redirect_to($redirectList());
            }

            $finalUrl = '';
            if ($type === 'pdf' && !empty($_FILES['pdf_file']) && ($_FILES['pdf_file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                $upload = handle_secure_upload($_FILES['pdf_file'], 'materials', ['application/pdf' => 'pdf'], 10 * 1024 * 1024, 'mat_' . $classId);
                if (!$upload['ok']) {
                    set_flash('error', (string)$upload['error']);
                    redirect_to($redirectList());
                }
                $finalUrl = (string)$upload['path'];
            } else {
                if (!is_valid_external_url($fileUrl)) {
                    set_flash('error', $type === 'pdf' ? 'Upload a PDF file (max 10MB) or provide a valid http(s) URL.' : 'Please provide a valid http(s) URL.');
                    redirect_to($redirectList());
                }
                $finalUrl = $fileUrl;
            }

            $stmt = $pdo->prepare(
                'INSERT INTO learning_materials (class_id, title, material_type, description, file_url, uploaded_by)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([$classId, $title, $type, $description === '' ? null : $description, $finalUrl, $teacherId]);
            set_flash('success', 'Material added.');
        } catch (PDOException $ex) {
            error_log('Teacher material create failed: ' . $ex->getMessage());
            set_flash('error', 'Unable to create material.');
        }
        redirect_to($redirectList(['page' => 1]));
    }

    if ($action === 'update') {
        $materialId = (int)($_POST['material_id'] ?? 0);
        $title = trim((string)($_POST['title'] ?? ''));
        $type = trim((string)($_POST['material_type'] ?? ''));
        $description = trim((string)($_POST['description'] ?? ''));
        $fileUrl = trim((string)($_POST['file_url'] ?? ''));
        $youtubeUrl = trim((string)($_POST['youtube_link'] ?? ''));
        $classId = (int)($_POST['class_id'] ?? 0);

        if ($materialId <= 0 || $title === '' || !in_array($type, $allowedTypes, true) || $classId <= 0) {
            set_flash('error', 'Title, valid type, and class are required.');
            redirect_to($redirectList(['edit' => $materialId]));
        }

        try {
            $own = $pdo->prepare(
                'SELECT m.file_url, m.material_type
                 FROM learning_materials m
                 JOIN classes c ON c.class_id = m.class_id
                 WHERE m.material_id = ? AND c.main_teacher_id = ?
                   AND EXISTS (SELECT 1 FROM classes c2 WHERE c2.class_id = ? AND c2.main_teacher_id = ?)
                 LIMIT 1'
            );
            $own->execute([$materialId, $teacherId, $classId, $teacherId]);
            $existing = $own->fetch(PDO::FETCH_ASSOC);
            if (!$existing) {
                set_flash('error', 'Invalid material or class selection.');
                redirect_to($redirectList());
            }

            $oldFileUrl = (string)($existing['file_url'] ?? '');
            $newFileUrl = '';
            $uploadedNewPath = null;

            if ($type === 'video') {
                if (!is_valid_external_url($youtubeUrl)) {
                    set_flash('error', 'Please provide a valid http(s) video URL.');
                    redirect_to($redirectList(['edit' => $materialId]));
                }
                $newFileUrl = $youtubeUrl;
            } elseif ($type === 'pdf') {
                if (!empty($_FILES['pdf_file']) && ($_FILES['pdf_file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                    $upload = handle_secure_upload($_FILES['pdf_file'], 'materials', ['application/pdf' => 'pdf'], 10 * 1024 * 1024, 'mat_' . $materialId);
                    if (!$upload['ok']) {
                        set_flash('error', (string)$upload['error']);
                        redirect_to($redirectList(['edit' => $materialId]));
                    }
                    $uploadedNewPath = (string)$upload['path'];
                    $newFileUrl = $uploadedNewPath;
                } elseif ($fileUrl !== '') {
                    if (!is_valid_external_url($fileUrl)) {
                        set_flash('error', 'Please provide a valid http(s) PDF URL or leave empty to keep the current file.');
                        redirect_to($redirectList(['edit' => $materialId]));
                    }
                    $newFileUrl = $fileUrl;
                } elseif ($oldFileUrl !== '') {
                    $newFileUrl = $oldFileUrl;
                } else {
                    set_flash('error', 'Please upload a PDF or provide a valid PDF URL.');
                    redirect_to($redirectList(['edit' => $materialId]));
                }
            } else {
                if (!is_valid_external_url($fileUrl)) {
                    set_flash('error', 'Please provide a valid http(s) URL for the note.');
                    redirect_to($redirectList(['edit' => $materialId]));
                }
                $newFileUrl = $fileUrl;
            }

            $stmt = $pdo->prepare(
                'UPDATE learning_materials
                 SET class_id = ?, title = ?, material_type = ?, description = ?, file_url = ?
                 WHERE material_id = ?'
            );
            $stmt->execute([$classId, $title, $type, $description === '' ? null : $description, $newFileUrl, $materialId]);

            if ($oldFileUrl !== '' && $oldFileUrl !== $newFileUrl) {
                delete_upload_file($oldFileUrl, 'materials');
            }
            set_flash('success', 'Material updated.');
            redirect_to($redirectList());
        } catch (PDOException $ex) {
            if ($uploadedNewPath !== null) {
                delete_upload_file($uploadedNewPath, 'materials');
            }
            error_log('Teacher material update failed: ' . $ex->getMessage());
            set_flash('error', 'Unable to update material.');
            redirect_to($redirectList(['edit' => $materialId]));
        }
    }

    if ($action === 'delete') {
        $materialId = (int)($_POST['material_id'] ?? 0);
        if ($materialId > 0) {
            try {
                $sel = $pdo->prepare(
                    'SELECT m.file_url
                     FROM learning_materials m
                     JOIN classes c ON c.class_id = m.class_id
                     WHERE m.material_id = ? AND c.main_teacher_id = ? LIMIT 1'
                );
                $sel->execute([$materialId, $teacherId]);
                $oldFile = $sel->fetchColumn();
                if ($oldFile !== false) {
                    $del = $pdo->prepare('DELETE FROM learning_materials WHERE material_id = ?');
                    $del->execute([$materialId]);
                    delete_upload_file((string)$oldFile, 'materials');
                    set_flash('success', 'Material deleted.');
                } else {
                    set_flash('error', 'Invalid material.');
                }
            } catch (PDOException $ex) {
                error_log('Teacher material delete failed: ' . $ex->getMessage());
                set_flash('error', 'Unable to delete material.');
            }
        }
        redirect_to($redirectList());
    }
}

$flash = get_flash();
$materials = [];
try {
    $where = ' WHERE c.main_teacher_id = :teacher_id';
    $params = [':teacher_id' => $teacherId];
    if ($filterClassId > 0) {
        $where .= ' AND c.class_id = :class_id';
        $params[':class_id'] = $filterClassId;
    }
    if ($filterType !== '') {
        $where .= ' AND m.material_type = :material_type';
        $params[':material_type'] = $filterType;
    }

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM learning_materials m JOIN classes c ON c.class_id = m.class_id {$where}");
    $countStmt->execute($params);
    $totalRows = (int)$countStmt->fetchColumn();
    $totalPages = max(1, (int)ceil($totalRows / $perPage));
    $page = clamp_page($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    $stmt = $pdo->prepare(
        "SELECT m.material_id, m.title, m.material_type, m.description, m.file_url, m.upload_date, c.class_name, c.year
         FROM learning_materials m
         JOIN classes c ON c.class_id = m.class_id
         {$where}
         ORDER BY m.material_id DESC
         LIMIT :limit OFFSET :offset"
    );
    foreach ($params as $key => $val) {
        $stmt->bindValue($key, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $materials = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $ex) {
    error_log('Teacher materials list failed: ' . $ex->getMessage());
}

if ($editId > 0) {
    try {
        $stmt = $pdo->prepare(
            'SELECT m.material_id, m.title, m.material_type, m.description, m.file_url, m.class_id
             FROM learning_materials m
             JOIN classes c ON c.class_id = m.class_id
             WHERE m.material_id = ? AND c.main_teacher_id = ? LIMIT 1'
        );
        $stmt->execute([$editId, $teacherId]);
        $editMaterial = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (PDOException $ex) {
        error_log('Teacher material edit load failed: ' . $ex->getMessage());
    }
}

$pageTitle = 'Materials';
include __DIR__ . '/layout/header.php';
include __DIR__ . '/layout/sidebar.php';
?>
    <main>
        <div style="display:flex; align-items:center; gap:12px; justify-content:space-between; flex-wrap:wrap; margin-bottom:12px;">
            <div>
                <div class="muted" style="font-size:13px; margin-bottom:4px;">Classes / Materials</div>
                <h1 style="margin:0;">Learning Materials</h1>
            </div>
            <a class="button" href="<?php echo e($basePath . '/teacher/manage-class.php'); ?>">Back to Classes</a>
        </div>

        <?php if ($flash): ?>
            <div class="flash <?php echo $flash['type'] === 'success' ? 'flash-success' : 'flash-error'; ?>" data-flash>
                <?php echo e($flash['message']); ?>
            </div>
        <?php endif; ?>

        <div class="card" style="margin-bottom:14px;">
            <h2 style="margin-top:0;">Add Material</h2>
            <form method="post" enctype="multipart/form-data" action="<?php echo e($redirectList()); ?>" style="display:grid; gap:10px; max-width:520px;">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="create">
                <div>
                    <label class="muted" style="font-size:12px;">Title</label>
                    <input name="title" type="text" required style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;">
                </div>
                <div>
                    <label class="muted" style="font-size:12px;">Type</label>
                    <select name="material_type" id="create-mat-type" required style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;">
                        <option value="">Select type</option>
                        <option value="pdf">PDF</option>
                        <option value="video">Video</option>
                        <option value="note">Note</option>
                    </select>
                </div>
                <div id="create-pdf-wrap" style="display:none;">
                    <label class="muted" style="font-size:12px;">Upload PDF (max 10MB, optional if URL given below)</label>
                    <input name="pdf_file" type="file" accept="application/pdf" style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;">
                </div>
                <div>
                    <label class="muted" style="font-size:12px;">Description (optional)</label>
                    <textarea name="description" rows="2" style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;"></textarea>
                </div>
                <div>
                    <label class="muted" style="font-size:12px;">File URL (http/https)</label>
                    <input name="file_url" type="url" placeholder="https://..." style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;">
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
                <button type="submit" class="button" style="width:max-content;">Add</button>
            </form>
        </div>

        <div class="card">
            <h2 style="margin-top:0;">My Materials</h2>
            <form method="get" style="display:flex; gap:10px; align-items:flex-end; flex-wrap:wrap; margin-bottom:12px;">
                <div style="display:flex; flex-direction:column; gap:4px; min-width:200px;">
                    <label class="muted" style="font-size:12px;">Class</label>
                    <select name="class_id" style="padding:8px 10px; border:1px solid #d1d5db; border-radius:8px;">
                        <option value="0">All classes</option>
                        <?php foreach ($classOptions as $opt): ?>
                            <option value="<?php echo (int)$opt['class_id']; ?>" <?php echo $filterClassId === (int)$opt['class_id'] ? 'selected' : ''; ?>>
                                <?php echo e($opt['class_name'] . ' - Year ' . $opt['year']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div style="display:flex; flex-direction:column; gap:4px; min-width:160px;">
                    <label class="muted" style="font-size:12px;">Type</label>
                    <select name="type" style="padding:8px 10px; border:1px solid #d1d5db; border-radius:8px;">
                        <option value="">All types</option>
                        <option value="pdf" <?php echo $filterType === 'pdf' ? 'selected' : ''; ?>>PDF</option>
                        <option value="video" <?php echo $filterType === 'video' ? 'selected' : ''; ?>>Video</option>
                        <option value="note" <?php echo $filterType === 'note' ? 'selected' : ''; ?>>Note</option>
                    </select>
                </div>
                <div style="display:flex; gap:8px; align-items:center;">
                    <button class="button" type="submit">Apply</button>
                    <a class="button" style="background:#6b7280;" href="<?php echo e($basePath . '/teacher/materials.php'); ?>">Reset</a>
                </div>
            </form>
            <?php if (!empty($materials)): ?>
                <div style="overflow-x:auto;">
                    <table>
                        <thead>
                            <tr>
                                <th>Title</th>
                                <th>Type</th>
                                <th>Description</th>
                                <th>Class</th>
                                <th>File</th>
                                <th>Uploaded</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($materials as $m): ?>
                                <?php $openUrl = safe_url($m['file_url'] ?? null, $basePath, true); ?>
                                <tr>
                                    <td><?php echo e($m['title']); ?></td>
                                    <td><?php echo e($m['material_type']); ?></td>
                                    <td><?php echo nl2br(e($m['description'] ?: '—')); ?></td>
                                    <td><?php echo e($m['class_name'] . ' • Year ' . $m['year']); ?></td>
                                    <td>
                                        <?php if ($openUrl !== null): ?>
                                            <a class="button" style="background:#0ea5e9;" href="<?php echo e($openUrl); ?>" target="_blank" rel="noopener">Open</a>
                                        <?php else: ?>
                                            <span class="muted">Invalid URL</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo e($m['upload_date']); ?></td>
                                    <td style="display:flex; gap:6px; flex-wrap:wrap;">
                                        <a class="button" style="background:#0ea5e9;" href="<?php echo e($redirectList(['edit' => $m['material_id']])); ?>">Edit</a>
                                        <form method="post" action="<?php echo e($redirectList()); ?>" style="margin:0;" onsubmit="return confirm('Delete this material?');">
                                            <?php echo csrf_field(); ?>
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="material_id" value="<?php echo (int)$m['material_id']; ?>">
                                            <button type="submit" class="button button-danger">Delete</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php
                    echo render_pagination($page, $totalPages, static function (int $p) use ($redirectList): string {
                        return $redirectList(['page' => $p]);
                    });
                ?>
            <?php else: ?>
                <p class="muted" style="margin:0;">No materials yet.</p>
            <?php endif; ?>
        </div>
    </main>

    <script>
        (function () {
            var createType = document.getElementById('create-mat-type');
            var createPdf = document.getElementById('create-pdf-wrap');
            if (createType && createPdf) {
                createType.addEventListener('change', function () {
                    createPdf.style.display = createType.value === 'pdf' ? '' : 'none';
                });
            }
        })();
    </script>

<?php if ($editMaterial): ?>
    <div id="edit-modal" style="position:fixed; inset:0; background:rgba(0,0,0,0.45); display:flex; align-items:center; justify-content:center; z-index:60;">
        <div style="background:#fff; border-radius:14px; padding:16px; width:100%; max-width:640px; box-shadow:0 20px 40px rgba(0,0,0,0.25); max-height:90vh; overflow-y:auto;">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">
                <h3 style="margin:0;">Edit Material</h3>
                <a class="button" style="background:#6b7280;" href="<?php echo e($redirectList()); ?>">Close</a>
            </div>
            <form method="post" enctype="multipart/form-data" action="<?php echo e($redirectList()); ?>" style="display:grid; gap:10px;">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="update">
                <input type="hidden" name="material_id" value="<?php echo (int)$editMaterial['material_id']; ?>">
                <div>
                    <label class="muted" style="font-size:12px;">Title</label>
                    <input name="title" type="text" value="<?php echo e($editMaterial['title']); ?>" required style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;">
                </div>
                <div>
                    <label class="muted" style="font-size:12px;">Type</label>
                    <select name="material_type" required style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;">
                        <option value="pdf" <?php echo $editMaterial['material_type'] === 'pdf' ? 'selected' : ''; ?>>PDF</option>
                        <option value="video" <?php echo $editMaterial['material_type'] === 'video' ? 'selected' : ''; ?>>Video</option>
                        <option value="note" <?php echo $editMaterial['material_type'] === 'note' ? 'selected' : ''; ?>>Note</option>
                    </select>
                </div>
                <div class="edit-field edit-pdf">
                    <label class="muted" style="font-size:12px;">Replace PDF File (optional, max 10MB)</label>
                    <input name="pdf_file" type="file" accept="application/pdf" style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;">
                    <p class="muted" style="margin:4px 0 0; font-size:12px;">Leave empty to keep the current PDF file.</p>
                </div>
                <div class="edit-field edit-video">
                    <label class="muted" style="font-size:12px;">Video URL (http/https)</label>
                    <input name="youtube_link" type="url" value="<?php echo $editMaterial['material_type'] === 'video' ? e($editMaterial['file_url']) : ''; ?>" placeholder="https://www.youtube.com/..." style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;">
                </div>
                <div>
                    <label class="muted" style="font-size:12px;">Description (optional)</label>
                    <textarea name="description" rows="2" style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;"><?php echo e($editMaterial['description'] ?? ''); ?></textarea>
                </div>
                <div class="edit-field edit-file">
                    <label class="muted" style="font-size:12px;">External URL (optional for PDF, required for Note)</label>
                    <input name="file_url" type="url" value="<?php echo (is_valid_external_url($editMaterial['file_url'] ?? null) && $editMaterial['material_type'] !== 'video') ? e($editMaterial['file_url']) : ''; ?>" placeholder="https://..." style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;">
                </div>
                <div>
                    <label class="muted" style="font-size:12px;">Class</label>
                    <select name="class_id" required style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;">
                        <option value="">Select a class</option>
                        <?php foreach ($classOptions as $opt): ?>
                            <option value="<?php echo (int)$opt['class_id']; ?>" <?php echo (int)$editMaterial['class_id'] === (int)$opt['class_id'] ? 'selected' : ''; ?>>
                                <?php echo e($opt['class_name'] . ' - Year ' . $opt['year']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div style="display:flex; gap:8px; align-items:center;">
                    <button type="submit" class="button">Save</button>
                    <a class="button" style="background:#6b7280;" href="<?php echo e($redirectList()); ?>">Cancel</a>
                </div>
            </form>
        </div>
    </div>
    <script>
        (function () {
            var modal = document.getElementById('edit-modal');
            if (!modal) return;
            var typeSelect = modal.querySelector('select[name="material_type"]');
            var pdfFields = modal.querySelectorAll('.edit-pdf');
            var videoFields = modal.querySelectorAll('.edit-video');
            var fileFields = modal.querySelectorAll('.edit-file');
            function toggleFields() {
                var type = typeSelect ? typeSelect.value : '';
                pdfFields.forEach(function (el) { el.style.display = (type === 'pdf') ? '' : 'none'; });
                videoFields.forEach(function (el) { el.style.display = (type === 'video') ? '' : 'none'; });
                fileFields.forEach(function (el) { el.style.display = (type === 'note' || type === 'pdf') ? '' : 'none'; });
            }
            if (typeSelect) {
                typeSelect.addEventListener('change', toggleFields);
                toggleFields();
            }
        })();
    </script>
<?php endif; ?>
<?php include __DIR__ . '/layout/footer.php'; ?>
