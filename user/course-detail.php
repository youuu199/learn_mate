<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/course_actions.php';

$classId = isset($_GET['class_id']) ? (int)$_GET['class_id'] : 0;
if ($classId <= 0) {
    redirect_to($basePath . '/user/courses.php');
}

$userId = isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null;
$userRole = strtolower((string)($_SESSION['user']['role'] ?? ''));

// Fetch class detail and teacher
$course = null;
$teacherId = null;
try {
    $stmt = $pdo->prepare(
        'SELECT c.class_id, c.class_name, c.year, c.class_img, c.class_price, c.description,
                c.main_teacher_id, u.full_name AS teacher_name
         FROM classes c
         LEFT JOIN users u ON c.main_teacher_id = u.user_id
         WHERE c.class_id = ?
         LIMIT 1'
    );
    $stmt->execute([$classId]);
    $course = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    $teacherId = $course ? (int)($course['main_teacher_id'] ?? 0) : null;
} catch (PDOException $ex) {
    error_log('Course detail fetch failed: ' . $ex->getMessage());
}

if (!$course) {
    redirect_to($basePath . '/user/courses.php');
}

// Check enrollment status
$enrolled = false;
$enrollmentStatus = '';
$isApproved = false;
$isRejected = false;
if ($userId) {
    try {
        $stmt = $pdo->prepare('SELECT transaction_status FROM enrollments WHERE user_id = ? AND class_id = ? LIMIT 1');
        $stmt->execute([$userId, $classId]);
        $rawStatus = $stmt->fetchColumn();
        if ($rawStatus !== false) {
            $enrollmentStatus = strtolower(trim((string)$rawStatus));
            $enrolled = true;
            $isApproved = ($enrollmentStatus === 'approved');
            $isRejected = ($enrollmentStatus === 'rejected');
        }
    } catch (PDOException $ex) {
        error_log('Enrollment check failed: ' . $ex->getMessage());
    }
}

// Handle POST actions via extracted controller
handle_course_post($pdo, $basePath, $classId, $userId, $userRole, $teacherId, $isApproved);

$heroImg = safe_url($course['class_img'] ?? null, $basePath, true)
    ?? 'https://images.unsplash.com/photo-1498050108023-c5249f4df085?auto=format&fit=crop&w=1200&q=80';

// Public feedback for this class
$classFeedback = [];
try {
    $stmt = $pdo->prepare(
        "SELECT f.comment, f.rating, f.created_at, u.full_name
         FROM feedback f
         JOIN users u ON u.user_id = f.user_id
         WHERE f.class_id = ? AND f.status = 'approved'
         ORDER BY f.feedback_id DESC
         LIMIT 6"
    );
    $stmt->execute([$classId]);
    $classFeedback = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $ex) {
    error_log('Feedback fetch failed: ' . $ex->getMessage());
}

// Count total lessons publicly (preview only; full content requires approved enrollment)
$lessonTotal = 0;
try {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM lessons WHERE class_id = ?');
    $stmt->execute([$classId]);
    $lessonTotal = (int)$stmt->fetchColumn();
} catch (PDOException $ex) {
    error_log('Lesson count failed: ' . $ex->getMessage());
}

// Private course data (loaded ONLY for approved students)
$lessons = [];
$lessonPage = 1;
$lessonPages = 1;
$lessonsPerPage = 6;
$lessonOffset = 0;
$completedLessonIds = [];
$allLessonsComplete = false;
$assignments = [];
$quizzes = [];
$quizQuestions = [];
$quizAnswers = [];
$materials = [];
$announcements = [];
$userSubmissions = [];
$certificateEligible = false;
$conversationMessages = [];
$hasProgressTable = table_exists($pdo, 'lesson_progress');

