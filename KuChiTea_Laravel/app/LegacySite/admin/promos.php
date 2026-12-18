<?php
// Load required files
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/admin_nav.php';
require_once __DIR__ . '/../includes/portal_layout.php';

portal_start('admin');

// Check admin access and branch scope
$user = require_admin_scope(['admin']);
$myB = (int)$user['branch_id'];
$branch = q('SELECT name FROM branches WHERE id=?', [$myB])->fetch();

// Handle coupon actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok()) {
        flash('danger', 'Session expired. Try again.');
        legacy_redirect('admin/promos.php');
    }

    $do = post('do');
    $id = (int)($_POST['id'] ?? 0);

    if ($do === 'coupon') {
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', post('code')));
        $type = post('type') === 'percent' ? 'percent' : 'fixed';
        $val = (float)($_POST['value'] ?? 0);

        $exp = preg_match('/^\d{4}-\d{2}-\d{2}$/', post('expires_on'))
            ? post('expires_on')
            : null;

        if ($code === '' || $val <= 0 || ($type === 'percent' && $val > 100)) {
            flash('danger', 'Enter a code and a valid discount value.');
        } elseif (
            q('SELECT COUNT(*) FROM coupons WHERE code=? AND id<>?', [$code, $id])->fetchColumn() > 0
        ) {
            flash('danger', 'That code already exists.');
        } elseif (
            $id && !q(
                'SELECT COUNT(*) FROM coupons WHERE id=? AND branch_id=?',
                [$id, $myB]
            )->fetchColumn()
        ) {
            flash('danger', 'You can only edit your own branch’s coupons.');
        } else {
            $v = [
                $code,
                $type,
                $val,
                (float)($_POST['min_spend'] ?? 0),
                (int)($_POST['max_uses'] ?? 0),
                $exp,
                isset($_POST['active']) ? 1 : 0
            ];

            if ($id) {
                q(
                    'UPDATE coupons SET code=?,type=?,value=?,min_spend=?,max_uses=?,expires_on=?,active=? WHERE id=? AND branch_id=?',
                    array_merge($v, [$id, $myB])
                );
            } else {
                q(
                    'INSERT INTO coupons(code,type,value,min_spend,max_uses,expires_on,active,branch_id) VALUES(?,?,?,?,?,?,?,?)',
                    array_merge($v, [$myB])
                );
            }

            log_action('coupon_saved', $code);
            flash('success', 'Coupon saved for ' . $branch['name'] . '.');
        }
    } elseif ($do === 'delete_coupon') {
        $st = q(
            'DELETE FROM coupons WHERE id=? AND branch_id=?',
            [$id, $myB]
        );

        if ($st->rowCount()) {
            log_action('coupon_deleted', '#' . $id);
            flash('success', 'Coupon deleted.');
        } else {
            flash('danger', 'You can only delete your own branch’s coupons.');
        }
    }

    legacy_redirect('admin/promos.php');
}

// Get branch and brand-wide coupons
$coupons = q(
    'SELECT * FROM coupons WHERE branch_id=? ORDER BY active DESC, id DESC',
    [$myB]
)->fetchAll();

$shared = q(
    'SELECT * FROM coupons WHERE branch_id IS NULL ORDER BY active DESC, id DESC'
)->fetchAll();

portal_head('Coupons', 'promos.php', admin_nav($user));

// Build coupon table rows
$row = function (array $c, bool $own): string {
    return '<tr><td><b>' . e($c['code']) . '</b>' .
        '</td><td>' .
        ($c['type'] === 'percent' ? e($c['value'] + 0) . '%' : money($c['value'])) .
        '</td><td>' . money($c['min_spend']) .
        '</td><td>' . (int)$c['used'] .
        ($c['max_uses'] ? ' / ' . (int)$c['max_uses'] : '') .
        '</td><td>' .
        ($c['expires_on'] ? e(date('M j, Y', strtotime($c['expires_on']))) : 'Never') .
        '</td><td>' .
        ($c['active']
            ? '<span class="badge text-bg-success">Active</span>'
            : '<span class="badge text-bg-secondary">Off</span>') .
        '</td><td class="text-end text-nowrap">' .
        ($own
            ? '<button class="btn btn-sm btn-soft" data-edit="' . e(json_encode($c)) . '" data-modal="cpModal" data-title="Edit coupon">Edit</button> ' .
              '<form method="post" class="d-inline" onsubmit="return confirm(\'Delete this coupon?\')">' .
              legacy_legacy_legacy_csrf_field() .
              '<input type="hidden" name="do" value="delete_coupon">' .
              '<input type="hidden" name="id" value="' . (int)$c['id'] . '">' .
              '<button class="btn btn-sm btn-outline-danger">Delete</button></form>'
            : '<span class="small text-secondary">All branches</span>') .
        '</td></tr>';
};
?>

