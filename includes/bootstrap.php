<?php
if (!defined('LM_APP')) {
    define('LM_APP', true);
}

$__lmIsHttps = (
    (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') ||
    (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443) ||
    (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')
);

if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => $__lmIsHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

if (PHP_SAPI !== 'cli' && !headers_sent()) {
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    if (!empty($_SESSION['user'])) {
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
    }
}

require_once __DIR__ . '/../db.php';

// Compute basePath pointing to project root.
if (!isset($basePath)) {
    $basePath = '';
    $projectRoot = realpath(__DIR__ . '/..');
    $docRoot = isset($_SERVER['DOCUMENT_ROOT']) ? realpath((string)$_SERVER['DOCUMENT_ROOT']) : false;

    if ($projectRoot !== false && $docRoot !== false) {
        $normProject = rtrim(str_replace('\\', '/', $projectRoot), '/');
        $normDoc = rtrim(str_replace('\\', '/', $docRoot), '/');
        if (strcasecmp($normProject, $normDoc) === 0) {
            $basePath = '';
        } elseif (stripos($normProject, $normDoc . '/') === 0) {
            $basePath = substr($normProject, strlen($normDoc));
        }
    }

    if ($basePath === '' && $projectRoot !== false && ($docRoot === false || stripos(str_replace('\\', '/', $projectRoot), rtrim(str_replace('\\', '/', $docRoot), '/') . '/') !== 0 && strcasecmp(rtrim(str_replace('\\', '/', $projectRoot), '/'), rtrim(str_replace('\\', '/', $docRoot), '/')) !== 0)) {
        $scriptName = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
        $dir = rtrim(dirname($scriptName), '/');
        $dir = (string)preg_replace('#/(admin|teacher|user|includes)$#i', '', $dir);
        $basePath = ($dir === '/' || $dir === '\\' || $dir === '.') ? '' : $dir;
    }
}

function e(mixed $value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

function verify_csrf(?string $token): bool
{
    $sessionToken = $_SESSION['csrf_token'] ?? '';
    if (!is_string($sessionToken) || $sessionToken === '' || !is_string($token) || $token === '') {
        return false;
    }
    return hash_equals($sessionToken, $token);
}

function set_flash(string $type, string $message): void
{
    $_SESSION['lm_flash'] = [
        'type' => $type === 'success' ? 'success' : 'error',
        'message' => $message,
    ];
}

function get_flash(): ?array
{
    if (empty($_SESSION['lm_flash']) || !is_array($_SESSION['lm_flash'])) {
        return null;
    }
    $flash = $_SESSION['lm_flash'];
    unset($_SESSION['lm_flash']);
    return [
        'type' => ($flash['type'] ?? 'error') === 'success' ? 'success' : 'error',
        'message' => (string)($flash['message'] ?? ''),
    ];
}

function redirect_to(string $url): never
{
    header('Location: ' . $url);
    exit;
}

function is_valid_date(?string $date): bool
{
    if ($date === null || $date === '') {
        return false;
    }
    $dt = DateTimeImmutable::createFromFormat('Y-m-d', $date);
    return $dt !== false && $dt->format('Y-m-d') === $date;
}

function require_auth(PDO $pdo, ?string $requiredRole = null, string $basePath = ''): array
{
    $sessionUserId = (int)($_SESSION['user']['id'] ?? 0);
    if ($sessionUserId <= 0) {
        redirect_to($basePath . '/?login=required');
    }

    try {
        $stmt = $pdo->prepare('SELECT user_id, full_name, email, phone, role FROM users WHERE user_id = ? LIMIT 1');
        $stmt->execute([$sessionUserId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $ex) {
        error_log('require_auth query failed: ' . $ex->getMessage());
        redirect_to($basePath . '/?login=required');
    }

    if (!$user) {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        session_destroy();
        redirect_to($basePath . '/?login=required');
    }

    $role = strtolower((string)($user['role'] ?? 'student'));
    $_SESSION['user'] = [
        'id' => (int)$user['user_id'],
        'name' => (string)$user['full_name'],
        'email' => (string)$user['email'],
        'phone' => (string)($user['phone'] ?? ''),
        'role' => $role,
    ];

    if ($requiredRole !== null && $role !== strtolower($requiredRole)) {
        redirect_to($basePath . '/?forbidden=1');
    }

    return $_SESSION['user'];
}

function is_strong_password(string $password): bool
{
    return strlen($password) >= 8
        && preg_match('/[A-Z]/', $password) === 1
        && preg_match('/[a-z]/', $password) === 1
        && preg_match('/[^A-Za-z0-9]/', $password) === 1;
}

function lm_rate_limit_file(string $email, string $ip): string
{
    $dir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'learnmate_rl';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    return $dir . DIRECTORY_SEPARATOR . hash('sha256', strtolower(trim($email)) . '|' . trim($ip)) . '.json';
}

function login_rate_limited(string $email, string $ip, int $maxAttempts = 5, int $windowSec = 900): bool
{
    $file = lm_rate_limit_file($email, $ip);
    if (!is_file($file)) {
        return false;
    }
    $raw = @file_get_contents($file);
    if ($raw === false) {
        return false;
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        return false;
    }
    $count = (int)($data['count'] ?? 0);
    $last = (int)($data['last'] ?? 0);
    if (time() - $last >= $windowSec) {
        @unlink($file);
        return false;
    }
    return $count >= $maxAttempts;
}

function login_record_failure(string $email, string $ip, int $windowSec = 900): void
{
    $file = lm_rate_limit_file($email, $ip);
    $count = 0;
    $last = 0;
    if (is_file($file)) {
        $data = json_decode((string)@file_get_contents($file), true);
        if (is_array($data)) {
            $last = (int)($data['last'] ?? 0);
            if (time() - $last < $windowSec) {
                $count = (int)($data['count'] ?? 0);
            }
        }
    }
    $payload = json_encode(['count' => $count + 1, 'last' => time()]);
    if ($payload !== false) {
        @file_put_contents($file, $payload, LOCK_EX);
    }
}

function login_clear_failures(string $email, string $ip): void
{
    $file = lm_rate_limit_file($email, $ip);
    if (is_file($file)) {
        @unlink($file);
    }
}

function normalize_upload_path(?string $path): ?string
{
    $path = trim((string)($path ?? ''));
    if ($path === '') {
        return null;
    }
    $path = str_replace('\\', '/', $path);
    if (preg_match('#(?:^|/)(uploads/(?:transactions|assignments|certificates|materials|classes)/[a-zA-Z0-9._-]+)$#i', $path, $m)) {
        return strtolower(substr($m[1], 0, strpos($m[1], '/', strlen('uploads/')) + 1)) . substr($m[1], strpos($m[1], '/', strlen('uploads/')) + 1);
    }
    return null;
}

function is_valid_external_url(?string $url): bool
{
    $url = trim((string)($url ?? ''));
    if ($url === '' || strtolower($url) === 'null') {
        return false;
    }
    if (!filter_var($url, FILTER_VALIDATE_URL)) {
        return false;
    }
    $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
    return in_array($scheme, ['http', 'https'], true);
}

function safe_url(?string $url, string $basePath = '', bool $allowLocalUpload = true): ?string
{
    $raw = trim((string)($url ?? ''));
    if ($raw === '' || strtolower($raw) === 'null') {
        return null;
    }

    if (is_valid_external_url($raw)) {
        return $raw;
    }

    if ($allowLocalUpload) {
        $rel = normalize_upload_path($raw);
        if ($rel !== null) {
            if (preg_match('#^uploads/(transactions|assignments|certificates|materials)/[a-zA-Z0-9._-]+$#', $rel)) {
                return $basePath . '/download.php?path=' . rawurlencode($rel);
            }
            if (preg_match('#^uploads/classes/[a-zA-Z0-9._-]+$#', $rel)) {
                return $basePath . '/' . $rel;
            }
        }
    }

    return null;
}

function handle_secure_upload(array $file, string $subDir, array $allowedMimes, int $maxBytes, string $prefix): array
{
    $allowedSubDirs = ['transactions', 'assignments', 'certificates', 'materials', 'classes'];
    if (!in_array($subDir, $allowedSubDirs, true)) {
        return ['ok' => false, 'path' => null, 'error' => 'Invalid upload directory.'];
    }

    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'path' => null, 'error' => 'File upload failed. Please try again.'];
    }

    $tmpName = (string)($file['tmp_name'] ?? '');
    if ($tmpName === '' || !is_uploaded_file($tmpName)) {
        return ['ok' => false, 'path' => null, 'error' => 'Invalid uploaded file.'];
    }

    $size = (int)($file['size'] ?? 0);
    if ($size <= 0 || $size > $maxBytes) {
        return ['ok' => false, 'path' => null, 'error' => 'File size exceeds allowed limit.'];
    }

    $detectedMime = '';
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo !== false) {
            $detectedMime = strtolower((string)finfo_file($finfo, $tmpName));
            finfo_close($finfo);
        }
    } elseif (function_exists('mime_content_type')) {
        $detectedMime = strtolower((string)mime_content_type($tmpName));
    }

    if ($detectedMime === '' || !array_key_exists($detectedMime, $allowedMimes)) {
        return ['ok' => false, 'path' => null, 'error' => 'Unsupported file type.'];
    }

    if (str_starts_with($detectedMime, 'image/')) {
        $imgInfo = @getimagesize($tmpName);
        if ($imgInfo === false) {
            return ['ok' => false, 'path' => null, 'error' => 'Invalid image file.'];
        }
        $imgMime = strtolower((string)($imgInfo['mime'] ?? ''));
        if ($imgMime === '' || !array_key_exists($imgMime, $allowedMimes)) {
            return ['ok' => false, 'path' => null, 'error' => 'Unsupported image format.'];
        }
        $detectedMime = $imgMime;
    } elseif ($detectedMime === 'application/pdf') {
        $fh = @fopen($tmpName, 'rb');
        $header = $fh ? (string)fread($fh, 5) : '';
        if ($fh) {
            fclose($fh);
        }
        if ($header !== '%PDF-') {
            return ['ok' => false, 'path' => null, 'error' => 'Invalid PDF file header.'];
        }
    }

    $ext = $allowedMimes[$detectedMime];
    $safePrefix = preg_replace('/[^a-zA-Z0-9_-]/', '', $prefix) ?: 'file';
    $filename = $safePrefix . '_' . bin2hex(random_bytes(12)) . '.' . $ext;

    $targetDir = __DIR__ . '/../uploads/' . $subDir;
    if (!is_dir($targetDir) && !mkdir($targetDir, 0755, true) && !is_dir($targetDir)) {
        return ['ok' => false, 'path' => null, 'error' => 'Unable to prepare upload folder.'];
    }

    $targetPath = $targetDir . DIRECTORY_SEPARATOR . $filename;
    if (!move_uploaded_file($tmpName, $targetPath)) {
        return ['ok' => false, 'path' => null, 'error' => 'Unable to save uploaded file.'];
    }

    return ['ok' => true, 'path' => 'uploads/' . $subDir . '/' . $filename, 'error' => null];
}

function delete_upload_file(?string $storedPath, string $subDir): void
{
    $rel = normalize_upload_path($storedPath);
    if ($rel === null || !str_starts_with($rel, 'uploads/' . $subDir . '/')) {
        return;
    }
    $uploadsDir = realpath(__DIR__ . '/../uploads/' . $subDir);
    if ($uploadsDir === false) {
        return;
    }
    $filename = basename($rel);
    $fullPath = realpath($uploadsDir . DIRECTORY_SEPARATOR . $filename);
    if ($fullPath === false) {
        return;
    }
    if (str_starts_with($fullPath, $uploadsDir . DIRECTORY_SEPARATOR) && is_file($fullPath)) {
        @unlink($fullPath);
    }
}

function table_exists(PDO $pdo, string $table): bool
{
    static $cache = [];
    $key = strtolower($table);
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    try {
        $stmt = $pdo->prepare(
            'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND LOWER(table_name) = ? LIMIT 1'
        );
        $stmt->execute([$key]);
        $cache[$key] = (bool)$stmt->fetchColumn();
    } catch (PDOException $ex) {
        $cache[$key] = false;
    }
    return $cache[$key];
}

function table_has_column(PDO $pdo, string $table, string $column): bool
{
    static $cache = [];
    $t = strtolower($table);
    $c = strtolower($column);
    $key = $t . '.' . $c;
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    try {
        $stmt = $pdo->prepare(
            'SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND LOWER(table_name) = ? AND LOWER(column_name) = ? LIMIT 1'
        );
        $stmt->execute([$t, $c]);
        $cache[$key] = (bool)$stmt->fetchColumn();
    } catch (PDOException $ex) {
        $cache[$key] = false;
    }
    return $cache[$key];
}

function get_submission_parts(array $sub): array
{
    $filePath = null;
    if (array_key_exists('file_path', $sub) && $sub['file_path'] !== null && trim((string)$sub['file_path']) !== '') {
        $norm = normalize_upload_path((string)$sub['file_path']);
        if ($norm !== null && preg_match('#^uploads/assignments/[a-zA-Z0-9._-]+$#', $norm)) {
            $filePath = $norm;
        }
    }

    $hasDedicatedNote = array_key_exists('student_note', $sub) && $sub['student_note'] !== null;
    $hasDedicatedFeedback = array_key_exists('teacher_feedback', $sub) && $sub['teacher_feedback'] !== null;

    if ($filePath !== null || $hasDedicatedNote || $hasDedicatedFeedback) {
        return [
            'file_path' => $filePath,
            'student_note' => $hasDedicatedNote ? trim((string)$sub['student_note']) : '',
            'teacher_feedback' => $hasDedicatedFeedback ? trim((string)$sub['teacher_feedback']) : '',
        ];
    }

    // Legacy fallback: parse single `feedback` column safely.
    $legacy = trim((string)($sub['feedback'] ?? ''));
    if ($legacy === '') {
        return ['file_path' => null, 'student_note' => '', 'teacher_feedback' => ''];
    }

    $teacherFeedback = '';
    $studentPart = $legacy;
    if (preg_match('/(?:^|\n)Teacher feedback:\s*(.*)$/is', $legacy, $tm, PREG_OFFSET_CAPTURE)) {
        $teacherFeedback = trim((string)$tm[1][0]);
        $studentPart = trim(substr($legacy, 0, $tm[0][1]));
    }

    // Only accept File: tokens that normalize to uploads/assignments/<safe-name>.
    if (preg_match_all('/(?:^|\n)File:\s*(\S+)/i', $studentPart, $matches)) {
        foreach ($matches[1] as $candidate) {
            $norm = normalize_upload_path((string)$candidate);
            if ($norm !== null && preg_match('#^uploads/assignments/[a-zA-Z0-9._-]+$#', $norm)) {
                $filePath = $norm;
            }
        }
    }

    $noteOnly = (string)preg_replace('/(?:^|\n)File:\s*\S+/i', '', $studentPart);
    $noteOnly = (string)preg_replace('/^Note:\s*/i', '', trim($noteOnly));

    return [
        'file_path' => $filePath,
        'student_note' => trim($noteOnly),
        'teacher_feedback' => $teacherFeedback,
    ];
}

function is_certificate_eligible(PDO $pdo, int $userId, int $classId): bool
{
    if ($userId <= 0 || $classId <= 0) {
        return false;
    }
    try {
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM enrollments WHERE user_id = ? AND class_id = ? AND LOWER(COALESCE(transaction_status, 'pending')) = 'approved'"
        );
        $stmt->execute([$userId, $classId]);
        if ((int)$stmt->fetchColumn() <= 0) {
            return false;
        }

        $stmt = $pdo->prepare('SELECT COUNT(*) FROM assignments WHERE class_id = ?');
        $stmt->execute([$classId]);
        $totalAssignments = (int)$stmt->fetchColumn();
        if ($totalAssignments <= 0) {
            return false;
        }

        $stmt = $pdo->prepare(
            'SELECT COUNT(*)
             FROM assignments a
             JOIN assignment_submissions s ON s.assignment_id = a.assignment_id AND s.user_id = ?
             WHERE a.class_id = ? AND s.grade IS NOT NULL AND s.grade >= 50'
        );
        $stmt->execute([$userId, $classId]);
        $passedAssignments = (int)$stmt->fetchColumn();

        return $passedAssignments === $totalAssignments;
    } catch (PDOException $ex) {
        error_log('is_certificate_eligible failed: ' . $ex->getMessage());
        return false;
    }
}

