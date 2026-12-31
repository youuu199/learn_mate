<?php
require_once __DIR__ . '/includes/bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    redirect_to($basePath . '/?login=open');
}

$email = strtolower(trim((string)($_POST['email'] ?? '')));
$password = (string)($_POST['password'] ?? '');
$csrf = (string)($_POST['csrf_token'] ?? '');
$ip = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');

// Never persist plaintext passwords in session.
$oldLoginPayload = [
    'email' => $email,
];

if (!verify_csrf($csrf)) {
    $_SESSION['old_login'] = $oldLoginPayload;
    redirect_to($basePath . '/?login=csrf');
}

if ($email === '' || $password === '') {
    $_SESSION['old_login'] = $oldLoginPayload;
    redirect_to($basePath . '/?login=missing');
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $_SESSION['old_login'] = $oldLoginPayload;
    redirect_to($basePath . '/?login=invalid');
}

if (login_rate_limited($email, $ip)) {
    $_SESSION['old_login'] = $oldLoginPayload;
    redirect_to($basePath . '/?login=locked');
}

try {
    $stmt = $pdo->prepare('SELECT user_id, full_name, email, phone, password, role FROM users WHERE email = ? LIMIT 1');
    $stmt->execute([$email]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $ex) {
    error_log('Login query failed: ' . $ex->getMessage());
    $_SESSION['old_login'] = $oldLoginPayload;
    redirect_to($basePath . '/?login=invalid');
}

// Generic failure message prevents account enumeration.
if (!$user || !password_verify($password, (string)$user['password'])) {
    login_record_failure($email, $ip);
    $_SESSION['old_login'] = $oldLoginPayload;
    redirect_to($basePath . '/?login=invalid');
}

$role = strtolower((string)($user['role'] ?? 'student'));

session_regenerate_id(true);
$_SESSION['user'] = [
    'id' => (int)$user['user_id'],
    'name' => (string)$user['full_name'],
    'email' => (string)$user['email'],
    'phone' => (string)($user['phone'] ?? ''),
    'role' => $role,
];
$_SESSION['csrf_token'] = bin2hex(random_bytes(32));
set_flash('success', 'Login successful.');
login_clear_failures($email, $ip);
unset($_SESSION['old_login']);

if ($role === 'admin') {
    redirect_to($basePath . '/admin/');
}
if ($role === 'teacher') {
    redirect_to($basePath . '/teacher/');
}
redirect_to($basePath . '/index.php');
