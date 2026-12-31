# LearnMate Project Audit

A prioritized audit of the **LearnMate** codebase (`admin/`, `teacher/`, `user/`, root files, and `learnmate.sql`), covering security vulnerabilities, broken features/bugs, database/schema issues, and architecture cleanup.

---

## Executive Summary

| Category | Priority | Summary |
| :--- | :--- | :--- |
| Security | Critical | Unrestricted file uploads (RCE risk), missing CSRF across all `admin/` and `teacher/` endpoints + GET logout, plaintext passwords saved in session and echoed in HTML, stored XSS / `javascript:` URI injection |
| Security | High / Medium | CSV formula injection, account enumeration & session-only rate limiting, stale role sessions & missing cookie/security headers, password policy mismatch, GET IDOR in teacher chat, unguarded layout partials, hardcoded DB credentials/error leaks, committed runtime uploads |
| Bugs & Schema | Critical / High | Nonexistent `Classes.section` crashes 2 teacher pages, mixed PDO placeholders break all admin content searches, JS typo breaks course category filter, broken logo link, `NOT NULL` schema violations on class create/update, uneditable PDF materials, FK constraint failures on delete, table/DB name casing mismatch, corrupted seed data in `learnmate.sql` |
| Logic & UX | Medium | Certificate eligibility mismatch, stuck rejected enrollments & announcement leak, assignment resubmission/feedback corruption, discarded short-answer quizzes, missing feedback moderation UI, stubbed teacher reports, overwritten admin error banners, broken HTML/pagination, PHP 8.2 `null` deprecations, mojibake |
| Architecture | Medium / Low | Dead/duplicate files, overloaded columns & missing DB constraints/transactions, duplicated bootstrap/helpers, N+1/redundant queries & `information_schema` probing, Tailwind Play CDN, unbuffered CSV exports, missing `.gitignore` |

---

## 1. Critical Security Vulnerabilities (Fix First)

### 1.1 Remote Code Execution (RCE) via Unrestricted File Uploads
- **`user/course-detail.php` (lines 106–127, `enroll`)** & **`user/course-detail.php` (lines 452–470, `submit_assignment`)**: Both endpoints trust the client-controlled `$_FILES[...]['type']` header (trivially spoofable) and keep the user-supplied filename extension via `pathinfo($file['name'], PATHINFO_EXTENSION)`. Any authenticated user can upload a `.php` file into `uploads/transactions/` or `uploads/assignments/` and execute arbitrary PHP.
  - Worse, `enroll` moves the uploaded file to disk *before* checking whether the user is already enrolled (`user/course-detail.php`, lines 123–138).
- **`teacher/class-manage.php` (lines 87–108)**: Derives the saved extension from user input (`pathinfo`) instead of mapping strictly from a server-verified `finfo_file()` MIME type, so a polyglot image with a `.php` extension can pass validation.
- **`teacher/class-manage.php` (lines 117–125)**: Old file deletion checks `strpos($normalizedOld, $uploadsRoot) === 0` without appending `DIRECTORY_SEPARATOR`, which can match sibling directories sharing the prefix.
- **`teacher/materials.php` (lines 101–120)**: Validates PDF uploads using only client-supplied `$_FILES['pdf_file']['type']` (no `finfo_file()` or `%PDF-` magic-byte check).
- **Missing upload directory hardening**: There is no `.htaccess` inside `uploads/` to disable script execution (`php_flag engine off` / `SetHandler default-handler`) or prevent direct unauthenticated public access to payment screenshots, student assignments, and certificates.
- **Fix**: Validate MIME with `finfo_file()` + `getimagesize()` (for images), derive extension strictly from an allowlist map (e.g. `['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp']`), generate random filenames (`bin2hex(random_bytes(16))`), block PHP execution in `uploads/`, and serve private files through an authenticated download script.

