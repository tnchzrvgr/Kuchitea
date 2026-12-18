
<?php
/* Public (customer-facing) page header. Set $title before including. No customer accounts: everyone can order and track. */
?>
<!doctype html>
<html lang="en" data-bs-theme="dark">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">

<title><?= e($title ?? 'Ku Chí Tea') ?> · Ku Chí Tea</title>

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

<link href="https://fonts.googleapis.com/css2?family=Bricolage+Grotesque:wght@500;700;800&family=Figtree:wght@400;500;600;700&display=swap" rel="stylesheet">

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">

<link href="<?= e(legacy_asset('assets/css/app.css')) ?>?v=<?= (int) @filemtime(__DIR__ . '/../assets/css/app.css') ?>" rel="stylesheet">
</head>

<body data-base="/">

<nav class="navbar navbar-expand-lg sticky-top kc-nav">
    <div class="container">

        <a class="navbar-brand" href="<?= e(url('/')) ?>">
            <img
                class="kc-logo"
                src="<?= e(legacy_asset('assets/img/logo.png')) ?>"
                alt="Ku Chí Tea"
            >
        </a>

        <button
            class="navbar-toggler"
            type="button"
            data-bs-toggle="collapse"
            data-bs-target="#nav"
            aria-label="Menu"
        >
            <span class="navbar-toggler-icon"></span>
        </button>

        <div class="collapse navbar-collapse" id="nav">

            <ul class="navbar-nav me-auto ms-lg-3">
                <li class="nav-item">
                    <a class="nav-link" href="<?= e(url('/')) ?>#featured">Featured</a>
                </li>

                <li class="nav-item">
                    <a class="nav-link" href="<?= e(url('/')) ?>#branches">Branches</a>
                </li>
            </ul>

            <div class="d-flex gap-2 align-items-center">
                <div class="dropdown">
                    <button class="btn btn-outline-secondary btn-sm dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                        <i class="bi bi-box-arrow-in-right me-1"></i> Staff login
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end">
                        <li><a class="dropdown-item" href="<?= e(url('staff/login.php')) ?>"><i class="bi bi-person-badge me-2"></i>Staff</a></li>
                        <li><a class="dropdown-item" href="<?= e(url('admin/login.php')) ?>"><i class="bi bi-shield-lock me-2"></i>Admin</a></li>
                    </ul>
                </div>
                <a class="btn btn-primary btn-sm" href="<?= e(url('/')) ?>#branches">
                    Order now
                </a>
            </div>

        </div>
    </div>
</nav>

<?php foreach (flash() as [$t, $m]): ?>
    <div class="container mt-3">
        <div class="alert alert-<?= e($t) ?> mb-0" role="alert">
            <?= e($m) ?>
        </div>
    </div>
<?php endforeach; ?>
