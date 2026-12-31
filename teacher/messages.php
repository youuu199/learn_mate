<?php
require_once __DIR__ . '/_common.php';

$classId = (int)($_GET['class_id'] ?? $_POST['class_id'] ?? 0);
$studentId = (int)($_GET['student_id'] ?? $_POST['student_id'] ?? 0);

$classOptions = [];
$classMap = [];
try {
    $stmt = $pdo->prepare('SELECT class_id, class_name, year FROM classes WHERE main_teacher_id = ? ORDER BY class_name');
    $stmt->execute([$teacherId]);
    $classOptions = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($classOptions as $c) {
        $classMap[(int)$c['class_id']] = $c;
    }
} catch (PDOException $ex) {
    error_log('Teacher chat class options failed: ' . $ex->getMessage());
}

// Validate class ownership on GET/POST (prevents IDOR).
if ($classId > 0 && !isset($classMap[$classId])) {
    set_flash('error', 'You do not have access to that class.');
    redirect_to($basePath . '/teacher/messages.php');
}

$students = [];
$studentMap = [];
if ($classId > 0) {
    try {
        $stmt = $pdo->prepare(
            "SELECT DISTINCT u.user_id, u.full_name
             FROM enrollments e
             JOIN users u ON u.user_id = e.user_id
             JOIN classes c ON c.class_id = e.class_id
             WHERE e.class_id = ? AND c.main_teacher_id = ?
               AND LOWER(COALESCE(e.transaction_status, 'pending')) = 'approved'
             ORDER BY u.full_name"
        );
        $stmt->execute([$classId, $teacherId]);
        $students = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($students as $s) {
            $studentMap[(int)$s['user_id']] = (string)$s['full_name'];
        }
    } catch (PDOException $ex) {
        error_log('Teacher chat students fetch failed: ' . $ex->getMessage());
    }
}

if ($studentId > 0 && !isset($studentMap[$studentId])) {
    $studentId = 0;
}
if ($studentId === 0 && !empty($students)) {
    $studentId = (int)$students[0]['user_id'];
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'send') {
    $redirectUrl = $basePath . '/teacher/messages.php?class_id=' . $classId . ($studentId > 0 ? '&student_id=' . $studentId : '');

    if (!verify_csrf((string)($_POST['csrf_token'] ?? ''))) {
        set_flash('error', 'Invalid or expired security token. Please try again.');
        redirect_to($redirectUrl);
    }

    if ($classId <= 0 || $studentId <= 0 || !isset($classMap[$classId]) || !isset($studentMap[$studentId])) {
        set_flash('error', 'Select an approved student from one of your classes.');
        redirect_to($basePath . '/teacher/messages.php');
    }

    $text = trim((string)($_POST['message_text'] ?? ''));
    if ($text === '' || mb_strlen($text) > 2000) {
        set_flash('error', 'Message must be between 1 and 2000 characters.');
        redirect_to($redirectUrl);
    }

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare(
            'SELECT conversation_id FROM conversations
             WHERE (user1_id = ? AND user2_id = ?) OR (user1_id = ? AND user2_id = ?)
             LIMIT 1'
        );
        $stmt->execute([$teacherId, $studentId, $studentId, $teacherId]);
        $conversationId = $stmt->fetchColumn();
        if (!$conversationId) {
            $stmt = $pdo->prepare('INSERT INTO conversations (user1_id, user2_id) VALUES (?, ?)');
            $stmt->execute([$teacherId, $studentId]);
            $conversationId = (int)$pdo->lastInsertId();
        }

        $stmt = $pdo->prepare('INSERT INTO messages (conversation_id, sender_id, message_text) VALUES (?, ?, ?)');
        $stmt->execute([$conversationId, $teacherId, $text]);
        $messageId = (int)$pdo->lastInsertId();

        $recStmt = $pdo->prepare(
            'INSERT INTO message_recipients (message_id, user_id, read_status, read_at) VALUES (?, ?, ?, ?)'
        );
        $recStmt->execute([$messageId, $studentId, 0, null]);
        $recStmt->execute([$messageId, $teacherId, 1, date('Y-m-d H:i:s')]);

        $pdo->commit();
        set_flash('success', 'Message sent.');
    } catch (PDOException $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Teacher send chat failed: ' . $ex->getMessage());
        set_flash('error', 'Unable to send message.');
    }
    redirect_to($redirectUrl);
}

