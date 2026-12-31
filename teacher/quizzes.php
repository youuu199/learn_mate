<?php
require_once __DIR__ . '/_common.php';

$manageId = (int)($_GET['manage'] ?? 0);
$search = trim((string)($_GET['q'] ?? ''));
$filterClassId = (int)($_GET['class_id'] ?? 0);
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 10;
$totalRows = 0;
$totalPages = 1;

$redirectList = static function (array $extra = []) use ($basePath, $filterClassId, $search, $page): string {
    $q = array_filter(array_merge([
        'class_id' => $filterClassId > 0 ? $filterClassId : null,
        'q' => $search !== '' ? $search : null,
        'page' => $page > 1 ? $page : null,
    ], $extra), static fn($v) => $v !== null && $v !== '');
    return $basePath . '/teacher/quizzes.php' . ($q ? '?' . http_build_query($q) : '');
};

$classOptions = [];
try {
    $stmt = $pdo->prepare('SELECT class_id, class_name, year FROM classes WHERE main_teacher_id = ? ORDER BY class_name');
    $stmt->execute([$teacherId]);
    $classOptions = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $ex) {
    error_log('Teacher quiz class options failed: ' . $ex->getMessage());
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if (!verify_csrf((string)($_POST['csrf_token'] ?? ''))) {
        set_flash('error', 'Invalid or expired security token. Please try again.');
        redirect_to($redirectList($manageId > 0 ? ['manage' => $manageId] : []));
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
                $stmt = $pdo->prepare('INSERT INTO quizzes (class_id, title, description, due_date) VALUES (?, ?, ?, ?)');
                $stmt->execute([$classId, $title, $description === '' ? null : $description, $dueDate === '' ? null : $dueDate]);
                set_flash('success', 'Quiz created.');
            }
        } catch (PDOException $ex) {
            error_log('Teacher quiz create failed: ' . $ex->getMessage());
            set_flash('error', 'Unable to create quiz.');
        }
        redirect_to($redirectList(['page' => 1]));
    }

    if ($action === 'update_quiz') {
        $quizId = (int)($_POST['quiz_id'] ?? 0);
        $title = trim((string)($_POST['title'] ?? ''));
        $description = trim((string)($_POST['description'] ?? ''));
        $dueDate = trim((string)($_POST['due_date'] ?? ''));
        $classId = (int)($_POST['class_id'] ?? 0);

        if ($quizId <= 0 || $title === '' || $classId <= 0) {
            set_flash('error', 'Title and class are required.');
            redirect_to($redirectList(['manage' => $quizId]));
        }
        if ($dueDate !== '' && !is_valid_date($dueDate)) {
            set_flash('error', 'Due date must be a valid YYYY-MM-DD date.');
            redirect_to($redirectList(['manage' => $quizId]));
        }
        try {
            $check = $pdo->prepare(
                'SELECT 1 FROM quizzes q JOIN classes c ON c.class_id = q.class_id
                 WHERE q.quiz_id = ? AND c.main_teacher_id = ?
                   AND EXISTS (SELECT 1 FROM classes c2 WHERE c2.class_id = ? AND c2.main_teacher_id = ?)
                 LIMIT 1'
            );
            $check->execute([$quizId, $teacherId, $classId, $teacherId]);
            if (!$check->fetchColumn()) {
                set_flash('error', 'Invalid quiz or class selection.');
            } else {
                $stmt = $pdo->prepare('UPDATE quizzes SET class_id = ?, title = ?, description = ?, due_date = ? WHERE quiz_id = ?');
                $stmt->execute([$classId, $title, $description === '' ? null : $description, $dueDate === '' ? null : $dueDate, $quizId]);
                set_flash('success', 'Quiz updated.');
            }
        } catch (PDOException $ex) {
            error_log('Update quiz failed: ' . $ex->getMessage());
            set_flash('error', 'Unable to update quiz.');
        }
        redirect_to($redirectList(['manage' => $quizId]));
    }

    if ($action === 'delete_quiz') {
        $quizId = (int)($_POST['quiz_id'] ?? 0);
        if ($quizId > 0) {
            try {
                $stmt = $pdo->prepare(
                    'SELECT 1 FROM quizzes q JOIN classes c ON c.class_id = q.class_id
                     WHERE q.quiz_id = ? AND c.main_teacher_id = ? LIMIT 1'
                );
                $stmt->execute([$quizId, $teacherId]);
                if (!$stmt->fetchColumn()) {
                    set_flash('error', 'Invalid quiz.');
                } else {
                    $pdo->beginTransaction();
                    $pdo->prepare('DELETE FROM quiz_answers WHERE question_id IN (SELECT question_id FROM quiz_questions WHERE quiz_id = ?)')->execute([$quizId]);
                    $pdo->prepare('DELETE FROM quiz_questions WHERE quiz_id = ?')->execute([$quizId]);
                    $pdo->prepare('DELETE FROM quiz_submissions WHERE quiz_id = ?')->execute([$quizId]);
                    $pdo->prepare('DELETE FROM quizzes WHERE quiz_id = ?')->execute([$quizId]);
                    $pdo->commit();
                    set_flash('success', 'Quiz deleted.');
                }
            } catch (PDOException $ex) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Delete quiz failed: ' . $ex->getMessage());
                set_flash('error', 'Unable to delete quiz.');
            }
        }
        redirect_to($redirectList());
    }

    if ($action === 'add_question') {
        $quizId = (int)($_POST['quiz_id'] ?? 0);
        $questionText = trim((string)($_POST['question_text'] ?? ''));
        $questionType = trim((string)($_POST['question_type'] ?? ''));
        $answerText = trim((string)($_POST['answer_text'] ?? ''));
        $correctOption = strtoupper(trim((string)($_POST['correct_option'] ?? '')));
        $tfAnswer = strtolower(trim((string)($_POST['tf_answer'] ?? 'true')));
        $options = [
            'A' => trim((string)($_POST['option_a'] ?? '')),
            'B' => trim((string)($_POST['option_b'] ?? '')),
            'C' => trim((string)($_POST['option_c'] ?? '')),
            'D' => trim((string)($_POST['option_d'] ?? '')),
        ];
        $validTypes = ['multiple_choice', 'true_false', 'short_answer'];

        if ($quizId <= 0 || $questionText === '' || !in_array($questionType, $validTypes, true)) {
            set_flash('error', 'Question text and valid type are required.');
            redirect_to($redirectList(['manage' => $quizId]));
        }

        if ($questionType === 'multiple_choice') {
            $nonEmpty = array_filter($options, static fn($t) => $t !== '');
            if (count($nonEmpty) < 2) {
                set_flash('error', 'Provide at least 2 options for a multiple choice question.');
                redirect_to($redirectList(['manage' => $quizId]));
            }
            if (!isset($nonEmpty[$correctOption])) {
                set_flash('error', 'Correct option must match one of the non-empty options (A-D).');
                redirect_to($redirectList(['manage' => $quizId]));
            }
        } elseif ($questionType === 'short_answer' && $answerText === '') {
            set_flash('error', 'Provide a reference answer for short answer questions.');
            redirect_to($redirectList(['manage' => $quizId]));
        }

        try {
            $stmt = $pdo->prepare(
                'SELECT 1 FROM quizzes q JOIN classes c ON c.class_id = q.class_id
                 WHERE q.quiz_id = ? AND c.main_teacher_id = ? LIMIT 1'
            );
            $stmt->execute([$quizId, $teacherId]);
            if (!$stmt->fetchColumn()) {
                set_flash('error', 'Invalid quiz.');
                redirect_to($redirectList());
            }

            $pdo->beginTransaction();
            $stmt = $pdo->prepare('INSERT INTO quiz_questions (quiz_id, question_text, question_type) VALUES (?, ?, ?)');
            $stmt->execute([$quizId, $questionText, $questionType]);
            $questionId = (int)$pdo->lastInsertId();

            if ($questionType === 'multiple_choice') {
                $ansStmt = $pdo->prepare('INSERT INTO quiz_answers (question_id, answer_text, is_correct) VALUES (?, ?, ?)');
                foreach ($options as $key => $text) {
                    if ($text === '') {
                        continue;
                    }
                    $ansStmt->execute([$questionId, $text, $correctOption === $key ? 1 : 0]);
                }
            } elseif ($questionType === 'true_false') {
                $isTrue = $tfAnswer === 'true';
                $stmt = $pdo->prepare("INSERT INTO quiz_answers (question_id, answer_text, is_correct) VALUES (?, 'True', ?), (?, 'False', ?)");
                $stmt->execute([$questionId, $isTrue ? 1 : 0, $questionId, $isTrue ? 0 : 1]);
            } else {
                $stmt = $pdo->prepare('INSERT INTO quiz_answers (question_id, answer_text, is_correct) VALUES (?, ?, 1)');
                $stmt->execute([$questionId, $answerText]);
            }
            $pdo->commit();
            set_flash('success', 'Question added.');
        } catch (PDOException $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Add quiz question failed: ' . $ex->getMessage());
            set_flash('error', 'Unable to add question.');
        }
        redirect_to($redirectList(['manage' => $quizId]));
    }

    if ($action === 'update_question') {
        $quizId = (int)($_POST['quiz_id'] ?? 0);
        $questionId = (int)($_POST['question_id'] ?? 0);
        $questionText = trim((string)($_POST['question_text'] ?? ''));
        $correctAnswerId = (int)($_POST['correct_answer'] ?? 0);
        $answerIds = $_POST['answer_id'] ?? [];
        $answerTexts = $_POST['answer_text'] ?? [];

        if ($quizId <= 0 || $questionId <= 0 || $questionText === '') {
            set_flash('error', 'Question text is required.');
            redirect_to($redirectList(['manage' => $quizId]));
        }

        try {
            $stmt = $pdo->prepare(
                'SELECT qq.question_type
                 FROM quiz_questions qq
                 JOIN quizzes q ON q.quiz_id = qq.quiz_id
                 JOIN classes c ON c.class_id = q.class_id
                 WHERE qq.question_id = ? AND qq.quiz_id = ? AND c.main_teacher_id = ?
                 LIMIT 1'
            );
            $stmt->execute([$questionId, $quizId, $teacherId]);
            $qType = $stmt->fetchColumn();
            if (!$qType) {
                set_flash('error', 'Invalid question.');
                redirect_to($redirectList(['manage' => $quizId]));
            }

            if ($qType !== 'short_answer' && !empty($answerIds) && $correctAnswerId <= 0) {
                set_flash('error', 'Select one correct answer.');
                redirect_to($redirectList(['manage' => $quizId]));
            }

            $pdo->beginTransaction();
            $pdo->prepare('UPDATE quiz_questions SET question_text = ? WHERE question_id = ?')->execute([$questionText, $questionId]);

            if (!empty($answerIds) && is_array($answerIds)) {
                $updAns = $pdo->prepare('UPDATE quiz_answers SET answer_text = ?, is_correct = ? WHERE answer_id = ? AND question_id = ?');
                foreach ($answerIds as $idx => $aidRaw) {
                    $aid = (int)$aidRaw;
                    $text = trim((string)($answerTexts[$idx] ?? ''));
                    if ($aid <= 0 || $text === '') {
                        continue;
                    }
                    $isCorrect = ($qType === 'short_answer') ? 1 : (($aid === $correctAnswerId) ? 1 : 0);
                    $updAns->execute([$text, $isCorrect, $aid, $questionId]);
                }
            }
            $pdo->commit();
            set_flash('success', 'Question updated.');
        } catch (PDOException $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Update quiz question failed: ' . $ex->getMessage());
            set_flash('error', 'Unable to update question.');
        }
        redirect_to($redirectList(['manage' => $quizId]));
    }

    if ($action === 'delete_question') {
        $quizId = (int)($_POST['quiz_id'] ?? 0);
        $questionId = (int)($_POST['question_id'] ?? 0);
        if ($quizId > 0 && $questionId > 0) {
            try {
                $stmt = $pdo->prepare(
                    'SELECT 1
                     FROM quiz_questions qq
                     JOIN quizzes q ON q.quiz_id = qq.quiz_id
                     JOIN classes c ON c.class_id = q.class_id
                     WHERE qq.question_id = ? AND qq.quiz_id = ? AND c.main_teacher_id = ?
                     LIMIT 1'
                );
                $stmt->execute([$questionId, $quizId, $teacherId]);
                if ($stmt->fetchColumn()) {
                    $pdo->beginTransaction();
                    $pdo->prepare('DELETE FROM quiz_answers WHERE question_id = ?')->execute([$questionId]);
                    $pdo->prepare('DELETE FROM quiz_questions WHERE question_id = ?')->execute([$questionId]);
                    $pdo->commit();
                    set_flash('success', 'Question deleted.');
                } else {
                    set_flash('error', 'Invalid question.');
                }
            } catch (PDOException $ex) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Delete quiz question failed: ' . $ex->getMessage());
                set_flash('error', 'Unable to delete question.');
            }
        }
        redirect_to($redirectList(['manage' => $quizId]));
    }
}

