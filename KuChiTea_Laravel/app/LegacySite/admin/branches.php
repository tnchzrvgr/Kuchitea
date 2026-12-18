<?php

// =====================================================
// 1. LOAD REQUIRED FILES
// =====================================================

// Loads the main system configuration, database connection,
// session handling, and other common functions.
require_once __DIR__ . '/../includes/bootstrap.php';

// Loads the navigation menu for administrators.
require_once __DIR__ . '/../includes/admin_nav.php';

// Loads the common layout of the admin portal.
require_once __DIR__ . '/../includes/portal_layout.php';


// =====================================================
// 2. START ADMIN PORTAL AND CHECK ACCESS
// =====================================================

// Starts the admin portal layout.
portal_start('admin');

// Allows access only to branch administrators.
$user = require_admin_scope(['admin']);

// Gets the branch ID assigned to the logged-in administrator.
// This ensures that the admin can manage only their own branch.
$myB = (int) $user['branch_id'];


// =====================================================
// 3. HANDLE BRANCH UPDATE FORM
// =====================================================

// Checks if the form was submitted using POST.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // Validates the CSRF token to protect against unauthorized form submissions.
    if (!csrf_ok()) {
        flash('danger', 'Session expired. Try again.');
        legacy_redirect('admin/branches.php');
    }

    // Handles the "Make a new QR" button (the form sends do=qr).
    // branch_qr_token($myB, true) creates a NEW random token and saves it
    // in the database (branches.qr_token). The old token is replaced, so the
    // old printed QR no longer matches and stops working.
    // Useful if the QR was shared outside the café or someone is spamming orders.
    if (post('do') === 'qr') {
        branch_qr_token($myB, true);
        log_action('qr_regenerated', 'New ordering QR for branch #' . $myB);
        flash('success', 'New QR created. Print it and replace the old one. The old QR no longer works.');
        legacy_redirect('admin/branches.php');
    }

    // Gets the submitted branch information.
    $name = post('name');
    $addr = post('address');

    // Converts latitude and longitude into numeric values.
    // If the submitted values are not numeric, they will be set to null.
    $lat = is_numeric($_POST['lat'] ?? '')
        ? (float) $_POST['lat']
        : null;

    $lng = is_numeric($_POST['lng'] ?? '')
        ? (float) $_POST['lng']
        : null;


    // -------------------------------------------------
    // 3.1 VALIDATE BRANCH INFORMATION
    // -------------------------------------------------

    // Checks if the required branch name and address are provided.
    if ($name === '' || $addr === '') {

        flash('danger', 'Branch name and address are required.');

    // Checks if latitude and longitude are within valid geographic ranges.
    } elseif (
        ($lat !== null && abs($lat) > 90) ||
        ($lng !== null && abs($lng) > 180)
    ) {

        flash('danger', 'Latitude or longitude is out of range.');

    } else {

        // -------------------------------------------------
        // 3.2 UPDATE BRANCH INFORMATION
        // -------------------------------------------------

        // Updates the information of the administrator's assigned branch.
        // The WHERE condition prevents updating other branches.
        q(
            'UPDATE branches
             SET name = ?,
                 address = ?,
                 phone = ?,
                 hours = ?,
                 lat = ?,
                 lng = ?,
                 active = ?
             WHERE id = ?',
            [
                $name,
                $addr,
                post('phone') ?: null,
                post('hours') ?: '10:00 AM – 9:00 PM',
                $lat,
                $lng,
                isset($_POST['active']) ? 1 : 0,
                $myB
            ]
        );

        // Records the branch update in the system activity logs.
        log_action('branch_updated', $name);

        // Displays a success message after saving.
        flash('success', 'Branch saved.');
    }

    // Returns the administrator to the branch management page.
    legacy_redirect('admin/branches.php');
}


// =====================================================
// 4. FETCH BRANCH INFORMATION
// =====================================================