<!-- Page heading -->
<h1 class="h3">Coupons · <?= e($branch['name']) ?></h1>
<p class="text-secondary">
    Coupons you create here work at <b>this branch only</b>.
    Customers enter them at checkout.
</p>

<!-- Branch coupons -->
<div class="panel mb-4">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h2 class="h5 mb-0">This branch’s coupons</h2>

        <button
            class="btn btn-primary btn-sm"
            data-new
            data-modal="cpModal"
            data-title="Add coupon"
        >
            <i class="bi bi-plus-lg"></i> Add coupon
        </button>
    </div>

    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead>
                <tr>
                    <th>Code</th>
                    <th>Discount</th>
                    <th>Min spend</th>
                    <th>Used</th>
                    <th>Expires</th>
                    <th>Status</th>
                    <th></th>
                </tr>
            </thead>

            <tbody>
                <?php foreach ($coupons as $c) echo $row($c, true); ?>

                <?php if (!$coupons): ?>
                    <tr>
                        <td colspan="7" class="text-secondary">
                            No coupons for this branch yet.
                        </td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Brand-wide coupons -->
<?php if ($shared): ?>
    <div class="panel">
        <h2 class="h5">
            Brand-wide coupons
            <span class="small text-secondary fw-normal">
                (valid at every branch, view only)
            </span>
        </h2>

        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead>
                    <tr>
                        <th>Code</th>
                        <th>Discount</th>
                        <th>Min spend</th>
                        <th>Used</th>
                        <th>Expires</th>
                        <th>Status</th>
                        <th></th>
                    </tr>
                </thead>

                <tbody>
                    <?php foreach ($shared as $c) echo $row($c, false); ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>

<!-- Add or edit coupon modal -->
<div class="modal fade" id="cpModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="post" class="modal-content">
            <?= legacy_legacy_legacy_csrf_field() ?>
            <input type="hidden" name="do" value="coupon">
            <input type="hidden" name="id" value="">

            <div class="modal-header">
                <h2 class="modal-title h5">Coupon</h2>
                <button
                    type="button"
                    class="btn-close"
                    data-bs-dismiss="modal"
                    aria-label="Close"
                ></button>
            </div>

            <div class="modal-body row g-3">
                <div class="col-12">
                    <label class="form-label" for="cc">Code</label>
                    <input
                        class="form-control text-uppercase"
                        id="cc"
                        name="code"
                        maxlength="30"
                        required
                    >
                </div>

                <div class="col-6">
                    <label class="form-label" for="ct">Type</label>
                    <select class="form-select" id="ct" name="type">
                        <option value="percent">Percent off</option>
                        <option value="fixed">Peso amount off</option>
                    </select>
                </div>

                <div class="col-6">
                    <label class="form-label" for="cv">Value</label>
                    <input
                        class="form-control"
                        type="number"
                        step="0.01"
                        min="0.01"
                        id="cv"
                        name="value"
                        required
                    >
                </div>

                <div class="col-6">
                    <label class="form-label" for="cm">Minimum spend (₱)</label>
                    <input
                        class="form-control"
                        type="number"
                        step="1"
                        min="0"
                        id="cm"
                        name="min_spend"
                        value="0"
                    >
                </div>

                <div class="col-6">
                    <label class="form-label" for="cu">Max uses (0 = unlimited)</label>
                    <input
                        class="form-control"
                        type="number"
                        min="0"
                        id="cu"
                        name="max_uses"
                        value="0"
                    >
                </div>

                <div class="col-6">
                    <label class="form-label" for="ce">Expires on</label>
                    <input
                        class="form-control"
                        type="date"
                        id="ce"
                        name="expires_on"
                    >
                </div>

                <div class="col-6 d-flex flex-column justify-content-end gap-1">
                    <div class="form-check">
                        <input
                            class="form-check-input"
                            type="checkbox"
                            id="ca"
                            name="active"
                            checked
                        >
                        <label class="form-check-label" for="ca">
                            Active
                        </label>
                    </div>
                </div>
            </div>

            <div class="modal-footer">
                <button
                    type="button"
                    class="btn btn-soft"
                    data-bs-dismiss="modal"
                >
                    Cancel
                </button>
                <button class="btn btn-primary">Save coupon</button>
            </div>
        </form>
    </div>
</div>

<?php
portal_foot('<script src="' . e(legacy_asset('assets/js/admin.js')) . '"></script>');
?>