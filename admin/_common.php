<?php
require_once __DIR__ . '/../includes/bootstrap.php';

$currentUser = require_auth($pdo, 'admin', $basePath);
$adminId = (int)$currentUser['id'];
