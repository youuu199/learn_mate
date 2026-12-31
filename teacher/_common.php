<?php
require_once __DIR__ . '/../includes/bootstrap.php';

$currentUser = require_auth($pdo, 'teacher', $basePath);
$teacherId = (int)$currentUser['id'];