### 1.2 Zero CSRF Protection Across All Admin & Teacher Actions
While `login.php`, `register.php`, `index.php`, `user/profile.php`, `user/contact.php`, and `user/course-detail.php` check `$_SESSION['csrf_token']`, **none** of the state-changing endpoints in `admin/` or `teacher/` validate CSRF tokens:
- **Admin**:
  - Role escalation to `admin`: `admin/users.php` (lines 37–61)
  - Class create / update / delete: `admin/classes.php` (lines 38–120)
  - Enrollment status approval / rejection: `admin/enrollments.php` (lines 16–35)
  - Content deletion: `admin/content.php` (lines 42–67)
  - Contact message deletion: `admin/messages.php` (lines 14–28)
- **Teacher**:
  - `teacher/class-manage.php` (lines 28–136)
  - `teacher/enroll-requests.php` (lines 23–47)
  - `teacher/assignment-requests.php` (lines 57–105)
  - `teacher/assignment-submissions.php` (lines 78–126)
  - `teacher/grades.php` (lines 69–118)
  - `teacher/announcements.php` (lines 37–110)
  - `teacher/assignments.php` (lines 41–132)
  - `teacher/lessons.php` (lines 49–164)
  - `teacher/materials.php` (lines 39–171)
  - `teacher/quizzes.php` (lines 36–260)
  - `teacher/messages.php` (lines 57–104)
- **Logout**: `logout.php` (lines 1–23), `admin/layout/sidebar.php` (line 35), and `teacher/layout/sidebar.php` (line 41) destroy sessions on `GET` without CSRF protection.

### 1.3 Plaintext Passwords Stored in Session & Echoed into HTML
- `login.php` (lines 23–26) and `register.php` (lines 25–31) save raw `password` and `confirm_password` into `$_SESSION['old_login']` / `$_SESSION['old_register']`.
- `user/header.php` (lines 66 and 86–90) echo those plaintext passwords back into HTML `value="..."` attributes.
- **Fix**: Never persist or prefill password fields on validation failure.

### 1.4 Stored XSS / Dangerous URL Scheme Injection (`javascript:`)
- **Assignment link hijacking**: `user/course-detail.php` (line 475) prepends student-supplied `$note` before `File: <path>`. `teacher/assignment-requests.php` (lines 142–148, 292) and `teacher/assignment-submissions.php` (lines 169–175, 253) use `extractFileLink()` to grab the *first* `File: <token>` match and render it directly into `<a href="...">`. A student submitting `File: javascript:...` in their note hijacks the teacher's Download link.
- **Unvalidated URL schemes**: `teacher/lessons.php` (lines 346–356), `teacher/materials.php` (line 373), `teacher/enroll-requests.php` (line 149), and `admin/enrollments.php` (line 204) render URLs into `href` without verifying the scheme is `http://`, `https://`, or an allowed local `uploads/...` path.

### 1.5 Other Security Gaps
- **CSV Formula Injection**: `admin/reports.php` (lines 20–85) does not sanitize cells starting with `=`, `+`, `-`, `@`, `\t`, or `\r` in CSV exports.
- **Account Enumeration & Bypassable Rate Limiting**: `login.php` (lines 54–95) returns distinct errors for unknown email (`login=invalid`) vs wrong password (`login=wrong_password`), and stores rate-limit counts only in `$_SESSION` (bypassed by dropping cookies).
- **Stale Role Sessions & Missing Hardening**: `admin/_common.php` (lines 13–16), `admin/index.php` (lines 13–16), and `teacher/` never re-verify role/account status against the DB, never configure `HttpOnly` / `SameSite` / `Secure` session cookies, and send no security headers (`X-Frame-Options`, `X-Content-Type-Options`, `Content-Security-Policy`, `Cache-Control: no-store`).
- **Password Policy Mismatch**: `register.php` (lines 80–89) requires uppercase + lowercase + symbol + 8 chars, whereas `user/profile.php` (line 108) only requires `strlen >= 8` and does not call `session_regenerate_id(true)` after password changes.
- **GET IDOR in Teacher Chat**: `teacher/messages.php` (lines 107–127) loads a conversation for any `?class_id=&student_id=` without verifying class ownership or enrollment (unlike the POST handler).
- **Unguarded Layout Partials**: `admin/layout/*.php` and `teacher/layout/*.php` have no auth or include guards—requesting `sidebar.php` directly leaks all admin/teacher routes.
- **No `approved` Enrollment Check on Grading / Chat**: `teacher/assignment-requests.php` (line 76), `teacher/assignment-submissions.php` (line 97), `teacher/grades.php` (line 89), and `teacher/messages.php` (lines 38–46, 64–71) check `Enrollments` without requiring `transaction_status = 'approved'`.
- **Third-Party CDN Without SRI**: `admin/reports.php` (line 425) loads Chart.js from jsDelivr without `integrity` and `crossorigin="anonymous"` attributes.
- **Secrets/DB Error Exposure & Committed Uploads**: `db.php` (lines 2–13) hardcodes DB credentials and prints raw `$e->getMessage()` on failure; real `uploads/` files (PDFs, payment receipts, certificates) are committed to Git with no `.gitignore`.