if ($isApproved && $userId) {
    try {
        $lessonPages = max(1, (int)ceil($lessonTotal / $lessonsPerPage));
        $lessonPage = clamp_page((int)($_GET['lesson_page'] ?? 1), $lessonPages);
        $lessonOffset = ($lessonPage - 1) * $lessonsPerPage;

        $stmt = $pdo->prepare(
            'SELECT lesson_id, lesson_title, lesson_description, lesson_date, youtube_link, pdf_url
             FROM lessons
             WHERE class_id = ?
             ORDER BY lesson_id ASC
             LIMIT :limit OFFSET :offset'
        );
        $stmt->bindValue(1, $classId, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $lessonsPerPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $lessonOffset, PDO::PARAM_INT);
        $stmt->execute();
        $lessons = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if ($hasProgressTable) {
            $pStmt = $pdo->prepare(
                'SELECT lp.lesson_id FROM lesson_progress lp JOIN lessons l ON l.lesson_id = lp.lesson_id WHERE lp.user_id = ? AND l.class_id = ?'
            );
            $pStmt->execute([$userId, $classId]);
            $completedLessonIds = array_map('intval', $pStmt->fetchAll(PDO::FETCH_COLUMN));
            $allLessonsComplete = ($lessonTotal === 0 || count($completedLessonIds) >= $lessonTotal);
        } else {
            $allLessonsComplete = true;
        }

        $stmt = $pdo->prepare('SELECT assignment_id, title, description, due_date FROM assignments WHERE class_id = ? ORDER BY assignment_id ASC');
        $stmt->execute([$classId]);
        $assignments = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $stmt = $pdo->prepare('SELECT quiz_id, title, description, due_date FROM quizzes WHERE class_id = ? ORDER BY quiz_id ASC');
        $stmt->execute([$classId]);
        $quizzes = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (!empty($quizzes)) {
            $quizIds = array_column($quizzes, 'quiz_id');
            $ph = implode(',', array_fill(0, count($quizIds), '?'));
            $qStmt = $pdo->prepare("SELECT question_id, quiz_id, question_text, question_type FROM quiz_questions WHERE quiz_id IN ({$ph}) ORDER BY question_id ASC");
            $qStmt->execute($quizIds);
            $qIds = [];
            foreach ($qStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $quizQuestions[$row['quiz_id']][] = $row;
                $qIds[] = (int)$row['question_id'];
            }
            if (!empty($qIds)) {
                $phQ = implode(',', array_fill(0, count($qIds), '?'));
                $aStmt = $pdo->prepare("SELECT answer_id, question_id, answer_text FROM quiz_answers WHERE question_id IN ({$phQ}) ORDER BY answer_id ASC");
                $aStmt->execute($qIds);
                foreach ($aStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $quizAnswers[$row['question_id']][] = $row;
                }
            }
        }

        $stmt = $pdo->prepare('SELECT material_id, title, material_type, file_url, upload_date FROM learning_materials WHERE class_id = ? ORDER BY material_id DESC');
        $stmt->execute([$classId]);
        $materials = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $stmt = $pdo->prepare(
            'SELECT a.announcement_id, a.announcement_text, a.post_date, u.full_name AS posted_by_name
             FROM announcements a
             LEFT JOIN users u ON a.posted_by = u.user_id
             WHERE a.class_id = ?
             ORDER BY a.announcement_id DESC
             LIMIT 10'
        );
        $stmt->execute([$classId]);
        $announcements = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (!empty($assignments)) {
            $ids = array_column($assignments, 'assignment_id');
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $extraCols = table_has_column($pdo, 'assignment_submissions', 'file_path')
                ? ', file_path, student_note, teacher_feedback'
                : '';
            $sStmt = $pdo->prepare(
                "SELECT assignment_id, submission_date, feedback, grade{$extraCols}
                 FROM assignment_submissions
                 WHERE user_id = ? AND assignment_id IN ({$ph})"
            );
            $sStmt->execute(array_merge([$userId], $ids));
            foreach ($sStmt->fetchAll(PDO::FETCH_ASSOC) as $sub) {
                $userSubmissions[(int)$sub['assignment_id']] = $sub;
            }
        }

        $certificateEligible = is_certificate_eligible($pdo, $userId, $classId);
        if ($certificateEligible) {
            $pdo->prepare('INSERT IGNORE INTO certificates (user_id, class_id, certificate_url) VALUES (?, ?, ?)')
                ->execute([$userId, $classId, 'user/certificate.php?class_id=' . $classId]);
        }

        if ($teacherId) {
            $cStmt = $pdo->prepare(
                'SELECT conversation_id FROM conversations WHERE (user1_id = ? AND user2_id = ?) OR (user1_id = ? AND user2_id = ?) LIMIT 1'
            );
            $cStmt->execute([$userId, $teacherId, $teacherId, $userId]);
            $convId = $cStmt->fetchColumn();
            if ($convId) {
                $mStmt = $pdo->prepare(
                    'SELECT m.message_id, m.sender_id, u.full_name AS sender_name, m.message_text, m.sent_at
                     FROM messages m
                     LEFT JOIN users u ON m.sender_id = u.user_id
                     WHERE m.conversation_id = ?
                     ORDER BY m.sent_at ASC, m.message_id ASC
                     LIMIT 50'
                );
                $mStmt->execute([$convId]);
                $conversationMessages = $mStmt->fetchAll(PDO::FETCH_ASSOC);
            }
        }
    } catch (PDOException $ex) {
        error_log('Approved course data load failed: ' . $ex->getMessage());
    }
}

include __DIR__ . '/header.php';
?>

