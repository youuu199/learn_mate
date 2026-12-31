<?php
if (!defined('LM_APP')) {
    http_response_code(403);
    exit('Forbidden');
}
$pageTitle = $pageTitle ?? 'Teacher Dashboard';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php echo e($pageTitle); ?></title>
    <link rel="stylesheet" href="<?php echo e($basePath . '/assets/css/dashboard.css'); ?>">
</head>
<body class="theme-teacher">
    <div class="topbar">
        <div class="brand">Teacher Dashboard</div>
        <div><?php echo e($_SESSION['user']['name'] ?? ''); ?></div>
    </div>
    <div class="layout">
