<?php
if (!defined('LM_APP')) {
    require_once __DIR__ . '/../includes/bootstrap.php';
}
$currentPath = rtrim(str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? '')), '/');

if (!function_exists('nav_active')) {
    function nav_active(string $path, string $basePath, string $currentPath): string
    {
        $target = $basePath . $path;
        if ($target === $currentPath) {
            return 'active';
        }
        if ($path === '/user/courses.php' && $currentPath === $basePath . '/user/course-detail.php') {
            return 'active';
        }
        if ($path === '/index.php' && ($currentPath === $basePath || $currentPath === $basePath . '/')) {
            return 'active';
        }
        return '';
    }
}

$oldRegister = $_SESSION['old_register'] ?? [];
unset($_SESSION['old_register']);
$oldLogin = $_SESSION['old_login'] ?? [];
unset($_SESSION['old_login']);

$headerFlash = get_flash();
$userRole = strtolower((string)($_SESSION['user']['role'] ?? ''));
$dashboardLink = $basePath . '/user/my-learning.php';
$dashboardLabel = 'My Learning';
if ($userRole === 'admin') {
    $dashboardLink = $basePath . '/admin/index.php';
    $dashboardLabel = 'Admin Dashboard';
} elseif ($userRole === 'teacher') {
    $dashboardLink = $basePath . '/teacher/index.php';
    $dashboardLabel = 'Teacher Dashboard';
}
?>
<!DOCTYPE html>
<html lang="en" class="scroll-smooth">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Learn Mate - Empower Your Learning</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <style>
        .active {
            color: #4f46e5;
            font-weight: bold;
        }
    </style>
</head>