<!-- Enroll Modal -->
<div id="enroll-modal" class="fixed inset-0 bg-black bg-opacity-50 hidden justify-center items-center z-50">
    <div class="bg-white rounded-2xl w-96 p-6 relative">
        <button type="button" onclick="toggleModal('enroll-modal')" class="absolute top-4 right-4 text-gray-500 hover:text-gray-800 text-xl" aria-label="Close">&times;</button>
        <h2 class="text-2xl font-bold mb-4 text-indigo-600"><?php echo $isRejected ? 'Re-submit Enrollment' : 'Submit Enrollment'; ?></h2>
        <p class="text-sm text-gray-600 mb-3">Upload your payment proof to request enrollment.</p>
        <form class="space-y-3" method="post" enctype="multipart/form-data" action="<?php echo e($basePath . '/user/course-detail.php?class_id=' . urlencode((string)$classId)); ?>">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="class_id" value="<?php echo (int)$classId; ?>">
            <input type="hidden" name="action" value="enroll">
            <label class="block text-sm text-gray-600">Payment proof (JPEG/PNG/WebP, max 3MB)</label>
            <input type="file" name="transaction_screenshot" accept="image/jpeg,image/png,image/webp" required class="block w-full text-sm text-gray-700 border rounded px-3 py-2">
            <button type="submit" class="w-full bg-indigo-600 text-white py-2 rounded-xl hover:bg-indigo-700 transition">Submit</button>
        </form>
    </div>
</div>

<section class="bg-indigo-50 py-12 px-6">
    <div class="max-w-6xl mx-auto grid md:grid-cols-2 gap-8 items-center">
        <div>
            <p class="text-sm uppercase tracking-wide text-indigo-500 mb-2">Class #<?php echo e($course['class_id']); ?></p>
            <h1 class="text-3xl md:text-4xl font-bold text-gray-800 mb-3"><?php echo e($course['class_name']); ?></h1>
            <p class="text-gray-600 mb-2">Year <?php echo e($course['year']); ?> &bull; <?php echo e($lessonTotal); ?> lessons</p>
            <p class="text-gray-700 mb-2">Instructor: <?php echo e($course['teacher_name'] ?: 'Instructor TBD'); ?></p>
            <p class="text-gray-800 font-semibold mb-6">Price: <?php echo e(number_format((int)($course['class_price'] ?? 0))); ?> MMK</p>

            <?php if ($enrolled): ?>
                <p class="inline-block mb-4 px-3 py-1 rounded-full text-sm <?php echo $isApproved ? 'bg-green-100 text-green-700' : ($isRejected ? 'bg-red-100 text-red-700' : 'bg-yellow-100 text-yellow-800'); ?>">
                    Enrollment status: <?php echo e(ucfirst($enrollmentStatus ?: 'pending')); ?>
                </p>
            <?php endif; ?>

            <div class="flex flex-wrap gap-3">
                <?php if ($enrolled && !$isRejected): ?>
                    <span class="bg-green-600 text-white px-6 py-2 rounded-xl">Already Enrolled</span>
                <?php elseif ($userId && $userRole === 'student'): ?>
                    <button type="button" id="open-enroll-modal" class="bg-indigo-600 text-white px-6 py-2 rounded-xl hover:bg-indigo-700 transition">
                        <?php echo $isRejected ? 'Re-submit Enrollment' : 'Enroll Now'; ?>
                    </button>
                <?php elseif (!$userId): ?>
                    <button type="button" id="enroll-btn" class="bg-indigo-600 text-white px-6 py-2 rounded-xl hover:bg-indigo-700 transition">Enroll Now</button>
                <?php endif; ?>
            </div>
        </div>
        <div class="rounded-2xl overflow-hidden shadow">
            <img src="<?php echo e($heroImg); ?>" alt="<?php echo e($course['class_name']); ?>" class="w-full h-72 object-cover">
        </div>
    </div>
</section>

<section class="max-w-6xl mx-auto py-12 px-6">
    <h2 class="text-2xl font-semibold text-gray-800 mb-4">About this class</h2>
    <p class="text-gray-600 mb-6">
        <?php
            $desc = trim((string)($course['description'] ?? ''));
            if ($desc !== '') {
                echo e($desc);
            } else {
                echo 'Dive into ' . e($course['class_name']) . ' with guidance from ' . e($course['teacher_name'] ?: 'your instructor') . '.';
            }
        ?>
    </p>
    <div class="grid md:grid-cols-2 gap-6">
        <div class="bg-white shadow rounded-xl p-5">
            <h3 class="text-lg font-semibold text-gray-800 mb-3">Details</h3>
            <ul class="text-gray-600 space-y-2 text-sm">
                <li>Year: <?php echo e($course['year']); ?></li>
                <li>Instructor: <?php echo e($course['teacher_name'] ?: 'Instructor TBD'); ?></li>
                <li>Lessons: <?php echo e($lessonTotal); ?></li>
                <li>Price: <?php echo e(number_format((int)($course['class_price'] ?? 0))); ?> MMK</li>
            </ul>
        </div>
        <div class="bg-white shadow rounded-xl p-5">
            <h3 class="text-lg font-semibold text-gray-800 mb-3">What you'll get</h3>
            <ul class="text-gray-600 space-y-2 text-sm list-disc list-inside">
                <li>Structured lessons and downloadable materials</li>
                <li>Server-saved lesson progress tracking</li>
                <li>Assignments, quizzes, and verified certificate</li>
            </ul>
        </div>
    </div>
</section>