// QR TOKEN
// Gets this branch's secret token from the database (branches.qr_token).
// If the branch has no token yet, one is created automatically.
// The token is a random code (example: a9f3c27d41be) placed inside the QR link.
// Customers are allowed to order only if the token in the link matches
// the one saved here. The checking is done by qr_gate() in includes/bootstrap.php,
// which is called in menu.php and checkout.php.
$qrToken = branch_qr_token($myB);

// Retrieves the information of the logged-in administrator's branch.
// Also counts the number of staff accounts assigned to that branch.
$b = q(
    'SELECT b.*,
            (
                SELECT COUNT(*)
                FROM users u
                WHERE u.branch_id = b.id
                AND u.role = "staff"
            ) staff
     FROM branches b
     WHERE b.id = ?',
    [$myB]
)->fetch();


// =====================================================
// 5. DISPLAY PAGE HEADER AND NAVIGATION
// =====================================================

// Sets the page title and displays the admin navigation menu.
portal_head('My branch', 'branches.php', admin_nav($user));

?>

<!-- =====================================================
     6. BRANCH PAGE HEADER
====================================================== -->

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">

    <div>
        <h1 class="h3 mb-0">My branch</h1>
    </div>

    <!-- Opens the modal for editing branch information. -->
    <button
        class="btn btn-primary"
        data-edit="<?= e(json_encode($b)) ?>"
        data-modal="brModal"
        data-title="Edit branch"
    >
        <i class="bi bi-pencil"></i> Edit branch
    </button>

</div>


<!-- =====================================================
     7. DISPLAY BRANCH INFORMATION
====================================================== -->

<div class="panel">
    <div class="row g-3">

        <!-- Branch name and address. -->
        <div class="col-md-6">
            <div class="small text-secondary">Branch</div>

            <div class="h5 mb-0">
                <?= e($b['name']) ?>
            </div>

            <div class="text-secondary">
                <?= e($b['address']) ?>
            </div>
        </div>


        <!-- Branch opening hours and contact number. -->
        <div class="col-6 col-md-3">
            <div class="small text-secondary">Opening hours</div>

            <div>
                <?= e($b['hours']) ?>
            </div>

            <div class="small text-secondary mt-2">Phone</div>

            <div>
                <?= e($b['phone'] ?: '–') ?>
            </div>
        </div>


        <!-- Branch coordinates and total staff accounts. -->
        <div class="col-6 col-md-3">
            <div class="small text-secondary">Location</div>

            <div>
                <?= $b['lat'] !== null
                    ? e($b['lat'] . ', ' . $b['lng'])
                    : 'Not set'
                ?>
            </div>

            <div class="small text-secondary mt-2">Staff accounts</div>

            <div>
                <?= (int) $b['staff'] ?>
            </div>
        </div>


        <!-- Displays whether the branch is visible to customers. -->
        <div class="col-12">
            <?= $b['active']
                ? '<span class="badge text-bg-success">Open to customers</span>'
                : '<span class="badge text-bg-secondary">Hidden from customers</span>'
            ?>
        </div>

    </div>
</div>


