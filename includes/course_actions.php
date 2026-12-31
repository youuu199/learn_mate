<?php
if (!defined('LM_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

function send_json_response(array $payload): never
{
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload);
    exit;
}

function handle_course_post(PDO $pdo, string $basePath, int $classId, ?int $userId, string $userRole, ?int $teacherId, bool $isApproved): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        return;
    }

    $action = (string)($_POST['action'] ?? '');
    $csrf = (string)($_POST['csrf_token'] ?? '');
    $detailUrl = $basePath . '/user/course-detail.php?class_id=' . urlencode((string)$classId);
    $isAjax = isset($_POST['ajax']) && $_POST['ajax'] === '1';

    if (!verify_csrf($csrf)) {
        if ($isAjax) {
            send_json_response(['status' => 'error', 'reason' => 'csrf']);
        }
        set_flash('error', 'Security check failed. Please refresh and try again.');
        redirect_to($detailUrl);
    }

    if ($action === 'add_feedback') {
        if (!$userId) {
            redirect_to($basePath . '/?login=required');
        }
        $postClassId = (int)($_POST['class_id'] ?? 0);
        $rating = (float)($_POST['rating'] ?? 0);
        $comment = trim((string)($_POST['comment'] ?? ''));

        if ($postClassId !== $classId) {
            set_flash('error', 'Invalid class selection.');
        } elseif ($rating < 1 || $rating > 5) {
            set_flash('error', 'Please choose a rating from 1 to 5.');
        } elseif (mb_strlen($comment) < 5 || mb_strlen($comment) > 500) {
            set_flash('error', 'Feedback must be between 5 and 500 characters.');
        } else {
            try {
                $stmt = $pdo->prepare('INSERT INTO feedback (user_id, class_id, rating, comment) VALUES (?, ?, ?, ?)');
                $stmt->execute([$userId, $classId, $rating, $comment]);
                $_SESSION['feedback_flash'] = 'Thanks for your feedback! It will appear after approval.';
            } catch (PDOException $ex) {
                error_log('Feedback insert failed: ' . $ex->getMessage());
                set_flash('error', 'Unable to save feedback right now.');
            }
        }
        redirect_to($detailUrl . '#feedback');
    }

    if ($action === 'enroll') {
        if (!$userId) {
            redirect_to($basePath . '/?login=required');
        }
        if ($userRole !== 'student') {
            set_flash('error', 'Only student accounts can enroll in classes.');
            redirect_to($detailUrl);
        }
        $postClassId = (int)($_POST['class_id'] ?? 0);
        if ($postClassId !== $classId) {
            redirect_to($basePath . '/?forbidden=1');
        }

        // Check existing enrollment BEFORE saving any uploaded file.
        try {
            $stmt = $pdo->prepare('SELECT enrollment_id, transaction_status, transaction_screenshot FROM enrollments WHERE user_id = ? AND class_id = ? LIMIT 1');
            $stmt->execute([$userId, $classId]);
            $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException $ex) {
            error_log('Enrollment pre-check failed: ' . $ex->getMessage());
            set_flash('error', 'Could not submit enrollment right now.');
            redirect_to($detailUrl);
        }

        if ($existing && strtolower((string)$existing['transaction_status']) !== 'rejected') {
            set_flash('error', 'You already have an active or pending enrollment for this class.');
            redirect_to($detailUrl);
        }

        if (empty($_FILES['transaction_screenshot'])) {
            set_flash('error', 'Please attach your payment screenshot.');
            redirect_to($detailUrl);
        }

        $upload = handle_secure_upload(
            $_FILES['transaction_screenshot'],
            'transactions',
            ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'],
            3 * 1024 * 1024,
            'txn_' . $userId . '_' . $classId
        );
        if (!$upload['ok']) {
            set_flash('error', (string)($upload['error'] ?? 'Invalid image file (JPEG/PNG/WebP, max 3MB).'));
            redirect_to($detailUrl);
        }

        try {
            if ($existing) {
                $upd = $pdo->prepare(
                    "UPDATE enrollments SET transaction_screenshot = ?, transaction_status = 'pending', enrollment_date = CURRENT_TIMESTAMP WHERE enrollment_id = ?"
                );
                $upd->execute([$upload['path'], $existing['enrollment_id']]);
                delete_upload_file($existing['transaction_screenshot'] ?? null, 'transactions');
                set_flash('success', 'Enrollment re-submitted for approval.');
            } else {
                $ins = $pdo->prepare(
                    "INSERT INTO enrollments (user_id, class_id, transaction_screenshot, transaction_status) VALUES (?, ?, ?, 'pending')"
                );
                $ins->execute([$userId, $classId, $upload['path']]);
                set_flash('success', 'Enrollment request submitted. Please wait for approval.');
            }
        } catch (PDOException $ex) {
            delete_upload_file($upload['path'], 'transactions');
            error_log('Enrollment insert failed: ' . $ex->getMessage());
            set_flash('error', 'Could not save enrollment right now.');
        }
        redirect_to($detailUrl);
    }

    if ($action === 'toggle_lesson_progress') {
        if (!$userId || $userRole !== 'student' || !$isApproved) {
            send_json_response(['status' => 'error', 'reason' => 'auth']);
        }
        $lessonId = (int)($_POST['lesson_id'] ?? 0);
        $completed = (($_POST['completed'] ?? '0') === '1');
        if ($lessonId <= 0) {
            send_json_response(['status' => 'error', 'reason' => 'invalid']);
        }
        try {
            $check = $pdo->prepare('SELECT 1 FROM lessons WHERE lesson_id = ? AND class_id = ? LIMIT 1');
            $check->execute([$lessonId, $classId]);
            if (!$check->fetchColumn()) {
                send_json_response(['status' => 'error', 'reason' => 'forbidden']);
            }
            if (table_exists($pdo, 'lesson_progress')) {
                if ($completed) {
                    $pdo->prepare('INSERT IGNORE INTO lesson_progress (user_id, lesson_id) VALUES (?, ?)')->execute([$userId, $lessonId]);
                } else {
                    $pdo->prepare('DELETE FROM lesson_progress WHERE user_id = ? AND lesson_id = ?')->execute([$userId, $lessonId]);
                }
            }
            $tStmt = $pdo->prepare('SELECT COUNT(*) FROM lessons WHERE class_id = ?');
            $tStmt->execute([$classId]);
            $totalLessons = (int)$tStmt->fetchColumn();
            $doneLessons = 0;
            if (table_exists($pdo, 'lesson_progress')) {
                $dStmt = $pdo->prepare(
                    'SELECT COUNT(*) FROM lesson_progress lp JOIN lessons l ON l.lesson_id = lp.lesson_id WHERE lp.user_id = ? AND l.class_id = ?'
                );
                $dStmt->execute([$userId, $classId]);
                $doneLessons = (int)$dStmt->fetchColumn();
            }
            send_json_response(['status' => 'success', 'completed' => $completed, 'done' => $doneLessons, 'total' => $totalLessons]);
        } catch (PDOException $ex) {
            error_log('Lesson progress toggle failed: ' . $ex->getMessage());
            send_json_response(['status' => 'error', 'reason' => 'server']);
        }
    }

    if ($action === 'submit_assignment') {
        if (!$userId || $userRole !== 'student' || !$isApproved) {
            redirect_to($basePath . '/?forbidden=1');
        }
        $assignmentId = (int)($_POST['assignment_id'] ?? 0);
        $note = trim((string)($_POST['submission_note'] ?? ''));

        if ($assignmentId <= 0) {
            redirect_to($basePath . '/?forbidden=1');
        }
        if (mb_strlen($note) > 1000) {
            set_flash('error', 'Submission note must be 1000 characters or fewer.');
            redirect_to($detailUrl);
        }

        try {
            $stmt = $pdo->prepare('SELECT 1 FROM assignments WHERE assignment_id = ? AND class_id = ? LIMIT 1');
            $stmt->execute([$assignmentId, $classId]);
            if (!$stmt->fetchColumn()) {
                redirect_to($basePath . '/?forbidden=1');
            }
        } catch (PDOException $ex) {
            error_log('Assignment verification failed: ' . $ex->getMessage());
            set_flash('error', 'Could not verify assignment.');
            redirect_to($detailUrl);
        }

        if (empty($_FILES['submission_file'])) {
            set_flash('error', 'Please attach a file.');
            redirect_to($detailUrl);
        }

        $upload = handle_secure_upload(
            $_FILES['submission_file'],
            'assignments',
            [
                'application/pdf' => 'pdf',
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
                'image/webp' => 'webp',
            ],
            5 * 1024 * 1024,
            'assign_' . $userId . '_' . $assignmentId
        );
        if (!$upload['ok']) {
            set_flash('error', (string)($upload['error'] ?? 'Invalid file (PDF/JPEG/PNG/WebP, max 5MB).'));
            redirect_to($detailUrl);
        }

        $legacyLines = [];
        if ($note !== '') {
            $legacyLines[] = 'Note: ' . $note;
        }
        $legacyLines[] = 'File: ' . $upload['path'];
        $legacyFeedback = implode("\n", $legacyLines);

        $hasStructured = table_has_column($pdo, 'assignment_submissions', 'file_path')
            && table_has_column($pdo, 'assignment_submissions', 'student_note')
            && table_has_column($pdo, 'assignment_submissions', 'teacher_feedback');

        try {
            $selCols = 'submission_id, feedback' . ($hasStructured ? ', file_path' : '');
            $stmt = $pdo->prepare("SELECT {$selCols} FROM assignment_submissions WHERE assignment_id = ? AND user_id = ? LIMIT 1");
            $stmt->execute([$assignmentId, $userId]);
            $existing = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($existing) {
                $oldParts = get_submission_parts($existing);
                if ($hasStructured) {
                    $pdo->prepare(
                        'UPDATE assignment_submissions
                         SET submission_date = CURRENT_TIMESTAMP, grade = NULL,
                             file_path = ?, student_note = ?, teacher_feedback = NULL, feedback = ?
                         WHERE submission_id = ?'
                    )->execute([$upload['path'], $note === '' ? null : $note, $legacyFeedback, $existing['submission_id']]);
                } else {
                    $pdo->prepare(
                        'UPDATE assignment_submissions
                         SET submission_date = CURRENT_TIMESTAMP, grade = NULL, feedback = ?
                         WHERE submission_id = ?'
                    )->execute([$legacyFeedback, $existing['submission_id']]);
                }
                delete_upload_file($oldParts['file_path'], 'assignments');
                set_flash('success', 'Assignment resubmitted. Previous grade has been reset for re-review.');
            } else {
                if ($hasStructured) {
                    $pdo->prepare(
                        'INSERT INTO assignment_submissions (assignment_id, user_id, file_path, student_note, teacher_feedback, feedback)
                         VALUES (?, ?, ?, ?, NULL, ?)'
                    )->execute([$assignmentId, $userId, $upload['path'], $note === '' ? null : $note, $legacyFeedback]);
                } else {
                    $pdo->prepare(
                        'INSERT INTO assignment_submissions (assignment_id, user_id, feedback) VALUES (?, ?, ?)'
                    )->execute([$assignmentId, $userId, $legacyFeedback]);
                }
                set_flash('success', 'Assignment submission sent.');
            }
        } catch (PDOException $ex) {
            delete_upload_file($upload['path'], 'assignments');
            error_log('Assignment submission failed: ' . $ex->getMessage());
            set_flash('error', 'Could not submit assignment right now.');
        }
        redirect_to($detailUrl);
    }

    if ($action === 'contact_teacher') {
        if (!$userId || $userRole !== 'student' || !$isApproved || !$teacherId || $teacherId === $userId) {
            redirect_to($basePath . '/?forbidden=1');
        }
        $msgText = trim((string)($_POST['message_to_teacher'] ?? ''));
        if (mb_strlen($msgText) < 2 || mb_strlen($msgText) > 1000) {
            set_flash('error', 'Message must be between 2 and 1000 characters.');
            redirect_to($detailUrl);
        }

        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare(
                'SELECT conversation_id FROM conversations WHERE (user1_id = ? AND user2_id = ?) OR (user1_id = ? AND user2_id = ?) LIMIT 1'
            );
            $stmt->execute([$userId, $teacherId, $teacherId, $userId]);
            $convId = $stmt->fetchColumn();
            if (!$convId) {
                $pdo->prepare('INSERT INTO conversations (user1_id, user2_id) VALUES (?, ?)')->execute([$userId, $teacherId]);
                $convId = (int)$pdo->lastInsertId();
            }

            $pdo->prepare('INSERT INTO messages (conversation_id, sender_id, message_text) VALUES (?, ?, ?)')->execute([$convId, $userId, $msgText]);
            $msgId = (int)$pdo->lastInsertId();

            $recStmt = $pdo->prepare('INSERT INTO message_recipients (message_id, user_id, read_status, read_at) VALUES (?, ?, ?, ?)');
            $recStmt->execute([$msgId, $teacherId, 0, null]);
            $recStmt->execute([$msgId, $userId, 1, date('Y-m-d H:i:s')]);
            $pdo->commit();
            set_flash('success', 'Message sent to instructor.');
        } catch (PDOException $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Contact teacher failed: ' . $ex->getMessage());
            set_flash('error', 'Could not send message right now.');
        }
        redirect_to($detailUrl);
    }

    if ($action === 'submit_quiz') {
        if (!$userId || $userRole !== 'student' || !$isApproved) {
            if ($isAjax) {
                send_json_response(['status' => 'error', 'reason' => 'auth']);
            }
            redirect_to($basePath . '/?forbidden=1');
        }
        $quizId = (int)($_POST['quiz_id'] ?? 0);
        if ($quizId <= 0) {
            if ($isAjax) {
                send_json_response(['status' => 'error', 'reason' => 'forbidden']);
            }
            redirect_to($basePath . '/?forbidden=1');
        }

        try {
            $stmt = $pdo->prepare('SELECT 1 FROM quizzes WHERE quiz_id = ? AND class_id = ? LIMIT 1');
            $stmt->execute([$quizId, $classId]);
            if (!$stmt->fetchColumn()) {
                if ($isAjax) {
                    send_json_response(['status' => 'error', 'reason' => 'forbidden']);
                }
                redirect_to($basePath . '/?forbidden=1');
            }

            $qStmt = $pdo->prepare('SELECT question_id, question_type FROM quiz_questions WHERE quiz_id = ?');
            $qStmt->execute([$quizId]);
            $questions = $qStmt->fetchAll(PDO::FETCH_ASSOC);

            $correctMap = [];
            if ($questions) {
                $qIds = array_column($questions, 'question_id');
                $ph = implode(',', array_fill(0, count($qIds), '?'));
                $aStmt = $pdo->prepare("SELECT answer_id, question_id, is_correct FROM quiz_answers WHERE question_id IN ({$ph})");
                $aStmt->execute($qIds);
                foreach ($aStmt->fetchAll(PDO::FETCH_ASSOC) as $ans) {
                    if ((int)$ans['is_correct'] === 1) {
                        $correctMap[(int)$ans['question_id']][] = (int)$ans['answer_id'];
                    }
                }
            }

            $correct = 0;
            $autoTotal = 0;
            $shortAnswers = [];
            $submittedShort = is_array($_POST['question_text'] ?? null) ? $_POST['question_text'] : [];

            foreach ($questions as $q) {
                $qId = (int)$q['question_id'];
                if ($q['question_type'] === 'short_answer') {
                    $shortAnswers[(string)$qId] = trim((string)($submittedShort[$qId] ?? ''));
                    continue;
                }
                $autoTotal++;
                $selected = isset($_POST['question'][$qId]) ? (int)$_POST['question'][$qId] : 0;
                if ($selected > 0 && in_array($selected, $correctMap[$qId] ?? [], true)) {
                    $correct++;
                }
            }

            $score = $autoTotal > 0 ? round(($correct / $autoTotal) * 100, 2) : null;
            $shortJson = $shortAnswers ? json_encode($shortAnswers, JSON_UNESCAPED_UNICODE) : null;
            $hasShortCol = table_has_column($pdo, 'quiz_submissions', 'short_answers');

            $exStmt = $pdo->prepare('SELECT submission_id FROM quiz_submissions WHERE quiz_id = ? AND user_id = ? LIMIT 1');
            $exStmt->execute([$quizId, $userId]);
            $existingId = $exStmt->fetchColumn();
            if ($existingId) {
                if ($hasShortCol) {
                    $pdo->prepare('UPDATE quiz_submissions SET submission_date = CURRENT_TIMESTAMP, score = ?, short_answers = ? WHERE submission_id = ?')
                        ->execute([$score, $shortJson, $existingId]);
                } else {
                    $pdo->prepare('UPDATE quiz_submissions SET submission_date = CURRENT_TIMESTAMP, score = ? WHERE submission_id = ?')
                        ->execute([$score, $existingId]);
                }
            } else {
                if ($hasShortCol) {
                    $pdo->prepare('INSERT INTO quiz_submissions (quiz_id, user_id, score, short_answers) VALUES (?, ?, ?, ?)')
                        ->execute([$quizId, $userId, $score, $shortJson]);
                } else {
                    $pdo->prepare('INSERT INTO quiz_submissions (quiz_id, user_id, score) VALUES (?, ?, ?)')
                        ->execute([$quizId, $userId, $score]);
                }
            }

            $shortCount = count($shortAnswers);
            if ($isAjax) {
                send_json_response([
                    'status' => 'success',
                    'correct' => $correct,
                    'total' => $autoTotal,
                    'short_count' => $shortCount,
                ]);
            }
            set_flash('success', "Quiz submitted. Correct: {$correct} / {$autoTotal}" . ($shortCount > 0 ? " ({$shortCount} short answer recorded)." : '.'));
            redirect_to($detailUrl);
        } catch (PDOException $ex) {
            error_log('Quiz submission failed: ' . $ex->getMessage());
            if ($isAjax) {
                send_json_response(['status' => 'error', 'reason' => 'server']);
            }
            set_flash('error', 'Could not submit quiz right now.');
            redirect_to($detailUrl);
        }
    }
}