<section class="max-w-6xl mx-auto py-10 px-6">
    <h2 class="text-2xl font-semibold text-gray-800 mb-4">Announcements</h2>
    <?php if (!$isApproved): ?>
        <p class="text-gray-500 text-sm">Announcements are available once your enrollment is approved.</p>
    <?php elseif (empty($announcements)): ?>
        <p class="text-gray-500 text-sm">No announcements yet.</p>
    <?php else: ?>
        <div class="space-y-3">
            <?php foreach ($announcements as $note): ?>
                <div class="bg-white shadow rounded-lg p-4">
                    <div class="flex items-center justify-between text-xs text-gray-500 mb-1">
                        <span><?php echo e($note['post_date']); ?></span>
                        <span><?php echo e($note['posted_by_name'] ?: 'Instructor'); ?></span>
                    </div>
                    <p class="text-gray-800 text-sm"><?php echo nl2br(e($note['announcement_text'])); ?></p>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>

<section id="feedback" class="max-w-6xl mx-auto py-10 px-6">
    <h2 class="text-2xl font-semibold text-gray-800 mb-4">Class Feedback</h2>

    <?php if (!empty($_SESSION['feedback_flash'])): ?>
        <div class="mb-4 rounded-xl bg-green-100 text-green-800 px-4 py-3 text-sm">
            <?php echo e($_SESSION['feedback_flash']); ?>
        </div>
        <?php unset($_SESSION['feedback_flash']); ?>
    <?php endif; ?>

    <div class="grid md:grid-cols-2 gap-6">
        <div class="bg-white shadow rounded-xl p-5">
            <h3 class="text-lg font-semibold text-gray-800 mb-3">Leave feedback</h3>
            <?php if ($userId): ?>
                <form method="post" class="space-y-4">
                    <input type="hidden" name="action" value="add_feedback">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="class_id" value="<?php echo (int)$classId; ?>">
                    <div>
                        <label for="rating" class="block text-sm font-medium text-gray-700 mb-1">Rating</label>
                        <select id="rating" name="rating" required class="w-full px-4 py-2 border rounded-lg focus:outline-none focus:ring-2 focus:ring-indigo-500">
                            <option value="">Select rating</option>
                            <option value="5">5 - Excellent</option>
                            <option value="4">4 - Very Good</option>
                            <option value="3">3 - Good</option>
                            <option value="2">2 - Fair</option>
                            <option value="1">1 - Poor</option>
                        </select>
                    </div>
                    <div>
                        <label for="comment" class="block text-sm font-medium text-gray-700 mb-1">Comment</label>
                        <textarea id="comment" name="comment" rows="4" required maxlength="500" class="w-full px-4 py-2 border rounded-lg focus:outline-none focus:ring-2 focus:ring-indigo-500" placeholder="Share your thoughts..."></textarea>
                    </div>
                    <button type="submit" class="bg-indigo-600 text-white px-5 py-2 rounded-xl font-semibold hover:bg-indigo-700 transition">Submit Feedback</button>
                    <p class="text-xs text-gray-500 mt-2">Your feedback will appear after approval.</p>
                </form>
            <?php else: ?>
                <p class="text-gray-600 mb-4">Please log in to submit feedback.</p>
                <button type="button" onclick="toggleModal('login-modal')" class="bg-indigo-600 text-white px-5 py-2 rounded-xl font-semibold hover:bg-indigo-700 transition">Login</button>
            <?php endif; ?>
        </div>

        <div class="bg-white shadow rounded-xl p-5">
            <h3 class="text-lg font-semibold text-gray-800 mb-3">Recent feedback</h3>
            <?php if (!empty($classFeedback)): ?>
                <div class="space-y-4">
                    <?php foreach ($classFeedback as $fb): ?>
                        <div class="border border-gray-100 rounded-lg p-4">
                            <div class="flex items-center justify-between mb-1">
                                <span class="text-sm font-medium text-gray-800"><?php echo e($fb['full_name']); ?></span>
                                <span class="text-sm text-amber-600">Rating: <?php echo (int)round((float)$fb['rating']); ?>/5</span>
                            </div>
                            <p class="text-gray-600 text-sm"><?php echo e($fb['comment']); ?></p>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <p class="text-gray-500 text-sm">No feedback yet.</p>
            <?php endif; ?>
        </div>
    </div>
</section>

