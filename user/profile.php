<?php
require_once __DIR__ . '/../includes/bootstrap.php';

$authUser = require_auth($pdo, null, $basePath);
$userId = (int)$authUser['id'];

try {
    $stmt = $pdo->prepare('SELECT user_id, full_name, phone, email, role, created_at FROM users WHERE user_id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) {
        redirect_to($basePath . '/?login=required');
    }
} catch (PDOException $ex) {
    error_log('Profile fetch failed: ' . $ex->getMessage());
    redirect_to($basePath . '/?login=required');
}

$name = (string)($user['full_name'] ?? '');
$phone = (string)($user['phone'] ?? '');
$email = (string)($user['email'] ?? '');
$role = (string)($user['role'] ?? '');
$createdAt = (string)($user['created_at'] ?? '');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'update_profile') {
    if (!verify_csrf((string)($_POST['csrf_token'] ?? ''))) {
        set_flash('error', 'Session expired. Please try again.');
        redirect_to($basePath . '/user/profile.php');
    }

    $newName = trim(strip_tags((string)($_POST['name'] ?? '')));
    $newPhone = trim(strip_tags((string)($_POST['phone'] ?? '')));

    if (mb_strlen($newName) < 2 || mb_strlen($newName) > 255) {
        set_flash('error', 'Please enter a valid name (2-255 chars).');
        redirect_to($basePath . '/user/profile.php');
    }
    if (!preg_match('/^[0-9+\-()\s]{7,20}$/', $newPhone)) {
        set_flash('error', 'Please enter a valid phone number.');
        redirect_to($basePath . '/user/profile.php');
    }

    try {
        $stmt = $pdo->prepare('UPDATE users SET full_name = ?, phone = ? WHERE user_id = ?');
        $stmt->execute([$newName, $newPhone, $userId]);
        $_SESSION['user']['name'] = $newName;
        $_SESSION['user']['phone'] = $newPhone;
        set_flash('success', 'Profile updated successfully.');
    } catch (PDOException $ex) {
        error_log('Profile update failed: ' . $ex->getMessage());
        set_flash('error', 'Could not update your profile right now.');
    }
    redirect_to($basePath . '/user/profile.php');
}

$passStatus = (string)($_GET['password'] ?? '');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'change_password') {
    if (!verify_csrf((string)($_POST['csrf_token'] ?? ''))) {
        redirect_to($basePath . '/user/profile.php?password=csrf');
    }

    $oldPass = (string)($_POST['old_password'] ?? '');
    $newPass = (string)($_POST['password'] ?? '');
    $confirm = (string)($_POST['password_confirm'] ?? '');

    if ($oldPass === '') {
        redirect_to($basePath . '/user/profile.php?password=missing_old');
    }
    if (!is_strong_password($newPass)) {
        redirect_to($basePath . '/user/profile.php?password=weak');
    }
    if (!hash_equals($newPass, $confirm)) {
        redirect_to($basePath . '/user/profile.php?password=mismatch');
    }

    try {
        $stmt = $pdo->prepare('SELECT password FROM users WHERE user_id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row || !password_verify($oldPass, (string)$row['password'])) {
            redirect_to($basePath . '/user/profile.php?password=old_wrong');
        }

        $hash = password_hash($newPass, PASSWORD_DEFAULT);
        $pdo->prepare('UPDATE users SET password = ? WHERE user_id = ?')->execute([$hash, $userId]);

        session_regenerate_id(true);
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

        redirect_to($basePath . '/user/profile.php?password=success');
    } catch (PDOException $ex) {
        error_log('Password change failed: ' . $ex->getMessage());
        redirect_to($basePath . '/user/profile.php?password=error');
    }
}

$passMsgs = [
    'success' => 'Password updated successfully.',
    'missing_old' => 'Please enter your current password.',
    'old_wrong' => 'Current password is incorrect.',
    'weak' => 'Password must be at least 8 chars and include 1 uppercase, 1 lowercase, and 1 symbol.',
    'mismatch' => 'Passwords do not match.',
    'csrf' => 'Session expired. Please try again.',
    'error' => 'Could not update your password right now.',
];
$passMsg = $passMsgs[$passStatus] ?? '';

include __DIR__ . '/header.php';
?>

