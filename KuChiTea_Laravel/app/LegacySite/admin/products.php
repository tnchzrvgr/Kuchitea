<?php
// Load required files
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/admin_nav.php';
require_once __DIR__ . '/../includes/portal_layout.php';
require_once __DIR__ . '/../includes/orders.php';

portal_start('admin');

// Check admin access and branch scope
$user = require_admin_scope(['admin']);
$myB = (int)$user['branch_id'];
$branch = q('SELECT name FROM branches WHERE id=?', [$myB])->fetch();

// Check if the product belongs to this branch or is shared
$onMenu = fn(int $id) => q(
    'SELECT COUNT(*) FROM products WHERE id=? AND (branch_id IS NULL OR branch_id=?)',
    [$id, $myB]
)->fetchColumn() > 0;

// Handle product actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok()) {
        flash('danger', 'Session expired. Try again.');
        redirect('admin/products.php');
    }

    $do = post('do');
    $id = (int)($_POST['id'] ?? 0);

    if ($do === 'product') {
        $name = post('name');
        $price = (float)($_POST['price'] ?? 0);

        if (isset($_POST['price_m'])) {
            // Built-in sizes: Medium (M) is required, Large (L) is optional.
            // No Large price = the item has only one size, sold at the Medium price.
            $priceM = (float)$_POST['price_m'];
            $rawL = trim((string)($_POST['price_l'] ?? ''));
            $priceL = $rawL === '' ? 0.0 : (float)$rawL;
            $szList = [];
            if ($priceL > 0) {
                $szList = [['l' => 'M', 'p' => $priceM], ['l' => 'L', 'p' => $priceL]];
            }
            $price = $priceM;
            if ($priceL > 9999) $price = 0; // fails the check below
        } else {
            $szList = parse_sizes(post('sizes'));
        }
        $sizes = $szList
            ? implode(',', array_map(fn($z) => $z['l'] . '=' . $z['p'], $szList))
            : null;

        // Use the default size as the base price
        if ($szList) {
            $price = $szList[default_size_index($szList)]['p'];
        }

        $cat = (int)($_POST['category_id'] ?? 0) ?: null;
        $tone = preg_match('/^#[0-9a-fA-F]{6}$/', post('tone'))
            ? post('tone')
            : '#8a5a3b';

        if (mb_strlen($name) < 2 || $price <= 0 || $price > 9999) {
            flash('danger', 'Enter a product name and a price above zero.');
        } else {
            // Optional product photo upload. Files are stored in the existing
            // menu-assets folder using the product name, so the current
            // product_photo() helper and customer/staff menus can display them.
            $uploadedPhoto = null;
            $photo = $_FILES['product_image'] ?? null;
            if ($photo && ($photo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $uploadError = (int)($photo['error'] ?? UPLOAD_ERR_NO_FILE);
                if ($uploadError !== UPLOAD_ERR_OK) {
                    flash('danger', 'The product image could not be uploaded. Please try again.');
                    redirect('admin/products.php');
                }
                if ((int)($photo['size'] ?? 0) > 3 * 1024 * 1024) {
                    flash('danger', 'Product image must be 3 MB or smaller.');
                    redirect('admin/products.php');
                }
                $tmp = (string)($photo['tmp_name'] ?? '');
                $mime = $tmp !== '' && is_uploaded_file($tmp) ? (new finfo(FILEINFO_MIME_TYPE))->file($tmp) : false;
                $extensions = [
                    'image/jpeg' => 'jpg',
                    'image/png'  => 'png',
                    'image/webp' => 'webp'
                ];
                if (!$mime || !isset($extensions[$mime])) {
                    flash('danger', 'Use a JPG, PNG, or WEBP image.');
                    redirect('admin/products.php');
                }

                $normalName = strtolower(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name) ?: $name);
                $fileBase = preg_replace('/[^a-z0-9]+/', '', $normalName);
                if ($fileBase === '') $fileBase = 'product-' . ($id ?: 'new');
                $extension = $extensions[$mime];
                // The legacy PHP helper searches app/LegacySite/assets/img/menu,
                // while the browser serves /assets/... from the Laravel public folder.
                // Save the same image in BOTH locations so lookup and browser display agree.
                $legacyPhotoDir = __DIR__ . '/../assets/img/menu/';
                $publicPhotoDir = dirname(__DIR__, 3) . '/public/assets/img/menu/';
                foreach ([$legacyPhotoDir, $publicPhotoDir] as $photoDir) {
                    if (!is_dir($photoDir) && !mkdir($photoDir, 0775, true) && !is_dir($photoDir)) {
                        flash('danger', 'Unable to create the product image folder.');
                        redirect('admin/products.php');
                    }
                    if (!is_writable($photoDir)) {
                        flash('danger', 'The product image folder is not writable. Check folder permissions.');
                        redirect('admin/products.php');
                    }
                }

                $uploadedPhoto = $fileBase . '.' . $extension;
                // Remove older extensions with the same normalized product name
                // in both folders, avoiding stale image selection/cache mismatches.
                foreach ([$legacyPhotoDir, $publicPhotoDir] as $photoDir) {
                    foreach (glob($photoDir . '*') ?: [] as $oldPhoto) {
                        if (is_file($oldPhoto)) {
                            $oldName = pathinfo($oldPhoto, PATHINFO_FILENAME);
                            $oldBase = strtolower(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $oldName) ?: $oldName);
                            $oldBase = preg_replace('/[^a-z0-9]/', '', $oldBase);
                            if ($oldBase === $fileBase && preg_match('/\.(jpg|jpeg|png|webp)$/i', $oldPhoto)) {
                                @unlink($oldPhoto);
                            }
                        }
                    }
                }

                if (!move_uploaded_file($tmp, $legacyPhotoDir . $uploadedPhoto)) {
                    flash('danger', 'Unable to save the product image. Check folder permissions.');
                    redirect('admin/products.php');
                }
                if (!copy($legacyPhotoDir . $uploadedPhoto, $publicPhotoDir . $uploadedPhoto)) {
                    @unlink($legacyPhotoDir . $uploadedPhoto);
                    flash('danger', 'Image was uploaded but could not be published. Check public/assets/img/menu permissions.');
                    redirect('admin/products.php');
                }
            }

            $vals = [
                $cat,
                $name,
                post('description') ?: null,
                $price,
                $sizes,
                $tone,
                isset($_POST['active']) ? 1 : 0
            ];

            if ($id) {
                $st = q(
                    'UPDATE products SET category_id=?,name=?,description=?,price=?,sizes=?,tone=?,active=? WHERE id=? AND branch_id=?',
                    array_merge($vals, [$id, $myB])
                );

                if (
                    $st->rowCount() ||
                    q('SELECT COUNT(*) FROM products WHERE id=? AND branch_id=?', [$id, $myB])->fetchColumn()
                ) {
                    log_action('product_updated', $name . ' ' . money($price));
                    flash('success', 'Product saved.');
                } else {
                    flash('danger', 'You can only edit this branch’s own items.');
                }
            } else {
                q(
                    'INSERT INTO products(category_id,name,description,price,sizes,tone,active,branch_id) VALUES(?,?,?,?,?,?,?,?)',
                    array_merge($vals, [$myB])
                );

                log_action('product_created', $name . ' ' . money($price));
                flash('success', 'Product added to ' . $branch['name'] . '.');
            }
        }
    } elseif ($do === 'delete_product') {
        $st = q(
            'DELETE FROM products WHERE id=? AND branch_id=?',
            [$id, $myB]
        );

        if ($st->rowCount()) {
            log_action('product_deleted', '#' . $id);
            flash('success', 'Product deleted. Past orders keep their item names.');
        } else {
            flash('danger', 'You can only delete this branch’s own items.');
        }
    } elseif ($do === 'branch_price') {
        // Update the shared product price for this branch only
        $raw = trim((string)($_POST['price'] ?? ''));
        $price = $raw === '' ? null : (float)$raw;

        if (!$onMenu($id)) {
            flash('danger', 'Product not found.');
        } elseif ($price !== null && ($price <= 0 || $price > 9999)) {
            flash('danger', 'Enter a price above zero, or leave it empty to use the shared price.');
        } else {
            q(
                'INSERT INTO branch_products(branch_id,product_id,price,hidden) VALUES(?,?,?,0) ON DUPLICATE KEY UPDATE price=VALUES(price)',
                [$myB, $id, $price]
            );

            log_action(
                'branch_price',
                'Product #' . $id . ' ' .
                ($price === null ? 'back to shared price' : money($price)) .
                ' at ' . $branch['name']
            );

            flash(
                'success',
                $price === null
                    ? 'This item now uses the shared price.'
                    : 'Price saved for ' . $branch['name'] . ' only.'
            );
        }
    } elseif ($do === 'branch_hide') {
        // Hide or show a shared product at this branch
        if (!$onMenu($id)) {
            flash('danger', 'Product not found.');
        } else {
            q(
                'INSERT INTO branch_products(branch_id,product_id,price,hidden) VALUES(?,?,NULL,1) ON DUPLICATE KEY UPDATE hidden=1-hidden',
                [$myB, $id]
            );

            log_action(
                'branch_menu',
                'Product #' . $id . ' hidden/shown at ' . $branch['name']
            );

            flash('success', 'Menu updated for ' . $branch['name'] . '.');
        }
    }

    redirect('admin/products.php');
}