function clamp_page(int $page, int $totalPages): int
{
    $totalPages = max(1, $totalPages);
    if ($page < 1) {
        return 1;
    }
    if ($page > $totalPages) {
        return $totalPages;
    }
    return $page;
}

function render_pagination(int $page, int $totalPages, callable $urlBuilder, string $style = 'dashboard'): string
{
    if ($totalPages <= 1) {
        return '';
    }
    $page = clamp_page($page, $totalPages);

    $pages = [1];
    $start = max(2, $page - 1);
    $end = min($totalPages - 1, $page + 1);
    if ($start > 2) {
        $pages[] = '...';
    }
    for ($i = $start; $i <= $end; $i++) {
        $pages[] = $i;
    }
    if ($end < $totalPages - 1) {
        $pages[] = '...';
    }
    if ($totalPages > 1) {
        $pages[] = $totalPages;
    }

    $prev = max(1, $page - 1);
    $next = min($totalPages, $page + 1);

    if ($style === 'tailwind') {
        $html = '<div class="flex flex-wrap justify-center items-center gap-2 mt-8">';
        $prevDisabled = $page <= 1 ? ' opacity-50 pointer-events-none' : '';
        $nextDisabled = $page >= $totalPages ? ' opacity-50 pointer-events-none' : '';
        $html .= '<a class="px-4 py-2 bg-white border border-gray-300 rounded-lg hover:bg-gray-100 transition text-sm' . $prevDisabled . '" href="' . e($urlBuilder($prev)) . '">Prev</a>';
        foreach ($pages as $item) {
            if ($item === '...') {
                $html .= '<span class="px-2 text-gray-500">&hellip;</span>';
            } else {
                $cls = $item === $page
                    ? 'bg-indigo-600 text-white border-indigo-600'
                    : 'bg-white text-gray-700 border-gray-300 hover:bg-indigo-50';
                $html .= '<a class="px-4 py-2 rounded-lg border text-sm ' . $cls . '" href="' . e($urlBuilder((int)$item)) . '">' . (int)$item . '</a>';
            }
        }
        $html .= '<a class="px-4 py-2 bg-white border border-gray-300 rounded-lg hover:bg-gray-100 transition text-sm' . $nextDisabled . '" href="' . e($urlBuilder($next)) . '">Next</a>';
        $html .= '</div>';
        return $html;
    }

    $html = '<div class="pagination">';
    $prevDisabled = $page <= 1 ? ' is-disabled' : '';
    $nextDisabled = $page >= $totalPages ? ' is-disabled' : '';
    $html .= '<a class="page-link' . $prevDisabled . '" href="' . e($urlBuilder($prev)) . '">Prev</a>';
    foreach ($pages as $item) {
        if ($item === '...') {
            $html .= '<span class="page-ellipsis">&hellip;</span>';
        } else {
            $active = $item === $page ? ' is-active' : '';
            $html .= '<a class="page-link' . $active . '" href="' . e($urlBuilder((int)$item)) . '">' . (int)$item . '</a>';
        }
    }
    $html .= '<a class="page-link' . $nextDisabled . '" href="' . e($urlBuilder($next)) . '">Next</a>';
    $html .= '</div>';
    return $html;
}

function csv_safe_cell(mixed $value): string
{
    $str = (string)($value ?? '');
    if ($str !== '' && in_array($str[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
        return "'" . $str;
    }
    return $str;
}

function stream_csv_download(string $filename, array $headers, PDOStatement $stmt, callable $mapper): never
{
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    $safeName = preg_replace('/[^a-zA-Z0-9._-]/', '_', $filename) ?: 'export.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $safeName . '"');
    header('X-Content-Type-Options: nosniff');
    $out = fopen('php://output', 'wb');
    if ($out === false) {
        exit;
    }
    fputcsv($out, array_map('csv_safe_cell', $headers), ',', '"', '\\');
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $cells = $mapper($row);
        fputcsv($out, array_map('csv_safe_cell', $cells), ',', '"', '\\');
    }
    fclose($out);
    exit;
}
