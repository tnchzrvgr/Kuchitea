<?php
// Load required files
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/admin_nav.php';
require_once __DIR__ . '/../includes/portal_layout.php';
require_once __DIR__ . '/../includes/face_login.php';

portal_start('admin');
face_login_ensure_column();

// Check admin access and branch scope
$user = require_admin_scope(['admin']);
$myB = (int)$user['branch_id'];
$branch = q('SELECT name FROM branches WHERE id=?', [$myB])->fetch();

// Validate passwords and staff ownership
$strong = fn($p) =>
    strlen($p) >= 8 &&
    preg_match('/[A-Za-z]/', $p) &&
    preg_match('/[0-9]/', $p);

$ownStaff = fn(int $id) =>
    $id > 0 &&
    q(
        "SELECT COUNT(*) FROM users WHERE id=? AND role='staff' AND branch_id=?",
        [$id, $myB]
    )->fetchColumn() > 0;

// Handle staff account actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok()) {
        flash('danger', 'Session expired. Try again.');
        legacy_redirect('admin/users.php');
    }

    $do = post('do');
    $id = (int)($_POST['id'] ?? 0);

    if ($do === 'save') {
        $name = post('name');
        $email = strtolower(post('email'));
        $pw = (string)($_POST['password'] ?? '');
        $errs = [];

        if (mb_strlen($name) < 2) {
            $errs[] = 'Enter a name.';
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errs[] = 'Enter a valid email.';
        }

        if (!$id && !$strong($pw)) {
            $errs[] = 'New accounts need a password with 8+ characters, a letter and a number.';
        }

        if (q('SELECT COUNT(*) FROM users WHERE email=? AND id<>?', [$email, $id])->fetchColumn() > 0) {
            $errs[] = 'That email is already used.';
        }

        if ($id && !$ownStaff($id)) {
            $errs[] = 'That account is not a staff member of your branch.';
        }

        if ($errs) {
            flash('danger', implode(' ', $errs));
        } elseif ($id) {
            q(
                "UPDATE users SET name=?, email=? WHERE id=? AND role='staff' AND branch_id=?",
                [$name, $email, $id, $myB]
            );

            log_action('user_updated', "$email (staff)");
            flash('success', 'Staff account updated.');
        } else {
            q(
                "INSERT INTO users(name,email,password_hash,role,branch_id) VALUES(?,?,?,'staff',?)",
                [$name, $email, password_hash($pw, PASSWORD_DEFAULT), $myB]
            );

            log_action('user_created', "$email (staff)");
            flash('success', 'Staff account created for ' . $branch['name'] . '.');
        }
    } elseif ($do === 'password') {
        $pw = (string)($_POST['password'] ?? '');

        if (!$ownStaff($id)) {
            flash('danger', 'That account is not a staff member of your branch.');
        } elseif (!$strong($pw)) {
            flash('danger', 'Password needs 8+ characters with a letter and a number.');
        } else {
            q(
                'UPDATE users SET password_hash=? WHERE id=?',
                [password_hash($pw, PASSWORD_DEFAULT), $id]
            );

            log_action('password_reset', 'Staff #' . $id);
            flash('success', 'Password changed.');
        }
    } elseif ($do === 'resetface') {
        if (!$ownStaff($id)) {
            flash('danger', 'That account is not a staff member of your branch.');
        } else {
            q('UPDATE users SET face_data=NULL, face_enrolled_at=NULL, id_verified=0, id_type=NULL, id_verified_at=NULL WHERE id=?', [$id]);
            // Release the ID number so the same ID can be used again on another account.
            q('UPDATE identity_verifications SET user_id=NULL WHERE user_id=?', [$id]);

            log_action('verification_reset', 'Staff #' . $id . ' identity verification reset');
            flash('success', 'Verification reset. The staff member does the full identity verification again at their next sign-in.');
        }
    } elseif ($do === 'toggle') {
        if (!$ownStaff($id)) {
            flash('danger', 'That account is not a staff member of your branch.');
        } else {
            q(
                "UPDATE users SET status=IF(status='active','disabled','active') WHERE id=?",
                [$id]
            );

            log_action('user_status', 'Staff #' . $id . ' toggled');
            flash('success', 'Account status changed.');
        }
    }

    legacy_redirect('admin/users.php');
}

// Staff of this branch (customers have no accounts any more, so there is nothing else to list)
$search = trim($_GET['q'] ?? '');
$like = "%$search%";

$rows = q(
    "SELECT * FROM users WHERE role='staff' AND branch_id=?" .
    ($search !== '' ? ' AND (name LIKE ? OR email LIKE ?)' : '') .
    ' ORDER BY id DESC LIMIT 200',
    $search !== '' ? [$myB, $like, $like] : [$myB]
)->fetchAll();

portal_head('Branch users', 'users.php', admin_nav($user));
?>

<!-- Page heading -->
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h1 class="h3 mb-0">Branch users</h1>
        <div class="text-secondary">
            <?= e($branch['name']) ?> only. You manage this branch’s staff;
            other branches have their own administrators.
        </div>
    </div>

    <button
        class="btn btn-primary"
        data-new
        data-modal="userModal"
        data-title="Add a staff member"
    >
        <i class="bi bi-person-plus"></i> Add staff
    </button>
</div>

<!-- Tabs and search -->
<div class="d-flex flex-wrap gap-2 justify-content-between mb-3">
    <div></div>

    <form method="get" class="d-flex gap-2">
        <input
            class="form-control"
            name="q"
            value="<?= e($search) ?>"
            placeholder="Search name or email"
        >
        <button class="btn btn-soft">Search</button>
    </form>
