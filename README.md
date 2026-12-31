# LearnMate

LearnMate is a role-based e-learning platform built with core PHP + MySQL.  
It provides course enrollment, lessons with server-side progress tracking, assignments, quizzes, learning materials, messaging, feedback moderation, reports/analytics, and certificate generation for three roles: admin, teacher, and student.

## Features

- Role-based authentication (`admin`, `teacher`, `student`) with DB-verified sessions
- Course/class catalog with server-side search, category filtering, and pagination
- Enrollment workflow with payment screenshot upload, approval/rejection, and re-submission for rejected requests
- Lesson, assignment, quiz, material, and announcement management
- Server-persisted lesson completion tracking (`lesson_progress`)
- Assignment submissions with structured file/note/feedback storage and teacher grading (`0-100`)
- Quiz support for multiple choice, true/false, and recorded short-answer questions
- Student-to-teacher direct messaging with read status tracking
- Feedback/review system with admin moderation (`pending` / `approved` / `rejected`)
- Printable certificates for approved enrollments meeting assignment completion criteria
- Admin analytics with native Canvas chart (no external Chart.js dependency) and formula-safe streaming CSV exports
- Authenticated private file downloads (`download.php`)

## Tech Stack

- PHP 8.2+ (no framework; syntax-checked on PHP 8.4)
- MySQL / MariaDB (UTF-8 `utf8mb4`)
- Apache (XAMPP friendly, with `.htaccess` hardening)
- PDO for database access (prepared statements, emulated prepares disabled)
- Shared dashboard stylesheet (`assets/css/dashboard.css`) for admin and teacher panels
- Tailwind CSS via CDN on user-facing pages

## Project Structure

```text
LearnMate/
|- admin/                     # Admin dashboard and management pages
|- teacher/                   # Teacher dashboard and course management
|- user/                      # Student/public-facing pages
|- includes/                  # Shared bootstrap, auth/CSRF/upload helpers, course actions
|  |- .htaccess               # Denies direct HTTP access
|  |- bootstrap.php
|  |- course_actions.php
|- assets/
|  |- css/
|     |- dashboard.css        # Shared admin & teacher dashboard styles
|- migrations/
|  |- upgrade_v2.sql          # Migration script for existing v1 databases
|- uploads/                   # Runtime uploads (.htaccess disables script execution)
|  |- .htaccess
|  |- assignments/            # Private (served via download.php)
|  |- certificates/           # Private (served via download.php)
|  |- materials/              # Private (served via download.php)
|  |- transactions/           # Private (served via download.php)
|  |- classes/                # Public class thumbnails (created at runtime)
|- images/                    # Static images/logo/assets
|- db.php                     # .env loader + PDO connection config
|- download.php               # Authenticated private file download endpoint
|- index.php                  # Landing page
|- login.php                  # Login handler
|- register.php               # Registration handler
|- logout.php                 # POST + CSRF logout handler
|- learnmate.sql              # Database dump (v2 schema + seed data)
|- .env.example               # Example environment configuration
|- .gitignore                 # Ignores .env and runtime uploads
|- AUDIT.md                   # Security, bug, and architecture audit checklist
```

## Role Capabilities

### Admin

- Manage users and roles (prevents changing your own role or demoting a teacher who still owns classes)
- Create, edit, and delete classes (with `class_price`, `categories`, and transactional cleanup)
- Oversee and update enrollment statuses
- Moderate student feedback (`approved` / `rejected` / `pending`) and oversee lessons, assignments, quizzes, materials, and announcements in `admin/content.php`
- Review and delete contact messages
- View platform analytics (native Canvas bar chart) and download formula-safe streaming CSV exports

Key pages:
- `admin/index.php`
- `admin/users.php`
- `admin/classes.php`
- `admin/enrollments.php`
- `admin/content.php`
- `admin/messages.php`
- `admin/reports.php`

### Teacher

- Manage assigned classes, metadata, and class images
- Create/manage lessons, assignments (with due dates), quizzes (with question management/deletion), materials (including PDF upload on create and edit), and announcements
- Review approved students' assignment submissions and save grades (`0-100`) and feedback
- Approve/reject enrollment requests
- View class summaries, assignment/quiz averages, and grade distributions (`teacher/reports.php`)
- Message approved students (with ownership verification and read-status updates)

Key pages:
- `teacher/index.php`
- `teacher/manage-class.php`
- `teacher/class-manage.php`
- `teacher/lessons.php`
- `teacher/assignments.php`
- `teacher/assignment-requests.php`
- `teacher/quizzes.php`
- `teacher/materials.php`
- `teacher/announcements.php`
- `teacher/enroll-requests.php`
- `teacher/reports.php`
- `teacher/messages.php`

### Student

- Browse and search courses/instructors and submit enrollment requests
- Upload payment screenshot during enrollment (and re-submit if rejected)
- Access announcements, lessons, materials, assignments, quizzes, and instructor chat after approval
- Track lesson completion server-side
- Submit/resubmit assignments (resubmitting resets previous grade/feedback for re-review) and attempt quizzes (including recorded short-answer responses)
- View grades/feedback and message the course instructor
- View/print certificates once requirements are met

Key pages:
- `index.php`
- `user/courses.php`
- `user/instructors.php`
- `user/course-detail.php`
- `user/my-learning.php`
- `user/certificates.php`
- `user/certificate.php`
- `user/contact.php`
- `user/profile.php`

