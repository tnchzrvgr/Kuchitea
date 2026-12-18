<?php
/* Ku Chi Tea legacy compatibility configuration, now read from Laravel .env. */

define('DB_HOST', env('DB_HOST', '127.0.0.1'));
define('DB_NAME', env('DB_DATABASE', 'kuchi_tea'));
define('DB_USER', env('DB_USERNAME', 'root'));
define('DB_PASS', env('DB_PASSWORD', ''));

define('RECAPTCHA_SITE_KEY', env('RECAPTCHA_SITE_KEY', '6LcueD4uAAAAADa4YnJYTAl4BmpZuHp0BQMN71T5'));
define('RECAPTCHA_SECRET_KEY', env('RECAPTCHA_SECRET_KEY', '6LcueD4uAAAAAJvqwWyEv2YtcAJ3XrIlpOwoEYqk'));
define('CAPTCHA_MODE', env('CAPTCHA_MODE', 'auto'));
define('RECAPTCHA_DEBUG', false);

define('FACE_LOGIN_THRESHOLD', 0.50);
define('FACE_LOGIN_MAX_TRIES', 5);
define('FACE_LOGIN_PENDING_TTL', 600);
define('IDV_FACE_THRESHOLD', 0.58);
define('IDV_MIN_OCR_CONF', 50);
define('IDV_MAX_SCAN_TRIES', 5);
define('IDV_MAX_FACE_TRIES', 5);
define('TIMEZONE', env('APP_TIMEZONE', 'Asia/Manila'));
define('FACEBOOK_URL', env('FACEBOOK_URL', 'https://www.facebook.com/kuchiteaph/'));

if (!defined('BASE_URL')) {
    define('BASE_URL', '');
}
