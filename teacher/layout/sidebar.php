<?php
if (!defined('LM_APP')) {
    http_response_code(403);
    exit('Forbidden');
}
$scriptName = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
$currentPath = strtok($scriptName, '?') ?: '';

$links = [
    ['label' => 'Dashboard', 'path' => '/teacher/index.php'],
    ['label' => 'Classes', 'path' => '/teacher/manage-class.php', 'also' => ['/teacher/class-manage.php']],
    ['label' => 'Enroll Requests', 'path' => '/teacher/enroll-requests.php'],
    ['label' => 'Assignments', 'path' => '/teacher/assignments.php'],
    ['label' => 'Assignment Submissions', 'path' => '/teacher/assignment-requests.php'],
    ['label' => 'Quizzes', 'path' => '/teacher/quizzes.php'],
    ['label' => 'Learning Materials', 'path' => '/teacher/materials.php'],
    ['label' => 'Lessons', 'path' => '/teacher/lessons.php'],
    ['label' => 'Announcements', 'path' => '/teacher/announcements.php'],
    ['label' => 'Reports', 'path' => '/teacher/reports.php'],
    ['label' => 'Chats', 'path' => '/teacher/messages.php'],
];

$activeLink = '';
foreach ($links as $link) {
    $candidates = array_merge([$link['path']], $link['also'] ?? []);
    foreach ($candidates as $cand) {
        if ($currentPath === $basePath . $cand) {
            $activeLink = $link['path'];
            break 2;
        }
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
