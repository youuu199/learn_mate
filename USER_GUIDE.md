<p align="center">
  <img src="images/LearnMate_Logo.png" alt="LearnMate Logo" width="120" />
</p>

<h1 align="center">LearnMate User Guide</h1>

Welcome to **LearnMate** — a role-based e-learning platform for **Students**, **Teachers**, and **Administrators**. This guide walks through every workflow, screen, requirement, and common question.

---

## Table of Contents

1. [Getting Started](#1-getting-started)
2. [Student Guide](#2-student-guide)
3. [Teacher Guide](#3-teacher-guide)
4. [Administrator Guide](#4-administrator-guide)
5. [File Upload Limits & Security Flow](#5-file-upload-limits--security-flow)
6. [FAQ & Troubleshooting](#6-faq--troubleshooting)

---

## 1. Getting Started

![LearnMate Homepage](docs/images/01-homepage.png)
*Homepage (`index.php`) — explore featured courses, read approved reviews, sign up, or log in.*

### Role & Portal Overview

```mermaid
flowchart LR
    U["User visits LearnMate"] --> AUTH["Login / Sign Up (CSRF protected)"]
    AUTH --> R{"Account Role"}
    R -->|"student"| S["Student Portal (index.php, user/*)"]
    R -->|"teacher"| T["Teacher Dashboard (teacher/*)"]
    R -->|"admin"| A["Admin Dashboard (admin/*)"]
    S --> S1["Browse, Enroll, Learn, Quiz, Assignments, Certificates"]
    T --> T1["Classes, Enroll Approvals, Content, Grading, Reports, Chat"]
    A --> A1["Users, Classes, Enrollments, Content & Feedback, Analytics"]
```

### Creating an Account (Sign Up)
New accounts are created with the **Student** role.
1. Click **Sign Up** in the top navigation bar (or **Get Started** on the homepage).
2. Fill in all required fields:
   - **Full Name**: 2–255 characters.
   - **Phone**: 7–20 characters (digits, spaces, `+`, `-`, and parentheses allowed).
   - **Email**: valid, unique email address.
   - **Password** & **Confirm Password**: at least **8 characters**, including at least **1 uppercase letter**, **1 lowercase letter**, and **1 symbol** (e.g., `!@#$%`).
3. Click **Sign Up**. After registration succeeds, the **Login** modal opens automatically.

> If validation fails, your name/phone/email remain filled in, but password fields are cleared for security and must be re-entered.

### Logging In
1. Click **Login** in the navigation bar.
2. Enter your **Email** and **Password** and submit.
3. After signing in, you are redirected by role:
   - **Admin** → `admin/index.php` (**Admin Dashboard**)
   - **Teacher** → `teacher/index.php` (**Teacher Dashboard**)
   - **Student** → `index.php` (Homepage; access courses under **My Learning**)

**Login Security & Lockout**:
- Failed login attempts display a generic invalid credentials message.
- After **5 failed attempts** from the same email + IP address, login is temporarily locked for **15 minutes**.

### Updating Your Profile & Password (`user/profile.php`)
1. Open the profile dropdown in the top-right corner and select **Profile**.
2. Edit your **Name** or **Phone** and click **Save Changes** (email and role are read-only).
3. To change your password, click **Change Password**, enter your current password and a new password matching the same strength rule (8+ chars, uppercase, lowercase, symbol), and click **Update Password**.
   - Changing your password automatically refreshes your session and security token.

### Logging Out
Open the profile dropdown (or the sidebar in the Teacher/Admin dashboard) and click **Logout**. Logout uses a secure `POST` form with CSRF protection.

---

## 2. Student Guide

### Enrollment-to-Certificate Lifecycle

```mermaid
flowchart TD
    A["Browse Courses (user/courses.php)"] --> B["Upload Payment Proof (Enroll)"]
    B --> C["Status: Pending"]
    C --> D{"Teacher / Admin Review"}
    D -->|"Rejected"| E["Re-submit Enrollment"]
    E --> C
    D -->|"Approved"| F["Unlock Lessons, Materials, Quizzes, Chat"]
    F --> G["Mark All Lessons Done (lesson_progress)"]
    G --> H["Submit Assignments (PDF / Image)"]
    H --> I{"All Assignments Graded >= 50?"}
    I -->|"No"| J["Wait for Grading or Resubmit"]
    J --> H
    I -->|"Yes"| K["Certificate Unlocked (user/certificate.php)"]
```

### Browsing Courses & Instructors
- **Courses (`user/courses.php`)**: Search by course name or instructor across the entire catalog, filter by **Category** pills, and navigate pages with pagination controls.
- **Instructors (`user/instructors.php`)**: Search instructors by name and click **View classes** to see courses taught by that instructor. (Personal instructor emails are kept private.)
- **Course Detail (`user/course-detail.php`)**: Shows course description, year, instructor name, total lesson count, price (MMK), and approved public reviews.

![Course Catalog](docs/images/02-courses.png)
*Course Catalog (`user/courses.php`) — server-side search, category filter pills, and paginated course cards.*

### Enrolling in a Course
1. Open a course from `index.php` or `user/courses.php` and click **Enroll Now**.
   - You must be signed in as a **Student** to enroll.
2. Upload your **payment proof** screenshot (**JPEG**, **PNG**, or **WebP**, max **3 MB**) and click **Submit**.
3. Your enrollment starts in **Pending** status until an administrator or the course teacher reviews your receipt.

**Tracking & Re-submitting Enrollments (`user/my-learning.php`)**:
- Open **My Learning** from the profile menu to view all enrolled classes, statuses (**Pending**, **Approved**, **Rejected**), submission dates, and your uploaded receipt.
- If an enrollment is **Rejected**, open the course detail page again and click **Re-submit Enrollment** to upload a new payment proof.

![My Learning Page](docs/images/04-my-learning.png)
*My Learning (`user/my-learning.php`) — track enrollment status, submission date, and receipts.*

### Accessing Approved Course Content (`user/course-detail.php`)

![Course Detail Approved View](docs/images/03-course-detail.png)
*Course Detail (`user/course-detail.php`) — approved students see full course details, lessons, quizzes, materials, assignments, and instructor chat.*

Private course sections unlock **only after your enrollment status is Approved**:

1. **Announcements**: View the latest notices posted by your instructor (newest first).
2. **Lessons & Progress Tracking**:
   - Lessons are displayed in order (`Lesson 1, 2, 3...`), 6 per page.
   - Click **Watch** to open the lesson video or **Download PDF** for attached notes.
   - Click **Mark as done** to record completion on the server (`lesson_progress`). Your completion counter (e.g., `Completed: 3 / 10`) persists across sessions and unlocks assignment submission once **all** lessons are completed.
3. **Learning Materials**: Click **Open** to view or download PDFs (served securely via `download.php`), videos, or notes.
4. **Quizzes**:
   - Click **Answer quiz** to expand a quiz.
   - Select answers for **Multiple Choice** / **True/False** questions and type responses for **Short Answer** questions.
   - Click **Submit quiz**. Multiple-choice and true/false questions are graded immediately, and short-answer responses are recorded for teacher review.
5. **Assignments**:
   - Once all lessons are marked done, attach your file (**PDF**, **JPEG**, **PNG**, or **WebP**, max **5 MB**), add an optional note (up to 1,000 chars), and click **Send submission**.
   - Click **View uploaded file** to download your submission, or **View grade & feedback** to see your instructor's grade (`0–100`) and comments.
   - **Resubmitting an Assignment**: Uploading a new submission replaces your previous file and **resets your grade and teacher feedback to blank** so the instructor can re-review it.
6. **Contact Your Instructor**:
   - Send messages (2–1,000 characters) directly to the course instructor and view your conversation history.
7. **Class Feedback**:
   - Submit a **1–5 star rating** and comment (5–500 characters) from either `index.php#feedback` or the course detail page.
   - Feedback appears publicly after an administrator approves it.

### Certificates (`user/certificates.php` & `user/certificate.php`)
You earn a **Certificate of Completion** when **all three** requirements are met for a class:
1. Your enrollment status is **Approved**.
2. The class has **at least 1 assignment**.
3. **Every assignment** in the class has been graded at **50 or higher**.

To download/print:
1. Open **Certificates** from the profile menu (or click **View / Download Certificate** on the course detail page).
2. Click **View / Print PDF**, then click **Download PDF** (opens your browser print dialog — choose *Save as PDF*).

![Certificate of Completion](docs/images/05-certificate.png)
*Certificate (`user/certificate.php`) — printable completion certificate with certificate ID and issue date.*

### Contact Support (`user/contact.php`)
Signed-in users can send support messages by choosing a subject (**General Question**, **Course Inquiry**, **Technical Support**, **Payment / Enrollment**, or **Other**), optional phone, and message (max 255 characters).

---

## 3. Teacher Guide

Sign in with a Teacher account to open the **Teacher Dashboard** (`teacher/index.php`).

![Teacher Dashboard](docs/images/06-teacher-dashboard.png)
*Teacher Dashboard (`teacher/index.php`) — assigned classes, approved student counts, pending enrollments, and quick actions.*

### Dashboard Overview (`teacher/index.php`)
- Shows counts for **Assigned classes**, **Approved students**, and **Pending enrollments** (with a direct **Review** button).
- Lists your recent classes, assignments (with quick **Edit** and **Grade** links), quizzes, learning materials, lessons, and announcements.

### Managing Classes (`teacher/manage-class.php` & `teacher/class-manage.php`)
1. Go to **Classes** to search, sort (Name, Approved Students, Year), and view pending enrollment request badges.
2. Click **Manage** on a class to:
   - Upload/replace the **Class Image** (JPEG, PNG, or WebP, max **3 MB**). The previous image is automatically cleaned up.
   - Edit **Class Name**, **Category** (required, max 50 chars), and **Year** (`2000–2100`).
   - Jump straight to that class's Assignments, Submissions / Grades, Quizzes, Materials, Lessons, Announcements, Reports, or Chats.

### Reviewing Enrollment Requests (`teacher/enroll-requests.php`)
- Pending requests always appear first, with a badge showing total pending requests across all pages.
- Click **View** to inspect the student's payment screenshot (served securely through `download.php`).
- Use **Approve**, **Reject**, or the status dropdown (**Pending** / **Approved** / **Rejected**) + **Update**.

### Managing Lessons (`teacher/lessons.php`)
- Create and edit lessons with **Title**, **Description**, **Lesson Date** (`YYYY-MM-DD`), **Class**, and optional **YouTube Link**, **PDF URL**, and **Image URL** (only valid `http://` or `https://` URLs are accepted).
- Filter by class or search by title/description. Deleting a lesson asks for confirmation and removes associated student progress entries.

### Managing Learning Materials (`teacher/materials.php`)
- **Material Types**: `pdf`, `video`, or `note`.
- **Adding a PDF**: You can either **upload a PDF file** (max **10 MB**, verified `%PDF-` header) or provide an external `http(s)` URL.
- **Editing a PDF**: Leave the upload field empty to keep your existing PDF file while updating metadata. Uploading a replacement PDF or deleting the material automatically removes the old file from disk.
- Filter by class and material type.

### Managing Assignments & Grading (`teacher/assignments.php` & `teacher/assignment-requests.php`)
- **Create / Edit Assignments**: Set **Title**, optional **Description**, optional **Due Date** (`YYYY-MM-DD`), and **Class**.
  - Deleting an assignment removes its submissions and uploaded student files inside a transaction.
- **Grade Submissions (`teacher/assignment-requests.php`)**:
  - Click **Submissions** on any assignment (or **Assignment Submissions** in the sidebar).
  - Only **Approved** students' submissions appear. Filter by class, assignment, or search term.
  - Click **Download** to open a student's file securely.
  - Enter a numeric **Grade (`0–100`)** and **Feedback**, then click **Save**. Student notes are stored separately and cannot spoof download links.

### Managing Quizzes (`teacher/quizzes.php`)
1. Create a quiz with **Title**, optional **Description**, optional **Due Date**, and **Class**.
2. Click **Manage** on a quiz to open the question manager modal:
   - Edit quiz details (**Update Quiz**).
   - **Add Question**: choose `multiple_choice` (at least 2 non-empty options and a matching correct letter `A–D`), `true_false` (choose True/False), or `short_answer` (provide a reference answer).
   - **Edit Existing Questions**: modify wording, option text, and the correct answer radio button, then click **Save changes**.
   - **Delete Question**: remove individual questions.
3. Deleting a quiz removes its questions, answers, and student submissions in a transaction.

### Posting Announcements (`teacher/announcements.php`)
Post, search, filter by class, edit (modal), and delete announcements for any of your assigned classes.

### Messaging Students (`teacher/messages.php`)
1. Select one of your classes on the left sidebar.
2. Select an **Approved** student enrolled in that class (access to foreign classes or unapproved users is blocked).
3. Opening a conversation automatically marks incoming student messages as **read**.
4. Type your reply (up to 2,000 characters) and click **Send**.

### Reports & Grade Distribution (`teacher/reports.php`)
- Filter by a specific class or view **All Classes**.
- See **Approved Students**, **Assignments (Graded / Pending)**, **Average Assignment Grade**, **Quizzes (Submissions)**, and **Average Quiz Score**.
- View the visual **Assignment Grade Distribution** bar breakdown (`A: 90–100`, `B: 80–89`, `C: 70–79`, `D: 50–69`, `F: <50`).

![Teacher Reports](docs/images/07-teacher-reports.png)
*Teacher Reports (`teacher/reports.php`) — class summary metrics and assignment grade distribution bars.*

---

## 4. Administrator Guide

Sign in with an Admin account to open the **Admin Dashboard** (`admin/index.php`).

![Admin Dashboard](docs/images/08-admin-dashboard.png)
*Admin Dashboard (`admin/index.php`) — platform totals, latest enrollments, recent classes, and recent users.*

### Dashboard Overview (`admin/index.php`)
- Platform-wide counts for Users (Admins/Teachers/Students), Classes, Enrollments (Total/Pending), and Content (Lessons, Assignments, Quizzes, Materials, Announcements).
- Displays a badge if any student feedback is awaiting moderation, with a quick link to **Feedback Moderation**.
- Shows Latest Enrollments, Recent Classes, and Recent Users.

### User Management (`admin/users.php`)
- Filter users by **Role** or search by name, email, or phone.
- Change another user's role (`Admin`, `Teacher`, `Student`):
  - **Safety rule**: You cannot change your own role.
  - **Ownership guard**: You cannot demote a **Teacher** who still owns one or more classes — reassign their classes first in **Classes**.

### Class Management (`admin/classes.php`)
- **Create / Edit Classes**: Requires **Class Name**, **Category** (max 50 chars), **Year** (`2000–2100`), **Price** (`>= 0`), **Main Teacher**, and optional **Description** (max 255 chars).
- Filter by year or search by class name, category, or teacher.
- **Delete Class**: Prompts for confirmation, deletes all linked records (lessons, progress, quizzes, assignments, submissions, announcements, feedback, enrollments, certificates) in a transaction, and cleans up uploaded files from disk.

### Enrollment Oversight (`admin/enrollments.php`)
- Filter by status (`Pending`, `Approved`, `Rejected`) or search by student/class.
- Click **View** to open the student's payment screenshot via `download.php`.
- Update enrollment status with **Approve**, **Reject**, or **Mark Pending** while preserving your current filter and page.

### Content Oversight (`admin/content.php`)
Use the **6 tabs** to search, review, and manage platform content:
- **Assignments** (delete removes submissions + uploaded files)
- **Quizzes** (delete removes questions, answers, and submissions)
- **Materials** (delete removes uploaded PDF from disk if stored locally)
- **Announcements**
- **Lessons** (delete removes student progress entries)
- **Feedback Moderation**: Review pending student ratings/comments and click **Approve** (publishes on homepage and course page), **Reject**, or **Delete**.

### Contact Messages (`admin/messages.php`)
Search and read full support messages submitted via `user/contact.php` (including `User ID`, name, email, phone, subject, and message), and delete handled messages with confirmation.

### Reports & Analytics (`admin/reports.php`)
- Choose a **Range** (`Day`, `Month`, or `Year`) and **Date**, then click **Apply**.
- Toggle between **Enrollments** (interactive offline Canvas bar chart), **Top Classes** (all-time by students), **Recent Enrollments**, and **Recent Submissions** for the selected period.
- **CSV Exports** (streamed row-by-row and protected against spreadsheet formula injection):
  - **Export Users (all)**
  - **Export Classes (all)**
  - **Export Enrollments (selected range)**

![Admin Reports & Analytics](docs/images/09-admin-reports.png)
*Admin Reports (`admin/reports.php`) — date-range analytics, native Canvas chart, and formula-safe CSV exports.*

---

## 5. File Upload Limits & Security Flow

```mermaid
flowchart LR
    U["User Uploads File"] --> V["Server Validation (MIME, Signature, Size)"]
    V --> S["Random Filename Saved in uploads/"]
    S --> H[".htaccess Blocks Direct Access & PHP Execution"]
    H --> D["Request via download.php?path=..."]
    D --> C{"Session + Role / Ownership OK?"}
    C -->|"Yes"| F["Stream File (nosniff)"]
    C -->|"No"| X["403 Forbidden"]
```

| Upload Type | Where | Allowed Formats | Max Size | Access |
| :--- | :--- | :--- | :--- | :--- |
| Payment Proof | Course enrollment modal (`user/course-detail.php`) | JPEG, PNG, WebP | 3 MB | Private (`download.php`) |
| Assignment Submission | Course assignments (`user/course-detail.php`) | PDF, JPEG, PNG, WebP | 5 MB | Private (`download.php`) |
| Class Thumbnail | Teacher class settings (`teacher/class-manage.php`) | JPEG, PNG, WebP | 3 MB | Public (`uploads/classes/`) |
| Learning Material PDF | Teacher materials (`teacher/materials.php`) | PDF | 10 MB | Private (`download.php`) |

All uploads are validated server-side by MIME type and file signature (image dimensions / `%PDF-` header) and stored with random filenames. Direct script execution in `uploads/` is disabled.

---

## 6. FAQ & Troubleshooting

- **Why can't I see lessons, quizzes, materials, or assignments on a course page?**  
  Your enrollment must be **Approved** by the teacher or admin first. Check your status under **My Learning**.
- **Why is the assignment Submit button disabled?**  
  All lessons in the class must be marked **Done** first. Check the `Completed: X / Y` badge above the Lessons section.
- **My enrollment was Rejected — how do I try again?**  
  Open the course detail page and click **Re-submit Enrollment** to upload a clearer or corrected payment receipt.
- **Why isn't my certificate showing up?**  
  A certificate only unlocks when: (1) enrollment is **Approved**, (2) the class has at least **1 assignment**, and (3) **all** assignments are graded at **50 or higher**.
- **I'm locked out of logging in.**  
  Wait **15 minutes** after 5 consecutive failed attempts, then try again with the correct email and password.
- **I submitted feedback, why isn't it visible?**  
  All feedback starts in **Pending** status and appears publicly only after an admin approves it in **Admin → Content Oversight → Feedback Moderation**.
- **Why does opening an uploaded file URL directly return `403 Forbidden`?**  
  Private files (receipts, student assignments, materials, certificates) are blocked from direct public access and must be opened through LearnMate while logged in as an authorized user (`download.php`).
- **Why did I see `?forbidden=1` (Access denied)?**  
  Your current account role does not match that page (for example, a student visiting `/teacher` or `/admin`). Sign in with the appropriate account.