<body class="bg-gray-50 text-gray-800">

    <!-- Login Modal -->
    <div id="login-modal" class="fixed inset-0 bg-black bg-opacity-50 hidden justify-center items-center z-50">
        <div class="bg-white rounded-2xl w-96 p-6 relative">
            <button type="button" onclick="toggleModal('login-modal')" class="absolute top-4 right-4 text-gray-500 hover:text-gray-800 text-xl" aria-label="Close login modal">&times;</button>
            <h2 class="text-2xl font-bold mb-4 text-indigo-600">Login</h2>
            <form class="space-y-4" method="post" action="<?php echo e($basePath . '/login.php'); ?>">
                <?php echo csrf_field(); ?>
                <input type="email" name="email" placeholder="Email" value="<?php echo e($oldLogin['email'] ?? ''); ?>" required class="w-full px-4 py-2 border rounded-lg focus:outline-none focus:ring-2 focus:ring-indigo-500">
                <input type="password" name="password" placeholder="Password" autocomplete="current-password" required class="w-full px-4 py-2 border rounded-lg focus:outline-none focus:ring-2 focus:ring-indigo-500">
                <button type="submit" class="w-full bg-indigo-600 text-white py-2 rounded-xl hover:bg-indigo-700 transition">Login</button>
            </form>
            <p class="mt-4 text-gray-500 text-sm">Don't have an account? <button type="button" class="text-indigo-600 underline" onclick="toggleModal('login-modal'); toggleModal('register-modal')">Sign Up</button></p>
        </div>
    </div>

    <!-- Register Modal -->
    <div id="register-modal" class="fixed inset-0 bg-black bg-opacity-50 hidden justify-center items-center z-50">
        <div class="bg-white rounded-2xl w-96 p-6 relative">
            <button type="button" onclick="toggleModal('register-modal')" class="absolute top-4 right-4 text-gray-500 hover:text-gray-800 text-xl" aria-label="Close register modal">&times;</button>
            <h2 class="text-2xl font-bold mb-4 text-indigo-600">Sign Up</h2>
            <form id="register-form" class="space-y-4" method="post" action="<?php echo e($basePath . '/register.php'); ?>">
                <?php echo csrf_field(); ?>
                <input type="text" name="name" placeholder="Full Name" value="<?php echo e($oldRegister['name'] ?? ''); ?>" required class="w-full px-4 py-2 border rounded-lg focus:outline-none focus:ring-2 focus:ring-indigo-500">
                <input type="tel" name="phone" placeholder="Phone" value="<?php echo e($oldRegister['phone'] ?? ''); ?>" required class="w-full px-4 py-2 border rounded-lg focus:outline-none focus:ring-2 focus:ring-indigo-500">
                <input type="email" name="email" placeholder="Email" value="<?php echo e($oldRegister['email'] ?? ''); ?>" required class="w-full px-4 py-2 border rounded-lg focus:outline-none focus:ring-2 focus:ring-indigo-500">
                <div class="relative">
                    <input id="register-password" type="password" name="password" placeholder="Password" autocomplete="new-password" required class="w-full px-4 py-2 border rounded-lg focus:outline-none focus:ring-2 focus:ring-indigo-500 pr-12">
                    <button type="button" class="toggle-pass absolute right-3 top-1/2 -translate-y-1/2 text-sm text-gray-500 hover:text-gray-700" data-target="register-password">Show</button>
                </div>
                <div class="relative">
                    <input id="register-confirm-password" type="password" name="confirm_password" placeholder="Confirm Password" autocomplete="new-password" required class="w-full px-4 py-2 border rounded-lg focus:outline-none focus:ring-2 focus:ring-indigo-500 pr-12">
                    <button type="button" class="toggle-pass absolute right-3 top-1/2 -translate-y-1/2 text-sm text-gray-500 hover:text-gray-700" data-target="register-confirm-password">Show</button>
                </div>
                <button type="submit" class="w-full bg-indigo-600 text-white py-2 rounded-xl hover:bg-indigo-700 transition">Sign Up</button>
            </form>
            <p class="mt-4 text-gray-500 text-sm">Already have an account? <button type="button" class="text-indigo-600 underline" onclick="toggleModal('register-modal'); toggleModal('login-modal')">Login</button></p>
        </div>
    </div>

    <!-- Navbar -->
    <header class="sticky top-0 bg-white shadow-md z-50">
        <nav class="max-w-7xl mx-auto flex justify-between items-center px-6 py-2">
            <!-- Logo -->
            <a href="<?php echo e($basePath . '/index.php'); ?>" class="flex items-center space-x-2">
                <img src="<?php echo e($basePath . '/images/LearnMate_Logo.png'); ?>" alt="LearnMate Logo" class="w-20 h-20 object-contain">
                <span class="text-xl md:text-2xl font-bold text-indigo-600 hidden sm:inline">Learn<span class="text-pink-500">Mate</span></span>
            </a>

            <!-- Mobile Menu Button -->
            <button type="button" id="menu-toggle" class="md:hidden text-3xl text-indigo-600 focus:outline-none" aria-label="Toggle menu">&#9776;</button>

            <!-- Desktop Menu -->
            <ul id="desktop-menu" class="hidden md:flex space-x-8 font-medium">
                <li><a href="<?php echo e($basePath . '/index.php'); ?>" class="hover:text-indigo-600 <?php echo e(nav_active('/index.php', $basePath, $currentPath)); ?>">Home</a></li>
                <li><a href="<?php echo e($basePath . '/user/courses.php'); ?>" class="hover:text-indigo-600 <?php echo e(nav_active('/user/courses.php', $basePath, $currentPath)); ?>">Courses</a></li>
                <li><a href="<?php echo e($basePath . '/user/instructors.php'); ?>" class="hover:text-indigo-600 <?php echo e(nav_active('/user/instructors.php', $basePath, $currentPath)); ?>">Instructors</a></li>
                <li><a href="<?php echo e($basePath . '/user/about.php'); ?>" class="hover:text-indigo-600 <?php echo e(nav_active('/user/about.php', $basePath, $currentPath)); ?>">About</a></li>
                <li><a href="<?php echo e($basePath . '/user/contact.php'); ?>" class="hover:text-indigo-600 <?php echo e(nav_active('/user/contact.php', $basePath, $currentPath)); ?>">Contact</a></li>
            </ul>

            <!-- Auth / Profile Area (desktop) -->
            <div class="hidden md:flex items-center space-x-4 justify-center">
                <?php if (!empty($_SESSION['user'])): ?>
                <div class="relative">
                    <div class="group">
                        <button type="button" class="flex items-center gap-3 bg-white border border-gray-100 px-3 py-1 rounded-full hover:shadow-md focus:outline-none">
                            <svg xmlns="http://www.w3.org/2000/svg" class="w-8 h-8 text-indigo-600" viewBox="0 0 24 24" fill="currentColor">
                                <path d="M12 12c2.761 0 5-2.239 5-5s-2.239-5-5-5-5 2.239-5 5 2.239 5 5 5zm0 2c-3.314 0-10 1.657-10 5v1h20v-1c0-3.343-6.686-5-10-5z"/>
                            </svg>
                            <span class="text-gray-700 font-medium hidden sm:inline"><?php echo e($_SESSION['user']['name'] ?? ''); ?></span>
                            <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 text-gray-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
                            </svg>
                        </button>

                        <div class="absolute right-0 mt-2 w-48 bg-white rounded-xl shadow-lg opacity-0 invisible group-hover:opacity-100 group-hover:visible transform transition-all duration-150">
                            <a href="<?php echo e($basePath . '/user/profile.php'); ?>" class="block px-4 py-2 text-gray-700 hover:bg-gray-100">Profile</a>
                            <a href="<?php echo e($dashboardLink); ?>" class="block px-4 py-2 text-gray-700 hover:bg-gray-100"><?php echo e($dashboardLabel); ?></a>
                            <?php if ($userRole === 'student'): ?>
                                <a href="<?php echo e($basePath . '/user/certificates.php'); ?>" class="block px-4 py-2 text-gray-700 hover:bg-gray-100">Certificates</a>
                            <?php endif; ?>
                            <div class="border-t border-gray-100"></div>
                            <form method="post" action="<?php echo e($basePath . '/logout.php'); ?>">
                                <?php echo csrf_field(); ?>
                                <button type="submit" class="w-full text-left px-4 py-2 text-gray-700 hover:bg-gray-100 rounded-b-xl">Logout</button>
                            </form>
                        </div>
                    </div>
                </div>
                <?php else: ?>
                <div class="flex space-x-4 justify-center items-center">
                    <button type="button" onclick="toggleModal('login-modal')" class="text-gray-600 hover:text-indigo-600 font-medium">Login</button>
                    <button type="button" onclick="toggleModal('register-modal')" class="bg-indigo-600 text-white px-4 py-2 rounded-xl font-semibold hover:bg-indigo-700 transition">Sign Up</button>
                </div>
                <?php endif; ?>
            </div>
        </nav>

        <!-- Mobile Dropdown Menu -->
        <div id="mobile-menu" class="hidden bg-white border-t md:hidden">
            <ul class="flex flex-col space-y-2 py-4 px-6">
                <li><a href="<?php echo e($basePath . '/index.php'); ?>" class="block hover:text-indigo-600 <?php echo e(nav_active('/index.php', $basePath, $currentPath)); ?>">Home</a></li>
                <li><a href="<?php echo e($basePath . '/user/courses.php'); ?>" class="block hover:text-indigo-600 <?php echo e(nav_active('/user/courses.php', $basePath, $currentPath)); ?>">Courses</a></li>
                <li><a href="<?php echo e($basePath . '/user/instructors.php'); ?>" class="block hover:text-indigo-600 <?php echo e(nav_active('/user/instructors.php', $basePath, $currentPath)); ?>">Instructors</a></li>
                <li><a href="<?php echo e($basePath . '/user/about.php'); ?>" class="block hover:text-indigo-600 <?php echo e(nav_active('/user/about.php', $basePath, $currentPath)); ?>">About</a></li>
                <li><a href="<?php echo e($basePath . '/user/contact.php'); ?>" class="block hover:text-indigo-600 <?php echo e(nav_active('/user/contact.php', $basePath, $currentPath)); ?>">Contact</a></li>

                <?php if (!empty($_SESSION['user'])): ?>
                <li class="px-2 py-3 border-b border-gray-100 flex items-center gap-3">
                    <svg xmlns="http://www.w3.org/2000/svg" class="w-10 h-10 text-indigo-600" viewBox="0 0 24 24" fill="currentColor">
                        <path d="M12 12c2.761 0 5-2.239 5-5s-2.239-5-5-5-5 2.239-5 5 2.239 5 5 5zm0 2c-3.314 0-10 1.657-10 5v1h20v-1c0-3.343-6.686-5-10-5z"/>
                    </svg>
                    <span class="block font-medium text-gray-800"><?php echo e($_SESSION['user']['name'] ?? ''); ?></span>
                </li>
                <li><a href="<?php echo e($basePath . '/user/profile.php'); ?>" class="block px-4 py-2 text-gray-700 hover:bg-gray-100">Profile</a></li>
                <li><a href="<?php echo e($dashboardLink); ?>" class="block px-4 py-2 text-gray-700 hover:bg-gray-100"><?php echo e($dashboardLabel); ?></a></li>
                <?php if ($userRole === 'student'): ?>
                    <li><a href="<?php echo e($basePath . '/user/certificates.php'); ?>" class="block px-4 py-2 text-gray-700 hover:bg-gray-100">Certificates</a></li>
                <?php endif; ?>
                <li class="border-t border-gray-100"></li>
                <li>
                    <form method="post" action="<?php echo e($basePath . '/logout.php'); ?>">
                        <?php echo csrf_field(); ?>
                        <button type="submit" class="w-full text-left px-4 py-2 text-gray-700 hover:bg-gray-100">Logout</button>
                    </form>
                </li>
                <?php else: ?>
                <li><button type="button" onclick="toggleModal('login-modal')" class="block text-gray-600 hover:text-indigo-600 font-medium text-left">Login</button></li>
                <li><button type="button" onclick="toggleModal('register-modal')" class="block bg-indigo-600 text-white px-4 py-2 rounded-xl font-semibold hover:bg-indigo-700 transition text-center w-full">Sign Up</button></li>
                <?php endif; ?>
            </ul>
        </div>
    </header>

<?php if ($headerFlash): ?>
    <div id="flash-alert" class="mt-4 flex justify-center transition-opacity duration-300 opacity-100 relative z-50 px-4">
        <div class="inline-flex rounded-xl px-4 py-3 shadow-md border <?php echo $headerFlash['type'] === 'success' ? 'bg-green-50 border-green-200 text-green-800' : 'bg-red-50 border-red-200 text-red-800'; ?>">
            <?php echo e($headerFlash['message']); ?>
        </div>
    </div>
<?php endif; ?>
