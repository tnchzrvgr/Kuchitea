<?php

// Load configuration
require_once __DIR__ . '/../config.php';

date_default_timezone_set(TIMEZONE);

// Database
function pdo(): PDO {
    static $pdo = null;

    if (!$pdo) {
        $pdo = new PDO(
            'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
            DB_USER,
            DB_PASS,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]
        );

        $pdo->exec("SET time_zone = '+08:00'");
    }

    return $pdo;
}

function q(string $sql, array $p = []): PDOStatement {
    $s = pdo()->prepare($sql);
    $s->execute($p);

    return $s;
}
function legacy_asset(string $path): string {
    return asset(ltrim($path, '/'));
}
// Common helper functions
// Laravel already provides e() globally; reuse it instead of redeclaring it.

function legacy_redirect(string $p): void {
    $full = preg_match('#^https?://#', $p)
        || (BASE_URL !== '' && strpos($p, BASE_URL . '/') === 0);

    header('Location: ' . str_replace(' ', '%20', $full ? $p : url($p)));
    exit;
}

function money($n): string {
    return '₱' . number_format((float)$n, 2);
}

function ip(): string {
    return $_SERVER['REMOTE_ADDR'] ?? 'cli';
}

function flash(?string $type = null, ?string $msg = null) {
    if ($type !== null) {
        $_SESSION['flash'][] = [$type, $msg];
        return null;
    }

    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);

    return $f;
}

function csrf(): string {
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }

    return $_SESSION['csrf'];
}

function legacy_legacy_legacy_csrf_field(): string {
    return '<input type="hidden" name="csrf" value="' . e(csrf()) . '">';
}

function csrf_ok(): bool {
    return isset($_POST['csrf'], $_SESSION['csrf'])
        && hash_equals($_SESSION['csrf'], (string)$_POST['csrf']);
}

// ---------- QR ordering: customers can only order after scanning the café's QR ----------

// Make sure the branches table has the qr_token column (adds it once if missing).
function qr_ready(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        q('SELECT qr_token FROM branches LIMIT 1');
    } catch (Throwable $e) {
        q('ALTER TABLE branches ADD COLUMN qr_token VARCHAR(32) DEFAULT NULL');
    }
}

// Get a branch's secret QR code. $renew = true makes a new one (the old QR stops working).
function branch_qr_token(int $bid, bool $renew = false): string {
    qr_ready();
    $t = (string) q('SELECT qr_token FROM branches WHERE id = ?', [$bid])->fetchColumn();

    if ($t === '' || $renew) {
        $t = bin2hex(random_bytes(6));
        q('UPDATE branches SET qr_token = ? WHERE id = ?', [$t, $bid]);
    }
    return $t;
}

// Let the customer in only if they scanned this branch's QR. Call on menu and checkout pages.
function qr_gate(array $branch): void {
    $bid  = (int) $branch['id'];
    $real = branch_qr_token($bid);
    $given = (string) ($_GET['t'] ?? '');

    // Just scanned: remember it for this phone, then hide the code from the address bar.
    if ($given !== '' && hash_equals($real, $given)) {
        $_SESSION['qr'][$bid] = $real;

        if ($_SERVER['REQUEST_METHOD'] === 'GET') {
            $qs = $_GET;
            unset($qs['t']);
            legacy_redirect(basename($_SERVER['SCRIPT_NAME']) . '?' . http_build_query($qs));
        }
        return;
    }

    // Scanned earlier and the code is still the current one.
    if (isset($_SESSION['qr'][$bid]) && hash_equals($real, (string) $_SESSION['qr'][$bid])) {
        return;
    }

    // Not scanned (or the QR was replaced): ask them to scan.
    unset($_SESSION['qr'][$bid]);
    http_response_code(403);
    $title = 'Scan the QR code';
    include __DIR__ . '/header.php';
    ?>
    <div class="container auth-wrap">
      <div class="panel auth-card text-center">
        <i class="bi bi-qr-code-scan text-caramel" style="font-size:3.5rem"></i>
        <h1 class="h4 mt-2">Scan the QR code to order</h1>
        <p class="text-secondary">
          Ordering is only available inside <b class="text-light"><?= e($branch['name']) ?></b>.
          Scan the QR code at the counter or on your table with your phone camera.
        </p>
        <a class="btn btn-soft" href="<?= e(url('index.php')) ?>">Back to the website</a>
      </div>
    </div>
    <?php
    include __DIR__ . '/footer.php';
    exit;
}

