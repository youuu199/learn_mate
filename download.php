<?php
require_once __DIR__ . '/includes/bootstrap.php';

$user = require_auth($pdo, null, $basePath);
$userId = (int)$user['id'];
$role = strtolower((string)$user['role']);

$requestedPath = (string)($_GET['path'] ?? '');
$relPath = normalize_upload_path($requestedPath);

if ($relPath === null || !preg_match('#^uploads/(transactions|assignments|certificates|materials)/([a-zA-Z0-9._-]+)$#', $relPath, $m)) {
    http_response_code(400);
    exit('Invalid file path.');
}

$type = $m[1];
$filename = $m[2];

$allowed = false;

try {
    if ($role === 'admin') {
        $allowed = true;
    } elseif ($type === 'transactions') {
        $candidates = [$relPath, '/' . $relPath, '/LearnMate/' . $relPath, '/learn-mate/' . $relPath];
        $ph = implode(',', array_fill(0, count($candidates), '?'));
        if ($role === 'student') {
            $stmt = $pdo->prepare("SELECT 1 FROM enrollments WHERE user_id = ? AND transaction_screenshot IN ($ph) LIMIT 1");
            $stmt->execute(array_merge([$userId], $candidates));
            $allowed = (bool)$stmt->fetchColumn();
        } elseif ($role === 'teacher') {
            $stmt = $pdo->prepare(
                "SELECT 1 FROM enrollments e
                 JOIN classes c ON c.class_id = e.class_id
                 WHERE c.main_teacher_id = ? AND e.transaction_screenshot IN ($ph)
                 LIMIT 1"
            );
            $stmt->execute(array_merge([$userId], $candidates));
            $allowed = (bool)$stmt->fetchColumn();
        }
    } elseif ($type === 'assignments') {
        $hasFilePathCol = table_has_column($pdo, 'assignment_submissions', 'file_path');
        $likePattern = '%' . $relPath . '%';
        if ($role === 'student') {
            if ($hasFilePathCol) {
                $stmt = $pdo->prepare(
                    'SELECT 1 FROM assignment_submissions
                     WHERE user_id = ? AND (file_path = ? OR feedback LIKE ?)
                     LIMIT 1'
                );
                $stmt->execute([$userId, $relPath, $likePattern]);
            } else {
                $stmt = $pdo->prepare(
                    'SELECT 1 FROM assignment_submissions
                     WHERE user_id = ? AND feedback LIKE ?
                     LIMIT 1'
                );
                $stmt->execute([$userId, $likePattern]);
            }
            $allowed = (bool)$stmt->fetchColumn();
        } elseif ($role === 'teacher') {
            if ($hasFilePathCol) {
                $stmt = $pdo->prepare(
                    'SELECT 1 FROM assignment_submissions s
                     JOIN assignments a ON a.assignment_id = s.assignment_id
                     JOIN classes c ON c.class_id = a.class_id
                     WHERE c.main_teacher_id = ? AND (s.file_path = ? OR s.feedback LIKE ?)
                     LIMIT 1'
                );
                $stmt->execute([$userId, $relPath, $likePattern]);
            } else {
                $stmt = $pdo->prepare(
                    'SELECT 1 FROM assignment_submissions s
                     JOIN assignments a ON a.assignment_id = s.assignment_id
                     JOIN classes c ON c.class_id = a.class_id
                     WHERE c.main_teacher_id = ? AND s.feedback LIKE ?
                     LIMIT 1'
                );
                $stmt->execute([$userId, $likePattern]);
            }
            $allowed = (bool)$stmt->fetchColumn();
        }
    } elseif ($type === 'certificates') {
        if ($role === 'student') {
            $candidates = [$relPath, '/' . $relPath, '/LearnMate/' . $relPath, '/learn-mate/' . $relPath];
            $ph = implode(',', array_fill(0, count($candidates), '?'));
            $stmt = $pdo->prepare("SELECT 1 FROM certificates WHERE user_id = ? AND certificate_url IN ($ph) LIMIT 1");
            $stmt->execute(array_merge([$userId], $candidates));
            $allowed = (bool)$stmt->fetchColumn();
        }
    } elseif ($type === 'materials') {
        $candidates = [$relPath, '/' . $relPath, '/LearnMate/' . $relPath, '/learn-mate/' . $relPath];
        $ph = implode(',', array_fill(0, count($candidates), '?'));
        if ($role === 'teacher') {
            $stmt = $pdo->prepare(
                "SELECT 1 FROM learning_materials m
                 JOIN classes c ON c.class_id = m.class_id
                 WHERE c.main_teacher_id = ? AND m.file_url IN ($ph)
                 LIMIT 1"
            );
            $stmt->execute(array_merge([$userId], $candidates));
            $allowed = (bool)$stmt->fetchColumn();
        } elseif ($role === 'student') {
            $stmt = $pdo->prepare(
                "SELECT 1 FROM learning_materials m
                 JOIN enrollments e ON e.class_id = m.class_id
                 WHERE e.user_id = ?
                   AND LOWER(COALESCE(e.transaction_status, 'pending')) = 'approved'
                   AND m.file_url IN ($ph)
                 LIMIT 1"
            );
            $stmt->execute(array_merge([$userId], $candidates));
            $allowed = (bool)$stmt->fetchColumn();
        }
    }
} catch (PDOException $ex) {
    error_log('Download auth check failed: ' . $ex->getMessage());
    http_response_code(500);
    exit('Unable to process download.');
}

if (!$allowed) {
    http_response_code(403);
    exit('Access denied.');
}

$baseDir = realpath(__DIR__ . '/uploads/' . $type);
if ($baseDir === false) {
    http_response_code(404);
    exit('File not found.');
}

$fullPath = realpath($baseDir . DIRECTORY_SEPARATOR . $filename);
if ($fullPath === false || !str_starts_with($fullPath, $baseDir . DIRECTORY_SEPARATOR) || !is_file($fullPath)) {
    http_response_code(404);
    exit('File not found.');
}

$mime = 'application/octet-stream';
if (function_exists('finfo_open')) {
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    if ($finfo !== false) {
        $detected = finfo_file($finfo, $fullPath);
        if (is_string($detected) && $detected !== '') {
            $mime = $detected;
        }
        finfo_close($finfo);
    }
}

$inlineTypes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'application/pdf'];
$disposition = in_array(strtolower($mime), $inlineTypes, true) ? 'inline' : 'attachment';

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($fullPath));
header('Content-Disposition: ' . $disposition . '; filename="' . addslashes($filename) . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, max-age=0');

readfile($fullPath);
exit;
