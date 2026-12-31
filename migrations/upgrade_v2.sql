-- LearnMate v2 Schema Migration
-- Run against an existing v1 `learnmate` database (back up first).

START TRANSACTION;

-- 1. Normalize enrollments.transaction_status
UPDATE `enrollments`
SET `transaction_status` = LOWER(COALESCE(`transaction_status`, 'pending'));

UPDATE `enrollments`
SET `transaction_status` = 'pending'
WHERE `transaction_status` NOT IN ('pending', 'approved', 'rejected');

UPDATE `enrollments`
SET `transaction_screenshot` = REPLACE(`transaction_screenshot`, '/LearnMate/uploads/', 'uploads/')
WHERE `transaction_screenshot` LIKE '/LearnMate/uploads/%';

UPDATE `enrollments`
SET `transaction_screenshot` = REPLACE(`transaction_screenshot`, 'uploads/tx/', 'uploads/transactions/')
WHERE `transaction_screenshot` LIKE 'uploads/tx/%';

ALTER TABLE `enrollments`
  MODIFY `transaction_status` enum('pending','approved','rejected') NOT NULL DEFAULT 'pending';

-- 2. Normalize certificate URLs
UPDATE `certificates`
SET `certificate_url` = REPLACE(`certificate_url`, '/LearnMate/uploads/', 'uploads/')
WHERE `certificate_url` LIKE '/LearnMate/uploads/%';

-- 3. Add structured columns to assignment_submissions and backfill legacy data
ALTER TABLE `assignment_submissions`
  ADD COLUMN `file_path` varchar(255) DEFAULT NULL AFTER `grade`,
  ADD COLUMN `student_note` text DEFAULT NULL AFTER `file_path`,
  ADD COLUMN `teacher_feedback` text DEFAULT NULL AFTER `student_note`;

UPDATE `assignment_submissions`
SET `feedback` = REPLACE(`feedback`, '/LearnMate/uploads/', 'uploads/')
WHERE `feedback` LIKE '%/LearnMate/uploads/%';

UPDATE `assignment_submissions`
SET `teacher_feedback` = TRIM(SUBSTRING_INDEX(`feedback`, 'Teacher feedback:', -1))
WHERE `feedback` LIKE '%Teacher feedback:%';

UPDATE `assignment_submissions`
SET `file_path` = TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(`feedback`, 'File:', -1), '\n', 1))
WHERE `feedback` LIKE '%File:%'
  AND TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(`feedback`, 'File:', -1), '\n', 1)) LIKE 'uploads/assignments/%';

UPDATE `assignment_submissions`
SET `student_note` = TRIM(SUBSTRING_INDEX(SUBSTRING(`feedback`, 6), '\n', 1))
WHERE `feedback` LIKE 'Note:%';

-- 4. Add short_answers storage to quiz_submissions
ALTER TABLE `quiz_submissions`
  ADD COLUMN `short_answers` text DEFAULT NULL AFTER `score`;

-- 5. Create server-side lesson_progress table
CREATE TABLE IF NOT EXISTS `lesson_progress` (
  `progress_id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `lesson_id` int(11) NOT NULL,
  `completed_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`progress_id`),
  UNIQUE KEY `uq_user_lesson` (`user_id`,`lesson_id`),
  KEY `lesson_id` (`lesson_id`),
  CONSTRAINT `lesson_progress_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE,
  CONSTRAINT `lesson_progress_ibfk_2` FOREIGN KEY (`lesson_id`) REFERENCES `lessons` (`lesson_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 6. Fix contact.subject column type for general support topics
ALTER TABLE `contact`
  MODIFY `subject` varchar(50) NOT NULL DEFAULT 'general';

-- 7. Fix shifted/duplicate quiz_answers rows 25-32 (questions 13-16)
UPDATE `quiz_answers` SET `question_id` = 13 WHERE `answer_id` IN (25, 26);
UPDATE `quiz_answers` SET `question_id` = 14 WHERE `answer_id` IN (27, 28);
UPDATE `quiz_answers` SET `question_id` = 15 WHERE `answer_id` IN (29, 30);
UPDATE `quiz_answers` SET `question_id` = 16 WHERE `answer_id` IN (31, 32);