---

## 2. Broken Features & High-Impact Bugs

### 2.1 Completely Broken Pages, Queries, and UI Controls
1. **Nonexistent `Classes.section` column crashes 2 teacher pages**: `teacher/assignment-submissions.php` (line 29) and `teacher/grades.php` (line 27) query `Classes.section` (not present in `learnmate.sql`, lines 134–143), so both always throw a `PDOException` and redirect away. `teacher/class-manage.php` (line 258) links `"Submissions / Grades"` to the broken `assignment-submissions.php` instead of `assignment-requests.php`.
2. **Broken Admin Content Search**: `admin/content.php` (lines 20–37) mixes positional (`LIKE ?`) and named (`:limit`, `:offset`) PDO placeholders in one query, causing `SQLSTATE[HY093]` on every search across all 4 tabs.
3. **Broken Course Category Filter (JS typo)**: `user/courses.php` (line 219) uses `cardCat.toLowerCase() === at.toLowerCase()` (`at` instead of `cat`), throwing `ReferenceError` whenever any category button is clicked.
4. **Broken Navbar Logo Link**: `user/header.php` (line 103) links the logo to `/user/index.php` (404; homepage is `/index.php`).
5. **Broken Class Create/Update Against Schema**:
   - `admin/classes.php` (lines 55–56) omits `class_price` (`NOT NULL`, no default) on `INSERT`.
   - Both `admin/classes.php` (lines 56, 109) and `teacher/class-manage.php` (line 40) pass `NULL` for empty `categories` (`varchar(50) NOT NULL`).
6. **Cannot Edit PDF Materials Without Re-uploading**: `teacher/materials.php` (lines 95–128, 433, 444) clears `file_url` for `pdf` in the edit form and then rejects the update with `"File URL is required"` if no new PDF is uploaded. Also leaves old PDF files orphaned on disk on update/delete.
7. **Deletes Fail Due to Foreign Key Constraints**: `learnmate.sql` (lines 1084–1237) has no `ON DELETE CASCADE`, causing deletes in `admin/classes.php` (line 77), `admin/content.php` (lines 53–54), `teacher/assignments.php` (lines 116–132), and `teacher/quizzes.php` (lines 123–131, omits `Quiz_Submissions`) to fail whenever child rows exist.

### 2.2 Broken Database & Cross-Platform Compatibility
- **Table & DB Name Casing**: `db.php` (line 3) uses `LearnMate` while `learnmate.sql` (line 19) uses `learnmate`; every PHP query uses PascalCase table names (`Users`, `Classes`, `Enrollments`, etc.) while `learnmate.sql` creates lowercase tables. This breaks on Linux MySQL/MariaDB (`lower_case_table_names=0`).
- **Corrupted Seed Data in `learnmate.sql`**:
  - Users `10–13` (`learnmate.sql`, lines 827–830) have double/triple concatenated bcrypt hashes and can never log in.
  - `quiz_answers` (`learnmate.sql`, lines 687–695) has duplicate/shifted `question_id` values: questions `11–14` have mismatched answers and questions `15–16` have **zero** answers.
  - Hardcoded `/LearnMate/uploads/...` paths and nonexistent `uploads/tx/u*.png` seed paths break receipt/assignment/certificate links whenever the app runs at `/` or `/learn-mate`.
  - `enrollments.transaction_status` mixes `'Approved'`, `'approved'`, and `'Pending'`.