// The QR code opens the home page. This remembers which café the customer scanned and returns that
// branch (or null if nothing was scanned, or the QR was replaced since). Call it before any output.
function qr_landing(): ?array {
    $given = (string) ($_GET['t'] ?? '');
    $bid   = (int) ($_GET['branch'] ?? 0);

    // Just scanned: check the secret code, remember it, then clean the address bar.
    if ($bid > 0 && $given !== '') {
        $b = q('SELECT * FROM branches WHERE id=? AND active=1', [$bid])->fetch();
        if ($b && hash_equals(branch_qr_token($bid), $given)) {
            $_SESSION['qr'][$bid] = $given;
            $_SESSION['scan_branch'] = $bid;
            legacy_redirect('index.php');
        }
    }

    // Scanned earlier on this phone and the code is still the current one.
    $sid = (int) ($_SESSION['scan_branch'] ?? 0);
    if ($sid > 0) {
        $b = q('SELECT * FROM branches WHERE id=? AND active=1', [$sid])->fetch();
        if ($b && isset($_SESSION['qr'][$sid]) && hash_equals(branch_qr_token($sid), (string) $_SESSION['qr'][$sid])) {
            return $b;
        }
        unset($_SESSION['scan_branch']);
    }
    return null;
}

// Ask Google if the "I'm not a robot" box was really ticked.
function recaptcha_ok(): bool {
    $token = (string)($_POST['g-recaptcha-response'] ?? '');
    $GLOBALS['RC_DEBUG'] = '';
    if ($token === '') {
        $GLOBALS['RC_DEBUG'] = 'NO TOKEN: the box gave no token (box not ticked, or the widget did not load / invalid domain)';
        return false;
    }

    $data = http_build_query(['secret' => RECAPTCHA_SECRET_KEY, 'response' => $token]);
    $url  = 'https://www.google.com/recaptcha/api/siteverify';
    $json = false;

    if (function_exists('curl_init')) {
        // cURL is the most reliable on XAMPP
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $data,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8,
            CURLOPT_SSL_VERIFYPEER => false,   // XAMPP often has no CA bundle; fine for a school project
        ]);
        $json = curl_exec($ch);
        curl_close($ch);
    }
    if ($json === false || $json === null) {
        $ctx = stream_context_create(['http' => [
            'method' => 'POST', 'header' => 'Content-type: application/x-www-form-urlencoded',
            'content' => $data, 'timeout' => 8,
        ]]);
        $json = @file_get_contents($url, false, $ctx);
    }
    $res = json_decode((string)$json, true);

    // Keep the reason so the page can show it while RECAPTCHA_DEBUG is true (config.php)
    if (empty($res['success'])) {
        $GLOBALS['RC_DEBUG'] = ($json === false || $json === null || $json === '')
            ? 'NO RESPONSE FROM GOOGLE: internet / cURL problem on this PC'
            : 'GOOGLE SAID: ' . (string)$json;
    }

    return !empty($res['success']);
}

