<?php
if (!defined('LM_APP')) {
    http_response_code(403);
    exit('Forbidden');
}
$scriptName = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
$currentPath = strtok($scriptName, '?') ?: '';

$links = [
    ['label' => 'Dashboard', 'path' => '/admin/index.php'],
    ['label' => 'Users', 'path' => '/admin/users.php'],
    ['label' => 'Classes', 'path' => '/admin/classes.php'],
    ['label' => 'Enrollments', 'path' => '/admin/enrollments.php'],
    ['label' => 'Content Oversight', 'path' => '/admin/content.php'],
    ['label' => 'Messages', 'path' => '/admin/messages.php'],
    ['label' => 'Reports', 'path' => '/admin/reports.php'],
];

$activeLink = '';
foreach ($links as $link) {
    $full = $basePath . $link['path'];
    if ($currentPath === $full) {
        $activeLink = $link['path'];
        break;
    }
}
?>
<aside class="sidebar">
    <?php foreach ($links as $link): ?>
        <?php $isActive = ($activeLink === $link['path']); ?>
        <a class="<?php echo $isActive ? 'active' : ''; ?>" href="<?php echo e($basePath . $link['path']); ?>">
            <?php echo e($link['label']); ?>
        </a>
    <?php endforeach; ?>
    <form method="post" action="<?php echo e($basePath . '/logout.php'); ?>" style="margin:0;">
        <?php echo csrf_field(); ?>
        <button type="submit" class="logout-btn">Logout</button>
    </form>
</aside>