### 2.3 Business Logic & UX Bugs
- **Certificate Eligibility Mismatch**:
  - `user/course-detail.php` (lines 353–378) generates an unused `.txt` file and shows `"Get certificate"` as soon as **1 assignment** is graded.
  - `user/certificates.php` (lines 33–41) and `user/certificate.php` (lines 38–46) require **all assignments** to be graded (yet also grant certificates automatically for classes with 0 assignments, accept grade `0`, and compare `DECIMAL` against `''`).
- **Rejected Enrollments Stuck & Announcement Leak**: In `user/course-detail.php` (lines 176–184), a `rejected` enrollment sets `$enrolled = true`, locking the user on `"Already Enrolled"` with no re-enrollment path. Line 765 exposes class Announcements to pending/rejected students.
- **Assignment Resubmission & Feedback Corruption**:
  - Resubmitting in `user/course-detail.php` (lines 481–484) overwrites teacher feedback while keeping the old `grade`.
  - `mergeTeacherFeedback()` in `teacher/assignment-requests.php` (lines 26–53), `teacher/assignment-submissions.php` (lines 46–72), and `teacher/grades.php` (lines 42–65) duplicates `"Teacher feedback:"` when student notes are empty, or truncates the student's `File:` link if their note contains `"Teacher feedback:"`.
  - `teacher/assignments.php` (lines 41–113, 241–300) omits `due_date` completely from create, edit, and listing views.
- **Short-Answer Quizzes Silently Discarded**: `user/course-detail.php` (lines 585–605) renders `<textarea name="question_text[...]">` but never stores or grades the submitted text.
- **Quiz Management Bugs (`teacher/quizzes.php`)**: Missing validation for empty options / missing correct answer in `add_question` (lines 158–201) and `update_question` (lines 239–252); unhandled `&qupdated=1` banner; no way to delete a question or manage options on existing questions.
- **No Feedback Moderation UI**: `index.php` (line 76) and `user/course-detail.php` (line 66) tell users feedback will appear after approval, but neither `admin/` nor `teacher/` has any page to approve/reject `feedback` rows.
- **Stubbed Teacher Reports & Misleading Links**: `teacher/reports.php` (lines 1–85) ignores `?class_id` and displays no grades or charts despite `teacher/index.php` (line 294) promising grade distribution graphs; `teacher/index.php` (line 208) labels `"Edit / Grade"` on a link that cannot grade.
- **POST Errors Overwritten by GET Success Flags**: Across all 5 admin CRUD pages (`admin/users.php`, `admin/classes.php`, `admin/enrollments.php`, `admin/content.php`, `admin/messages.php`), GET `?updated=1`/`?created=1`/`?deleted=1` checks run after POST handlers and overwrite error messages with green success banners.
- **Broken Admin Receipt Fallback & Unrendered Errors**:
  - `admin/enrollments.php` (line 206) contains a leftover debug alert: `onclick="alert('http://localhost/LearnMate/admin/trx_bob_web.png');"`.
  - `admin/reports.php` (line 218) never renders `$loadError`; `admin/index.php` and `admin/messages.php` silently swallow `PDOException`s.
  - `admin/users.php` (lines 200–201) labels `"Users (latest 50)"` despite paginating at `$perPage = 10`.
  - `admin/index.php` (lines 156–157) and `admin/reports.php` (lines 253–254) omit Announcements (and Lessons) from content totals.
  - `admin/users.php` (lines 48–49) allows demoting an active `main_teacher_id` without checking/reassigning classes.