// ---- Bot check used by the login pages and checkout --------------------------------------------
// On localhost (the key's registered domain) the real Google reCAPTCHA is used.
// When the site is opened any other way (QR code on a phone: http://192.168.x.x/...), Google refuses the key
// ("Invalid domain for site key") or shows a test banner, so a simple built-in check is used instead:
// a small math question plus a hidden trap field that bots fill in.
function captcha_is_google(): bool {
    // CAPTCHA_MODE (config.php): 'google' = always the real reCAPTCHA, 'auto' = reCAPTCHA only on localhost
    if (!defined('CAPTCHA_MODE') || CAPTCHA_MODE === 'google') return true;
    $h = strtolower(preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost')));
    return in_array($h, ['localhost', '127.0.0.1', '[::1]'], true);
}

function captcha_ok(): bool {
    if (captcha_is_google()) return recaptcha_ok();

    $GLOBALS['RC_DEBUG'] = '';
    $q = $_SESSION['kc_math'] ?? null;
    unset($_SESSION['kc_math']);

    if (post('kc_website') !== '') return false;

    $ans = post('kc_answer');
    if ($ans === '') {
        $GLOBALS['RC_DEBUG'] = 'NO TOKEN';
        return false;
    }

    return is_array($q)
        && preg_match('/^\d{1,3}$/', $ans)
        && (int)$ans === $q[0] + $q[1];
}

function captcha_error(): string {
    if (captcha_is_google()) return recaptcha_error();
    return ($GLOBALS['RC_DEBUG'] ?? '') === 'NO TOKEN'
        ? 'Please answer the security question first.'
        : 'Wrong answer. Please answer the new security question.';
}

// The widget. $checkout = true also unlocks/locks the #placeBtn through kcCaptchaOk()/kcCaptchaOff().
function captcha_html(bool $checkout = false): string {
    if (captcha_is_google()) {
        $cb = $checkout ? ' data-callback="kcCaptchaOk" data-expired-callback="kcCaptchaOff" data-error-callback="kcCaptchaOff"' : '';
        return '<div class="kc-captcha"><div class="g-recaptcha" data-sitekey="' . e(RECAPTCHA_SITE_KEY) . '" data-theme="light"' . $cb . '></div></div>'
             . '<script src="https://www.google.com/recaptcha/api.js" async defer></script>';
    }

    $a = random_int(2, 9);
    $b = random_int(2, 9);
    $_SESSION['kc_math'] = [$a, $b];
   $on = $checkout ? ' oninput="kcCaptchaOk()"' : '';

    return '<div class="kc-captcha mb-2">'
         . '<label class="form-label small mb-1" for="kcAnswer"><i class="bi bi-shield-check"></i> Security check: what is <b>' . $a . ' + ' . $b . '</b>?</label>'
         . '<input type="text" class="form-control" id="kcAnswer" name="kc_answer" inputmode="numeric" maxlength="3" autocomplete="off" required' . $on . '>'
         . '<input type="text" name="kc_website" value="" tabindex="-1" autocomplete="off" aria-hidden="true" style="position:absolute;left:-9999px;width:1px;height:1px;opacity:0">'
         . '</div>';
}

// Friendly reCAPTCHA error text (+ the debug text when RECAPTCHA_DEBUG is true).
function recaptcha_error(): string {
    $why = (string)($GLOBALS['RC_DEBUG'] ?? '');
    if (strpos($why, 'NO TOKEN') === 0) {
        $msg = 'Please tick "I\'m not a robot" first.';
    } elseif (strpos($why, 'timeout-or-duplicate') !== false) {
        $msg = 'Please tick "I\'m not a robot" again.';
    } elseif (strpos($why, 'NO RESPONSE') === 0) {
        $msg = 'Cannot reach Google reCAPTCHA. Check the internet connection and try again.';
    } else {
        $msg = 'reCAPTCHA check failed. Please tick "I\'m not a robot" again.';
    }
    return $msg . recaptcha_debug();
}

// Extra text for the reCAPTCHA error message (only when RECAPTCHA_DEBUG is true in config.php).
function recaptcha_debug(): string {
    if (!defined('RECAPTCHA_DEBUG') || !RECAPTCHA_DEBUG) return '';
    return ' [DEBUG: ' . ($GLOBALS['RC_DEBUG'] ?? '') . ']';
}

function post(string $k, string $d = ''): string {
    return trim((string)($_POST[$k] ?? $d));
}

function json_out($data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

/* Sessions: one separate session per portal.
   guest -> kc_guest (public pages: only used for CSRF and flash messages, no customer accounts)
   staff -> kc_staff
   admin -> kc_admin (administrators + owner)

   Different cookies allow each role to be signed in
   at the same time in one browser. */

// Portal roles and page destinations
const PORTAL_ROLES = [
    'guest' => [],
    'staff' => ['staff'],
    'admin' => ['admin', 'owner']
];

const PORTAL_LOGIN = [
    'guest' => 'index.php',
    'staff' => 'staff/login.php',
    'admin' => 'admin/login.php'
];

const PORTAL_HOME = [
    'guest' => 'index.php',
    'staff' => 'staff/index.php',
    'admin' => 'admin/index.php'
];

// Start the selected portal session
function portal_start(string $portal): void {
    $GLOBALS['PORTAL'] = $portal;

    if (session_status() === PHP_SESSION_NONE) {
        session_name('kc_' . $portal);

        session_set_cookie_params([
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax'
        ]);

        session_start();
    }
}

// Get the currently logged-in user
function me(): ?array {
    return $_SESSION['user'] ?? null;
}

// Check user role and account status
function require_role(array $roles): array {
    $portal = $GLOBALS['PORTAL'] ?? 'guest';
    $u = me();

    if ($u) {
        $row = q(
            'SELECT id,name,email,role,branch_id,status
             FROM users
             WHERE id=?',
            [$u['id']]
        )->fetch();

        if (
            !$row
            || $row['status'] !== 'active'
            || !in_array($row['role'], PORTAL_ROLES[$portal], true)
        ) {
            $_SESSION = [];
            $u = null;
        } else {
            $_SESSION['user'] = $u = $row;
        }
    }

    if (!$u) {
    legacy_redirect(
        PORTAL_LOGIN[$portal]
        . '?next='
        . urlencode($_SERVER['REQUEST_URI'] ?? '')
    );
}

    if (!in_array($u['role'], $roles, true)) {
        http_response_code(403);

        exit(
            '<!doctype html><meta charset="utf-8"><title>No access</title>'
            . '<body style="font-family:sans-serif;background:#241510;color:#f2e8dc;display:grid;place-items:center;height:100vh;margin:0">'
            . '<div style="text-align:center"><h1>You don’t have access to this page</h1>'
            . '<p>Your role (' . e($u['role']) . ') can’t open it.</p>'
            . '<a style="color:#d9a05b" href="' . e(url(PORTAL_HOME[$portal])) . '">Back to your home page</a></div>'
        );
    }

    return $u;
}

// Restrict administrators to their assigned branch
function require_admin_scope(array $roles = ['admin']): array {
    $u = require_role($roles);

    if ($u['role'] === 'admin' && !$u['branch_id']) {
        http_response_code(403);

        exit(
            '<!doctype html><meta charset="utf-8"><title>No branch</title>'
            . '<body style="font-family:sans-serif;background:#241510;color:#f2e8dc;display:grid;place-items:center;height:100vh;margin:0">'
            . '<div style="text-align:center"><h1>Your admin account has no branch yet</h1>'
            . '<p>Every administrator manages one branch. Ask the owner to assign yours.</p>'
            . '<a style="color:#d9a05b" href="' . e(url('admin/logout.php')) . '">Sign out</a></div>'
        );
    }

    return $u;
}

// Get the allowed branch for the current user
function scoped_branch(array $u, int $requested = 0): int {
    return $u['role'] === 'admin' ? (int)$u['branch_id'] : $requested;
}

// Validate the next page after login
function safe_next(?string $n, string $fallback): string {
    $n = rawurldecode((string)$n);

    return (
        $n !== ''
        && strpos($n, BASE_URL . '/') === 0
        && strpos($n, '//') !== 0
        && strpos($n, '://') === false
    ) ? $n : url($fallback);
}

// Activity logging
function log_action(
    string $action,
    string $details = '',
    ?array $user = null,
    ?int $branchId = null
): void {
    $u = $user ?? me();

    try {
        q(
            'INSERT INTO activity_logs(user_id,user_name,role,action,details,ip,branch_id)
             VALUES(?,?,?,?,?,?,?)',
            [
                $u['id'] ?? null,
                $u['name'] ?? 'guest',
                $u['role'] ?? 'guest',
                $action,
                $details,
                ip(),
                $branchId ?? ($u['branch_id'] ?? null)
            ]
        );
    } catch (Throwable $e) {
        // Logging must never break a page
    }
}

// Login authentication.
// Step 1 of the staff/admin/owner sign-in: checks the email and password only.
// With $defer = true (used by the staff and admin portals) the person is NOT signed in yet:
// the account is parked in $_SESSION['face_pending'] and must pass face recognition
// (staff/face.php or admin/face.php) before complete_login() creates the real session.

function attempt_login(string $email, string $pass, string $portal, bool $defer = false, string $next = ''): array {
    q('DELETE FROM login_attempts WHERE created_at < (NOW() - INTERVAL 1 DAY)');

    $tries = q(
        'SELECT COUNT(*) FROM login_attempts
         WHERE email=? AND created_at > (NOW() - INTERVAL 15 MINUTE)',
        [$email]
    )->fetchColumn();

    if ($tries >= 6) {
        return ['error' => 'Too many failed attempts. Try again in 15 minutes.'];
    }

    $u = q('SELECT * FROM users WHERE email=?', [$email])->fetch();

    if (
        !$u
        || !password_verify($pass, $u['password_hash'])
        || !in_array($u['role'], PORTAL_ROLES[$portal] ?? [], true)
    ) {
        q('INSERT INTO login_attempts(email,ip) VALUES(?,?)', [$email, ip()]);
        return ['error' => 'Wrong email or password.'];
    }

    if ($u['status'] !== 'active') {
        return ['error' => 'This account is disabled. Please contact an administrator.'];
    }

    if (!$defer) {
        complete_login($u);
        return ['ok' => true, 'pending' => false];
    }

    // Staff, admin and owner must all pass verification before signing in.
    session_regenerate_id(true);
    unset($_SESSION['user']);

    $_SESSION['face_pending'] = [
        'id' => (int)$u['id'],
        'next' => $next,
        'at' => time(),
        'tries' => 0,
    ];

    return ['ok' => true, 'pending' => true];
}

// Create the signed-in session (called after every sign-in step has passed).
function complete_login(array $u): void {
    session_regenerate_id(true);

    unset($_SESSION['face_pending']);

    $_SESSION['user'] = [
        'id' => $u['id'],
        'name' => $u['name'],
        'email' => $u['email'],
        'role' => $u['role'],
        'branch_id' => $u['branch_id']
    ];

    // Update login details and activity log
    q(
        'UPDATE users SET last_login=NOW() WHERE id=?',
        [$u['id']]
    );

    log_action('login', 'Signed in', $_SESSION['user']);

    q(
        'DELETE FROM login_attempts WHERE email=?',
        [$u['email']]
    );
}

// Log out the current user

function do_logout(string $to): void {
    log_action('logout');

    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();

        setcookie(
            session_name(),
            '',
            [
                'expires' => time() - 42000,
                'path' => $p['path'] ?: '/',
                'domain' => $p['domain'],
                'secure' => $p['secure'],
                'httponly' => $p['httponly'],
                'samesite' => $p['samesite'] ?? 'Lax'
            ]
        );
    }

    session_destroy();

    legacy_redirect($to);
}

// Branch data
function branches(bool $onlyActive = true): array {
    return q(
        'SELECT * FROM branches'
        . ($onlyActive ? ' WHERE active=1' : '')
        . ' ORDER BY name'
    )->fetchAll();
}

/* Menu photo: put a picture in assets/img/menu/ named after the product.
   Capitals, spaces and dashes are ignored.
   No file = the drawn cup/icon is shown instead. */

// Find product image

function product_photo(string $name): ?string {
    $norm = fn($t) => preg_replace(
        '/[^a-z0-9]/',
        '',
        strtolower(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $t) ?: $t)
    );

    $want = $norm($name);
    $dir = __DIR__ . '/../assets/img/menu/';

    $files = glob(
        $dir . '*.{jpg,jpeg,png,webp,JPG,JPEG,PNG,WEBP}',
        GLOB_BRACE
    ) ?: [];

    foreach ($files as $f) {
        if ($norm(pathinfo($f, PATHINFO_FILENAME)) === $want) {
            return legacy_asset(
                'assets/img/menu/' . rawurlencode(basename($f))
            ) . '?v=' . filemtime($f);
        }
    }

    return null;
}

