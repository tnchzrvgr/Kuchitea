<?php
/*
 * Identity verification + face recognition for staff, administrators and the owner.
 *
 * FIRST sign-in (account not verified yet):
 *   email + password (+ reCAPTCHA) -> ID type + upload -> OCR scan -> face registration
 *   -> face matching with the ID photo -> personal information -> final verification -> dashboard
 *   (staff/verify.php and admin/verify.php, api/idv.php, assets/js/idv.js)
 * NEXT sign-ins (account verified):
 *   email + password (+ reCAPTCHA) -> FACE RECOGNITION -> dashboard
 *   (staff/face.php and admin/face.php, api/face_login.php, assets/js/facelogin.js)
 *
 * - The face captured during verification is the registered face. Only 128 numbers per pose
 *   (descriptors) are stored in users.face_data, never a photo, and the ID photo is deleted.
 * - The person is NOT signed in until the whole flow passes: login_page() only parks the account in
 *   $_SESSION['face_pending']; complete_login() (bootstrap.php) creates the real session.
 * - An admin can reset a staff member's verification (Branch users) when re-verification is needed.
 *
 * face-api.js and Tesseract.js run in the browser; the SERVER re-computes and decides every step.
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/idv.php';   // idv_clean_descriptor(), idv_distance()

if (!defined('FACE_LOGIN_THRESHOLD'))  define('FACE_LOGIN_THRESHOLD', 0.50);  // max distance = same person (lower = stricter)
if (!defined('FACE_LOGIN_MAX_TRIES'))  define('FACE_LOGIN_MAX_TRIES', 5);     // failed face tries before going back to sign in
if (!defined('FACE_LOGIN_PENDING_TTL')) define('FACE_LOGIN_PENDING_TTL', 600); // seconds allowed between password and face

const FACE_ENROLL_STEPS = ['straight', 'left', 'right', 'closer', 'farther'];
const FACE_VERIFY_STEPS = ['straight', 'left', 'right'];

// Add the verification columns to the users table the first time (no manual SQL needed).
function face_login_ensure_column(): void {
    static $done = false;
    
    if ($done) return;
    $done = true;

    $have = [];
    foreach (q('SHOW COLUMNS FROM users')->fetchAll() as $c) $have[$c['Field']] = true;

    $add = [];
    if (empty($have['face_data']))            $add[] = 'ADD COLUMN face_data TEXT NULL';
    if (empty($have['face_enrolled_at']))     $add[] = 'ADD COLUMN face_enrolled_at DATETIME NULL';
    if (empty($have['id_verified']))          $add[] = 'ADD COLUMN id_verified TINYINT(1) NOT NULL DEFAULT 0';
    if (empty($have['id_type']))              $add[] = 'ADD COLUMN id_type VARCHAR(12) NULL';
    if (empty($have['id_verified_at']))       $add[] = 'ADD COLUMN id_verified_at DATETIME NULL';
    if (empty($have['id_verification_id']))   $add[] = 'ADD COLUMN id_verification_id INT NULL';
    if (empty($have['daily_authenticated_at'])) $add[] = 'ADD COLUMN daily_authenticated_at DATETIME NULL';
    if ($add) pdo()->exec('ALTER TABLE users ' . implode(', ', $add));
}

// The account that passed the password step and now has to pass the face step (or null).
function face_login_pending(): ?array {
    $p = $_SESSION['face_pending'] ?? null;
    if (!$p || (time() - (int)$p['at']) > FACE_LOGIN_PENDING_TTL) {
        unset($_SESSION['face_pending']);
        return null;
    }

    $portal = $GLOBALS['PORTAL'] ?? 'guest';
    $u = q('SELECT * FROM users WHERE id=?', [(int)$p['id']])->fetch();
    if (!$u || $u['status'] !== 'active' || !in_array($u['role'], PORTAL_ROLES[$portal] ?? [], true)) {
        unset($_SESSION['face_pending']);
        return null;
    }

    return $u;
}

function face_login_has_face(array $u): bool {
    $d = json_decode((string)($u['face_data'] ?? ''), true);
    return is_array($d) && count($d) >= 3;
}

// Verified = finished the first-time identity verification and has a registered face.
function face_login_is_verified(array $u): bool {
    return !empty($u['id_verified']) && face_login_has_face($u);
}

// Clean the descriptors the browser sent for the given steps. Null when something is missing/invalid.
function face_login_clean_caps($caps, array $steps): ?array {
    if (!is_array($caps)) return null;
    $out = [];
    foreach ($steps as $step) {
        $d = idv_clean_descriptor($caps[$step] ?? null);
        if (!$d) return null;
        $out[$step] = $d;
    }
    return $out;
}

// All poses must come from the same live person (blocks swapping faces between poses).
function face_login_consistent(array $c): bool {
    $limits = ['closer' => 0.65, 'farther' => 0.65, 'left' => 0.80, 'right' => 0.80];
    foreach ($limits as $step => $limit) {
        if (isset($c[$step]) && idv_distance($c['straight'], $c[$step]) > $limit) return false;
    }
    return true;
}

// Compare a live capture with the registered face.
function face_login_decide(array $stored, array $live): array {
    $best = [];
    foreach ($live as $step => $d) {
        $m = 9.0;
        foreach ($stored as $s) {
            $m = min($m, idv_distance($s, $d));
        }
        $best[$step] = $m;
    }

    $t = FACE_LOGIN_THRESHOLD;
    $pass = count(array_filter($best, fn($x) => $x <= $t + 0.05));
    $match = face_login_consistent($live)
        && $best['straight'] <= $t
        && $pass >= 2
        && max($best) <= $t + 0.15;

    return ['match' => $match, 'distance' => round($best['straight'], 4)];
}

// Page shown after the password + reCAPTCHA step for an account that is already verified.
function face_login_page(string $portal, string $loginUrl, string $home): void {
    face_login_ensure_column();

    $u = face_login_pending();
    if (!$u) {
        legacy_redirect($loginUrl);
    }
    if (!face_login_is_verified($u)) {
        legacy_redirect($portal . '/verify.php');   // first time: full identity verification
    }

    $label  = $u['role'] === 'owner' ? 'Owner' : ($u['role'] === 'admin' ? 'Administrator' : 'Staff');
    $steps  = FACE_VERIFY_STEPS;
    $say    = [
        'straight' => 'Look straight at the camera',
        'left'     => 'Slowly turn your head to the left',
        'right'    => 'Now turn your head to the right',
    ];

    $title = 'Face recognition';
    include __DIR__ . '/header.php';
    ?>
    <style>
        .fl-steps { display:flex; flex-wrap:wrap; gap:.4rem; margin:0 0 1.25rem; padding:0; list-style:none; justify-content:center; }
        .fl-steps li { display:flex; align-items:center; gap:.4rem; padding:.3rem .7rem; border:1px solid var(--line, #4a3328); border-radius:999px; font-size:.8rem; color:#b9a898; }
        .fl-steps li.ok { color:#7ee2a8; border-color:#2e9e6a; }
        .fl-steps li.on { color:#fff; border-color:var(--caramel, #d9a05b); }
        .fl-cam { position:relative; width:100%; max-width:420px; margin:0 auto; border-radius:14px; overflow:hidden; background:#000; aspect-ratio:4/3; }
        .fl-cam video, .fl-cam canvas { position:absolute; inset:0; width:100%; height:100%; object-fit:cover; transform:scaleX(-1); }
        .fl-say { font-size:1.2rem; font-weight:700; text-align:center; margin:1rem 0 .25rem; min-height:2rem; }
        .fl-chip { display:inline-flex; align-items:center; gap:.35rem; padding:.2rem .65rem; border-radius:999px; font-size:.8rem; border:1px solid var(--line, #4a3328); color:#b9a898; }
        .fl-chip.ok { color:#7ee2a8; border-color:#2e9e6a; }
        .fl-chip.bad { color:#ffb4a8; border-color:#c0584a; }
        .fl-todo { list-style:none; padding:0; margin:1rem auto 0; display:grid; gap:.35rem; max-width:420px; }
        .fl-todo li { display:flex; gap:.5rem; align-items:center; color:#b9a898; font-size:.92rem; }
        .fl-todo li.cur { color:#fff; font-weight:600; }
        .fl-todo li.done { color:#7ee2a8; }
        .fl-cancel { display:inline-flex; align-items:center; gap:.4rem; padding:.5rem 1.1rem; border:1px solid rgba(217,160,91,.45); border-radius:10px; color:var(--caramel, #d9a05b) !important; font-weight:600; text-decoration:none !important; background:transparent; transition:background .15s, border-color .15s, color .15s; }
        .fl-cancel:hover, .fl-cancel:focus-visible { background:rgba(217,160,91,.14); border-color:var(--caramel, #d9a05b); color:#f0bd7c !important; }
    </style>

    <div class="container auth-wrap" style="max-width:560px">
        <div class="panel auth-card" id="faceApp"
             data-api="<?= e(url('api/face_login.php?portal=' . $portal)) ?>"
             data-csrf="<?= e(csrf()) ?>"
             data-mode="verify"
             data-steps="<?= e(json_encode($steps)) ?>"
             data-say="<?= e(json_encode($say)) ?>"
             data-login="<?= e(url($loginUrl)) ?>">

            <ol class="fl-steps">
                <li class="ok"><i class="bi bi-check-circle-fill"></i> Email &amp; password</li>
                <li class="ok"><i class="bi bi-check-circle-fill"></i> reCAPTCHA</li>
                <li class="on"><i class="bi bi-person-bounding-box"></i> Face recognition</li>
            </ol>

            <h1 class="h4 text-center mb-1">Verify your face</h1>
            <p class="text-center text-secondary small mb-3">
                <?= e($u['name']) ?> · <?= e($label) ?><br>
                Look at the camera and follow the instructions to finish signing in.
                No ID upload is needed.
            </p>

            <div id="notice"></div>

            <div class="fl-cam">
                <video id="cam" autoplay playsinline muted></video>
                <canvas id="camOverlay"></canvas>
            </div>

            <div class="fl-say" id="camSay">Press “Start camera”.</div>
            <div class="d-flex justify-content-center gap-2 mb-2">
                <span class="fl-chip" id="chipFace">Face visible</span>
                <span class="fl-chip" id="chipLight">Lighting</span>
            </div>

            <ul class="fl-todo" id="todo">
                <?php foreach ($steps as $s): ?>
                    <li data-pose="<?= e($s) ?>"><i class="bi bi-circle"></i> <?= e($say[$s]) ?></li>
                <?php endforeach; ?>
            </ul>

            <div class="d-grid gap-2 mt-3">
                <button class="btn btn-primary" id="btnCam" type="button">
                    <i class="bi bi-camera-video"></i> Start camera
                </button>
                <button class="btn btn-soft" id="btnRetry" type="button" style="display:none">
                    <i class="bi bi-arrow-repeat"></i> Repeat face capture
                </button>
            </div>

            <p class="text-center mt-3 mb-0 small">
                <a href="#" id="btnCancel" class="fl-cancel"><i class="bi bi-arrow-left"></i> Cancel and go back to sign in</a>
            </p>
        </div>
    </div>

    <script src="<?= e(legacy_asset('assets/js/facelogin.js')) ?>?v=<?= (int)@filemtime(__DIR__ . '/../assets/js/facelogin.js') ?>"></script>
    <?php
    include __DIR__ . '/footer.php';
    exit;
}