- **Broken HTML, Pagination, PHP 8.2 Deprecations, and Mojibake**:
  - `user/courses.php` (lines 176–262) and `user/instructors.php` (lines 109–155) output pagination and `<script>` *after* `footer.php` (`</html>`), and client-side search only filters the 6 items on the current page.
  - `user/instructors.php` (line 102) has escaped `\"` inside single quotes; pagination ellipsis breaks on pages `6..N-1` in `teacher/announcements.php`, `teacher/assignments.php`, `teacher/lessons.php`, `user/courses.php`, and `user/instructors.php`.
  - Admin and teacher pagination pages (`admin/*.php`, `teacher/enroll-requests.php`) do not clamp `$page` to `$totalPages`.
  - PHP 8.2 `null` deprecation warnings in `admin/messages.php` (lines 133–136), `admin/reports.php` (lines 35–80, 381, 410–411 — can corrupt CSV downloads), `admin/enrollments.php` (line 209), and `teacher/grades.php` (line 214).
  - Mojibake characters appear in `index.php` (line 537), `user/course-detail.php` (line 869), `teacher/materials.php` (lines 371–372), and `admin/reports.php` (line 413).
  - Lessons in `user/course-detail.php` (line 201) are ordered `DESC` (newest lesson labeled "Lesson 1"), and the lesson-completion lock is purely `localStorage`-based and breaks across lesson pages.
  - `teacher/messages.php` (lines 107–127) never updates `message_recipients.read_status`, lacks `DISTINCT` on enrollments, and shows raw `"Class ID: <id>"`; student counts across `teacher/` include `pending`/`rejected` enrollments.
  - Missing confirmation dialogs on destructive delete buttons in `admin/classes.php`, `admin/content.php`, and `admin/messages.php`.
  - `teacher/assignment-requests.php`, `teacher/assignment-submissions.php`, and `teacher/grades.php` lack Post-Redirect-Get (PRG), causing duplicate submissions on refresh.

---

## 3. Architecture, Schema & Cleanup Changes

1. **Remove Dead / Duplicate Files**:
   - Delete `user/lucture.php` (misspelled static HTML prototype with `.html` links and hardcoded placeholder YouTube videos).
   - Delete unused `user/main.js` and dead auth JS blocks in `user/footer.php` (lines 129–144).
   - Consolidate or remove broken duplicate pages `teacher/assignment-submissions.php` and `teacher/grades.php` into `teacher/assignment-requests.php`.
   - Clarify naming between `teacher/manage-class.php` (class list) and `teacher/class-manage.php` (single class detail).
2. **Schema Normalization (`learnmate.sql`)**:
   - Split `assignment_submissions.feedback` into dedicated columns: `file_path`, `student_note`, and `teacher_feedback`.
   - Convert `enrollments.transaction_status` to `ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending'`.
   - Add `UNIQUE` constraints on `enrollments(user_id, class_id)`, `assignment_submissions(assignment_id, user_id)`, `quiz_submissions(quiz_id, user_id)`, and `certificates(user_id, class_id)`.
   - Add explicit `ON DELETE CASCADE` / `ON DELETE RESTRICT` rules and wrap multi-table writes (`teacher/messages.php`, `teacher/quizzes.php`, `user/course-detail.php`) in PDO transactions.
   - Fix `contact.subject` (`ENUM('family','friend','colleague','emergency')` does not match a website support contact form).
3. **Centralize Bootstrap, Config, and Shared Helpers**:
   - Move DB settings to environment variables (`.env`), add `charset=utf8mb4` and `PDO::ATTR_EMULATE_PREPARES => false` in `db.php`, and stop printing raw DB exceptions.
   - Create shared `includes/` helpers for session hardening, role auth, CSRF generation/validation, safe file uploads, flash messages (via `$_SESSION`, not GET flags), and URL path resolution (store relative paths like `uploads/...` in DB instead of `/LearnMate/uploads/...`).
   - Refactor `admin/_common.php` (remove closing `?>`, include it in `admin/index.php`) and add a matching `teacher/_common.php`.
   - Refactor `user/course-detail.php` (1,441 lines mixing 5 POST handlers, 12 queries, HTML, and JS) into smaller handlers/partials.
   - Deduplicate `columnExists()`, `mergeTeacherFeedback()`/`extractFileLink()`, pagination controls, and flash auto-hide JS.