<section class="max-w-6xl mx-auto py-10 px-6">
    <div class="flex items-center justify-between mb-4 flex-wrap gap-2">
        <h2 class="text-2xl font-semibold text-gray-800">Lessons</h2>
        <?php if ($isApproved && $hasProgressTable && $lessonTotal > 0): ?>
            <span id="lesson-progress-badge" class="text-sm px-3 py-1 rounded-full bg-indigo-100 text-indigo-700">
                Completed: <?php echo count($completedLessonIds); ?> / <?php echo $lessonTotal; ?>
            </span>
        <?php endif; ?>
    </div>
    <?php if (!$isApproved): ?>
        <p class="text-gray-500 text-sm"><?php echo $enrolled && !$isRejected ? 'Your enrollment is pending approval. Lessons will unlock once approved.' : 'Enroll to unlock all ' . e($lessonTotal) . ' lessons.'; ?></p>
    <?php elseif (!empty($lessons)): ?>
        <div class="grid md:grid-cols-2 gap-4">
            <?php foreach ($lessons as $idx => $lesson):
                $lid = (int)$lesson['lesson_id'];
                $isDone = in_array($lid, $completedLessonIds, true);
                $ytUrl = safe_url($lesson['youtube_link'] ?? null, $basePath, false);
                $pdfUrl = safe_url($lesson['pdf_url'] ?? null, $basePath, true);
            ?>
                <div class="bg-white shadow rounded-xl p-4 flex flex-col gap-3">
                    <div>
                        <p class="text-xs text-gray-400 mb-1"><?php echo e($lesson['lesson_date']); ?></p>
                        <h3 class="text-lg font-semibold text-gray-800">Lesson <?php echo ($lessonOffset + $idx + 1); ?>: <?php echo e($lesson['lesson_title']); ?></h3>
                        <p class="text-gray-600 text-sm mt-2"><?php echo e($lesson['lesson_description'] ?? ''); ?></p>
                    </div>
                    <?php if ($ytUrl !== null || $pdfUrl !== null): ?>
                        <div class="flex gap-3 text-sm">
                            <?php if ($ytUrl !== null): ?>
                                <a class="text-indigo-600 hover:underline" href="<?php echo e($ytUrl); ?>" target="_blank" rel="noopener">Watch</a>
                            <?php endif; ?>
                            <?php if ($pdfUrl !== null): ?>
                                <a class="text-indigo-600 hover:underline" href="<?php echo e($pdfUrl); ?>" target="_blank" rel="noopener">Download PDF</a>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                    <button type="button"
                            class="mark-complete px-3 py-2 rounded border text-sm self-start <?php echo $isDone ? 'bg-green-100 text-green-700 border-green-200' : ''; ?>"
                            data-lesson-id="<?php echo $lid; ?>"
                            data-done="<?php echo $isDone ? '1' : '0'; ?>">
                        <?php echo $isDone ? 'Done' : 'Mark as done'; ?>
                    </button>
                </div>
            <?php endforeach; ?>
        </div>
        <?php
            echo render_pagination($lessonPage, $lessonPages, static function (int $p) use ($basePath, $classId): string {
                return $basePath . '/user/course-detail.php?class_id=' . urlencode((string)$classId) . '&lesson_page=' . $p;
            }, 'tailwind');
        ?>
    <?php else: ?>
        <p class="text-gray-500 text-sm">No lessons published yet.</p>
    <?php endif; ?>
</section>

<section class="max-w-6xl mx-auto py-10 px-6">
    <h2 class="text-2xl font-semibold text-gray-800 mb-4">Quizzes</h2>
    <?php if (!$isApproved): ?>
        <p class="text-gray-500 text-sm">Quizzes unlock once your enrollment is approved.</p>
    <?php elseif (!empty($quizzes)): ?>
        <div class="space-y-4">
            <?php foreach ($quizzes as $quiz):
                $questions = $quizQuestions[$quiz['quiz_id']] ?? [];
            ?>
                <div class="bg-white shadow rounded-xl p-4 flex flex-col gap-4">
                    <div>
                        <p class="text-xs text-gray-400 mb-1"><?php echo e($quiz['due_date'] ?? ''); ?></p>
                        <h3 class="text-lg font-semibold text-gray-800"><?php echo e($quiz['title']); ?></h3>
                        <p class="text-gray-600 text-sm mt-2"><?php echo e($quiz['description'] ?? ''); ?></p>
                    </div>
                    <?php if (!empty($questions)): ?>
                        <button type="button" class="text-indigo-600 text-sm font-medium underline self-start quiz-toggle" data-quiz-toggle="<?php echo (int)$quiz['quiz_id']; ?>">Answer quiz</button>
                        <form method="post" action="<?php echo e($basePath . '/user/course-detail.php?class_id=' . urlencode((string)$classId)); ?>" class="space-y-3 hidden" data-quiz-form="<?php echo (int)$quiz['quiz_id']; ?>">
                            <?php echo csrf_field(); ?>
                            <input type="hidden" name="action" value="submit_quiz">
                            <input type="hidden" name="quiz_id" value="<?php echo (int)$quiz['quiz_id']; ?>">
                            <input type="hidden" name="ajax" value="1">
                            <?php foreach ($questions as $idx => $q):
                                $answers = $quizAnswers[$q['question_id']] ?? [];
                            ?>
                                <div class="border border-gray-200 rounded-lg p-3">
                                    <p class="text-sm font-semibold text-gray-800 mb-2">Q<?php echo $idx + 1; ?>. <?php echo e($q['question_text']); ?></p>
                                    <?php if ($q['question_type'] === 'multiple_choice' || $q['question_type'] === 'true_false'): ?>
                                        <div class="space-y-2">
                                            <?php foreach ($answers as $ans): ?>
                                                <label class="flex items-center gap-2 text-sm text-gray-700">
                                                    <input type="radio" name="question[<?php echo (int)$q['question_id']; ?>]" value="<?php echo (int)$ans['answer_id']; ?>" class="text-indigo-600">
                                                    <span><?php echo e($ans['answer_text']); ?></span>
                                                </label>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php else: ?>
                                        <textarea name="question_text[<?php echo (int)$q['question_id']; ?>]" rows="2" class="w-full border rounded px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" placeholder="Your short answer"></textarea>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                            <div class="text-sm text-gray-600" data-quiz-result="<?php echo (int)$quiz['quiz_id']; ?>"></div>
                            <button type="submit" class="bg-indigo-600 text-white px-4 py-2 rounded-lg text-sm hover:bg-indigo-700 transition">Submit quiz</button>
                        </form>
                    <?php else: ?>
                        <p class="text-sm text-gray-500">No questions available for this quiz.</p>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    <?php else: ?>
        <p class="text-gray-500 text-sm">No quizzes available yet.</p>
    <?php endif; ?>