<!-- =====================================================
     7B. ORDERING QR CODE

     The QR panel shown to the administrator.
     - The canvas below is where the QR image is drawn.
     - The textbox (#qrHost) holds the address of this computer
       (its IP on the café Wi-Fi). It is filled in automatically by
       the script right after this panel.
     - Print QR / Save image / Make a new QR are the buttons.
====================================================== -->

<div class="panel mt-3" id="qrPanel">
    <div class="row g-4 align-items-center">

        <div class="col-md-4 text-center">
            <div class="d-none d-print-block h4 mb-2 text-center">Scan to order · <?= e($b['name']) ?></div>
            <canvas id="qrCanvas" style="max-width:100%;border-radius:12px;background:#fff"></canvas>
        </div>

        <div class="col-md-8">
            <h2 class="h5">Ordering QR code</h2>
            <p class="text-secondary mb-3 no-print">
                Customers can only order after scanning this QR inside the café.
                Print it and place it on the counter or the tables.
            </p>

            <div class="no-print">
                <label class="form-label" for="qrHost">Address of this computer on the café Wi-Fi</label>
                <input class="form-control mb-1" id="qrHost" autocomplete="off">
                <div class="form-text mb-3">
                    Phones must be on the same Wi-Fi. Use the computer's IP (run <code>ipconfig</code>), not <code>localhost</code>.
                </div>

                <div class="small text-secondary mb-3" style="word-break:break-all">
                    Link in the QR: <span id="qrLink"></span>
                </div>

                <div class="d-flex flex-wrap gap-2">
                    <button type="button" class="btn btn-primary" id="qrPrint"><i class="bi bi-printer"></i> Print QR</button>
                    <button type="button" class="btn btn-soft" id="qrSave"><i class="bi bi-download"></i> Save image</button>
                    <form method="post" class="d-inline"
                          onsubmit="return confirm('Make a new QR? The old printed QR will stop working.')">
                        <?= legacy_legacy_legacy_csrf_field() ?>
                        <input type="hidden" name="do" value="qr">
                        <button class="btn btn-outline-light"><i class="bi bi-arrow-repeat"></i> Make a new QR</button>
                    </form>
                </div>
            </div>
        </div>

    </div>
</div>

<!-- Loads the QR library used to draw the QR code. -->
<script src="<?= e(legacy_asset('assets/js/qr.js')) ?>"></script>

<!-- How the QR link is built.
     Full link = http:// + [address of this computer] + [home page path with token]
     Example:    http://192.168.0.23/KuChiTea Cafe/index.php?branch=3&t=a9f3c27d41be
     The address part is detected again every time this page is opened/reloaded,
     so if the PC is on a different Wi-Fi (new IP), the QR is redrawn with the new IP.
     The token part does not change unless "Make a new QR" is clicked. -->
<script>
(function () {
    // STEP 1: PATH + TOKEN. The part of the link after the address:
    // index.php?branch=<branch id>&t=<secret token from the database>.
    var path = <?= json_encode('/index.php?' . http_build_query([
    'branch' => $myB,
    't' => $qrToken
])) ?>;
    // STEP 2: PHP asks the computer for its CURRENT IP address.
    // This is why the address changes automatically after switching Wi-Fi + reload:
    // the PC gets a new IP on the new network, so PHP returns a new value.
   var guess = '192.168.1.6';
    var port = '';
    var h = location.hostname;
    // STEP 3: Check if the admin opened the page using "localhost".
    // Phones cannot open "localhost" (it means the phone itself), so if the
    // page is on localhost we use the detected IP instead. Otherwise we keep
    // the address already shown in the browser.
    var local = (h === 'localhost' || h === '127.0.0.1' || h === '::1');
    var input = document.getElementById('qrHost');
    // Kung naka-deploy ang site sa subfolder (hal. /kuchitea), isama ito sa link.
    // Kinukuha mula sa address ng admin page: lahat ng nasa harap ng "/admin/".
    var adminAt = location.pathname.indexOf('/admin/');
    var basePath = adminAt > 0 ? location.pathname.substring(0, adminAt) : '';
    // Kapag naka-deploy na (hindi localhost), gamitin ang totoong address ng site
    // (hal. kuchitea.cafe). Ang 192.168.x.x ay para lang sa local testing.
    input.value = local ? (guess + port) : location.host;

    // STEP 4: Build the full link and draw the QR from it.
    function draw() {
        var link = location.protocol + '//' + input.value.trim() + basePath + path;
        document.getElementById('qrLink').textContent = link;
        KCQR.draw(document.getElementById('qrCanvas'), link, 300);
    }
    // STEP 5: Redraw the QR whenever the admin edits the address textbox,
    // and draw it once when the page loads.
    input.addEventListener('input', draw);
    draw();

    // Print QR button: prints only the QR panel (print styles are in assets/css/app.css).

    document.getElementById('qrPrint').addEventListener('click', function () {
        document.body.classList.add('printing-qr');
        window.print();
        document.body.classList.remove('printing-qr');
    });
    // Save image button: downloads the QR as a PNG file (kuchi-order-qr.png).
    document.getElementById('qrSave').addEventListener('click', function () {
        var a = document.createElement('a');
        a.href = document.getElementById('qrCanvas').toDataURL('image/png');
        a.download = 'kuchi-order-qr.png';
        a.click();
    });
})();
</script>


<!-- =====================================================
     8. EDIT BRANCH MODAL
====================================================== -->

<div class="modal fade" id="brModal" tabindex="-1" aria-hidden="true">

    <div class="modal-dialog">

        <!-- Form for updating the branch information. -->
        <form method="post" class="modal-content">

            <!-- CSRF protection token. -->
            <?= legacy_legacy_legacy_csrf_field() ?>


            <!-- Modal Header -->
            <div class="modal-header">

                <h2 class="modal-title h5">Branch</h2>

                <button
                    type="button"
                    class="btn-close"
                    data-bs-dismiss="modal"
                    aria-label="Close"
                ></button>

            </div>


            <!-- Modal Body: Branch Information Fields -->
            <div class="modal-body row g-3">

                <!-- Branch Name -->
                <div class="col-12">
                    <label class="form-label" for="bn">
                        Name
                    </label>

                    <input
                        class="form-control"
                        id="bn"
                        name="name"
                        required
                    >
                </div>


                <!-- Branch Address -->
                <div class="col-12">
                    <label class="form-label" for="ba">
                        Address
                    </label>

                    <input
                        class="form-control"
                        id="ba"
                        name="address"
                        required
                    >
                </div>


                <!-- Branch Contact Number -->
                <div class="col-6">
                    <label class="form-label" for="bp">
                        Phone
                    </label>

                    <input
                        class="form-control"
                        id="bp"
                        name="phone"
                    >
                </div>


                <!-- Branch Operating Hours -->
                <div class="col-6">
                    <label class="form-label" for="bh">
                        Opening hours
                    </label>

                    <input
                        class="form-control"
                        id="bh"
                        name="hours"
                        placeholder="10:00 AM – 9:00 PM"
                    >
                </div>


                <!-- Branch Latitude -->
                <div class="col-6">
                    <label class="form-label" for="blat">
                        Latitude
                    </label>

                    <input
                        class="form-control"
                        id="blat"
                        name="lat"
                        inputmode="decimal"
                    >
                </div>


                <!-- Branch Longitude -->
                <div class="col-6">
                    <label class="form-label" for="blng">
                        Longitude
                    </label>

                    <input
                        class="form-control"
                        id="blng"
                        name="lng"
                        inputmode="decimal"
                    >
                </div>


                <!-- Checkbox for controlling branch visibility to customers. -->
                <div class="col-12">
                    <div class="form-check">

                        <input
                            class="form-check-input"
                            type="checkbox"
                            id="bact"
                            name="active"
                            checked
                        >

                        <label class="form-check-label" for="bact">
                            Open to customers
                        </label>

                    </div>
                </div>

            </div>


            <!-- Modal Footer: Cancel and Save Buttons -->
            <div class="modal-footer">

                <!-- Closes the modal without saving changes. -->
                <button
                    type="button"
                    class="btn btn-soft"
                    data-bs-dismiss="modal"
                >
                    Cancel
                </button>

                <!-- Submits the form to save branch information. -->
                <button class="btn btn-primary">
                    Save branch
                </button>

            </div>

        </form>

    </div>
</div>


<?php

// =====================================================
// 9. CLOSE PAGE LAYOUT
// =====================================================

// Loads the required JavaScript file for admin page interactions.
// Also closes the admin portal layout.
portal_foot('<script src="' . e(legacy_asset('assets/js/admin.js')) . '"></script>');

?>