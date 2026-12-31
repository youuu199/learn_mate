<?php
require_once __DIR__ . '/_common.php';

$pageTitle = 'Messages';

$search = trim((string)($_GET['search'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 10;
$loadError = '';

$redirectUrl = $basePath . '/admin/messages.php?' . http_build_query([
    'search' => $search,
    'page' => $page,
]);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'delete_contact') {
    if (!verify_csrf((string)($_POST['csrf_token'] ?? ''))) {
        set_flash('error', 'Invalid or expired security token. Please try again.');
        redirect_to($redirectUrl);
    }

    $contactId = (int)($_POST['contact_id'] ?? 0);
    if ($contactId > 0) {
        try {
            $stmt = $pdo->prepare('DELETE FROM contact WHERE contact_id = ?');
            $stmt->execute([$contactId]);
            set_flash('success', $stmt->rowCount() > 0 ? 'Contact message deleted.' : 'Contact message not found.');
        } catch (PDOException $ex) {
            error_log('Admin delete contact message failed: ' . $ex->getMessage());
            set_flash('error', 'Unable to delete contact message.');
        }
    } else {
        set_flash('error', 'Invalid message ID.');
    }
    redirect_to($redirectUrl);
}

$flash = get_flash();

$messages = [];
$totalRows = 0;
$totalPages = 1;
try {
    $where = '';
    $params = [];
    if ($search !== '') {
        $where = 'WHERE (c.contact_name LIKE :s1 OR COALESCE(c.contact_email, "") LIKE :s2 OR c.subject LIKE :s3 OR COALESCE(c.message, "") LIKE :s4)';
        $like = '%' . $search . '%';
        $params[':s1'] = $like;
        $params[':s2'] = $like;
        $params[':s3'] = $like;
        $params[':s4'] = $like;
    }
    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM contact c {$where}");
    foreach ($params as $key => $val) {
        $countStmt->bindValue($key, $val, PDO::PARAM_STR);
    }
    $countStmt->execute();
    $totalRows = (int)$countStmt->fetchColumn();
    $totalPages = max(1, (int)ceil($totalRows / $perPage));
    $page = clamp_page($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    $stmt = $pdo->prepare(
        "SELECT c.contact_id, c.user_id, c.contact_name, c.contact_email, c.contact_phone, c.subject, c.message
         FROM contact c
         {$where}
         ORDER BY c.contact_id DESC
         LIMIT :limit OFFSET :offset"
    );
    foreach ($params as $key => $val) {
        $stmt->bindValue($key, $val, PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $ex) {
    error_log('Admin contact messages fetch failed: ' . $ex->getMessage());
    $loadError = 'Unable to load contact messages right now.';
}

include __DIR__ . '/layout/header.php';
include __DIR__ . '/layout/sidebar.php';
?>
    <main>
        <div style="margin-bottom:12px;">
            <p class="muted" style="margin:0;">Admin / Messages</p>
            <h1 style="margin:0;">Contact Messages</h1>
        </div>

        <?php if ($flash): ?>
            <div class="flash <?php echo $flash['type'] === 'success' ? 'flash-success' : 'flash-error'; ?>" data-flash>
                <?php echo e($flash['message']); ?>
            </div>
        <?php endif; ?>

        <div class="card" style="margin-bottom:14px;">
            <form method="get" style="display:flex; gap:10px; align-items:flex-end; flex-wrap:wrap;">
                <div style="display:flex; flex-direction:column; gap:4px; flex:1; min-width:220px;">
                    <label class="muted" style="font-size:12px;">Search messages</label>
                    <input type="text" name="search" value="<?php echo e($search); ?>" placeholder="Search by name, email, subject, or message..." style="padding:8px 10px; border:1px solid #d1d5db; border-radius:8px;">
                </div>
                <div style="display:flex; gap:8px; align-items:center;">
                    <button class="button" type="submit">Filter</button>
                    <a class="button" style="background:#6b7280;" href="<?php echo e($basePath . '/admin/messages.php'); ?>">Reset</a>
                </div>
            </form>
        </div>

        <div class="card">
            <div class="row" style="margin-bottom:8px;">
                <h3 style="margin:0;">Contact Messages</h3>
                <span class="muted"><?php echo e($totalRows); ?> total</span>
            </div>
            <?php if ($loadError !== ''): ?>
                <p class="muted" style="margin:0; color:#b91c1c;"><?php echo e($loadError); ?></p>
            <?php elseif ($messages): ?>
                <div style="overflow-x:auto;">
                    <table>
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>User ID</th>
                                <th>Name</th>
                                <th>Email</th>
                                <th>Phone</th>
                                <th>Subject</th>
                                <th>Message</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($messages as $m): ?>
                                <tr>
                                    <td><?php echo e($m['contact_id']); ?></td>
                                    <td><?php echo e($m['user_id']); ?></td>
                                    <td><?php echo e($m['contact_name']); ?></td>
                                    <td><?php echo e($m['contact_email'] ?? '-'); ?></td>
                                    <td><?php echo e($m['contact_phone'] ?: '-'); ?></td>
                                    <td><?php echo e($m['subject']); ?></td>
                                    <td style="max-width:320px; white-space:pre-wrap; word-break:break-word;"><?php echo e($m['message'] ?? ''); ?></td>
                                    <td>
                                        <form method="post" action="<?php echo e($redirectUrl); ?>" style="margin:0;" onsubmit="return confirm('Delete this contact message?');">
                                            <?php echo csrf_field(); ?>
                                            <input type="hidden" name="action" value="delete_contact">
                                            <input type="hidden" name="contact_id" value="<?php echo (int)$m['contact_id']; ?>">
                                            <button type="submit" class="button button-danger">Delete</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php
                    echo render_pagination($page, $totalPages, static function (int $p) use ($basePath, $search): string {
                        return $basePath . '/admin/messages.php?' . http_build_query([
                            'search' => $search,
                            'page' => $p,
                        ]);
                    });
                ?>
            <?php else: ?>
                <p class="muted" style="margin:0;">No messages found.</p>
            <?php endif; ?>
        </div>
    </main>
<?php include __DIR__ . '/layout/footer.php'; ?>