</section>

<section class="max-w-6xl mx-auto py-10 px-6">
    <h2 class="text-2xl font-semibold text-gray-800 mb-4">Learning Materials</h2>
    <?php if (!$isApproved): ?>
        <p class="text-gray-500 text-sm">Materials unlock once your enrollment is approved.</p>
    <?php elseif (!empty($materials)): ?>
        <div class="grid md:grid-cols-2 gap-4">
            <?php foreach ($materials as $mat):
                $matHref = safe_url($mat['file_url'] ?? null, $basePath, true);
            ?>
                <div class="bg-white shadow rounded-xl p-4 flex items-center justify-between gap-3">
                    <div>
                        <p class="text-xs text-gray-400 mb-1"><?php echo e($mat['upload_date']); ?></p>
                        <h3 class="text-lg font-semibold text-gray-800"><?php echo e($mat['title']); ?></h3>
                        <p class="text-gray-500 text-sm capitalize"><?php echo e($mat['material_type']); ?></p>
                    </div>
                    <?php if ($matHref !== null): ?>
                        <a class="text-indigo-600 hover:underline font-medium shrink-0" href="<?php echo e($matHref); ?>" target="_blank" rel="noopener">Open</a>
                    <?php else: ?>
                        <span class="text-xs text-gray-400">Unavailable</span>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    <?php else: ?>
        <p class="text-gray-500 text-sm">No materials available yet.</p>
    <?php endif; ?>
</section>

<section class="max-w-6xl mx-auto py-10 px-6">
    <h2 class="text-2xl font-semibold text-gray-800 mb-4">Assignments</h2>
    <?php if (!$isApproved): ?>
        <p class="text-gray-500 text-sm">Assignments unlock once your enrollment is approved.</p>
    <?php elseif (!empty($assignments)): ?>
        <p id="assignment-lock" class="text-sm text-yellow-700 bg-yellow-50 border border-yellow-200 rounded px-3 py-2 mb-4 <?php echo $allLessonsComplete ? 'hidden' : ''; ?>">
            Complete all <?php echo $lessonTotal; ?> lessons before submitting assignments.
        </p>
        <div class="space-y-5">
            <?php foreach ($assignments as $assignment):
                $submission = $userSubmissions[(int)$assignment['assignment_id']] ?? null;
                $parts = $submission ? get_submission_parts($submission) : null;
                $subFileUrl = ($parts && $parts['file_path'] !== null) ? safe_url($parts['file_path'], $basePath, true) : null;
            ?>
                <div class="bg-white shadow rounded-xl p-5">
                    <div class="flex items-center justify-between gap-2">
                        <div>
                            <h3 class="text-lg font-semibold text-gray-800"><?php echo e($assignment['title']); ?></h3>
                            <p class="text-gray-500 text-sm">Due: <?php echo e($assignment['due_date'] ?? '—'); ?></p>
                        </div>
                        <?php if ($submission): ?>
                            <span class="text-sm px-3 py-1 rounded bg-green-100 text-green-700">Submitted</span>
                        <?php endif; ?>
                    </div>
                    <p class="text-gray-600 text-sm mt-2 mb-4"><?php echo e($assignment['description'] ?? ''); ?></p>
                    <form method="post" enctype="multipart/form-data" class="space-y-3" data-assignment-form action="<?php echo e($basePath . '/user/course-detail.php?class_id=' . urlencode((string)$classId)); ?>">
                        <?php echo csrf_field(); ?>
                        <input type="hidden" name="class_id" value="<?php echo (int)$classId; ?>">
                        <input type="hidden" name="assignment_id" value="<?php echo (int)$assignment['assignment_id']; ?>">
                        <input type="hidden" name="action" value="submit_assignment">
                        <div>
                            <label class="block text-sm text-gray-700 mb-1">Submission note (optional)</label>
                            <textarea name="submission_note" rows="2" maxlength="1000" <?php echo $allLessonsComplete ? '' : 'disabled'; ?> class="w-full border rounded px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" placeholder="Add a short note..."></textarea>
                        </div>
                        <div>
                            <label class="block text-sm text-gray-700 mb-1">Attach file (PDF/JPEG/PNG/WebP, max 5MB)</label>
                            <input type="file" name="submission_file" accept=".pdf,image/jpeg,image/png,image/webp" <?php echo $allLessonsComplete ? '' : 'disabled'; ?> class="w-full text-sm assignment-file" required>
                        </div>
                        <button type="submit" <?php echo $allLessonsComplete ? '' : 'disabled'; ?> class="bg-indigo-600 text-white px-4 py-2 rounded-lg text-sm hover:bg-indigo-700 transition assignment-submit <?php echo $allLessonsComplete ? '' : 'opacity-60 cursor-not-allowed'; ?>">
                            <?php echo $submission ? 'Resubmit (resets grade)' : 'Send submission'; ?>
                        </button>
                    </form>

                    <?php if ($submission): ?>
                        <div class="mt-3 text-xs text-gray-500 flex flex-wrap gap-3 items-center">
                            <span>Last submitted: <?php echo e($submission['submission_date']); ?></span>
                            <?php if ($subFileUrl !== null): ?>
                                <a class="text-indigo-600 underline" href="<?php echo e($subFileUrl); ?>" target="_blank" rel="noopener">View uploaded file</a>
                            <?php endif; ?>
                            <button type="button" class="text-indigo-600 underline" data-feedback-toggle="fb-<?php echo (int)$assignment['assignment_id']; ?>">View grade &amp; feedback</button>
                        </div>
                        <div id="fb-<?php echo (int)$assignment['assignment_id']; ?>" class="hidden mt-2 border border-gray-200 rounded p-3 text-sm bg-gray-50">
                            <p class="font-semibold text-gray-800 mb-1">Grade: <?php echo $submission['grade'] !== null ? e($submission['grade']) : 'Not graded yet'; ?></p>
                            <?php if ($parts && $parts['teacher_feedback'] !== ''): ?>
                                <p class="text-gray-700"><?php echo nl2br(e($parts['teacher_feedback'])); ?></p>
                            <?php else: ?>
                                <p class="text-gray-500">No instructor feedback yet.</p>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    <?php else: ?>
        <p class="text-gray-500 text-sm">No assignments available yet.</p>
    <?php endif; ?>
