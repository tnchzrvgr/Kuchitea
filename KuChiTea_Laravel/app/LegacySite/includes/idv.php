<?php
/*
 * Integrated Identity Verification: server-side helpers.
 *
 * Flow (enforced here, in this order):
 *   upload -> scan -> face -> info -> done
 *
 * The browser does the heavy work (Tesseract.js OCR + face-api.js face
 * descriptors). The SERVER decides every step: it re-parses the OCR text,
 * re-computes the face distance, and only then moves the session to the next
 * stage. The personal information step cannot be opened before the earlier
 * stages succeeded.
 */

require_once __DIR__ . '/bootstrap.php';

// Fallbacks so an older config.php still works.
if (!defined('IDV_FACE_THRESHOLD')) define('IDV_FACE_THRESHOLD', 0.50);
if (!defined('IDV_MIN_OCR_CONF'))   define('IDV_MIN_OCR_CONF', 35);
if (!defined('IDV_MAX_SCAN_TRIES')) define('IDV_MAX_SCAN_TRIES', 5);
if (!defined('IDV_MAX_FACE_TRIES')) define('IDV_MAX_FACE_TRIES', 5);
if (!defined('REQUIRE_ID_VERIFICATION')) define('REQUIRE_ID_VERIFICATION', false);

const IDV_TYPES = [
    'philsys'  => 'Philippine National ID (PhilSys)',
    'drivers'  => "Driver's License (LTO)",
    'passport' => 'Philippine Passport',
    'umid'     => 'UMID',
    'school'   => 'School ID',
];

// Government-issued IDs are the main accepted IDs. The School ID is an extra option with weaker proof:
// schools issue it, not a government agency, layouts differ a lot and it often has no date of birth.
const IDV_GOVERNMENT = ['philsys', 'drivers', 'passport', 'umid'];

function idv_is_government(string $type): bool {
    return in_array($type, IDV_GOVERNMENT, true);
}

const IDV_STAGES = ['upload' => 1, 'scan' => 2, 'face' => 3, 'info' => 4, 'done' => 5];

const IDV_FACE_STEPS = ['straight', 'left', 'right', 'closer', 'farther'];

// ---------------------------------------------------------------- database

// Create the table the first time (so no manual SQL import is needed).
function idv_ensure_table(): void {
    static $done = false;
    if ($done) return;

    pdo()->exec(
        "CREATE TABLE IF NOT EXISTS identity_verifications (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NULL,
            status ENUM('started','scan_failed','face_failed','verified','cancelled') NOT NULL DEFAULT 'started',
            stage VARCHAR(12) NOT NULL DEFAULT 'upload',
            id_type VARCHAR(12) NOT NULL,
            full_name VARCHAR(120) NULL,
            birth_date DATE NULL,
            age TINYINT UNSIGNED NULL,
            address VARCHAR(255) NULL,
            id_number_masked VARCHAR(32) NULL,
            id_number_hash CHAR(64) NULL,
            expiry_date DATE NULL,
            ocr_confidence DECIMAL(5,2) NULL,
            face_distance DECIMAL(6,4) NULL,
            face_match TINYINT(1) NOT NULL DEFAULT 0,
            scan_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
            face_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
            user_edited TINYINT(1) NOT NULL DEFAULT 0,
            fail_reason VARCHAR(160) NULL,
            consent_at DATETIME NOT NULL,
            ip VARCHAR(45) NULL,
            user_agent VARCHAR(200) NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            completed_at DATETIME NULL,
            INDEX idx_idv_status (status),
            INDEX idx_idv_created (created_at),
            INDEX idx_idv_hash (id_number_hash),
            INDEX idx_idv_user (user_id)
        ) ENGINE=InnoDB"
    );

    // Tables created by the older (customer) version have no user_id yet.
    if (!q("SHOW COLUMNS FROM identity_verifications LIKE 'user_id'")->fetch()) {
        pdo()->exec('ALTER TABLE identity_verifications ADD COLUMN user_id INT NULL AFTER id, ADD INDEX idx_idv_user (user_id)');
    }

    $done = true;
}

// ---------------------------------------------------------------- session state

function idv_get(): ?array {
    return $_SESSION['idv'] ?? null;
}