$flash = get_flash();
$quizzes = [];
try {
    $where = ' WHERE c.main_teacher_id = :teacher_id ';
    $params = [':teacher_id' => $teacherId];
    if ($filterClassId > 0) {
        $where .= ' AND c.class_id = :class_id ';
        $params[':class_id'] = $filterClassId;
    }
    if ($search !== '') {
        $where .= ' AND q.title LIKE :search ';
        $params[':search'] = '%' . $search . '%';
    }

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM quizzes q JOIN classes c ON c.class_id = q.class_id {$where}");
    foreach ($params as $key => $val) {
        $countStmt->bindValue($key, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $countStmt->execute();
    $totalRows = (int)$countStmt->fetchColumn();
    $totalPages = max(1, (int)ceil($totalRows / $perPage));
    $page = clamp_page($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    $stmt = $pdo->prepare(
        "SELECT q.quiz_id, q.title, q.description, q.due_date, c.class_name, c.year
         FROM quizzes q
         JOIN classes c ON c.class_id = q.class_id
         {$where}
         ORDER BY q.quiz_id DESC
         LIMIT :limit OFFSET :offset"
    );
    foreach ($params as $key => $val) {
        $stmt->bindValue($key, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $quizzes = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $ex) {
    error_log('Teacher quizzes list failed: ' . $ex->getMessage());
}

$quizQuestions = [];
$manageQuiz = null;
if ($manageId > 0) {
    try {
        $stmt = $pdo->prepare(
            'SELECT q.quiz_id, q.title, q.description, q.due_date, q.class_id
             FROM quizzes q JOIN classes c ON c.class_id = q.class_id
             WHERE q.quiz_id = ? AND c.main_teacher_id = ? LIMIT 1'
        );
        $stmt->execute([$manageId, $teacherId]);
        $manageQuiz = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

        if ($manageQuiz) {
            $stmt = $pdo->prepare(
                'SELECT qq.question_id, qq.question_text, qq.question_type, qa.answer_id, qa.answer_text, qa.is_correct
                 FROM quiz_questions qq
                 LEFT JOIN quiz_answers qa ON qa.question_id = qq.question_id
                 WHERE qq.quiz_id = ?
                 ORDER BY qq.question_id DESC, qa.answer_id ASC'
            );
            $stmt->execute([$manageId]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $qid = (int)$row['question_id'];
                if (!isset($quizQuestions[$qid])) {
                    $quizQuestions[$qid] = [
                        'question_id' => $qid,
                        'question_text' => $row['question_text'],
                        'question_type' => $row['question_type'],
                        'answers' => [],
                    ];
                }
                if ($row['answer_id'] !== null) {
                    $quizQuestions[$qid]['answers'][] = [
                        'answer_id' => (int)$row['answer_id'],
                        'text' => $row['answer_text'],
                        'is_correct' => (bool)$row['is_correct'],
                    ];
                }
            }
        }
    } catch (PDOException $ex) {
        error_log('Quiz questions fetch failed: ' . $ex->getMessage());
    }
}

$pageTitle = 'Quizzes';
include __DIR__ . '/layout/header.php';
include __DIR__ . '/layout/sidebar.php';
?>
    <main>
        <div style="display:flex; align-items:center; gap:12px; justify-content:space-between; flex-wrap:wrap; margin-bottom:12px;">
            <div>
                <div class="muted" style="font-size:13px; margin-bottom:4px;">Classes / Quizzes</div>
                <h1 style="margin:0;">Quizzes</h1>
            </div>
            <a class="button" href="<?php echo e($basePath . '/teacher/manage-class.php'); ?>">Back to Classes</a>
        </div>

        <?php if ($flash): ?>
            <div class="flash <?php echo $flash['type'] === 'success' ? 'flash-success' : 'flash-error'; ?>" data-flash>
                <?php echo e($flash['message']); ?>
            </div>
        <?php endif; ?>

        <div class="card" style="margin-bottom:14px;">
            <h2 style="margin-top:0;">Create Quiz</h2>
            <form method="post" action="<?php echo e($redirectList()); ?>" style="display:grid; gap:10px; max-width:520px;">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="create">
                <div>
                    <label class="muted" style="font-size:12px;">Title</label>
                    <input name="title" type="text" required style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;">
                </div>
                <div>
                    <label class="muted" style="font-size:12px;">Description (optional)</label>
                    <textarea name="description" rows="2" style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;"></textarea>
                </div>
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
                <button type="submit" class="button" style="width:max-content;">Create</button>
            </form>
        </div>

        <div class="card">
            <h2 style="margin-top:0;">My Quizzes</h2>
            <form method="get" style="display:flex; gap:10px; align-items:flex-end; flex-wrap:wrap; margin-bottom:12px;">
                <div style="display:flex; flex-direction:column; gap:4px; min-width:200px; flex:1;">
                    <label class="muted" style="font-size:12px;">Search</label>
                    <input type="text" name="q" value="<?php echo e($search); ?>" placeholder="Search by title" style="padding:8px 10px; border:1px solid #d1d5db; border-radius:8px;">
                </div>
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
                <div style="display:flex; gap:8px; align-items:center;">
                    <button class="button" type="submit">Apply</button>
                    <a class="button" style="background:#6b7280;" href="<?php echo e($basePath . '/teacher/quizzes.php'); ?>">Reset</a>
                </div>
            </form>
            <?php if (!empty($quizzes)): ?>
                <div style="overflow-x:auto;">
                    <table>
                        <thead><tr><th>Title</th><th>Class</th><th>Due</th><th>Description</th><th>Actions</th></tr></thead>
                        <tbody>
                            <?php foreach ($quizzes as $q): ?>
                                <tr>
                                    <td><?php echo e($q['title']); ?></td>
                                    <td><?php echo e($q['class_name'] . ', Year ' . $q['year']); ?></td>
                                    <td><?php echo e($q['due_date'] ?: '—'); ?></td>
                                    <td><?php echo nl2br(e($q['description'] ?: '—')); ?></td>
                                    <td style="white-space:nowrap;">
                                        <a class="button" style="background:#0ea5e9;" href="<?php echo e($redirectList(['manage' => $q['quiz_id']])); ?>">Manage</a>
                                        <form method="post" action="<?php echo e($redirectList()); ?>" style="margin:0; display:inline;" onsubmit="return confirm('Delete this quiz and all its questions and submissions?');">
                                            <?php echo csrf_field(); ?>
                                            <input type="hidden" name="action" value="delete_quiz">
                                            <input type="hidden" name="quiz_id" value="<?php echo (int)$q['quiz_id']; ?>">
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
                <p class="muted" style="margin:0;">No quizzes yet.</p>
            <?php endif; ?>
        </div>

        <?php if ($manageId > 0 && !empty($manageQuiz)): ?>
            <div id="manage-modal" style="position:fixed; inset:0; background:rgba(0,0,0,0.4); display:flex; align-items:center; justify-content:center; z-index:50;">
                <div style="background:#fff; border-radius:12px; padding:16px; width:100%; max-width:780px; max-height:90vh; overflow-y:auto; box-shadow:0 10px 30px rgba(0,0,0,0.15);">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">
                        <h2 style="margin:0;">Manage Questions</h2>
                        <a class="button" style="background:#6b7280;" href="<?php echo e($redirectList()); ?>">Close</a>
                    </div>
                    <?php if ($flash): ?>
                        <div class="flash <?php echo $flash['type'] === 'success' ? 'flash-success' : 'flash-error'; ?>">
                            <?php echo e($flash['message']); ?>
                        </div>
                    <?php endif; ?>
                    <div class="card" style="margin:0 0 14px;">
                        <h3 style="margin:0 0 8px;">Quiz Details</h3>
                        <form method="post" action="<?php echo e($redirectList(['manage' => $manageId])); ?>" style="display:grid; gap:10px;">
                            <?php echo csrf_field(); ?>
                            <input type="hidden" name="action" value="update_quiz">
                            <input type="hidden" name="quiz_id" value="<?php echo (int)$manageQuiz['quiz_id']; ?>">
                            <div>
                                <label class="muted" style="font-size:12px;">Title</label>
                                <input name="title" type="text" value="<?php echo e($manageQuiz['title']); ?>" required style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;">
                            </div>
                            <div>
                                <label class="muted" style="font-size:12px;">Description</label>
                                <textarea name="description" rows="2" style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;"><?php echo e($manageQuiz['description'] ?? ''); ?></textarea>
                            </div>
                            <div style="display:flex; gap:10px; align-items:end; flex-wrap:wrap;">
                                <div style="flex:1; min-width:200px;">
                                    <label class="muted" style="font-size:12px;">Class</label>
                                    <select name="class_id" required style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;">
                                        <option value="">Select class</option>
                                        <?php foreach ($classOptions as $opt): ?>
                                            <option value="<?php echo (int)$opt['class_id']; ?>" <?php echo ((int)$manageQuiz['class_id'] === (int)$opt['class_id']) ? 'selected' : ''; ?>>
                                                <?php echo e($opt['class_name'] . ' - Year ' . $opt['year']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div style="width:180px;">
                                    <label class="muted" style="font-size:12px;">Due Date</label>
                                    <input name="due_date" type="date" value="<?php echo e($manageQuiz['due_date'] ?? ''); ?>" style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;">
                                </div>
                            </div>
                            <button type="submit" class="button" style="width:max-content;">Update Quiz</button>
                        </form>
                    </div>
                    <form method="post" action="<?php echo e($redirectList(['manage' => $manageId])); ?>" style="display:grid; gap:10px; margin-bottom:14px;">
                        <?php echo csrf_field(); ?>
                        <input type="hidden" name="action" value="add_question">
                        <input type="hidden" name="quiz_id" value="<?php echo (int)$manageId; ?>">
                        <div>
                            <label class="muted" style="font-size:12px;">Question</label>
                            <textarea name="question_text" rows="3" required style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;"></textarea>
                        </div>
                        <div>
                            <label class="muted" style="font-size:12px;">Question Type</label>
                            <select name="question_type" required style="width:100%; padding:10px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:14px; box-sizing:border-box;">
                                <option value="multiple_choice">Multiple Choice</option>
                                <option value="true_false">True / False</option>
                                <option value="short_answer">Short Answer</option>
                            </select>
                        </div>
                        <div style="display:grid; gap:8px; padding:10px; border:1px dashed #d1d5db; border-radius:8px; background:#f9fafb;">
                            <div class="muted" style="font-size:12px;">Multiple Choice Options (at least 2, mark one correct)</div>
                            <input name="option_a" type="text" placeholder="Option A" style="width:100%; padding:8px 10px; border:1px solid #d1d5db; border-radius:8px; font-size:13px; box-sizing:border-box;">
                            <input name="option_b" type="text" placeholder="Option B" style="width:100%; padding:8px 10px; border:1px solid #d1d5db; border-radius:8px; font-size:13px; box-sizing:border-box;">
                            <input name="option_c" type="text" placeholder="Option C" style="width:100%; padding:8px 10px; border:1px solid #d1d5db; border-radius:8px; font-size:13px; box-sizing:border-box;">
                            <input name="option_d" type="text" placeholder="Option D" style="width:100%; padding:8px 10px; border:1px solid #d1d5db; border-radius:8px; font-size:13px; box-sizing:border-box;">
                            <label class="muted" style="font-size:12px;">Correct Option (A-D)</label>
                            <input name="correct_option" type="text" maxlength="1" placeholder="A" style="width:80px; padding:8px 10px; border:1px solid #d1d5db; border-radius:8px; font-size:13px;">
                        </div>
                        <div style="display:flex; gap:8px; align-items:center;">
                            <label class="muted" style="font-size:12px; margin:0;">True/False correct:</label>
                            <select name="tf_answer" style="padding:8px 10px; border:1px solid #d1d5db; border-radius:8px; font-size:13px;">
                                <option value="true">True</option>
                                <option value="false">False</option>
                            </select>
                        </div>
                        <div>
                            <label class="muted" style="font-size:12px;">Short Answer (reference answer)</label>
                            <input name="answer_text" type="text" style="width:100%; padding:8px 10px; border:1px solid #d1d5db; border-radius:8px; font-size:13px; box-sizing:border-box;">
                        </div>
                        <button type="submit" class="button" style="width:max-content;">Save Question</button>
                    </form>
                    <div class="card" id="view" style="margin:0;">
                        <h3 style="margin:0 0 8px;">Existing Questions</h3>
                        <?php if (!empty($quizQuestions)): ?>
                            <div style="display:grid; gap:8px;">
                                <?php $qIndex = 1; ?>
                                <?php foreach ($quizQuestions as $qq): ?>
                                    <div style="border:1px solid #e5e7eb; border-radius:8px; padding:10px;">
                                        <form method="post" action="<?php echo e($redirectList(['manage' => $manageId])); ?>" style="display:grid; gap:8px;">
                                            <?php echo csrf_field(); ?>
                                            <input type="hidden" name="action" value="update_question">
                                            <input type="hidden" name="quiz_id" value="<?php echo (int)$manageId; ?>">
                                            <input type="hidden" name="question_id" value="<?php echo (int)$qq['question_id']; ?>">
                                            <div>
                                                <label class="muted" style="font-size:12px;">Question <?php echo $qIndex; ?> (<?php echo e($qq['question_type']); ?>)</label>
                                                <textarea name="question_text" rows="2" style="width:100%; padding:8px 10px; border:1px solid #d1d5db; border-radius:8px; font-size:13px; box-sizing:border-box;"><?php echo e($qq['question_text']); ?></textarea>
                                            </div>
                                            <?php if (!empty($qq['answers'])): ?>
                                                <div class="muted" style="font-size:12px;">Answers</div>
                                                <?php foreach ($qq['answers'] as $ans): ?>
                                                    <div style="display:flex; gap:8px; align-items:center;">
                                                        <input type="hidden" name="answer_id[]" value="<?php echo (int)$ans['answer_id']; ?>">
                                                        <input name="answer_text[]" type="text" value="<?php echo e($ans['text']); ?>" style="flex:1; padding:6px 8px; border:1px solid #d1d5db; border-radius:6px; font-size:13px;">
                                                        <?php if ($qq['question_type'] !== 'short_answer'): ?>
                                                            <label style="display:flex; align-items:center; gap:4px; font-size:12px; color:#374151;">
                                                                <input type="radio" name="correct_answer" value="<?php echo (int)$ans['answer_id']; ?>" <?php echo $ans['is_correct'] ? 'checked' : ''; ?>>
                                                                Correct
                                                            </label>
                                                        <?php endif; ?>
                                                    </div>
                                                <?php endforeach; ?>
                                            <?php endif; ?>
                                            <div style="display:flex; gap:8px;">
                                                <button type="submit" class="button" style="width:max-content; padding:6px 10px; font-size:13px;">Save changes</button>
                                            </div>
                                        </form>
                                        <form method="post" action="<?php echo e($redirectList(['manage' => $manageId])); ?>" style="margin-top:6px;" onsubmit="return confirm('Delete this question?');">
                                            <?php echo csrf_field(); ?>
                                            <input type="hidden" name="action" value="delete_question">
                                            <input type="hidden" name="quiz_id" value="<?php echo (int)$manageId; ?>">
                                            <input type="hidden" name="question_id" value="<?php echo (int)$qq['question_id']; ?>">
                                            <button type="submit" class="button button-danger" style="padding:5px 10px; font-size:12px;">Delete Question</button>
                                        </form>
                                    </div>
                                    <?php $qIndex++; ?>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <p class="muted" style="margin:0;">No questions yet.</p>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        <?php endif; ?>
    </main>
<?php include __DIR__ . '/layout/footer.php'; ?>