</section>

<section class="max-w-6xl mx-auto py-10 px-6">
    <h2 class="text-2xl font-semibold text-gray-800 mb-4">Certificate</h2>
    <?php if (!$isApproved): ?>
        <p class="text-gray-500 text-sm">Certificate unlocks once your enrollment is approved and all assignments are graded (50+).</p>
    <?php elseif (!$certificateEligible): ?>
        <p class="text-gray-500 text-sm">Certificate will be available after all class assignments are graded at 50 or higher.</p>
    <?php else: ?>
        <a class="inline-flex items-center gap-2 bg-indigo-600 text-white px-4 py-2 rounded-lg text-sm hover:bg-indigo-700 transition" href="<?php echo e($basePath . '/user/certificate.php?class_id=' . urlencode((string)$classId)); ?>">View / Download Certificate</a>
    <?php endif; ?>
</section>

<section class="max-w-6xl mx-auto py-10 px-6">
    <h2 class="text-2xl font-semibold text-gray-800 mb-4">Contact your instructor</h2>
    <?php if (!$isApproved): ?>
        <p class="text-gray-500 text-sm">You can contact your instructor once your enrollment is approved.</p>
    <?php elseif (!$teacherId): ?>
        <p class="text-gray-500 text-sm">Instructor contact unavailable.</p>
    <?php else: ?>
        <div class="space-y-4">
            <form method="post" action="<?php echo e($basePath . '/user/course-detail.php?class_id=' . urlencode((string)$classId)); ?>" class="space-y-3 max-w-3xl">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="contact_teacher">
                <label class="block text-sm text-gray-700">Message</label>
                <textarea name="message_to_teacher" rows="3" maxlength="1000" class="w-full border rounded px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" placeholder="Ask a question or share an update..." required></textarea>
                <button type="submit" class="bg-indigo-600 text-white px-4 py-2 rounded-lg text-sm hover:bg-indigo-700 transition">Send message</button>
            </form>

            <?php if (!empty($conversationMessages)): ?>
                <div class="max-w-3xl">
                    <h3 class="text-sm font-semibold text-gray-700 mb-2">Conversation history</h3>
                    <div class="bg-white border border-gray-200 rounded-lg divide-y divide-gray-100">
                        <?php foreach ($conversationMessages as $msg): ?>
                            <div class="p-3">
                                <div class="flex items-center justify-between text-xs text-gray-500 mb-1">
                                    <span class="font-medium text-gray-700"><?php echo e($msg['sender_name'] ?: 'User'); ?></span>
                                    <span><?php echo e($msg['sent_at']); ?></span>
                                </div>
                                <p class="text-sm text-gray-800"><?php echo nl2br(e($msg['message_text'])); ?></p>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php else: ?>
                <p class="text-sm text-gray-500">No messages yet. Send the first one above.</p>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</section>