// Get categories and branch products
$cats = q('SELECT * FROM categories ORDER BY sort,id')->fetchAll();

$prods = q(
    'SELECT p.*, c.name AS cat, bp.price AS bprice, COALESCE(bp.hidden,0) AS bhidden
     FROM products p
     LEFT JOIN categories c ON c.id=p.category_id
     LEFT JOIN branch_products bp ON bp.product_id=p.id AND bp.branch_id=?
     WHERE p.branch_id IS NULL OR p.branch_id=?
     ORDER BY c.sort, p.name',
    [$myB, $myB]
)->fetchAll();

// Search, category filtering, and pagination are applied to the branch-scoped list.
$search = trim((string)($_GET['q'] ?? ''));
$selectedCategory = (string)($_GET['category'] ?? '');
$filtered = array_values(array_filter($prods, function ($p) use ($search, $selectedCategory) {
    $matchesSearch = $search === ''
        || mb_stripos((string)$p['name'], $search) !== false
        || mb_stripos((string)($p['description'] ?? ''), $search) !== false;
    $matchesCategory = $selectedCategory === ''
        || (string)($p['category_id'] ?? '') === $selectedCategory;
    return $matchesSearch && $matchesCategory;
}));

$perPage = 10;
$totalProducts = count($filtered);
$totalPages = max(1, (int)ceil($totalProducts / $perPage));
$currentPage = max(1, min($totalPages, (int)($_GET['page'] ?? 1)));
$pageProducts = array_slice($filtered, ($currentPage - 1) * $perPage, $perPage);
$startItem = $totalProducts ? (($currentPage - 1) * $perPage) + 1 : 0;
$endItem = min($currentPage * $perPage, $totalProducts);

