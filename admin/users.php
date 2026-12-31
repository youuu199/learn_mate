<?php
require_once __DIR__ . '/_common.php';

$pageTitle = 'Users';

$roleFilter = (string)($_GET['role'] ?? '');
if (!in_array($roleFilter, ['', 'admin', 'teacher', 'student'], true)) {
    $roleFilter = '';
}
$search = trim((string)($_GET['search'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 10;
$loadError = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'update_role') {
    $redirectUrl = $basePath . '/admin/users.php?' . http_build_query([
        'role' => $roleFilter,
        'search' => $search,
        'page' => $page,
    ]);

    if (!verify_csrf((string)($_POST['csrf_token'] ?? ''))) {
        set_flash('error', 'Invalid or expired security token. Please try again.');
        redirect_to($redirectUrl);
    }

    $userId = (int)($_POST['user_id'] ?? 0);
    $newRole = strtolower((string)($_POST['new_role'] ?? ''));
    $allowedRoles = ['admin', 'teacher', 'student'];

    if ($userId === $adminId) {
        set_flash('error', 'You cannot change your own role.');
        redirect_to($redirectUrl);
    }
    if ($userId <= 0 || !in_array($newRole, $allowedRoles, true)) {
        set_flash('error', 'Invalid role or user.');
        redirect_to($redirectUrl);
    }

    try {
        $stmt = $pdo->prepare('SELECT user_id, role FROM users WHERE user_id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $target = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$target) {
            set_flash('error', 'User not found.');
            redirect_to($redirectUrl);
        }

        if (strtolower((string)$target['role']) === 'teacher' && $newRole !== 'teacher') {
            $classCheck = $pdo->prepare('SELECT COUNT(*) FROM classes WHERE main_teacher_id = ?');
            $classCheck->execute([$userId]);
            $ownedCount = (int)$classCheck->fetchColumn();
            if ($ownedCount > 0) {
                set_flash('error', 'Cannot change role: this teacher owns ' . $ownedCount . ' class(es). Reassign them first.');
                redirect_to($redirectUrl);
            }
        }

        $upd = $pdo->prepare('UPDATE users SET role = ? WHERE user_id = ?');
        $upd->execute([$newRole, $userId]);
        set_flash('success', 'Role updated.');
        redirect_to($redirectUrl);
    } catch (PDOException $ex) {
        error_log('Admin update role failed: ' . $ex->getMessage());
        set_flash('error', 'Unable to update role.');
        redirect_to($redirectUrl);
    }
}

$flash = get_flash();

$counts = ['all' => 0, 'admin' => 0, 'teacher' => 0, 'student' => 0];
try {
    $row = $pdo->query(
        "SELECT
            COUNT(*) AS total,
            COALESCE(SUM(role = 'admin'), 0) AS admin_count,
            COALESCE(SUM(role = 'teacher'), 0) AS teacher_count,
            COALESCE(SUM(role = 'student'), 0) AS student_count
         FROM users"
    )->fetch(PDO::FETCH_ASSOC);
    $counts['all'] = (int)($row['total'] ?? 0);
    $counts['admin'] = (int)($row['admin_count'] ?? 0);
    $counts['teacher'] = (int)($row['teacher_count'] ?? 0);
    $counts['student'] = (int)($row['student_count'] ?? 0);
} catch (PDOException $ex) {
    error_log('Admin user counts failed: ' . $ex->getMessage());
}

$users = [];
$totalRows = 0;
$totalPages = 1;
try {
    $where = [];
    $params = [];
    if ($roleFilter !== '') {
        $where[] = 'u.role = :role';
        $params[':role'] = $roleFilter;
    }
    if ($search !== '') {
        $where[] = '(u.email LIKE :s1 OR u.full_name LIKE :s2 OR COALESCE(u.phone, "") LIKE :s3)';
        $like = '%' . $search . '%';
        $params[':s1'] = $like;
        $params[':s2'] = $like;
        $params[':s3'] = $like;
    }
    $whereSql = $where ? (' WHERE ' . implode(' AND ', $where)) : '';

    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM users u' . $whereSql);
    $countStmt->execute($params);
    $totalRows = (int)$countStmt->fetchColumn();
    $totalPages = max(1, (int)ceil($totalRows / $perPage));
    $page = clamp_page($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    $sql = "
        SELECT u.user_id, u.full_name, u.email, u.role, u.phone, u.created_at
        FROM users u
        {$whereSql}
        ORDER BY u.created_at DESC, u.user_id DESC
        LIMIT :limit OFFSET :offset
    ";
    $stmt = $pdo->prepare($sql);
    foreach ($params as $key => $val) {
        $stmt->bindValue($key, $val, PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $ex) {
    error_log('Admin user list failed: ' . $ex->getMessage());
    $loadError = 'Unable to load users right now.';
}

include __DIR__ . '/layout/header.php';
include __DIR__ . '/layout/sidebar.php';
?>
    <main>
        <div style="margin-bottom:12px;">
            <p class="muted" style="margin:0;">Admin / Users</p>
            <h1 style="margin:0;">User Management</h1>
        </div>

        <div class="grid cards-3" style="margin-bottom:14px;">
            <div class="card">
                <p class="muted" style="margin:0;">All users</p>
                <h2 style="margin:4px 0 0;"><?php echo e($counts['all']); ?></h2>
            </div>
            <div class="card">
                <p class="muted" style="margin:0;">Teachers</p>
                <h2 style="margin:4px 0 0;"><?php echo e($counts['teacher']); ?></h2>
            </div>
            <div class="card">
                <p class="muted" style="margin:0;">Students</p>
                <h2 style="margin:4px 0 0;"><?php echo e($counts['student']); ?></h2>
                <div class="muted" style="font-size:12px;">Admins: <?php echo e($counts['admin']); ?></div>
            </div>
        </div>

        <?php if ($flash): ?>
            <div class="flash <?php echo $flash['type'] === 'success' ? 'flash-success' : 'flash-error'; ?>" data-flash>
                <?php echo e($flash['message']); ?>
            </div>
        <?php endif; ?>

        <div class="card" style="margin-bottom:14px;">
            <form method="get" style="display:flex; gap:10px; align-items:flex-end; flex-wrap:wrap;">
                <div style="display:flex; flex-direction:column; gap:4px;">
                    <label class="muted" style="font-size:12px;">Role</label>
                    <select name="role" style="padding:8px 10px; border:1px solid #d1d5db; border-radius:8px; min-width:160px;">
                        <option value="">All roles</option>
                        <option value="admin" <?php echo $roleFilter === 'admin' ? 'selected' : ''; ?>>Admin</option>
                        <option value="teacher" <?php echo $roleFilter === 'teacher' ? 'selected' : ''; ?>>Teacher</option>
                        <option value="student" <?php echo $roleFilter === 'student' ? 'selected' : ''; ?>>Student</option>
                    </select>
                </div>
                <div style="display:flex; flex-direction:column; gap:4px; flex:1; min-width:220px;">
                    <label class="muted" style="font-size:12px;">Search (name, email, or phone)</label>
                    <input type="text" name="search" value="<?php echo e($search); ?>" placeholder="Search users..." style="padding:8px 10px; border:1px solid #d1d5db; border-radius:8px;">
                </div>
                <div style="display:flex; gap:8px; align-items:center;">
                    <button class="button" type="submit">Filter</button>
                    <a class="button" style="background:#6b7280;" href="<?php echo e($basePath . '/admin/users.php'); ?>">Reset</a>
                </div>
            </form>
        </div>

        <div class="card">
            <div class="row" style="margin-bottom:8px;">
                <h3 style="margin:0;">Users (<?php echo e($totalRows); ?> total)</h3>
                <span class="muted">Showing <?php echo e(count($users)); ?> on page <?php echo e($page); ?> of <?php echo e($totalPages); ?></span>
            </div>
            <?php if ($loadError !== ''): ?>
                <p class="muted" style="margin:0; color:#b91c1c;"><?php echo e($loadError); ?></p>
            <?php elseif ($users): ?>
                <div style="overflow-x:auto;">
                    <table>
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>Name</th>
                                <th>Role</th>
                                <th>Change role</th>
                                <th>Email</th>
                                <th>Phone</th>
                                <th>Created</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($users as $u): ?>
                                <tr>
                                    <td><?php echo e($u['user_id']); ?></td>
                                    <td><?php echo e($u['full_name'] ?: ('User #' . $u['user_id'])); ?></td>
                                    <td><?php echo e(!empty($u['role']) ? ucfirst((string)$u['role']) : '-'); ?></td>
                                    <td>
                                        <?php if ((int)$u['user_id'] === $adminId): ?>
                                            <span class="muted" style="font-size:12px;">Cannot change own role</span>
                                        <?php else: ?>
                                            <form method="post" style="display:flex; gap:6px; align-items:center; margin:0;">
                                                <?php echo csrf_field(); ?>
                                                <input type="hidden" name="action" value="update_role">
                                                <input type="hidden" name="user_id" value="<?php echo (int)$u['user_id']; ?>">
                                                <select name="new_role" style="padding:6px 8px; border:1px solid #d1d5db; border-radius:6px;">
                                                    <option value="admin" <?php echo ($u['role'] === 'admin') ? 'selected' : ''; ?>>Admin</option>
                                                    <option value="teacher" <?php echo ($u['role'] === 'teacher') ? 'selected' : ''; ?>>Teacher</option>
                                                    <option value="student" <?php echo ($u['role'] === 'student') ? 'selected' : ''; ?>>Student</option>
                                                </select>
                                                <button type="submit" class="button" style="padding:6px 10px;">Save</button>
                                            </form>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo e($u['email'] ?? ''); ?></td>
                                    <td><?php echo e($u['phone'] ?? ''); ?></td>
                                    <td><?php echo e(!empty($u['created_at']) ? date('M d, Y', strtotime((string)$u['created_at'])) : '—'); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php
                    echo render_pagination($page, $totalPages, static function (int $p) use ($basePath, $roleFilter, $search): string {
                        return $basePath . '/admin/users.php?' . http_build_query([
                            'role' => $roleFilter,
                            'search' => $search,
                            'page' => $p,
                        ]);
                    });
                ?>
            <?php else: ?>
                <p class="muted" style="margin:0;">No users found for this filter. Try clearing role/search.</p>
            <?php endif; ?>
        </div>
    </main>
<?php include __DIR__ . '/layout/footer.php'; ?>