// Draw a cup icon
function cup_svg(string $tone = '#8a5a3b', int $w = 110): string {
    $t = e($tone);

    return '<svg class="cup" width="' . $w . '" viewBox="0 0 120 150" aria-hidden="true">'
        . '<rect x="58" y="2" width="6" height="42" rx="3" fill="#f2e8dc" transform="rotate(8 61 24)"/>'
        . '<path d="M22 42 Q60 24 98 42 L98 48 L22 48Z" fill="#f2e8dc" opacity=".92"/>'
        . '<path d="M26 50 H94 L86 138 Q85 147 77 147 H43 Q35 147 34 138Z" fill="#f2e8dc" fill-opacity=".14" stroke="#f2e8dc" stroke-opacity=".5" stroke-width="2"/>'
        . '<path d="M29 68 H91 L85 138 Q84 144 77 144 H43 Q36 144 35 138Z" fill="' . $t . '"/>'
        . '<g fill="#1b100b"><circle cx="48" cy="133" r="5"/><circle cx="60" cy="135" r="5"/><circle cx="72" cy="133" r="5"/><circle cx="54" cy="124" r="5"/><circle cx="67" cy="125" r="5"/></g></svg>';
}

// Convert order status into readable labels
function status_label(string $s): string {
    return [
        'pending' => 'Waiting for the cashier',
        'accepted' => 'Accepted',
        'preparing' => 'Being prepared',
        'ready' => 'Ready for pickup',
        'completed' => 'Completed',
        'cancelled' => 'Cancelled'
    ][$s] ?? $s;
}

