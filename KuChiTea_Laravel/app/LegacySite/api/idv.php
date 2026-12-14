<?php
/*
 * First-time identity verification API for staff / admin / owner (JSON).
 *   POST ?portal=staff|admin   Every step is checked here:
 *   start -> upload -> scan -> face -> info -> submit
 * A step only works when the session is at the matching stage, and only for an account that already
 * passed email + password + reCAPTCHA ($_SESSION['face_pending']). On the final step the verification
 * is saved against that account, the face becomes the registered face and the person is signed in.
 */
require_once __DIR__ . '/../includes/face_login.php';

$portal = (string)($_GET['portal'] ?? '');
if (!in_array($portal, ['staff', 'admin'], true)) {
    json_out(['ok' => false, 'error' => 'Unknown portal.'], 400);
}
portal_start($portal);
face_login_ensure_column();
idv_ensure_table();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_out(['ok' => false, 'error' => 'POST only.'], 405);
}
if (!csrf_ok()) {
    json_out(['ok' => false, 'login' => true, 'error' => 'Your session expired. Please sign in again.'], 419);
}

$action = (string)($_POST['action'] ?? '');

// The account that is verifying itself (password + reCAPTCHA already passed).
$acct = face_login_pending();
if (!$acct) {
    json_out(['ok' => false, 'login' => true, 'error' => 'Your sign-in expired. Please enter your email and password again.'], 401);
}
if (face_login_is_verified($acct)) {
    json_out(['ok' => false, 'login' => true, 'error' => 'This account is already verified. Please sign in again to use face recognition.'], 409);
}
$home = ($_SESSION['face_pending']['next'] ?? '') !== '' ? $_SESSION['face_pending']['next'] : url(PORTAL_HOME[$portal]);

// Stop the whole flow after too many failures.
function idv_lock(string $status, string $reason): void {
    $s = idv_get();
    if (!$s) return;
    idv_delete_image($s['file'] ?? null);
    q('UPDATE identity_verifications SET status=?, stage=?, fail_reason=?, completed_at=NOW() WHERE id=?',
      [$status, 'failed', mb_substr($reason, 0, 160), (int)$s['rid']]);
    idv_set(['stage' => 'failed', 'file' => null, 'id_desc' => null, 'live' => null]);
}