$flash = get_flash();
$conversationMessages = [];
if ($classId > 0 && $studentId > 0 && isset($classMap[$classId], $studentMap[$studentId])) {
    try {
        $stmt = $pdo->prepare(
            'SELECT conversation_id FROM conversations
             WHERE (user1_id = ? AND user2_id = ?) OR (user1_id = ? AND user2_id = ?)
             LIMIT 1'
        );
        $stmt->execute([$teacherId, $studentId, $studentId, $teacherId]);
        $conversationId = $stmt->fetchColumn();
        if ($conversationId) {
            // Mark incoming student messages as read.
            $pdo->prepare(
                'UPDATE message_recipients mr
                 JOIN messages m ON m.message_id = mr.message_id
                 SET mr.read_status = 1, mr.read_at = CURRENT_TIMESTAMP
                 WHERE m.conversation_id = ? AND mr.user_id = ? AND mr.read_status = 0'
            )->execute([$conversationId, $teacherId]);

            $stmt = $pdo->prepare(
                'SELECT m.message_id, m.sender_id, m.message_text, m.sent_at, u.full_name AS sender_name
                 FROM messages m
                 LEFT JOIN users u ON u.user_id = m.sender_id
                 WHERE m.conversation_id = ?
                 ORDER BY m.sent_at ASC, m.message_id ASC'
            );
            $stmt->execute([$conversationId]);
            $conversationMessages = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (PDOException $ex) {
        error_log('Teacher chat fetch failed: ' . $ex->getMessage());
    }
}

$selectedClass = $classId > 0 ? ($classMap[$classId] ?? null) : null;
$selectedStudentName = $studentId > 0 ? ($studentMap[$studentId] ?? '') : '';

$pageTitle = 'Chats';
include __DIR__ . '/layout/header.php';
include __DIR__ . '/layout/sidebar.php';
?>
    <main>
        <div style="display:flex; align-items:center; gap:12px; justify-content:space-between; flex-wrap:wrap; margin-bottom:12px;">
            <div>
                <div class="muted" style="font-size:13px; margin-bottom:4px;">Classes / Chats</div>
                <h1 style="margin:0;">Class Chats</h1>
            </div>
            <a class="button" href="<?php echo e($basePath . '/teacher/manage-class.php'); ?>">Back to Classes</a>
        </div>

        <?php if ($flash): ?>
            <div class="flash <?php echo $flash['type'] === 'success' ? 'flash-success' : 'flash-error'; ?>" data-flash>
                <?php echo e($flash['message']); ?>
            </div>
        <?php endif; ?>

        <div class="card" style="display:grid; grid-template-columns: 240px 1fr; gap:12px; min-height:480px;">
            <div>
                <h3 style="margin:0 0 8px;">Classes</h3>
                <div style="display:grid; gap:6px;">
                    <?php foreach ($classOptions as $c): ?>
                        <a class="button" style="display:block; background:<?php echo $classId === (int)$c['class_id'] ? '#0ea5e9' : '#4f46e5'; ?>;" href="<?php echo e($basePath . '/teacher/messages.php?class_id=' . urlencode((string)$c['class_id'])); ?>">
                            <?php echo e($c['class_name'] . ' • Year ' . $c['year']); ?>
                        </a>
                    <?php endforeach; ?>
                </div>
                <?php if ($classId > 0): ?>
                    <h4 style="margin:12px 0 6px;">Approved Students</h4>
                    <div style="display:grid; gap:6px; max-height:300px; overflow-y:auto; border:1px solid #e5e7eb; border-radius:8px; padding:8px;">
                        <?php if (!empty($students)): ?>
                            <?php foreach ($students as $s): ?>
                                <a class="button" style="display:block; background:<?php echo $studentId === (int)$s['user_id'] ? '#0ea5e9' : '#6b7280'; ?>;" href="<?php echo e($basePath . '/teacher/messages.php?class_id=' . urlencode((string)$classId) . '&student_id=' . urlencode((string)$s['user_id'])); ?>">
                                    <?php echo e($s['full_name']); ?>
                                </a>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <span class="muted">No approved students.</span>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>

            <div style="border:1px solid #e5e7eb; border-radius:12px; padding:12px; display:flex; flex-direction:column; min-height:440px; background:#fafafa;">
                <?php if (!$selectedClass): ?>
                    <p class="muted" style="margin:0;">Select a class to view chats.</p>
                <?php elseif ($studentId <= 0): ?>
                    <p class="muted" style="margin:0;">Select an approved student to view chats.</p>
                <?php else: ?>
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
                        <div>
                            <strong><?php echo e($selectedStudentName); ?></strong><br>
                            <span class="muted"><?php echo e($selectedClass['class_name'] . ' • Year ' . $selectedClass['year']); ?></span>
                        </div>
                    </div>
                    <div style="flex:1; border:1px solid #e5e7eb; border-radius:8px; padding:10px; background:#fff; overflow-y:auto; max-height:360px; margin-bottom:10px;">
                        <?php if (!empty($conversationMessages)): ?>
                            <?php foreach ($conversationMessages as $msg): ?>
                                <?php $isTeacher = ((int)$msg['sender_id'] === $teacherId); ?>
                                <div style="margin-bottom:10px; display:flex; <?php echo $isTeacher ? 'justify-content:flex-end;' : 'justify-content:flex-start;'; ?>">
                                    <div style="max-width:80%; min-width:40%; background:<?php echo $isTeacher ? '#eef2ff' : '#f3f4f6'; ?>; border-radius:12px; padding:8px 10px;">
                                        <div style="font-size:12px; color:#6b7280; margin-bottom:4px;">
                                            <?php echo e($msg['sender_name'] ?: 'User'); ?> &bull; <?php echo e($msg['sent_at'] ?? ''); ?>
                                        </div>
                                        <div style="font-size:14px; color:#111827; line-height:1.5;"><?php echo nl2br(e($msg['message_text'])); ?></div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <p class="muted" style="margin:0;">No messages yet. Start the conversation.</p>
                        <?php endif; ?>
                    </div>
                    <form method="post" style="display:grid; gap:8px;">
                        <?php echo csrf_field(); ?>
                        <input type="hidden" name="action" value="send">
                        <input type="hidden" name="class_id" value="<?php echo (int)$classId; ?>">
                        <input type="hidden" name="student_id" value="<?php echo (int)$studentId; ?>">
                        <textarea name="message_text" rows="2" maxlength="2000" required style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;" placeholder="Type a message..."></textarea>
                        <button type="submit" class="button" style="width:max-content;">Send</button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </main>
<?php include __DIR__ . '/layout/footer.php'; ?>