$paginationUrl = function (int $page) use ($search, $selectedCategory) {
    $params = ['page' => $page];
    if ($search !== '') $params['q'] = $search;
    if ($selectedCategory !== '') $params['category'] = $selectedCategory;
    return url('admin/products.php') . '?' . http_build_query($params);
};

portal_head('Menu & prices', 'products.php', admin_nav($user));
?>

<!-- Page heading -->
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h1 class="h3 mb-0">Menu &amp; prices · <?= e($branch['name']) ?></h1>
        <div class="text-secondary">
            Prices and visibility you change here apply to <b>this branch only</b>. Sold-out marking is done by your staff.
        </div>
    </div>

    <button class="btn btn-primary" data-new data-modal="prodModal" data-title="Add an item for this branch">
        <i class="bi bi-plus-lg"></i> Add item for this branch
    </button>
</div>

<!-- Product data table -->
<div class="panel">
    <form method="get" action="<?= e(url('admin/products.php')) ?>" class="row g-2 align-items-end mb-3">
        <div class="col-12 col-md-6">
            <label class="form-label" for="productSearch">Search products</label>
            <input class="form-control" type="search" id="productSearch" name="q"
                   value="<?= e($search) ?>" placeholder="Search product name or description...">
        </div>
        <div class="col-8 col-md-4">
            <label class="form-label" for="categoryFilter">Category</label>
            <select class="form-select" id="categoryFilter" name="category">
                <option value="">All categories</option>
                <?php foreach ($cats as $c): ?>
                    <option value="<?= (int)$c['id'] ?>" <?= $selectedCategory === (string)$c['id'] ? 'selected' : '' ?>>
                        <?= e($c['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-4 col-md-2 d-flex gap-2">
            <button class="btn btn-primary flex-grow-1" type="submit"><i class="bi bi-search"></i> Search</button>
            <a class="btn btn-soft" href="<?= e(url('admin/products.php')) ?>" title="Clear filters" aria-label="Clear filters">
                <i class="bi bi-arrow-counterclockwise"></i>
            </a>
        </div>
    </form>

    <div class="table-responsive product-table-scroll" style="max-height:620px; overflow:auto; border-radius:10px;">
        <table class="table table-hover align-middle mb-0" style="min-width:850px;">
            <thead style="position:sticky; top:0; z-index:2;">
                <tr>
                    <th>Product</th>
                    <th class="text-end">Price here</th>
                    <th>Status here</th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$pageProducts): ?>
                    <tr><td colspan="4" class="text-center text-secondary py-5">
                        No products found. Try another search or category.
                    </td></tr>
                <?php else: ?>
                    <?php
                    $catCount = array_count_values(array_map(fn($x) => $x['cat'] ?? 'Other', $pageProducts));
                    $lastCat = null;
                    foreach ($pageProducts as $p):
                        $own = (int)$p['branch_id'] === $myB;
                        $eff = $own ? $p['price'] : ($p['bprice'] ?? $p['price']);
                        $cn = $p['cat'] ?? 'Other';
                        $off = (!$own && !$p['active']) || $p['bhidden'] || ($own && !$p['active']);
                        $ph = product_photo($p['name']);
                    ?>
                        <?php if ($cn !== $lastCat): $lastCat = $cn; ?>
                            <tr class="cat-row">
                                <td colspan="4">
                                    <i class="bi bi-tag-fill me-1"></i> <?= e($cn) ?>
                                    <span class="badge badge-soft ms-1"><?= (int)$catCount[$cn] ?></span>
                                </td>
                            </tr>
                        <?php endif; ?>
                        <tr class="<?= $off ? 'is-off' : '' ?>">
                            <td>
                                <div class="d-flex align-items-center gap-3">
                                    <span class="stock-thumb" style="--tone:<?= e($p['tone']) ?>">
                                        <?php if ($ph): ?>
                                            <img src="<?= e($ph) ?>" alt="<?= e($p['name']) ?>" loading="lazy">
                                        <?php else: ?>
                                            <i class="bi bi-cup-straw"></i>
                                        <?php endif; ?>
                                    </span>
                                    <div>
                                        <b><?= e($p['name']) ?></b>
                                        <?= $own ? '<span class="badge badge-soft">Only at this branch</span>' : '' ?>
                                        <div class="small text-secondary"><?= e($p['description']) ?></div>
                                        <?php if ($p['sizes']): ?>
                                            <div class="small text-secondary">Sizes: <?= e(str_replace(',', ' · ', $p['sizes'])) ?></div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </td>
                            <td class="text-end">
                                <?= money($eff) ?>
                                <?php if (!$own && $p['bprice'] !== null): ?>
                                    <div class="small text-secondary">shared price <?= money($p['price']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if (!$own && !$p['active']): ?>
                                    <span class="badge text-bg-secondary">Off the shared menu</span>
                                <?php elseif ($p['bhidden'] || ($own && !$p['active'])): ?>
                                    <span class="badge text-bg-secondary">Hidden</span>
                                <?php else: ?>
                                    <span class="badge text-bg-success">On menu</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-end text-nowrap">
                                <?php if ($own): ?>
                                    <button class="btn btn-sm btn-soft" data-edit="<?= e(json_encode($p)) ?>"
                                            data-modal="prodModal" data-title="Edit item">Edit</button>
                                    <form method="post" class="d-inline" onsubmit="return confirm('Delete this item?')">
                                        <?= legacy_legacy_legacy_csrf_field() ?>
                                        <input type="hidden" name="do" value="delete_product">
                                        <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
                                        <button class="btn btn-sm btn-outline-danger">Delete</button>
                                    </form>
                                <?php elseif ($p['active']): ?>
                                    <button class="btn btn-sm btn-soft"
                                            data-edit="<?= e(json_encode(['id' => $p['id'], 'price' => $p['bprice']])) ?>"
                                            data-modal="priceModal" data-title="Price of <?= e($p['name']) ?> at this branch">Set price</button>
                                    <form method="post" class="d-inline">
                                        <?= legacy_legacy_legacy_csrf_field() ?>
                                        <input type="hidden" name="do" value="branch_hide">
                                        <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
                                        <button class="btn btn-sm <?= $p['bhidden'] ? 'btn-outline-light' : 'btn-outline-danger' ?>">
                                            <?= $p['bhidden'] ? 'Show' : 'Hide' ?>
                                        </button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php if ($totalPages > 1): ?>
        <nav class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3" aria-label="Product table pages">
            <span class="small text-secondary">Page <?= $currentPage ?> of <?= $totalPages ?></span>
            <ul class="pagination pagination-sm mb-0">
                <li class="page-item <?= $currentPage <= 1 ? 'disabled' : '' ?>">
                    <a class="page-link" href="<?= e($paginationUrl(max(1, $currentPage - 1))) ?>" aria-label="Previous">Previous</a>
                </li>
                <?php
                $firstPage = max(1, $currentPage - 2);
                $lastPage = min($totalPages, $currentPage + 2);
                for ($pg = $firstPage; $pg <= $lastPage; $pg++):
                ?>
                    <li class="page-item <?= $pg === $currentPage ? 'active' : '' ?>">
                        <a class="page-link" href="<?= e($paginationUrl($pg)) ?>"><?= $pg ?></a>
                    </li>
                <?php endfor; ?>
                <li class="page-item <?= $currentPage >= $totalPages ? 'disabled' : '' ?>">
                    <a class="page-link" href="<?= e($paginationUrl(min($totalPages, $currentPage + 1))) ?>" aria-label="Next">Next</a>
                </li>
            </ul>
        </nav>
    <?php endif; ?>
</div>

<!-- Add or edit product modal -->
<div class="modal fade" id="prodModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="post" enctype="multipart/form-data" class="modal-content">
            <?= legacy_legacy_legacy_csrf_field() ?>
            <input type="hidden" name="do" value="product">
            <input type="hidden" name="id" value="">

            <div class="modal-header">
                <h2 class="modal-title h5">Item</h2>
                <button
                    type="button"
                    class="btn-close"
                    data-bs-dismiss="modal"
                    aria-label="Close"
                ></button>
            </div>

            <div class="modal-body row g-3">
                <div class="col-12">
                    <div class="form-text mt-0">
                        This item will only appear at <?= e($branch['name']) ?>.
                    </div>
                </div>

                <div class="col-12">
                    <label class="form-label" for="pn">Name</label>
                    <input class="form-control" id="pn" name="name" required>
                </div>

                <div class="col-12">
                    <label class="form-label" for="pd">Short description</label>
                    <input class="form-control" id="pd" name="description" maxlength="200">
                </div>

                <div class="col-12">
                    <label class="form-label" for="productImage">Product picture</label>
                    <input class="form-control" type="file" id="productImage" name="product_image"
                           accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp">
                    <div class="form-text">Optional. JPG, PNG, or WEBP; maximum 3 MB. Leave empty to keep the current picture.</div>
                    <div class="mt-2" id="productImagePreviewWrap" hidden>
                        <img id="productImagePreview" src="" alt="Product image preview"
                             style="width:112px;height:112px;object-fit:cover;border-radius:12px;border:1px solid var(--bs-border-color);">
                    </div>
                </div>

                <div class="col-6">
                    <label class="form-label" for="pc">Category</label>
                    <select class="form-select" id="pc" name="category_id">
                        <option value="">None</option>
                        <?php foreach ($cats as $c): ?>
                            <option value="<?= (int)$c['id'] ?>">
                                <?= e($c['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-6">
                    <label class="form-label" for="pt">Cup color</label>
                    <input
                        class="form-control form-control-color w-100"
                        type="color"
                        id="pt"
                        name="tone"
                        value="#8a5a3b"
                    >
                </div>

                <!-- Used to fill the size prices when editing an item. -->
                <input type="hidden" name="price" value="">
                <input type="hidden" name="sizes" value="">

                <div class="col-6">
                    <label class="form-label" for="pm">Medium (M) price (₱)</label>
                    <input class="form-control" type="number" step="0.01" min="1" max="9999" id="pm" name="price_m" required>
                </div>

                <div class="col-6">
                    <label class="form-label" for="pl">Large (L) price (₱)</label>
                    <input class="form-control" type="number" step="0.01" min="1" max="9999" id="pl" name="price_l">
                </div>

                <div class="col-12">
                    <div class="form-text mt-0">
                        Sizes are built in: just type the price of each size.
                        Leave Large empty if this item has only one size (it is then sold at the Medium price).
                    </div>
                </div>

                <div class="col-12">
                    <div class="form-check">
                        <input
                            class="form-check-input"
                            type="checkbox"
                            id="pa"
                            name="active"
                            checked
                        >
                        <label class="form-check-label" for="pa">
                            Visible on the menu
                        </label>
                    </div>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-soft" data-bs-dismiss="modal">
                    Cancel
                </button>
                <button class="btn btn-primary">Save item</button>
            </div>
        </form>
    </div>
</div>

<!-- Branch price modal -->
<div class="modal fade" id="priceModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="post" class="modal-content">
            <?= legacy_legacy_legacy_csrf_field() ?>
            <input type="hidden" name="do" value="branch_price">
            <input type="hidden" name="id" value="">

            <div class="modal-header">
                <h2 class="modal-title h5">Price at this branch</h2>
                <button
                    type="button"
                    class="btn-close"
                    data-bs-dismiss="modal"
                    aria-label="Close"
                ></button>
            </div>

            <div class="modal-body">
                <label class="form-label" for="bpr">
                    Price at <?= e($branch['name']) ?> (₱)
                </label>

                <input
                    class="form-control"
                    type="number"
                    step="0.01"
                    min="1"
                    id="bpr"
                    name="price"
                >

                <div class="form-text">
                    Only this branch is affected. For items with sizes, this is the
                    price of the default size (Medium), and the other sizes move by
                    the same amount. Leave empty to use the shared price.
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-soft" data-bs-dismiss="modal">
                    Cancel
                </button>
                <button class="btn btn-primary">Save price</button>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    const input = document.getElementById('productImage');
    const wrap = document.getElementById('productImagePreviewWrap');
    const preview = document.getElementById('productImagePreview');
    if (!input || !wrap || !preview) return;
    let objectUrl = null;
    input.addEventListener('change', function () {
        if (objectUrl) URL.revokeObjectURL(objectUrl);
        const file = input.files && input.files[0];
        if (!file) {
            wrap.hidden = true;
            preview.removeAttribute('src');
            return;
        }
        if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type) || file.size > 3 * 1024 * 1024) {
            input.value = '';
            wrap.hidden = true;
            alert('Choose a JPG, PNG, or WEBP image that is 3 MB or smaller.');
            return;
        }
        objectUrl = URL.createObjectURL(file);
        preview.src = objectUrl;
        wrap.hidden = false;
    });
    // Fill the Medium / Large prices when an existing item is edited.
    var prodForm = document.querySelector('#prodModal form');
    if (prodForm) {
        prodForm.addEventListener('modalfill', function () {
            var m = '', l = '';
            (prodForm.elements['sizes'].value || '').split(',').forEach(function (part) {
                var x = part.split('=');
                var k = (x[0] || '').trim().toUpperCase();
                var v = (x[1] || '').trim();
                if (k === 'M') m = v; else if (k === 'L') l = v;
            });
            if (m === '') m = prodForm.elements['price'].value;
            prodForm.elements['price_m'].value = m;
            prodForm.elements['price_l'].value = l;
        });
    }
    document.getElementById('prodModal')?.addEventListener('hidden.bs.modal', function () {
        input.value = '';
        wrap.hidden = true;
        preview.removeAttribute('src');
        if (objectUrl) URL.revokeObjectURL(objectUrl);
        objectUrl = null;
    });
})();
</script>

<?php
portal_foot('<script src="' . e(legacy_asset('assets/js/admin.js')) . '"></script>');
?>