switch ($action) {

    // ------------------------------------------------------------ resume the page
    case 'status': {
        $s = idv_get();
        json_out([
            'ok'       => true,
            'stage'    => $s['stage'] ?? 'start',
            'type'     => $s['type'] ?? null,
            'verified' => idv_is_verified(),
        ]);
    }

    // ------------------------------------------------------------ 0. consent + ID type
    case 'start': {
        if (($_POST['consent'] ?? '') !== '1') {
            json_out(['ok' => false, 'error' => 'Please tick the consent box to continue.'], 422);
        }
        $type = (string)($_POST['type'] ?? '');
        if (!isset(IDV_TYPES[$type])) {
            json_out(['ok' => false, 'error' => 'Choose one of the supported ID types.'], 422);
        }

        // At most 10 new attempts per hour per device.
        $recent = (int)q(
            'SELECT COUNT(*) FROM identity_verifications WHERE ip=? AND created_at > (NOW() - INTERVAL 1 HOUR)',
            [ip()]
        )->fetchColumn();
        if ($recent >= 10) {
            json_out(['ok' => false, 'error' => 'Too many attempts. Please wait a while and try again.'], 429);
        }

        // Close any unfinished earlier attempt.
        $old = idv_get();
        if ($old && !in_array($old['stage'] ?? '', ['done', 'failed'], true)) {
            idv_delete_image($old['file'] ?? null);
            q("UPDATE identity_verifications SET status='cancelled', completed_at=NOW() WHERE id=? AND status='started'", [(int)$old['rid']]);
        }
        idv_cleanup_old();

        q('INSERT INTO identity_verifications(user_id, id_type, consent_at, ip, user_agent) VALUES(?, ?, NOW(), ?, ?)',
          [(int)$acct['id'], $type, ip(), mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200)]);
        $rid = (int)pdo()->lastInsertId();

        unset($_SESSION['idv_verified']);
        $_SESSION['idv'] = [
            'rid' => $rid, 'type' => $type, 'stage' => 'upload',
            'scan_tries' => 0, 'face_tries' => 0, 'file' => null,
        ];
        json_out(['ok' => true, 'stage' => 'upload']);
    }

    // ------------------------------------------------------------ 1. upload the ID image
    case 'upload': {
        $s = idv_get();
        if (!$s || !in_array($s['stage'] ?? '', ['upload', 'scan'], true)) {
            json_out(['ok' => false, 'error' => 'That step is not available yet. Please follow the steps in order.', 'stage' => $s['stage'] ?? 'start'], 409);
        }

        $f = $_FILES['id_image'] ?? null;
        if (!$f || $f['error'] !== UPLOAD_ERR_OK) {
            json_out(['ok' => false, 'error' => 'No image received. Please choose a photo of your ID.'], 422);
        }
        if ($f['size'] > 6 * 1024 * 1024) {
            json_out(['ok' => false, 'error' => 'The image is too large (6 MB maximum).'], 422);
        }
        $info = @getimagesize($f['tmp_name']);
        if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            json_out(['ok' => false, 'error' => 'Please upload a JPG, PNG or WEBP photo of the ID.'], 422);
        }
        if ($info[0] < 400 || $info[1] < 250) {
            json_out(['ok' => false, 'error' => 'The image is too small to read. Use a larger, clearer photo.'], 422);
        }

        idv_delete_image($s['file'] ?? null);
        $name = $s['rid'] . '_' . bin2hex(random_bytes(6)) . '.jpg';
        $dest = idv_dir() . '/' . $name;

        // Re-encode as a plain JPEG (drops hidden metadata such as GPS).
        $saved = false;
        if (function_exists('imagecreatefromstring')) {
            $im = @imagecreatefromstring((string)file_get_contents($f['tmp_name']));
            if ($im) {
                $saved = @imagejpeg($im, $dest, 90);
                imagedestroy($im);
            }
        }
        if (!$saved) $saved = @move_uploaded_file($f['tmp_name'], $dest);

        if (!$saved) {
            json_out(['ok' => false, 'error' => 'Could not store the image. Please try again.'], 500);
        }

        idv_set(['stage' => 'scan', 'file' => $name]);
        json_out(['ok' => true, 'stage' => 'scan']);
    }

    // ------------------------------------------------------------ 2. OCR result + ID photo face
    case 'scan': {
        $s = idv_require_stage('scan');
        $type = (string)$s['type'];

        $text   = mb_substr((string)($_POST['ocr_text'] ?? ''), 0, 20000);
        $text2  = mb_substr((string)($_POST['ocr_text2'] ?? ''), 0, 20000);
        $text3  = mb_substr((string)($_POST['ocr_text3'] ?? ''), 0, 20000);
        $digits = mb_substr((string)($_POST['ocr_digits'] ?? ''), 0, 5000);
        $conf   = max(0, min(100, (float)($_POST['ocr_conf'] ?? 0)));
        $idDesc = idv_clean_descriptor(json_decode((string)($_POST['id_desc'] ?? 'null'), true));

        $parsed = idv_parse_multi([$text, $text3, $text2], $digits, $type);
        $reason = '';

        // TEMPORARY DEBUG: save what the browser read, only when something is missing. Delete this block when done.
        if ($parsed['missing']) {
            @file_put_contents(
                storage_path('logs/idv-debug.log'),
                '[' . date('Y-m-d H:i:s') . "] conf=$conf missing=" . implode(',', $parsed['missing'])
                . "\n--- text (gray) ---\n$text\n--- text2 (bw) ---\n$text2\n--- text3 (red) ---\n$text3\n--- digits ---\n$digits\n=========\n\n",
                FILE_APPEND
            );
        }

        if (mb_strlen(trim($text . $text2 . $text3)) < 20) {
            $reason = 'The ID could not be read (almost no text found). Please upload a clearer photo.';
        } elseif ($conf < IDV_MIN_OCR_CONF) {
            $reason = 'The ID photo is blurry, too dark or has glare. Please upload a clearer photo.';
        } elseif ($parsed['missing']) {
            $reason = 'We could not read your ' . implode(', ', $parsed['missing']) . '. Make sure the whole ID is visible, flat and well lit, then upload it again.';
        } elseif ($parsed['expired']) {
            $reason = 'This ID looks expired. Please use a valid (not expired) ID.';
        } elseif (!$idDesc) {
            $reason = 'We could not find a clear face photo on the ID. Please upload a sharper image of the whole ID.';
        }

        $tries = (int)($s['scan_tries'] ?? 0) + 1;
        q('UPDATE identity_verifications SET scan_attempts=?, ocr_confidence=? WHERE id=?', [$tries, round($conf, 2), (int)$s['rid']]);
        idv_set(['scan_tries' => $tries]);

        if ($reason !== '') {
            // The image has to be submitted again.
            idv_delete_image($s['file'] ?? null);
            idv_set(['stage' => 'upload', 'file' => null]);

            if ($tries >= IDV_MAX_SCAN_TRIES) {
                idv_lock('scan_failed', $reason);
                json_out(['ok' => false, 'retry' => false, 'locked' => true,
                          'message' => 'Too many unsuccessful scans. Verification stopped. You can start over.']);
            }
            json_out(['ok' => false, 'retry' => true, 'message' => $reason,
                      'tries_left' => IDV_MAX_SCAN_TRIES - $tries]);
        }

        idv_set([
            'stage'    => 'face',
            'fields'   => $parsed['fields'],
            'id_desc'  => $idDesc,
            'ocr_conf' => round($conf, 2),
        ]);
        json_out(['ok' => true, 'stage' => 'face', 'confidence' => round($conf)]);
    }

    // ------------------------------------------------------------ 3 + 4. face capture + matching
    case 'face': {
        $s = idv_require_stage('face');

        $caps = json_decode((string)($_POST['caps'] ?? 'null'), true);
        if (!is_array($caps)) {
            json_out(['ok' => false, 'retry' => true, 'message' => 'The face capture was not received. Please repeat it.']);
        }

        $res = idv_face_decide($s['id_desc'], $caps);

        $tries = (int)($s['face_tries'] ?? 0) + 1;
        idv_set(['face_tries' => $tries]);

        if (!$res['ok']) {
            q('UPDATE identity_verifications SET face_attempts=? WHERE id=?', [$tries, (int)$s['rid']]);
            json_out(['ok' => false, 'retry' => true, 'message' => $res['reason']]);
        }

        q('UPDATE identity_verifications SET face_attempts=?, face_distance=?, face_match=? WHERE id=?',
          [$tries, $res['distance'], $res['match'] ? 1 : 0, (int)$s['rid']]);

        if ($res['match']) {
            // Keep the live face numbers (no photo): they become the registered face at the final step.
            $live = [];
            foreach (IDV_FACE_STEPS as $step) {
                $live[] = array_map(fn($v) => round($v, 5), idv_clean_descriptor($caps[$step]));
            }
            idv_set(['stage' => 'info', 'face_distance' => $res['distance'], 'live' => $live]);
            json_out(['ok' => true, 'match' => true, 'stage' => 'info', 'distance' => $res['distance']]);
        }

        $why = $res['consistent']
            ? 'The captured face does not match the photo on the ID.'
            : 'The captures did not look like the same person. Please repeat the face capture.';

        if ($tries >= IDV_MAX_FACE_TRIES) {
            idv_lock('face_failed', $why);
            json_out(['ok' => true, 'match' => false, 'retry' => false, 'locked' => true,
                      'message' => $why . ' Verification stopped. You can start over.']);
        }
        json_out(['ok' => true, 'match' => false, 'retry' => true, 'message' => $why,
                  'distance' => $res['distance'], 'tries_left' => IDV_MAX_FACE_TRIES - $tries]);
    }

    // ------------------------------------------------------------ 5. personal information (only after 1-4 passed)
    case 'info': {
        $s = idv_require_stage('info');
        $f = $s['fields'];
        json_out([
            'ok'     => true,
            'fields' => [
                'id_type'     => IDV_TYPES[$s['type']],
                'government'  => idv_is_government($s['type']),
                'full_name'   => $f['full_name'],
                'birth_date'  => $f['birth_date'],
                'age'         => $f['birth_date'] ? idv_age($f['birth_date']) : '',
                'address'     => $f['address'],
                'id_number'   => $f['id_number'],
                'expiry_date' => $f['expiry_date'],
            ],
        ]);
    }

    // ------------------------------------------------------------ 6. final verification
    case 'submit': {
        $s = idv_require_stage('info');
        $orig = $s['fields'];

        if (($_POST['confirm'] ?? '') !== '1') {
            json_out(['ok' => false, 'error' => 'Please confirm that the information is correct.'], 422);
        }

        $name = trim(preg_replace('/\s+/', ' ', (string)($_POST['full_name'] ?? '')));
        $dob  = trim((string)($_POST['birth_date'] ?? ''));
        $addr = mb_substr(trim((string)($_POST['address'] ?? '')), 0, 250);
        $exp  = (string)($orig['expiry_date'] ?? '');   // no longer typed by the user; keeps what the scan read

        if (mb_strlen($name) < 3 || mb_strlen($name) > 120 || !preg_match('/[A-Za-z]{2,}/', $name)) {
            json_out(['ok' => false, 'error' => 'Enter your full name.'], 422);
        }
        if (!idv_valid_date($dob) || $dob >= date('Y-m-d')) {
            json_out(['ok' => false, 'error' => 'Enter a valid date of birth.'], 422);
        }
        $age = idv_age($dob);
        if ($age > 120) {
            json_out(['ok' => false, 'error' => 'Enter a valid date of birth.'], 422);
        }
        if ($exp !== '' && !idv_valid_date($exp)) {
            json_out(['ok' => false, 'error' => 'Enter a valid expiration date or leave it empty.'], 422);
        }
        if ($exp !== '' && $exp < date('Y-m-d')) {
            json_out(['ok' => false, 'error' => 'The ID is expired, so it cannot be verified.'], 422);
        }

        $edited = ($name !== $orig['full_name'] || $dob !== $orig['birth_date'] || $addr !== $orig['address'] || $exp !== $orig['expiry_date']) ? 1 : 0;

        $idno = (string)$orig['id_number'];
        $hash = hash_hmac('sha256', $idno, DB_NAME . '|' . DB_PASS . '|kc-idv');

        // One real ID can only belong to one account.
        $dup = q("SELECT COUNT(*) FROM identity_verifications WHERE id_number_hash=? AND status='verified' AND user_id IS NOT NULL AND user_id<>?",
                 [$hash, (int)$acct['id']])->fetchColumn();
        if ($dup > 0) {
            json_out(['ok' => false, 'error' => 'This ID is already registered to another account.'], 422);
        }
        if (empty($s['live']) || count($s['live']) < 3) {
            json_out(['ok' => false, 'error' => 'The face registration is missing. Please start over.'], 409);
        }

        q("UPDATE identity_verifications
              SET status='verified', stage='done', full_name=?, birth_date=?, age=?, address=?,
                  id_number_masked=?, id_number_hash=?, expiry_date=?, user_edited=?, completed_at=NOW()
            WHERE id=?",
          [$name, $dob, $age, $addr !== '' ? $addr : null, idv_mask_id($idno), $hash,
           $exp !== '' ? $exp : null, $edited, (int)$s['rid']]);

        idv_delete_image($s['file'] ?? null);

        // Mark the account as verified, register the face,
        // and save today's successful authentication.
        q(
            'UPDATE users
             SET id_verified = 1,
                 id_type = ?,
                 id_verified_at = NOW(),
                 id_verification_id = ?,
                 face_data = ?,
                 face_enrolled_at = NOW(),
                 daily_authenticated_at = NOW()
             WHERE id = ?',
            [
                $s['type'],
                (int)$s['rid'],
                json_encode($s['live']),
                (int)$acct['id']
            ]
        );
        $who = ['id' => $acct['id'], 'name' => $acct['name'], 'role' => $acct['role'], 'branch_id' => $acct['branch_id']];
        log_action('identity_verified', 'Identity verification #' . (int)$s['rid'] . ' (' . $s['type'] . ')', $who);

        unset($_SESSION['idv']);

        // Everything passed: sign the person in. The result page then offers the dashboard.
        complete_login($acct);

        json_out([
            'ok'       => true,
            'redirect' => $home,
            'role'     => $acct['role'],
            'result' => [
                'reference' => 'IDV-' . str_pad((string)$s['rid'], 5, '0', STR_PAD_LEFT),
                'name'      => $name,
                'age'       => $age,
                'id_type'   => IDV_TYPES[$s['type']],
                'id_number' => idv_mask_id($idno),
                'date'      => date('M j, Y g:i A'),
                'status'    => 'Verified',
                'distance'  => $s['face_distance'] ?? null,
            ],
        ]);
    }

    // ------------------------------------------------------------ start over / cancel
    case 'reset': {
        $s = idv_get();
        if ($s) {
            idv_delete_image($s['file'] ?? null);
            q("UPDATE identity_verifications SET status='cancelled', completed_at=NOW() WHERE id=? AND status='started'", [(int)$s['rid']]);
        }
        unset($_SESSION['idv']);
        json_out(['ok' => true, 'stage' => 'start']);
    }

    default:
        json_out(['ok' => false, 'error' => 'Unknown action.'], 400);
}