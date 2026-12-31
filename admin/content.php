<?php
require_once __DIR__ . '/_common.php';

$pageTitle = 'Content Oversight';

$allowedTabs = ['assignments', 'quizzes', 'materials', 'announcements', 'lessons', 'feedback'];
$tab = (string)($_GET['tab'] ?? 'assignments');
if (!in_array($tab, $allowedTabs, true)) {
    $tab = 'assignments';
}
$search = trim((string)($_GET['search'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 10;
$loadError = '';

$redirectUrl = $basePath . '/admin/content.php?' . http_build_query([
    'tab' => $tab,
    'search' => $search,
    'page' => $page,
]);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    if (!verify_csrf((string)($_POST['csrf_token'] ?? ''))) {
        set_flash('error', 'Invalid or expired security token. Please try again.');
        redirect_to($redirectUrl);
    }

    if ($action === 'moderate_feedback') {
        $fbId = (int)($_POST['id'] ?? 0);
        $decision = (string)($_POST['decision'] ?? '');
        if ($fbId > 0 && in_array($decision, ['approved', 'rejected', 'pending'], true)) {
            try {
                $stmt = $pdo->prepare('UPDATE feedback SET status = ? WHERE feedback_id = ?');
                $stmt->execute([$decision, $fbId]);
                set_flash('success', 'Feedback marked as ' . $decision . '.');
            } catch (PDOException $ex) {
                error_log('Admin moderate feedback failed: ' . $ex->getMessage());
                set_flash('error', 'Unable to update feedback status.');
            }
        } else {
            set_flash('error', 'Invalid feedback request.');
        }
        redirect_to($basePath . '/admin/content.php?' . http_build_query(['tab' => 'feedback', 'search' => $search, 'page' => $page]));
    }

    if ($action === 'delete_content') {
        $contentType = (string)($_POST['content_type'] ?? '');
        $id = (int)($_POST['id'] ?? 0);
        if ($id <= 0) {
            set_flash('error', 'Invalid item.');
            redirect_to($redirectUrl);
        }

        try {
            if ($contentType === 'assignment') {
                $fileStmt = $pdo->prepare(
                    'SELECT feedback' . (table_has_column($pdo, 'assignment_submissions', 'file_path') ? ', file_path' : '') . '
                     FROM assignment_submissions WHERE assignment_id = ?'
                );
                $fileStmt->execute([$id]);
                $files = $fileStmt->fetchAll(PDO::FETCH_ASSOC);

                $pdo->beginTransaction();
                $pdo->prepare('DELETE FROM assignment_submissions WHERE assignment_id = ?')->execute([$id]);
                $stmt = $pdo->prepare('DELETE FROM assignments WHERE assignment_id = ?');
                $stmt->execute([$id]);
                $pdo->commit();

                foreach ($files as $fr) {
                    $parts = get_submission_parts($fr);
                    delete_upload_file($parts['file_path'], 'assignments');
                }
                set_flash('success', $stmt->rowCount() > 0 ? 'Assignment deleted.' : 'Assignment not found.');
            } elseif ($contentType === 'quiz') {
                $pdo->beginTransaction();
                $pdo->prepare('DELETE FROM quiz_answers WHERE question_id IN (SELECT question_id FROM quiz_questions WHERE quiz_id = ?)')->execute([$id]);
                $pdo->prepare('DELETE FROM quiz_questions WHERE quiz_id = ?')->execute([$id]);
                $pdo->prepare('DELETE FROM quiz_submissions WHERE quiz_id = ?')->execute([$id]);
                $stmt = $pdo->prepare('DELETE FROM quizzes WHERE quiz_id = ?');
                $stmt->execute([$id]);
                $pdo->commit();
                set_flash('success', $stmt->rowCount() > 0 ? 'Quiz deleted.' : 'Quiz not found.');
            } elseif ($contentType === 'material') {
                $mStmt = $pdo->prepare('SELECT file_url FROM learning_materials WHERE material_id = ? LIMIT 1');
                $mStmt->execute([$id]);
                $fileUrl = $mStmt->fetchColumn();

                $stmt = $pdo->prepare('DELETE FROM learning_materials WHERE material_id = ?');
                $stmt->execute([$id]);
                if ($fileUrl) {
                    delete_upload_file((string)$fileUrl, 'materials');
                }
                set_flash('success', $stmt->rowCount() > 0 ? 'Material deleted.' : 'Material not found.');
            } elseif ($contentType === 'announcement') {
                $stmt = $pdo->prepare('DELETE FROM announcements WHERE announcement_id = ?');
                $stmt->execute([$id]);
                set_flash('success', $stmt->rowCount() > 0 ? 'Announcement deleted.' : 'Announcement not found.');
            } elseif ($contentType === 'lesson') {
                $pdo->beginTransaction();
                if (table_exists($pdo, 'lesson_progress')) {
                    $pdo->prepare('DELETE FROM lesson_progress WHERE lesson_id = ?')->execute([$id]);
                }
                $stmt = $pdo->prepare('DELETE FROM lessons WHERE lesson_id = ?');
                $stmt->execute([$id]);
                $pdo->commit();
                set_flash('success', $stmt->rowCount() > 0 ? 'Lesson deleted.' : 'Lesson not found.');
            } elseif ($contentType === 'feedback') {
                $stmt = $pdo->prepare('DELETE FROM feedback WHERE feedback_id = ?');
                $stmt->execute([$id]);
                set_flash('success', $stmt->rowCount() > 0 ? 'Feedback deleted.' : 'Feedback not found.');
            } else {
                set_flash('error', 'Invalid content type.');
            }
        } catch (PDOException $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Admin delete content failed: ' . $ex->getMessage());
            set_flash('error', 'Unable to delete item.');
        }
        redirect_to($redirectUrl);
    }
}

$flash = get_flash();

function admin_fetch_tab_rows(PDO $pdo, string $fromClause, string $searchExpr, string $searchVal, string $selectCols, string $orderCol, int $perPage, int &$page, int &$totalRows, int &$totalPages): array
{
    $where = '';
    if ($searchVal !== '') {
        $where = "WHERE {$searchExpr} LIKE :search";
    }
    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM {$fromClause} {$where}");
    if ($searchVal !== '') {
        $countStmt->bindValue(':search', '%' . $searchVal . '%', PDO::PARAM_STR);
    }
    $countStmt->execute();
    $totalRows = (int)$countStmt->fetchColumn();
    $totalPages = max(1, (int)ceil($totalRows / $perPage));
    $page = clamp_page($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    $stmt = $pdo->prepare("SELECT {$selectCols} FROM {$fromClause} {$where} ORDER BY {$orderCol} DESC LIMIT :limit OFFSET :offset");
    if ($searchVal !== '') {
        $stmt->bindValue(':search', '%' . $searchVal . '%', PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

$rows = [];
$totalRows = 0;
$totalPages = 1;
try {
    if ($tab === 'assignments') {
        $rows = admin_fetch_tab_rows(
            $pdo,
            'assignments a JOIN classes c ON c.class_id = a.class_id',
            'a.title',
            $search,
            'a.assignment_id, a.title, c.class_name, a.due_date',
            'a.assignment_id',
            $perPage,
            $page,
            $totalRows,
            $totalPages
        );
    } elseif ($tab === 'quizzes') {
        $rows = admin_fetch_tab_rows(
            $pdo,
            'quizzes q JOIN classes c ON c.class_id = q.class_id',
            'q.title',
            $search,
            'q.quiz_id, q.title, c.class_name, q.due_date',
            'q.quiz_id',
            $perPage,
            $page,
            $totalRows,
            $totalPages
        );
    } elseif ($tab === 'materials') {
        $rows = admin_fetch_tab_rows(
            $pdo,
            'learning_materials m JOIN classes c ON c.class_id = m.class_id',
            'm.title',
            $search,
            'm.material_id, m.title, m.material_type, m.file_url, c.class_name, m.upload_date',
            'm.material_id',
            $perPage,
            $page,
            $totalRows,
            $totalPages
        );
    } elseif ($tab === 'announcements') {
        $rows = admin_fetch_tab_rows(
            $pdo,
            'announcements a JOIN classes c ON c.class_id = a.class_id',
            'a.announcement_text',
            $search,
            'a.announcement_id, a.announcement_text, c.class_name, a.post_date',
            'a.announcement_id',
            $perPage,
            $page,
            $totalRows,
            $totalPages
        );
    } elseif ($tab === 'lessons') {
        $rows = admin_fetch_tab_rows(
            $pdo,
            'lessons l JOIN classes c ON c.class_id = l.class_id',
            'l.lesson_title',
            $search,
            'l.lesson_id, l.lesson_title, l.lesson_date, c.class_name',
            'l.lesson_id',
            $perPage,
            $page,
            $totalRows,
            $totalPages
        );
    } else {
        $rows = admin_fetch_tab_rows(
            $pdo,
            'feedback f JOIN classes c ON c.class_id = f.class_id LEFT JOIN users u ON u.user_id = f.user_id',
            'COALESCE(f.comment, "")',
            $search,
            'f.feedback_id, f.rating, f.comment, f.status, f.created_at, c.class_name, u.full_name',
            'f.feedback_id',
            $perPage,
            $page,
            $totalRows,
            $totalPages
        );
    }
} catch (PDOException $ex) {
    error_log('Admin content fetch failed: ' . $ex->getMessage());
    $loadError = 'Unable to load content right now.';
}

include __DIR__ . '/layout/header.php';
include __DIR__ . '/layout/sidebar.php';
?>
    <main>
        <div style="margin-bottom:12px;">
            <p class="muted" style="margin:0;">Admin / Content</p>
            <h1 style="margin:0;">Content Oversight</h1>
        </div>

        <?php if ($flash): ?>
            <div class="flash <?php echo $flash['type'] === 'success' ? 'flash-success' : 'flash-error'; ?>" data-flash>
                <?php echo e($flash['message']); ?>
            </div>
        <?php endif; ?>

        <div class="card" style="margin-bottom:14px;">
            <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center; margin-bottom:8px;">
                <?php
                    $tabs = [
                        'assignments' => 'Assignments',
                        'quizzes' => 'Quizzes',
                        'materials' => 'Materials',
                        'announcements' => 'Announcements',
                        'lessons' => 'Lessons',
                        'feedback' => 'Feedback Moderation',
                    ];
                    foreach ($tabs as $key => $label):
                        $active = $tab === $key;
                ?>
                    <a class="button" style="background:<?php echo $active ? '#4f46e5' : '#e5e7eb'; ?>; color:<?php echo $active ? '#fff' : '#111827'; ?>;"
                       href="<?php echo e($basePath . '/admin/content.php?tab=' . $key); ?>"><?php echo e($label); ?></a>
                <?php endforeach; ?>
            </div>
            <form method="get" style="display:flex; gap:10px; align-items:flex-end; flex-wrap:wrap;">
                <input type="hidden" name="tab" value="<?php echo e($tab); ?>">
                <div style="display:flex; flex-direction:column; gap:4px; flex:1; min-width:220px;">
                    <label class="muted" style="font-size:12px;">Search</label>
                    <input type="text" name="search" value="<?php echo e($search); ?>" placeholder="Search..." style="padding:8px 10px; border:1px solid #d1d5db; border-radius:8px;">
                </div>
                <div style="display:flex; gap:8px; align-items:center;">
                    <button class="button" type="submit">Filter</button>
                    <a class="button" style="background:#6b7280;" href="<?php echo e($basePath . '/admin/content.php?tab=' . $tab); ?>">Reset</a>
                </div>
            </form>
        </div>

        <div class="card">
            <?php if ($loadError !== ''): ?>
                <p class="muted" style="margin:0; color:#b91c1c;"><?php echo e($loadError); ?></p>
            <?php elseif ($tab === 'assignments'): ?>
                <h3 style="margin-top:0;">Assignments</h3>
                <?php if ($rows): ?>
                    <div style="overflow-x:auto;">
                        <table>
                            <thead><tr><th>ID</th><th>Title</th><th>Class</th><th>Due</th><th>Actions</th></tr></thead>
                            <tbody>
                                <?php foreach ($rows as $a): ?>
                                    <tr>
                                        <td><?php echo e($a['assignment_id']); ?></td>
                                        <td><?php echo e($a['title']); ?></td>
                                        <td><?php echo e($a['class_name'] ?? ''); ?></td>
                                        <td><?php echo e($a['due_date'] ?? '—'); ?></td>
                                        <td>
                                            <form method="post" action="<?php echo e($redirectUrl); ?>" style="margin:0;" onsubmit="return confirm('Delete this assignment and its submissions?');">
                                                <?php echo csrf_field(); ?>
                                                <input type="hidden" name="action" value="delete_content">
                                                <input type="hidden" name="content_type" value="assignment">
                                                <input type="hidden" name="id" value="<?php echo (int)$a['assignment_id']; ?>">
                                                <button type="submit" class="button button-danger">Delete</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <p class="muted" style="margin:0;">No assignments found.</p>
                <?php endif; ?>

            <?php elseif ($tab === 'quizzes'): ?>
                <h3 style="margin-top:0;">Quizzes</h3>
                <?php if ($rows): ?>
                    <div style="overflow-x:auto;">
                        <table>
                            <thead><tr><th>ID</th><th>Title</th><th>Class</th><th>Due</th><th>Actions</th></tr></thead>
                            <tbody>
                                <?php foreach ($rows as $q): ?>
                                    <tr>
                                        <td><?php echo e($q['quiz_id']); ?></td>
                                        <td><?php echo e($q['title']); ?></td>
                                        <td><?php echo e($q['class_name'] ?? ''); ?></td>
                                        <td><?php echo e($q['due_date'] ?? '—'); ?></td>
                                        <td>
                                            <form method="post" action="<?php echo e($redirectUrl); ?>" style="margin:0;" onsubmit="return confirm('Delete this quiz and all its questions/submissions?');">
                                                <?php echo csrf_field(); ?>
                                                <input type="hidden" name="action" value="delete_content">
                                                <input type="hidden" name="content_type" value="quiz">
                                                <input type="hidden" name="id" value="<?php echo (int)$q['quiz_id']; ?>">
                                                <button type="submit" class="button button-danger">Delete</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <p class="muted" style="margin:0;">No quizzes found.</p>
                <?php endif; ?>

            <?php elseif ($tab === 'materials'): ?>
                <h3 style="margin-top:0;">Learning Materials</h3>
                <?php if ($rows): ?>
                    <div style="overflow-x:auto;">
                        <table>
                            <thead><tr><th>ID</th><th>Title</th><th>Type</th><th>Class</th><th>Uploaded</th><th>Actions</th></tr></thead>
                            <tbody>
                                <?php foreach ($rows as $m): ?>
                                    <tr>
                                        <td><?php echo e($m['material_id']); ?></td>
                                        <td><?php echo e($m['title']); ?></td>
                                        <td><?php echo e($m['material_type']); ?></td>
                                        <td><?php echo e($m['class_name'] ?? ''); ?></td>
                                        <td><?php echo e($m['upload_date'] ?? ''); ?></td>
                                        <td>
                                            <form method="post" action="<?php echo e($redirectUrl); ?>" style="margin:0;" onsubmit="return confirm('Delete this material?');">
                                                <?php echo csrf_field(); ?>
                                                <input type="hidden" name="action" value="delete_content">
                                                <input type="hidden" name="content_type" value="material">
                                                <input type="hidden" name="id" value="<?php echo (int)$m['material_id']; ?>">
                                                <button type="submit" class="button button-danger">Delete</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <p class="muted" style="margin:0;">No materials found.</p>
                <?php endif; ?>

            <?php elseif ($tab === 'announcements'): ?>
                <h3 style="margin-top:0;">Announcements</h3>
                <?php if ($rows): ?>
                    <div style="overflow-x:auto;">
                        <table>
                            <thead><tr><th>ID</th><th>Class</th><th>Text</th><th>Date</th><th>Actions</th></tr></thead>
                            <tbody>
                                <?php foreach ($rows as $a): ?>
                                    <tr>
                                        <td><?php echo e($a['announcement_id']); ?></td>
                                        <td><?php echo e($a['class_name'] ?? ''); ?></td>
                                        <td><?php echo e(mb_strimwidth((string)($a['announcement_text'] ?? ''), 0, 80, '...')); ?></td>
                                        <td><?php echo e($a['post_date'] ?? ''); ?></td>
                                        <td>
                                            <form method="post" action="<?php echo e($redirectUrl); ?>" style="margin:0;" onsubmit="return confirm('Delete this announcement?');">
                                                <?php echo csrf_field(); ?>
                                                <input type="hidden" name="action" value="delete_content">
                                                <input type="hidden" name="content_type" value="announcement">
                                                <input type="hidden" name="id" value="<?php echo (int)$a['announcement_id']; ?>">
                                                <button type="submit" class="button button-danger">Delete</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <p class="muted" style="margin:0;">No announcements found.</p>
                <?php endif; ?>

            <?php elseif ($tab === 'lessons'): ?>
                <h3 style="margin-top:0;">Lessons</h3>
                <?php if ($rows): ?>
                    <div style="overflow-x:auto;">
                        <table>
                            <thead><tr><th>ID</th><th>Title</th><th>Class</th><th>Date</th><th>Actions</th></tr></thead>
                            <tbody>
                                <?php foreach ($rows as $l): ?>
                                    <tr>
                                        <td><?php echo e($l['lesson_id']); ?></td>
                                        <td><?php echo e($l['lesson_title']); ?></td>
                                        <td><?php echo e($l['class_name'] ?? ''); ?></td>
                                        <td><?php echo e($l['lesson_date'] ?? '—'); ?></td>
                                        <td>
                                            <form method="post" action="<?php echo e($redirectUrl); ?>" style="margin:0;" onsubmit="return confirm('Delete this lesson?');">
                                                <?php echo csrf_field(); ?>
                                                <input type="hidden" name="action" value="delete_content">
                                                <input type="hidden" name="content_type" value="lesson">
                                                <input type="hidden" name="id" value="<?php echo (int)$l['lesson_id']; ?>">
                                                <button type="submit" class="button button-danger">Delete</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <p class="muted" style="margin:0;">No lessons found.</p>
                <?php endif; ?>

            <?php else: ?>
                <h3 style="margin-top:0;">Feedback Moderation</h3>
                <?php if ($rows): ?>
                    <div style="overflow-x:auto;">
                        <table>
                            <thead><tr><th>ID</th><th>User</th><th>Class</th><th>Rating</th><th>Comment</th><th>Status</th><th>Actions</th></tr></thead>
                            <tbody>
                                <?php foreach ($rows as $f): ?>
                                    <?php
                                        $st = strtolower((string)($f['status'] ?? 'pending'));
                                        $pillCls = $st === 'approved' ? 'pill pill-green' : ($st === 'rejected' ? 'pill pill-red' : 'pill pill-yellow');
                                    ?>
                                    <tr>
                                        <td><?php echo e($f['feedback_id']); ?></td>
                                        <td><?php echo e($f['full_name'] ?: 'User'); ?></td>
                                        <td><?php echo e($f['class_name'] ?? ''); ?></td>
                                        <td><?php echo e($f['rating']); ?>/5</td>
                                        <td style="max-width:300px;"><?php echo e($f['comment'] ?? ''); ?></td>
                                        <td><span class="<?php echo e($pillCls); ?>"><?php echo e(ucfirst($st)); ?></span></td>
                                        <td style="display:flex; gap:6px; flex-wrap:wrap;">
                                            <form method="post" action="<?php echo e($redirectUrl); ?>" style="margin:0;">
                                                <?php echo csrf_field(); ?>
                                                <input type="hidden" name="action" value="moderate_feedback">
                                                <input type="hidden" name="id" value="<?php echo (int)$f['feedback_id']; ?>">
                                                <input type="hidden" name="decision" value="approved">
                                                <button type="submit" class="button" style="background:#10b981;">Approve</button>
                                            </form>
                                            <form method="post" action="<?php echo e($redirectUrl); ?>" style="margin:0;">
                                                <?php echo csrf_field(); ?>
                                                <input type="hidden" name="action" value="moderate_feedback">
                                                <input type="hidden" name="id" value="<?php echo (int)$f['feedback_id']; ?>">
                                                <input type="hidden" name="decision" value="rejected">
                                                <button type="submit" class="button" style="background:#f59e0b;">Reject</button>
                                            </form>
                                            <form method="post" action="<?php echo e($redirectUrl); ?>" style="margin:0;" onsubmit="return confirm('Delete this feedback?');">
                                                <?php echo csrf_field(); ?>
                                                <input type="hidden" name="action" value="delete_content">
                                                <input type="hidden" name="content_type" value="feedback">
                                                <input type="hidden" name="id" value="<?php echo (int)$f['feedback_id']; ?>">
                                                <button type="submit" class="button button-danger">Delete</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <p class="muted" style="margin:0;">No feedback entries found.</p>
                <?php endif; ?>
            <?php endif; ?>
        </div>

        <?php if ($totalPages > 1): ?>
            <div class="card" style="margin-top:12px;">
                <?php
                    echo render_pagination($page, $totalPages, static function (int $p) use ($basePath, $tab, $search): string {
                        return $basePath . '/admin/content.php?' . http_build_query([
                            'tab' => $tab,
                            'search' => $search,
                            'page' => $p,
                        ]);
                    });
                ?>
            </div>
        <?php endif; ?>
    </main>
<?php include __DIR__ . '/layout/footer.php'; ?>