<script>
(function () {
    var enrollBtn = document.getElementById('enroll-btn');
    if (enrollBtn) {
        enrollBtn.addEventListener('click', function () {
            if (typeof window.showAlertInModal === 'function') {
                window.showAlertInModal('login-modal', 'Please log in to enroll.', 'error');
            } else if (typeof ensureModalOpen === 'function') {
                ensureModalOpen('login-modal');
            }
        });
    }

    var openEnroll = document.getElementById('open-enroll-modal');
    if (openEnroll) {
        openEnroll.addEventListener('click', function () {
            ensureModalOpen('enroll-modal');
        });
    }

    // Server-persisted lesson completion tracking
    var csrfToken = <?php echo json_encode(csrf_token()); ?>;
    var actionUrl = <?php echo json_encode($basePath . '/user/course-detail.php?class_id=' . $classId); ?>;

    function updateLockState(done, total) {
        var locked = total > 0 && done < total;
        var badge = document.getElementById('lesson-progress-badge');
        if (badge) badge.textContent = 'Completed: ' + done + ' / ' + total;
        var lockMsg = document.getElementById('assignment-lock');
        if (lockMsg) lockMsg.classList.toggle('hidden', !locked);
        document.querySelectorAll('[data-assignment-form]').forEach(function (form) {
            form.querySelectorAll('textarea, .assignment-file, .assignment-submit').forEach(function (el) {
                el.disabled = locked;
                el.classList.toggle('opacity-60', locked);
                el.classList.toggle('cursor-not-allowed', locked);
            });
        });
    }

    document.querySelectorAll('.mark-complete').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var lessonId = btn.getAttribute('data-lesson-id');
            var nextDone = btn.getAttribute('data-done') !== '1';
            var fd = new FormData();
            fd.append('action', 'toggle_lesson_progress');
            fd.append('csrf_token', csrfToken);
            fd.append('ajax', '1');
            fd.append('lesson_id', lessonId);
            fd.append('completed', nextDone ? '1' : '0');

            btn.disabled = true;
            fetch(actionUrl, { method: 'POST', body: fd })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    if (data && data.status === 'success') {
                        btn.setAttribute('data-done', data.completed ? '1' : '0');
                        btn.textContent = data.completed ? 'Done' : 'Mark as done';
                        btn.classList.toggle('bg-green-100', data.completed);
                        btn.classList.toggle('text-green-700', data.completed);
                        btn.classList.toggle('border-green-200', data.completed);
                        updateLockState(data.done || 0, data.total || 0);
                    }
                })
                .catch(function () {})
                .finally(function () { btn.disabled = false; });
        });
    });

    // Toggle feedback/grade panels
    document.querySelectorAll('[data-feedback-toggle]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var target = document.getElementById(btn.getAttribute('data-feedback-toggle'));
            if (target) target.classList.toggle('hidden');
        });
    });

    // Quiz toggle show/hide
    document.querySelectorAll('.quiz-toggle').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var id = btn.getAttribute('data-quiz-toggle');
            var form = document.querySelector('[data-quiz-form="' + id + '"]');
            if (form) form.classList.toggle('hidden');
        });
    });

    // AJAX quiz submit
    document.querySelectorAll('[data-quiz-form]').forEach(function (form) {
        form.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var quizId = form.getAttribute('data-quiz-form');
            var resultEl = document.querySelector('[data-quiz-result="' + quizId + '"]');
            var btn = form.querySelector('button[type="submit"]');
            if (btn) btn.disabled = true;

            fetch(form.getAttribute('action') || actionUrl, {
                method: 'POST',
                body: new FormData(form)
            })
                .then(function (res) { return res.json(); })
                .then(function (payload) {
                    if (!resultEl) return;
                    if (payload && payload.status === 'success') {
                        var correct = payload.correct || 0;
                        var total = payload.total || 0;
                        var shortCount = payload.short_count || 0;
                        var msg = 'Submitted. Correct: ' + correct + ' / ' + total + '.';
                        if (shortCount > 0) msg += ' (' + shortCount + ' short answer recorded for review.)';
                        resultEl.textContent = msg;
                        resultEl.className = 'text-sm text-green-700';
                    } else {
                        var reason = (payload && payload.reason) || '';
                        var errMsg = 'Could not submit quiz. Please try again.';
                        if (reason === 'csrf') errMsg = 'Session expired. Please refresh.';
                        else if (reason === 'auth') errMsg = 'Please log in as an approved student.';
                        resultEl.textContent = errMsg;
                        resultEl.className = 'text-sm text-red-700';
                    }
                })
                .catch(function () {
                    if (resultEl) {
                        resultEl.textContent = 'Could not submit quiz. Please try again.';
                        resultEl.className = 'text-sm text-red-700';
                    }
                })
                .finally(function () { if (btn) btn.disabled = false; });
        });
    });
})();
</script>

<?php include __DIR__ . '/footer.php'; ?>
