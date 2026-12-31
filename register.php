<?php
require_once __DIR__ . '/includes/bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    redirect_to($basePath . '/?register=open');
}

$name = trim(strip_tags((string)($_POST['name'] ?? '')));
$phone = trim(strip_tags((string)($_POST['phone'] ?? '')));
$email = strtolower(trim((string)($_POST['email'] ?? '')));
$password = (string)($_POST['password'] ?? '');
$confirmPassword = (string)($_POST['confirm_password'] ?? '');
$csrf = (string)($_POST['csrf_token'] ?? '');

// Never persist plaintext passwords in session.
$oldRegisterPayload = [
    'name' => $name,
    'phone' => $phone,
    'email' => $email,
];

if (!verify_csrf($csrf)) {
    $_SESSION['old_register'] = $oldRegisterPayload;
    redirect_to($basePath . '/?register=csrf');
}

if ($name === '' || $phone === '' || $email === '' || $password === '' || $confirmPassword === '') {
    $_SESSION['old_register'] = $oldRegisterPayload;
    redirect_to($basePath . '/?register=missing');
}

if (mb_strlen($name) < 2 || mb_strlen($name) > 255) {
    $_SESSION['old_register'] = $oldRegisterPayload;
    redirect_to($basePath . '/?register=invalid_name');
}

if (!preg_match('/^[0-9+\-()\s]{7,20}$/', $phone)) {
    $_SESSION['old_register'] = $oldRegisterPayload;
    redirect_to($basePath . '/?register=invalid_phone');
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $_SESSION['old_register'] = $oldRegisterPayload;
    redirect_to($basePath . '/?register=invalid_email');
}

if (!is_strong_password($password)) {
    $_SESSION['old_register'] = $oldRegisterPayload;
    redirect_to($basePath . '/?register=weak_password');
}

if (!hash_equals($password, $confirmPassword)) {
    $_SESSION['old_register'] = $oldRegisterPayload;
    redirect_to($basePath . '/?register=password_mismatch');
}

try {
    $stmt = $pdo->prepare('SELECT user_id FROM users WHERE email = ? LIMIT 1');
    $stmt->execute([$email]);
    if ($stmt->fetch()) {
        $_SESSION['old_register'] = $oldRegisterPayload;
        redirect_to($basePath . '/?register=exists');
    }

    $hash = password_hash($password, PASSWORD_DEFAULT);
    $stmt = $pdo->prepare('INSERT INTO users (full_name, phone, email, password, role) VALUES (?, ?, ?, ?, ?)');
    $stmt->execute([$name, $phone, $email, $hash, 'student']);
} catch (PDOException $ex) {
    error_log('Registration insert failed: ' . $ex->getMessage());
    $_SESSION['old_register'] = $oldRegisterPayload;
    redirect_to($basePath . '/?register=error');
}

unset($_SESSION['old_register']);
redirect_to($basePath . '/?login=open&register=success');