<section class="bg-gray-50 py-16 px-6 min-h-screen">
    <div class="max-w-3xl mx-auto">
        <h1 class="text-3xl font-bold text-gray-800 mb-6">Your Profile</h1>

        <div class="bg-white shadow rounded-2xl p-6 mb-6">
            <h2 class="text-xl font-bold text-gray-800 mb-3">Account Info</h2>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 text-sm">
                <div class="p-3 rounded-xl bg-gray-50"><span class="text-gray-500">User ID:</span> <strong><?php echo e($userId); ?></strong></div>
                <div class="p-3 rounded-xl bg-gray-50"><span class="text-gray-500">Role:</span> <strong><?php echo e(ucfirst($role)); ?></strong></div>
                <div class="p-3 rounded-xl bg-gray-50 sm:col-span-2"><span class="text-gray-500">Email:</span> <strong><?php echo e($email); ?></strong></div>
                <div class="p-3 rounded-xl bg-gray-50 sm:col-span-2"><span class="text-gray-500">Created:</span> <strong><?php echo e($createdAt); ?></strong></div>
            </div>
        </div>

        <div class="bg-white shadow rounded-2xl p-6 space-y-4">
            <p class="text-gray-600 text-sm">Update your profile details below.</p>
            <form method="post" action="<?php echo e($basePath . '/user/profile.php'); ?>" class="space-y-4">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="update_profile">
                <div>
                    <label class="block mb-1 font-medium text-gray-700" for="name">Name</label>
                    <input type="text" id="name" name="name" required value="<?php echo e($name); ?>"
                           class="w-full px-4 py-2 border rounded-xl focus:outline-none focus:ring-2 focus:ring-indigo-500">
                </div>
                <div>
                    <label class="block mb-1 font-medium text-gray-700" for="phone">Phone</label>
                    <input type="text" id="phone" name="phone" required value="<?php echo e($phone); ?>"
                           class="w-full px-4 py-2 border rounded-xl focus:outline-none focus:ring-2 focus:ring-indigo-500">
                </div>
                <div>
                    <label class="block mb-1 font-medium text-gray-700" for="email">Email (read-only)</label>
                    <input type="email" id="email" value="<?php echo e($email); ?>"
                           class="w-full px-4 py-2 border rounded-xl bg-gray-100 cursor-not-allowed" readonly>
                </div>
                <div class="flex flex-wrap gap-3">
                    <button type="submit" class="bg-indigo-600 text-white px-6 py-3 rounded-xl font-semibold hover:bg-indigo-700 transition">Save Changes</button>
                    <button type="button" id="open-password-modal" class="border border-indigo-600 text-indigo-600 px-6 py-3 rounded-xl font-semibold hover:bg-indigo-50 transition">Change Password</button>
                </div>
            </form>
        </div>
    </div>
</section>

<!-- Password Modal -->
<div id="password-modal" class="fixed inset-0 bg-black bg-opacity-50 hidden justify-center items-center z-50">
    <div class="bg-white rounded-2xl w-96 p-6 relative">
        <button type="button" onclick="toggleModal('password-modal')" class="absolute top-4 right-4 text-gray-500 hover:text-gray-800 text-xl" aria-label="Close">&times;</button>
        <h2 class="text-2xl font-bold mb-4 text-indigo-600">Change Password</h2>

        <?php if ($passMsg !== ''): ?>
            <div class="mb-3 px-4 py-2 rounded text-sm <?php echo $passStatus === 'success' ? 'bg-green-100 text-green-700' : 'bg-red-100 text-red-700'; ?>">
                <?php echo e($passMsg); ?>
            </div>
        <?php endif; ?>

        <form method="post" action="<?php echo e($basePath . '/user/profile.php'); ?>" class="space-y-3">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="change_password">
            <div>
                <label class="block mb-1 font-medium text-gray-700" for="old_password">Current Password</label>
                <input type="password" id="old_password" name="old_password" autocomplete="current-password" required
                       class="w-full px-4 py-2 border rounded-xl focus:outline-none focus:ring-2 focus:ring-indigo-500">
            </div>
            <div>
                <label class="block mb-1 font-medium text-gray-700" for="password">New Password</label>
                <input type="password" id="password" name="password" autocomplete="new-password" required
                       class="w-full px-4 py-2 border rounded-xl focus:outline-none focus:ring-2 focus:ring-indigo-500">
                <p class="text-xs text-gray-500 mt-1">Min 8 chars with uppercase, lowercase, and symbol.</p>
            </div>
            <div>
                <label class="block mb-1 font-medium text-gray-700" for="password_confirm">Confirm Password</label>
                <input type="password" id="password_confirm" name="password_confirm" autocomplete="new-password" required
                       class="w-full px-4 py-2 border rounded-xl focus:outline-none focus:ring-2 focus:ring-indigo-500">
            </div>
            <button type="submit" class="w-full bg-indigo-600 text-white py-2 rounded-xl hover:bg-indigo-700 transition">Update Password</button>
        </form>
    </div>
</div>

<script>
(function () {
    var openPass = document.getElementById('open-password-modal');
    if (openPass) {
        openPass.addEventListener('click', function (ev) {
            ev.preventDefault();
            ensureModalOpen('password-modal');
        });
    }
    var passStatus = <?php echo json_encode($passStatus); ?>;
    if (passStatus) {
        document.addEventListener('DOMContentLoaded', function () {
            ensureModalOpen('password-modal');
        });
    }
})();
</script>

<?php include __DIR__ . '/footer.php'; ?>