4. **Performance & Frontend Hygiene**:
   - Remove repeated `information_schema.columns` probes and consolidate 11–14 separate `COUNT(*)` queries in `admin/index.php`, `admin/reports.php`, `admin/users.php`, and `admin/classes.php` into conditional-aggregation queries.
   - Replace correlated `COUNT(*)` subqueries in `admin/` and `teacher/` with grouped `LEFT JOIN`s, and move `PDO::prepare()` calls outside loops in `teacher/quizzes.php`.
   - Stream CSV exports row-by-row with `fputcsv()` (`; charset=utf-8`) instead of `fetchAll()` in `admin/reports.php` (lines 24–85).
   - Move search/category filtering to SQL in `user/courses.php` and `user/instructors.php`, and replace the `LIMIT 100` cap in `teacher/assignment-requests.php` with real pagination.
   - Replace Tailwind Play CDN (`cdn.tailwindcss.com`) with a compiled CSS build, add SRI to Chart.js in `admin/reports.php` (line 425), extract inline `<style>` blocks from `admin/layout/header.php` and `teacher/layout/header.php` to static CSS files, add `.gitignore`, and fix unencoded image paths (`Founder & CEO.webp` / `Lead Instructor.webp`) in `user/about.php` (lines 73–83).

---

## 4. Suggested Implementation Phases

### Phase 1: Critical Security Fixes
- [x] Harden all file upload handlers (`finfo_file()`, MIME-to-extension allowlist, random filenames) and check enrollment before saving receipt uploads
- [x] Add `uploads/.htaccess` to block PHP execution and serve private files through an authenticated download endpoint (`download.php`)
- [x] Add CSRF token generation & validation to every POST handler in `admin/` and `teacher/`, plus switch logout to POST with CSRF
- [x] Stop storing/echoing plaintext passwords in `login.php`, `register.php`, and `user/header.php`
- [x] Validate URL schemes (`http`/`https`/local `uploads/`) on all rendered links and prevent student notes from hijacking `File:` download links
- [x] Sanitize CSV exports against formula injection in `admin/reports.php`
- [x] Fix GET IDOR in `teacher/messages.php`, align password policy & regenerate session in `user/profile.php`, add generic login error & IP-based rate limiting, and guard layout partials

### Phase 2: Broken Features & Schema Fixes
- [x] Fix `admin/content.php` mixed PDO placeholders (broken search) and add feedback/lessons moderation tabs
- [x] Fix `user/courses.php` category filter typo (`at` → `cat`) and `user/header.php` logo link (`/index.php`)
- [x] Fix `admin/classes.php` and `teacher/class-manage.php` `NOT NULL` schema violations (`class_price`, `categories`)
- [x] Fix `teacher/materials.php` PDF editing without re-upload and remove orphaned files on update/delete
- [x] Remove broken `teacher/assignment-submissions.php` and `teacher/grades.php`, and fix `teacher/class-manage.php` link to `assignment-requests.php`
- [x] Standardize table/DB names to lowercase across PHP queries and repair corrupted seed hashes & shifted `quiz_answers` in `learnmate.sql`
- [x] Align certificate eligibility rules across `course-detail.php`, `certificates.php`, and `certificate.php`
- [x] Fix rejected enrollment re-apply flow, announcement visibility, lesson ordering (`ASC`), short-answer quiz handling, and assignment resubmission feedback/grade handling
- [x] Fix overwritten admin error banners, debug alert in `admin/enrollments.php`, PHP 8.2+/8.4 `null` deprecations, broken HTML/pagination, and mojibake strings

### Phase 3: Architecture, Schema Normalization & Cleanup
- [x] Delete dead/duplicate files (`user/lucture.php`, `user/main.js`, redundant teacher grading pages) and add `.gitignore`
- [x] Normalize `learnmate.sql` (`assignment_submissions` columns, `transaction_status` ENUM, `UNIQUE` indexes, FK cascade/restrict rules, `contact.subject`) + add `migrations/upgrade_v2.sql`
- [x] Move DB config to `.env` (`.env.example`), add `charset=utf8mb4` + `ATTR_EMULATE_PREPARES => false`, and hide raw DB errors
- [x] Create shared `includes/` helpers (`bootstrap.php`, `course_actions.php`) and `teacher/_common.php`; refactor `user/course-detail.php`
- [x] Consolidate redundant `COUNT(*)` / `information_schema` queries, stream CSV exports with `fputcsv()`, move course/instructor search to SQL, and replace external Chart.js CDN with native Canvas chart (note: Tailwind Play CDN in `user/header.php` retained until a build pipeline is introduced)