## Local Setup (XAMPP)

1. Place project folder in XAMPP web root:
   - `c:\xampp\htdocs\LearnMate`
2. Ensure Apache has `AllowOverride All` enabled for the web root so `.htaccess` rules in `includes/` and `uploads/` are enforced.
3. Start Apache and MySQL from XAMPP Control Panel.
4. Create database in phpMyAdmin:
   - Name: `learnmate`
5. Import SQL dump:
   - phpMyAdmin -> `learnmate` -> Import -> select `learnmate.sql`
6. Configure DB connection via `.env` (copy `.env.example` to `.env`):
   - `DB_HOST=localhost`, `DB_NAME=learnmate`, `DB_USER=root`, `DB_PASS=`
7. Upgrading an existing v1 database:
   - Back up your database and run `migrations/upgrade_v2.sql` in phpMyAdmin.
8. Open application:
   - `http://localhost/LearnMate/`

## Database Notes

- Database name is lowercase `learnmate` (matches both `learnmate.sql` and default `db.php`).
- All SQL queries use lowercase table names for Linux MySQL compatibility.
- `assignment_submissions` stores structured columns (`file_path`, `student_note`, `teacher_feedback`) alongside the legacy `feedback` column for backward compatibility.
- `quiz_submissions` includes `short_answers` (JSON) to record non-auto-graded responses for review.
- `enrollments.transaction_status` is `ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending'`.

Core tables:
- `users`
- `classes`
- `enrollments`
- `lessons`
- `lesson_progress`
- `assignments`
- `assignment_submissions`
- `quizzes`
- `quiz_questions`
- `quiz_answers`
- `quiz_submissions`
- `learning_materials`
- `announcements`
- `feedback`
- `contact`
- `conversations`
- `messages`
- `message_recipients`
- `certificates`

## Seed Data and Accounts

- `learnmate.sql` includes seeded users/classes/content.
- User emails are preloaded (including admin/teacher/student records).
- If you do not know a seeded password, reset one account:

```sql
UPDATE users
SET password = '$2y$10$L8Gc9UCIFydNHRrJQExumuCtUb3HXuaOQk3rcGcGA2OWGnNB/NWwi'
WHERE email = 'admin@gmail.com';
```

That hash corresponds to: `Password@123`

## File Upload Paths

Runtime-created folders under `uploads/`:

- `uploads/assignments` — private (`.htaccess` denies direct access; served via `download.php`)
- `uploads/transactions` — private (`.htaccess` denies direct access; served via `download.php`)
- `uploads/materials` — private (`.htaccess` denies direct access; served via `download.php`)
- `uploads/certificates` — private (`.htaccess` denies direct access; served via `download.php`)
- `uploads/classes` — public class thumbnails

`uploads/.htaccess` disables PHP/script execution across all upload subdirectories. Ensure Apache/PHP has write permission to `uploads/`.

## Security/Validation Implemented

- Password hashing/verification via `password_hash` and `password_verify` with consistent strength checks across registration and profile password updates
- Centralized bootstrap (`includes/bootstrap.php`) with hardened cookies (`HttpOnly`, `SameSite=Lax`, `Secure` on HTTPS), security headers, and DB-backed role verification on every protected request
- Session-based CSRF tokens on all state-changing POST endpoints (including POST logout)
- Guarded layout partials (`LM_APP` constant check) and `includes/.htaccess` denial
- Strict upload validation (`finfo_file()`, MIME-to-extension allowlist, image/PDF magic-byte checks, random filenames) + `uploads/.htaccess`
- Authenticated download endpoint (`download.php`) enforcing role/ownership checks on private files
- URL scheme sanitization (`http`/`https`/local `uploads/`) and student-note `File:` spoof protection
- CSV formula-injection neutralization and row-by-row `fputcsv()` streaming in `admin/reports.php`
- File-backed login rate-limiting keyed by email + IP and generic login failure messages

## Known Behavior

- Enrollment must be `approved` before a student can view announcements, lessons, materials, assignments, quizzes, or instructor chat.
- Rejected enrollments can be re-submitted with a new payment screenshot from the course detail page.
- Certificates require an `approved` enrollment, at least one assignment in the class, and all assignments in that class graded at `50` or higher.
- Assignment resubmission replaces the uploaded file and resets `grade` and `teacher_feedback` to `NULL` for re-review.
- Assignment submissions use dedicated `file_path`, `student_note`, and `teacher_feedback` columns, with a safe fallback parser for legacy `feedback` rows.

## Troubleshooting

- `Database connection error. Please try again later.`:
  - Check `.env` / `db.php` credentials, database name (`learnmate`), and the PHP error log for the detailed exception message.
- Direct links to `/uploads/...` return `403 Forbidden`:
  - Expected for private folders (`transactions`, `assignments`, `certificates`, `materials`); access them through the app (`download.php`). Ensure Apache has `AllowOverride All` enabled so `.htaccess` files work properly.
- Blank/partial UI on public pages:
  - Confirm internet access for Tailwind CSS CDN (`https://cdn.tailwindcss.com`).
- Upload errors:
  - Check PHP upload limits (`upload_max_filesize`, `post_max_size`) and folder permissions on `uploads/`.
- Redirect to `?forbidden=1`:
  - Ensure account role matches target area (`/admin`, `/teacher`, student pages).