function idv_set(array $changes): void {
    $_SESSION['idv'] = array_merge($_SESSION['idv'] ?? [], $changes);
}

// A step may only run when the session is exactly at that stage.
function idv_require_stage(string $stage): array {
    $s = idv_get();
    if (!$s || ($s['stage'] ?? '') !== $stage) {
        json_out([
            'ok'    => false,
            'error' => 'That step is not available yet. Please follow the steps in order.',
            'stage' => $s['stage'] ?? 'start',
        ], 409);
    }
    return $s;
}

function idv_dir(): string {
    $d = __DIR__ . '/../storage/idv';
    if (!is_dir($d)) @mkdir($d, 0775, true);
    // Never serve these files directly.
    $ht = $d . '/.htaccess';
    if (!is_file($ht)) {
        @file_put_contents($ht, "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
    }
    return $d;
}

function idv_delete_image(?string $file): void {
    if (!$file) return;
    $path = idv_dir() . '/' . basename($file);
    if (is_file($path)) @unlink($path);
}

// Remove leftovers of abandoned sessions (older than a day).
function idv_cleanup_old(): void {
    foreach (glob(idv_dir() . '/*.jpg') ?: [] as $f) {
        if (@filemtime($f) < time() - 86400) @unlink($f);
    }
}

// ---------------------------------------------------------------- OCR text parsing

const IDV_MONTHS = [
    'JAN' => 1, 'FEB' => 2, 'MAR' => 3, 'APR' => 4, 'MAY' => 5, 'JUN' => 6,
    'JUL' => 7, 'AUG' => 8, 'SEP' => 9, 'OCT' => 10, 'NOV' => 11, 'DEC' => 12,
];

function idv_ymd(int $y, int $m, int $d): ?string {
    if ($y < 1900 || $y > 2100 || !checkdate($m, $d, $y)) return null;
    return sprintf('%04d-%02d-%02d', $y, $m, $d);
}

// Repair a 4-digit year read by OCR (O/@ -> 0, B -> 8, and a 0 read as 6 or 8: 2606 / 2806 -> 2006).
function idv_fix_year(string $y): ?int {
    $y = strtr($y, ['O' => '0', '@' => '0', 'B' => '8']);
    if (!ctype_digit($y) || strlen($y) !== 4) return null;
    $tries = [$y];
    for ($i = 1; $i < 4; $i++) {
        if ($y[$i] === '6' || $y[$i] === '8') { $c = $y; $c[$i] = '0'; $tries[] = $c; }
    }
    foreach ($tries as $c) {
        if ((int)$c >= 1900 && (int)$c <= 2100) return (int)$c;
    }
    return null;
}

// Every date found in one line of text, as Y-m-d.
function idv_dates_in_line(string $line): array {
    $line = strtoupper($line);
    $out = [];

    // 2001-05-17 / 2001/05/17 / 2001.05.17
    if (preg_match_all('#\b((?:19|20)\d{2})[-/. ](\d{1,2})[-/. ](\d{1,2})\b#', $line, $m, PREG_SET_ORDER)) {
        foreach ($m as $x) { $d = idv_ymd((int)$x[1], (int)$x[2], (int)$x[3]); if ($d) $out[] = $d; }
    }
    // 17 MAY 2001 / 17MAY2001
    if (preg_match_all('#\b(\d{1,2})\s*([A-Z]{3,9})\.?,?\s*((?:19|20)\d{2})\b#', $line, $m, PREG_SET_ORDER)) {
        foreach ($m as $x) {
            $mo = IDV_MONTHS[substr($x[2], 0, 3)] ?? 0;
            $d = $mo ? idv_ymd((int)$x[3], $mo, (int)$x[1]) : null;
            if ($d) $out[] = $d;
        }
    }
    // MAY 17, 2001 (the browser OCR sometimes misreads the day or year: 03 -> 63, 2006 -> 2606, so repair them)
    if (preg_match_all('#\b([A-Z]{3,9})\.?\s*([0-9O@]{1,2}),?\s*([0-9OB@]{4})\b#', $line, $m, PREG_SET_ORDER)) {
        foreach ($m as $x) {
            $mo = IDV_MONTHS[substr($x[1], 0, 3)] ?? 0;
            $year = $mo ? idv_fix_year($x[3]) : null;
            $day = str_replace(['O', '@'], '0', $x[2]);
            $d = $year ? idv_ymd($year, $mo, (int)$day) : null;
            // a leading 0 is often read as 6 or 8 (03 -> 63 / 83): try 0 + the second digit
            if (!$d && $year && strlen($day) === 2 && $day[0] > '3') {
                $d = idv_ymd($year, $mo, (int)('0' . $day[1]));
            }
            if ($d) $out[] = $d;
        }
    }
    // 05/17/2001 (month first; day first only when the first number is above 12)
    if (preg_match_all('#\b(\d{1,2})[-/.](\d{1,2})[-/.]((?:19|20)\d{2})\b#', $line, $m, PREG_SET_ORDER)) {
        foreach ($m as $x) {
            $a = (int)$x[1]; $b = (int)$x[2];
            $d = $a > 12 ? idv_ymd((int)$x[3], $b, $a) : idv_ymd((int)$x[3], $a, $b);
            if ($d) $out[] = $d;
        }
    }
    return array_values(array_unique($out));
}

function idv_clean_lines(string $text): array {
    $text = str_replace("\r", "\n", $text);
    $lines = [];
    foreach (explode("\n", $text) as $l) {
        $l = trim(preg_replace('/\s+/', ' ', $l));
        if ($l !== '') $lines[] = $l;
    }
    return $lines;
}

// Does this line look like a field label (so it is not a value)?
function idv_is_label(string $line): bool {
    return (bool)preg_match(
        '/(LAST NAME|FIRST NAME|GIVEN NAME|MIDDLE NAME|SURNAME|APELYIDO|PANGALAN|BIRTH|KAPANGANAKAN|ADDRESS|TIRAHAN|SEX|KASARIAN|NATIONALITY|EXPIR|REPUBLIC|REPUBLIKA|PHILIPPINES|PILIPINAS|LICENSE|AGENCY|BLOOD|EYES|WEIGHT|HEIGHT|SIGNATURE|DATE OF|PLACE OF)/i',
        $line
    );
}

// Value that follows a label (same line after ":" or the next usable line).
function idv_label_value(array $lines, string $labelRe): string {
    foreach ($lines as $i => $line) {
        if (!preg_match($labelRe, $line)) continue;

        // Text after the label on the same line (e.g. "Last Name: DELA CRUZ")
        if (preg_match('/[:]\s*(.+)$/u', $line, $m) && !idv_is_label($m[1]) && preg_match('/[A-Za-z]{2,}/', $m[1])) {
            return trim($m[1]);
        }
        // Otherwise the next line that is not itself a label
        for ($j = $i + 1; $j < min($i + 3, count($lines)); $j++) {
            if (!idv_is_label($lines[$j]) && preg_match('/[A-Za-z]{2,}/', $lines[$j])) {
                return trim($lines[$j]);
            }
        }
    }
    return '';
}

function idv_clean_name_part(string $s): string {
    // OCR often puts a digit inside a word (J0HN, MAR1A, R05E): turn it back into the letter.
    $s = preg_replace_callback('/\b(?=[A-Za-z]*\d)(?=\d*[A-Za-z])[A-Za-z0-9]{2,}\b/', function ($m) {
        return strtr($m[0], ['0' => 'O', '1' => 'I', '5' => 'S', '8' => 'B', '6' => 'G']);
    }, $s);
    $s = preg_replace('/[^A-Za-zÑñ\.\-\' ]+/u', ' ', $s);
    $s = trim(preg_replace('/\s+/', ' ', $s));
    return mb_convert_case(mb_strtolower($s, 'UTF-8'), MB_CASE_TITLE, 'UTF-8');
}

function idv_find_name(array $lines): string {
    // Driver's license: "Last Name, First Name, Middle Name" followed by "DELA CRUZ, JUAN, SANTOS"
    foreach ($lines as $i => $line) {
        if (preg_match('/LAST NAME\s*,\s*FIRST NAME/i', $line)) {
            $val = $lines[$i + 1] ?? '';
            $parts = array_map('trim', explode(',', $val));
            if (count($parts) >= 2 && preg_match('/[A-Za-z]{2,}/', $parts[0]) && preg_match('/[A-Za-z]{2,}/', $parts[1])) {
                $last = $parts[0]; $first = $parts[1]; $mid = $parts[2] ?? '';
                return trim(idv_clean_name_part("$first $mid $last"));
            }
        }
    }

    $last  = idv_label_value($lines, '/(LAST NAME|APELYIDO|SURNAME)/i');
    $given = idv_label_value($lines, '/(GIVEN NAMES?|MGA PANGALAN|FIRST NAME)/i');
    $mid   = idv_label_value($lines, '/(MIDDLE NAME|GITNANG APELYIDO)/i');

    if ($last !== '' && $given !== '') return trim(idv_clean_name_part("$given $mid $last"));

    // Some IDs just have "Name: JUAN S. DELA CRUZ" on one line.
    foreach ($lines as $i => $line) {
        if (preg_match('/^\s*(?:FULL\s+)?NAME\s*[:\-]\s*(.+)$/i', $line, $m) && preg_match('/[A-Za-z]{2,}\s+[A-Za-z]{2,}/', $m[1])) {
            $n = idv_clean_name_part($m[1]);
            if (mb_strlen($n) >= 5) return $n;
        }
    }
    return '';
}

// Labels that end an address block (not every word that merely looks like a label, e.g. "PHILIPPINES" inside an address).
function idv_is_address_stop(string $line): bool {
    return (bool)preg_match(
        '/^\s*(LICENSE\s*N|LIC\.?\s*NO|EXPIRATION|EXPIRY|AGENCY|BLOOD|EYES|WEIGHT|HEIGHT|SIGNATURE|DATE OF|PLACE OF|SEX\b|NATIONALITY|LAST NAME|FIRST NAME|GIVEN NAME|MIDDLE NAME|ID\s*N|PCN|CRN|SSS|CONDITIONS|RESTRICTIONS|DL CODES|[0-9OIL]{4}[-\s][0-9OIL]{4}[-\s][0-9OIL]{4}|[A-Z]\d{2}-\d{2}-\d{6})/i',
        $line
    );
}

// Does this line look like part of a Philippine address?
function idv_looks_like_address(string $line): bool {
    return (bool)preg_match(
        '/\b(BRGY|BARANGAY|BGY|PUROK|ST\.?|STREET|AVE\.?|AVENUE|RD\.?|ROAD|SUBD|SUBDIVISION|VILLAGE|PHASE|BLK|BLOCK|LOT|CITY|MUNICIPALITY|PROVINCE|BATANGAS|CAVITE|LAGUNA|QUEZON|RIZAL|MANILA|LIPA|IBAAN|ZONE|SITIO|COMPOUND|HOMES|PHILIPPINES)\b/i',
        $line
    ) && preg_match('/[A-Za-z]{3,}/', $line);
}

function idv_find_address(array $lines): string {
    // 1) A line with an address label (OCR often misreads it: ADDRES, ADDRE55, TIRAHAN...)
    foreach ($lines as $i => $line) {
        if (!preg_match('/(ADDR[E3][S5]{1,2}\b|ADDRESS|TIRAHAN)/i', $line)) continue;

        $parts = [];

        // Text on the same line after the label, with or without ":" (e.g. "Address 123 Rizal St, Ibaan")
        $same = preg_replace('/^.*?(?:ADDR[E3][S5]{1,2}|ADDRESS|TIRAHAN)\s*(?:\/\s*[A-Za-z]+)?\s*[:\-]?\s*/i', '', $line);
        if ($same !== $line && preg_match('/[A-Za-z0-9]{3,}/', $same) && !idv_is_address_stop($same)) {
            $parts[] = trim($same);
        }

        // The next lines, until the next field label
        for ($j = $i + 1; $j < min($i + 4, count($lines)); $j++) {
            if (idv_is_address_stop($lines[$j])) break;
            if (idv_is_label($lines[$j]) && !idv_looks_like_address($lines[$j])) break;
            if (!preg_match('/[A-Za-z0-9]{2,}/', $lines[$j])) continue;
            $parts[] = $lines[$j];
        }

        $addr = trim(preg_replace('/\s+/', ' ', implode(', ', $parts)), " ,");
        if ($addr !== '') return mb_substr($addr, 0, 250);
    }

    // 2) No readable label: take the lines that look like an address (barangay, street, city, province...)
    $found = [];
    foreach ($lines as $line) {
        if (idv_is_address_stop($line)) continue;
        if (idv_looks_like_address($line) && preg_match('/\d|,/', $line)) $found[] = $line;
        if (count($found) >= 3) break;
    }
    if ($found) {
        $addr = trim(preg_replace('/\s+/', ' ', implode(', ', $found)), " ,");
        return mb_substr($addr, 0, 250);
    }
    return '';
}

function idv_find_id_number(string $text, string $type): string {
    $t = strtoupper($text);

    // PhilSys / UMID numbers are digits only: a letter inside a long number is a misread digit (O->0, I->1, S->5, B->8).
    if ($type === 'philsys' || $type === 'umid') {
        $t = preg_replace_callback('/[0-9OILSB][0-9OILSB\-\s]{8,22}[0-9OILSB]/', function ($m) {
            return strtr($m[0], ['O' => '0', 'I' => '1', 'L' => '1', 'S' => '5', 'B' => '8']);
        }, $t);
    }

    switch ($type) {
        case 'philsys':   // 1234-5678-9012-3456
            if (preg_match('/\b(\d{4})[-\s]?(\d{4})[-\s]?(\d{4})[-\s]?(\d{4})\b/', $t, $m)) {
                return "$m[1]-$m[2]-$m[3]-$m[4]";
            }
            break;
        case 'drivers':   // N01-12-123456
            if (preg_match('/\b([A-Z]\d{2})[-\s]?(\d{2})[-\s]?(\d{6})\b/', $t, $m)) {
                return "$m[1]-$m[2]-$m[3]";
            }
            break;
        case 'passport':  // P1234567A (or older XX1234567)
            if (preg_match('/\b([A-Z]\d{7}[A-Z])\b/', $t, $m)) return $m[1];
            if (preg_match('/\b([A-Z]{2}\d{7})\b/', $t, $m)) return $m[1];
            break;
        case 'umid':      // CRN 0000-0000000-0
            if (preg_match('/\b(\d{4})[-\s]?(\d{7})[-\s]?(\d)\b/', $t, $m)) {
                return "$m[1]-$m[2]-$m[3]";
            }
            break;
        case 'school':    // layouts differ per school: look for a labelled number first, then a number-like token
            if (preg_match('/(?:STUDENT|STUD\.?|ID|EMPLOYEE)\s*(?:NO|NUMBER|#)\.?\s*[:\-]?\s*([A-Z0-9][A-Z0-9\-]{4,15})/', $t, $m)) {
                return $m[1];
            }
            if (preg_match('/\b(\d{2,4}[-\s]\d{3,8}(?:[-\s]\d{1,4})?)\b/', $t, $m)) return preg_replace('/\s+/', '-', $m[1]);
            if (preg_match('/\b(\d{7,12})\b/', $t, $m)) return $m[1];
            break;
    }
    return '';
}

// Turn the raw OCR text into fields and say which required ones are missing.
function idv_parse(string $text, string $type): array {
    $lines = idv_clean_lines($text);
    $today = date('Y-m-d');

    $name    = idv_find_name($lines);
    $address = idv_find_address($lines);
    $idno    = idv_find_id_number($text, $type);

    // Dates: prefer the ones next to a label, then fall back to guessing from all dates.
    $dob = ''; $exp = '';
    foreach ($lines as $i => $line) {
        $near = array_merge(idv_dates_in_line($line), idv_dates_in_line($lines[$i + 1] ?? ''));
        if (!$dob && preg_match('/(BIRTH|KAPANGANAKAN|DOB)/i', $line) && $near) $dob = $near[0];
        if (!$exp && preg_match('/(EXPIR|VALID UNTIL|VALIDITY|PAGKAPASO)/i', $line) && $near) $exp = end($near);
    }
    $all = [];
    foreach ($lines as $line) $all = array_merge($all, idv_dates_in_line($line));
    $all = array_values(array_unique($all));
    sort($all);

    if (!$dob && idv_is_government($type)) {
        foreach ($all as $d) {
            if ($d < $today && $d >= date('Y-m-d', strtotime('-110 years'))) { $dob = $d; break; }
        }
    }
    if (!$exp && $type !== 'philsys') {
        foreach (array_reverse($all) as $d) {
            if ($d > $today) { $exp = $d; break; }
        }
    }

    // A date of birth must be sensible.
    if ($dob && ($dob >= $today || $dob < date('Y-m-d', strtotime('-120 years')))) $dob = '';

    $missing = [];
    if ($name === '')  $missing[] = 'full name';
    // A School ID usually has no date of birth. It is then typed in the review step.
    if ($dob === '' && idv_is_government($type)) $missing[] = 'date of birth';
    if ($idno === '')  $missing[] = 'ID number (' . (IDV_TYPES[$type] ?? $type) . ')';

    return [
        'fields' => [
            'full_name'   => $name,
            'birth_date'  => $dob,
            'address'     => $address,
            'id_number'   => $idno,
            'expiry_date' => $exp,
        ],
        'missing' => $missing,
        'expired' => ($exp !== '' && $exp < $today),
    ];
}

// OCR in the browser often reads only PART of the 16-digit number (first group clipped, last digits cut off).
// Collect every long digit run from every reading, then (1) count full 16-digit readings and
// (2) glue together two partial readings that overlap, e.g. 2068-4935-8695-79 + 68-4935-8695-7916.
function idv_combine_number(array $readings): string {
    $chains = [];
    foreach ($readings as $r) {
        $t = strtoupper((string)$r);
        if (!preg_match_all('/[0-9OILSB|][0-9OILSB|)\]@~.\- \t]{6,30}/', $t, $m)) continue;
        foreach ($m[0] as $run) {
            $d = preg_replace('/\D/', '', strtr($run, ['O' => '0', 'I' => '1', 'L' => '1', '|' => '1', 'S' => '5', 'B' => '8']));
            if (strlen($d) >= 8 && strlen($d) <= 16) $chains[] = $d;
        }
    }
    $votes = [];
    foreach ($chains as $d) {
        if (strlen($d) === 16) $votes[$d] = ($votes[$d] ?? 0) + 2;
    }
    $parts = array_values(array_unique(array_filter($chains, fn($d) => strlen($d) < 16)));
    foreach ($parts as $a) {
        foreach ($parts as $b) {
            if ($a === $b) continue;
            for ($k = min(strlen($a), strlen($b)); $k >= 6; $k--) {
                if (substr($a, -$k) === substr($b, 0, $k) && strlen($a) + strlen($b) - $k === 16) {
                    $c = $a . substr($b, $k);
                    $votes[$c] = ($votes[$c] ?? 0) + 1;
                    break;
                }
            }
        }
    }
    if (!$votes) return '';
    arsort($votes);
    $n = (string) array_key_first($votes);
    return substr($n, 0, 4) . '-' . substr($n, 4, 4) . '-' . substr($n, 8, 4) . '-' . substr($n, 12, 4);
}

// Parse several OCR readings of the same ID and keep, field by field, the first value that was found.
// $digits is the digits-only reading, which is the most reliable source for numeric ID numbers.
function idv_parse_multi(array $texts, string $digits, string $type): array {
    $fields = ['full_name' => '', 'birth_date' => '', 'address' => '', 'id_number' => '', 'expiry_date' => ''];
    foreach ($texts as $t) {
        if (trim((string)$t) === '') continue;
        $p = idv_parse((string)$t, $type);
        foreach ($p['fields'] as $k => $v) {
            if ($fields[$k] === '' && $v !== '') $fields[$k] = $v;
        }
    }

    if (($type === 'philsys' || $type === 'umid') && trim($digits) !== '') {
        // Each digits reading is separated by "=====". Keep the number that most readings agree on.
        $votes = [];
        foreach (explode('=====', $digits) as $reading) {
            $c = idv_find_id_number($reading, $type);
            if ($c !== '') $votes[$c] = ($votes[$c] ?? 0) + 1;
        }
        if ($votes) {
            arsort($votes);
            $fields['id_number'] = (string) array_key_first($votes);
        } elseif ($type === 'philsys') {
            // no clean reading: glue together partial readings from all passes
            $n = idv_combine_number(array_merge($texts, explode('=====', $digits)));
            if ($n !== '') $fields['id_number'] = $n;
        }
    } elseif ($type === 'philsys' && $fields['id_number'] === '') {
        $n = idv_combine_number($texts);
        if ($n !== '') $fields['id_number'] = $n;
    }

    $today = date('Y-m-d');
    $missing = [];
    if ($fields['full_name'] === '') $missing[] = 'full name';
    if ($fields['birth_date'] === '' && idv_is_government($type)) $missing[] = 'date of birth';
    if ($fields['id_number'] === '') $missing[] = 'ID number (' . (IDV_TYPES[$type] ?? $type) . ')';

    return [
        'fields'  => $fields,
        'missing' => $missing,
        'expired' => ($fields['expiry_date'] !== '' && $fields['expiry_date'] < $today),
    ];
}

// ---------------------------------------------------------------- face decision

function idv_clean_descriptor($d): ?array {
    if (!is_array($d) || count($d) !== 128) return null;
    $out = [];
    foreach ($d as $v) {
        if (!is_numeric($v) || !is_finite((float)$v) || abs((float)$v) > 5) return null;
        $out[] = (float)$v;
    }
    return $out;
}

function idv_distance(array $a, array $b): float {
    $s = 0.0;
    for ($i = 0; $i < 128; $i++) { $x = $a[$i] - $b[$i]; $s += $x * $x; }
    return sqrt($s);
}

// $idDesc = descriptor of the photo on the ID, $caps = one descriptor per guided pose.
function idv_face_decide(array $idDesc, array $caps): array {
    $clean = [];
    foreach (IDV_FACE_STEPS as $step) {
        $d = idv_clean_descriptor($caps[$step] ?? null);
        if (!$d) return ['ok' => false, 'reason' => 'The face capture is incomplete. Please repeat it.'];
        $clean[$step] = $d;
    }

    // Compare the front-facing captures with the ID photo.
    $dist = [];
    foreach (['straight', 'closer', 'farther'] as $step) {
        $dist[$step] = idv_distance($idDesc, $clean[$step]);
    }
    $best  = min($dist);
    $avg   = array_sum($dist) / count($dist);

    // Every front-facing capture has to look like the ID photo, not just the best one.
    // The closer / farther captures get a little more room because their faces are scaled differently.
    $limitStep = [
        'straight' => IDV_FACE_THRESHOLD,
        'closer'   => IDV_FACE_THRESHOLD + 0.05,
        'farther'  => IDV_FACE_THRESHOLD + 0.05,
    ];
    $allClose = true;
    foreach ($limitStep as $step => $limit) {
        if ($dist[$step] > $limit) $allClose = false;
    }

    // All captures must come from the same live person (blocks swapping faces between poses).
    $consistent = true;
    $limits = ['closer' => 0.55, 'farther' => 0.55, 'left' => 0.75, 'right' => 0.75];
    foreach ($limits as $step => $limit) {
        if (idv_distance($clean['straight'], $clean[$step]) > $limit) $consistent = false;
    }

    return [
        'ok'         => true,
        'match'      => ($allClose && $avg <= IDV_FACE_THRESHOLD && $consistent),
        'distance'   => round($avg, 4),
        'average'    => round($avg, 4),
        'consistent' => $consistent,
    ];
}

// ---------------------------------------------------------------- misc

function idv_mask_id(string $id): string {
    $len = strlen($id);
    if ($len <= 4) return str_repeat('*', $len);
    return preg_replace('/[A-Za-z0-9]/', '*', substr($id, 0, $len - 4)) . substr($id, -4);
}

function idv_age(string $birth): int {
    try {
        return (int)(new DateTime($birth))->diff(new DateTime('today'))->y;
    } catch (Throwable $e) {
        return 0;
    }
}

function idv_valid_date(string $d): bool {
    return (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4));
}

// True when this browser session finished a successful verification.
function idv_is_verified(): bool {
    return !empty($_SESSION['idv_verified']['id']);
}