/* ---------- Queue position ----------
   Only the number of PAID orders (accepted / preparing) that are ahead of this one.
   There is no estimated waiting time: the cashier hands out a pager and it buzzes when the order is ready. */
function queue_info(array $o): array {
    $none = ['ahead' => 0, 'paid' => !empty($o['paid_at'])];

    if (!in_array($o['status'], ['pending', 'accepted', 'preparing'], true)) {
        return $none;
    }

    $paidAt = $o['paid_at'] ?? null;
    if ($paidAt) {
        $ahead = (int)q(
            "SELECT COUNT(*) FROM orders
             WHERE branch_id=? AND DATE(created_at)=DATE(?)
               AND status IN ('accepted','preparing')
               AND (paid_at < ? OR (paid_at = ? AND id < ?))",
            [$o['branch_id'], $o['created_at'], $paidAt, $paidAt, $o['id']]
        )->fetchColumn();
    } else {
        // Not paid yet: everybody who is already paid is ahead
        $ahead = (int)q(
            "SELECT COUNT(*) FROM orders
             WHERE branch_id=? AND DATE(created_at)=DATE(?)
               AND status IN ('accepted','preparing')",
            [$o['branch_id'], $o['created_at']]
        )->fetchColumn();
    }

    return ['ahead' => $ahead, 'paid' => (bool)$paidAt];
}

/* Tracking number (replaces customer accounts).
   Every order gets a random code like K7M2-9QXH. Whoever has the code can see
   that order's status, nobody else can guess it (32^8 combinations).
   Letters that look alike (0/O, 1/I) are never generated. */

// Create a new tracking number that no other order uses
function new_track_code(): string {
    $abc = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    do {
        $c = '';

        for ($i = 0; $i < 8; $i++) {
            $c .= $abc[random_int(0, strlen($abc) - 1)];
        }

        $c = substr($c, 0, 4) . '-' . substr($c, 4);
    } while (q('SELECT COUNT(*) FROM orders WHERE track_code=?', [$c])->fetchColumn() > 0);

    return $c;
}

// Clean up what a customer typed ("k7m2 9qxh", "K7M29QXH") into K7M2-9QXH, or '' if it cannot be a code
function clean_track_code(string $raw): string {
    $c = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $raw));

    return strlen($c) === 8 ? substr($c, 0, 4) . '-' . substr($c, 4) : '';
}