</div>

<!-- Staff list -->
    <div class="panel">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Status</th>
                        <th>Last sign-in</th>
                        <th></th>
                    </tr>
                </thead>

                <tbody>
                    <?php foreach ($rows as $u): ?>
                        <tr>
                            <td>
                                <b><?= e($u['name']) ?></b>
                                <div class="small text-secondary">
                                    <?= e($u['email']) ?>
                                </div>
                            </td>

                            <td>
                                <?= $u['status'] === 'active'
                                    ? '<span class="badge text-bg-success">Active</span>'
                                    : '<span class="badge text-bg-secondary">Disabled</span>' ?>
                                <?= face_login_is_verified($u)
                                    ? '<span class="badge text-bg-info" title="Identity verified on ' . e((string)$u['id_verified_at']) . '">Verified ✓</span>'
                                    : '<span class="badge text-bg-warning" title="Does the identity verification at the next sign-in">Not verified</span>' ?>
                            </td>

                            <td class="small text-secondary">
                                <?= $u['last_login']
                                    ? e(date('M j, g:i A', strtotime($u['last_login'])))
                                    : 'Never' ?>
                            </td>

                            <td class="text-end text-nowrap">
                                <button
                                    class="btn btn-sm btn-soft"
                                    data-edit="<?= e(json_encode([
                                        'id' => $u['id'],
                                        'name' => $u['name'],
                                        'email' => $u['email']
                                    ])) ?>"
                                    data-modal="userModal"
                                    data-title="Edit staff member"
                                >
                                    Edit
                                </button>

                                <button
                                    class="btn btn-sm btn-soft"
                                    data-edit="<?= e(json_encode(['id' => $u['id']])) ?>"
                                    data-modal="pwModal"
                                    data-title="Set new password for <?= e($u['name']) ?>"
                                >
                                    Password
                                </button>

                                <?php if (face_login_is_verified($u)): ?>
                                    <form method="post" class="d-inline"
                                          onsubmit="return confirm('Reset the identity verification of <?= e($u['name']) ?>? They must upload an ID and register their face again at the next sign-in.')">
                                        <?= legacy_legacy_legacy_csrf_field() ?>
                                        <input type="hidden" name="do" value="resetface">
                                        <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                                        <button class="btn btn-sm btn-soft">Re-verify</button>
                                    </form>
                                <?php endif; ?>

                                <form method="post" class="d-inline">
                                    <?= legacy_legacy_legacy_csrf_field() ?>
                                    <input type="hidden" name="do" value="toggle">
                                    <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">

                                    <button class="btn btn-sm <?= $u['status'] === 'active' ? 'btn-outline-danger' : 'btn-outline-light' ?>">
                                        <?= $u['status'] === 'active' ? 'Disable' : 'Enable' ?>
                                    </button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>

                    <?php if (!$rows): ?>
                        <tr>
                            <td colspan="4" class="text-secondary">
                                No staff yet for this branch. Use “Add staff”.
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>


<!-- Add or edit staff modal -->
<div class="modal fade" id="userModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="post" class="modal-content">
            <?= legacy_legacy_legacy_csrf_field() ?>
            <input type="hidden" name="do" value="save">
            <input type="hidden" name="id" value="">

            <div class="modal-header">
                <h2 class="modal-title h5">Staff member</h2>
                <button
                    type="button"
                    class="btn-close"
                    data-bs-dismiss="modal"
                    aria-label="Close"
                ></button>
            </div>

            <div class="modal-body row g-3">
                <div class="col-12">
                    <label class="form-label" for="un">Full name</label>
                    <input class="form-control" id="un" name="name" required>
                </div>

                <div class="col-12">
                    <label class="form-label" for="ue">Email</label>
                    <input class="form-control" type="email" id="ue" name="email" required>
                </div>

                <div class="col-12">
                    <div class="form-text mt-0">
                        Role: Staff · Branch: <?= e($branch['name']) ?>
                    </div>
                </div>

                <div class="col-12" id="pwBox">
                    <label class="form-label" for="up">Password (new users only)</label>
                    <input
                        class="form-control"
                        type="password"
                        id="up"
                        name="password"
                        autocomplete="new-password"
                    >
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-soft" data-bs-dismiss="modal">
                    Cancel
                </button>
                <button class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>

<!-- Change staff password modal -->
<div class="modal fade" id="pwModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="post" class="modal-content">
            <?= legacy_legacy_legacy_csrf_field() ?>
            <input type="hidden" name="do" value="password">
            <input type="hidden" name="id" value="">

            <div class="modal-header">
                <h2 class="modal-title h5">New password</h2>
                <button
                    type="button"
                    class="btn-close"
                    data-bs-dismiss="modal"
                    aria-label="Close"
                ></button>
            </div>

            <div class="modal-body">
                <label class="form-label" for="np">New password</label>
                <input
                    class="form-control"
                    type="password"
                    id="np"
                    name="password"
                    required
                    autocomplete="new-password"
                >
                <div class="form-text">
                    At least 8 characters with a letter and a number.
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-soft" data-bs-dismiss="modal">
                    Cancel
                </button>
                <button class="btn btn-primary">Change password</button>
            </div>
        </form>
    </div>
</div>

<?php
portal_foot('<script src="' . e(legacy_asset('assets/js/admin.js')) . '"></script><script>
document.querySelector("#userModal form").addEventListener("modalfill",function(){
    var f=this;
    document.getElementById("pwBox").style.display=f.querySelector("[name=id]").value?"none":"";
});
</script>');
?>