-- 8. Reset corrupted concatenated bcrypt hashes on seeded users 10-13 to Password@123
UPDATE `users`
SET `password` = '$2y$10$L8Gc9UCIFydNHRrJQExumuCtUb3HXuaOQk3rcGcGA2OWGnNB/NWwi'
WHERE `user_id` IN (10, 11, 12, 13) AND CHAR_LENGTH(`password`) > 60;

-- 9. Add UNIQUE constraints (ensure no duplicate rows exist before running)
ALTER TABLE `enrollments`
  ADD UNIQUE KEY `uq_enrollment_user_class` (`user_id`,`class_id`);

ALTER TABLE `assignment_submissions`
  ADD UNIQUE KEY `uq_assignment_user` (`assignment_id`,`user_id`);

ALTER TABLE `quiz_submissions`
  ADD UNIQUE KEY `uq_quiz_user` (`quiz_id`,`user_id`);

ALTER TABLE `certificates`
  ADD UNIQUE KEY `uq_certificate_user_class` (`user_id`,`class_id`);

-- 10. Recreate foreign keys with ON DELETE CASCADE (RESTRICT on classes.main_teacher_id)
ALTER TABLE `announcements`
  DROP FOREIGN KEY `announcements_ibfk_1`,
  DROP FOREIGN KEY `announcements_ibfk_2`,
  ADD CONSTRAINT `announcements_ibfk_1` FOREIGN KEY (`class_id`) REFERENCES `classes` (`class_id`) ON DELETE CASCADE,
  ADD CONSTRAINT `announcements_ibfk_2` FOREIGN KEY (`posted_by`) REFERENCES `users` (`user_id`) ON DELETE CASCADE;

ALTER TABLE `assignments`
  DROP FOREIGN KEY `assignments_ibfk_1`,
  ADD CONSTRAINT `assignments_ibfk_1` FOREIGN KEY (`class_id`) REFERENCES `classes` (`class_id`) ON DELETE CASCADE;

ALTER TABLE `assignment_submissions`
  DROP FOREIGN KEY `assignment_submissions_ibfk_1`,
  DROP FOREIGN KEY `assignment_submissions_ibfk_2`,
  ADD CONSTRAINT `assignment_submissions_ibfk_1` FOREIGN KEY (`assignment_id`) REFERENCES `assignments` (`assignment_id`) ON DELETE CASCADE,
  ADD CONSTRAINT `assignment_submissions_ibfk_2` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE;

ALTER TABLE `certificates`
  DROP FOREIGN KEY `certificates_ibfk_1`,
  DROP FOREIGN KEY `certificates_ibfk_2`,
  ADD CONSTRAINT `certificates_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE,
  ADD CONSTRAINT `certificates_ibfk_2` FOREIGN KEY (`class_id`) REFERENCES `classes` (`class_id`) ON DELETE CASCADE;

ALTER TABLE `classes`
  DROP FOREIGN KEY `classes_ibfk_1`,
  ADD CONSTRAINT `classes_ibfk_1` FOREIGN KEY (`main_teacher_id`) REFERENCES `users` (`user_id`) ON DELETE RESTRICT;

ALTER TABLE `contact`
  DROP FOREIGN KEY `contact_ibfk_1`,
  ADD CONSTRAINT `contact_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE;

ALTER TABLE `conversations`
  DROP FOREIGN KEY `conversations_ibfk_1`,
  DROP FOREIGN KEY `conversations_ibfk_2`,
  ADD CONSTRAINT `conversations_ibfk_1` FOREIGN KEY (`user1_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE,
  ADD CONSTRAINT `conversations_ibfk_2` FOREIGN KEY (`user2_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE;

ALTER TABLE `enrollments`
  DROP FOREIGN KEY `enrollments_ibfk_1`,
  DROP FOREIGN KEY `enrollments_ibfk_2`,
  ADD CONSTRAINT `enrollments_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE,
  ADD CONSTRAINT `enrollments_ibfk_2` FOREIGN KEY (`class_id`) REFERENCES `classes` (`class_id`) ON DELETE CASCADE;

ALTER TABLE `feedback`
  DROP FOREIGN KEY `feedback_ibfk_1`,
  DROP FOREIGN KEY `feedback_ibfk_2`,
  ADD CONSTRAINT `feedback_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE,
  ADD CONSTRAINT `feedback_ibfk_2` FOREIGN KEY (`class_id`) REFERENCES `classes` (`class_id`) ON DELETE CASCADE;

ALTER TABLE `learning_materials`
  DROP FOREIGN KEY `learning_materials_ibfk_1`,
  DROP FOREIGN KEY `learning_materials_ibfk_2`,
  ADD CONSTRAINT `learning_materials_ibfk_1` FOREIGN KEY (`class_id`) REFERENCES `classes` (`class_id`) ON DELETE CASCADE,
  ADD CONSTRAINT `learning_materials_ibfk_2` FOREIGN KEY (`uploaded_by`) REFERENCES `users` (`user_id`) ON DELETE CASCADE;

ALTER TABLE `lessons`
  DROP FOREIGN KEY `lessons_ibfk_1`,
  DROP FOREIGN KEY `lessons_ibfk_2`,
  ADD CONSTRAINT `lessons_ibfk_1` FOREIGN KEY (`class_id`) REFERENCES `classes` (`class_id`) ON DELETE CASCADE,
  ADD CONSTRAINT `lessons_ibfk_2` FOREIGN KEY (`created_by`) REFERENCES `users` (`user_id`) ON DELETE CASCADE;

ALTER TABLE `messages`
  DROP FOREIGN KEY `messages_ibfk_1`,
  DROP FOREIGN KEY `messages_ibfk_2`,
  ADD CONSTRAINT `messages_ibfk_1` FOREIGN KEY (`conversation_id`) REFERENCES `conversations` (`conversation_id`) ON DELETE CASCADE,
  ADD CONSTRAINT `messages_ibfk_2` FOREIGN KEY (`sender_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE;

ALTER TABLE `message_recipients`
  DROP FOREIGN KEY `message_recipients_ibfk_1`,
  DROP FOREIGN KEY `message_recipients_ibfk_2`,
  ADD CONSTRAINT `message_recipients_ibfk_1` FOREIGN KEY (`message_id`) REFERENCES `messages` (`message_id`) ON DELETE CASCADE,
  ADD CONSTRAINT `message_recipients_ibfk_2` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE;

ALTER TABLE `quizzes`
  DROP FOREIGN KEY `quizzes_ibfk_1`,
  ADD CONSTRAINT `quizzes_ibfk_1` FOREIGN KEY (`class_id`) REFERENCES `classes` (`class_id`) ON DELETE CASCADE;

ALTER TABLE `quiz_answers`
  DROP FOREIGN KEY `quiz_answers_ibfk_1`,
  ADD CONSTRAINT `quiz_answers_ibfk_1` FOREIGN KEY (`question_id`) REFERENCES `quiz_questions` (`question_id`) ON DELETE CASCADE;

ALTER TABLE `quiz_questions`
  DROP FOREIGN KEY `quiz_questions_ibfk_1`,
  ADD CONSTRAINT `quiz_questions_ibfk_1` FOREIGN KEY (`quiz_id`) REFERENCES `quizzes` (`quiz_id`) ON DELETE CASCADE;

ALTER TABLE `quiz_submissions`
  DROP FOREIGN KEY `quiz_submissions_ibfk_1`,
  DROP FOREIGN KEY `quiz_submissions_ibfk_2`,
  ADD CONSTRAINT `quiz_submissions_ibfk_1` FOREIGN KEY (`quiz_id`) REFERENCES `quizzes` (`quiz_id`) ON DELETE CASCADE,
  ADD CONSTRAINT `quiz_submissions_ibfk_2` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE;

COMMIT;
