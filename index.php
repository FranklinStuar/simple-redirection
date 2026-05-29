<?php

// ─── Security headers ─────────────────────────────────────────────────────────
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');

// ─── Bootstrap ────────────────────────────────────────────────────────────────
define('APP_ROOT', __DIR__);
define('DATA_DIR',  APP_ROOT . '/_app_data_');
define('ENV_FILE',  DATA_DIR . '/.env');

// ─── Read .env (inline — no dependency on the panel's env_get() helper) ───────
$_env = array();
if (file_exists(ENV_FILE)) {
    foreach (file(ENV_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $_envLine) {
        $_envLine = trim($_envLine);
        if ($_envLine === '' || substr($_envLine, 0, 1) === '#' || strpos($_envLine, '=') === false) {
            continue;
        }
        list($_envKey, $_envVal) = explode('=', $_envLine, 2);
        $_env[trim($_envKey)] = trim($_envVal);
    }
}
define('PANEL_PATH', '/' . ltrim(isset($_env['PANEL_PATH']) ? $_env['PANEL_PATH'] : 'connection', '/'));
unset($_envLine, $_envKey, $_envVal);

// ─── Panel dispatch ───────────────────────────────────────────────────────────
$_reqPath = parse_url(isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH);
if (!$_reqPath) {
    $_reqPath = '/';
}
if ($_reqPath === PANEL_PATH || strpos($_reqPath, PANEL_PATH . '/') === 0) {
    require __DIR__ . '/connection/index.php';
    exit;
}
unset($_reqPath);

// ─── Redirect router ─────────────────────────────────────────────────────────
require DATA_DIR . '/router.php';

$_redirectsFile = DATA_DIR . '/redirects.php';
$rules = file_exists($_redirectsFile) ? (require $_redirectsFile) : array();
$rules = is_array($rules) ? (isset($rules['rules']) ? $rules['rules'] : array()) : array();
unset($_redirectsFile);

$path        = router_get_path();
$queryString = isset($_SERVER['QUERY_STRING']) ? $_SERVER['QUERY_STRING'] : '';

$rule = router_find_rule($path, $rules);

if ($rule !== null) {
    $destination = router_build_url(
        $rule['to'],
        (bool) (isset($rule['pass_params']) ? $rule['pass_params'] : false),
        $queryString
    );
    $code = (int) (isset($rule['code']) ? $rule['code'] : 301);
    header('Location: ' . $destination, true, $code);
    exit;
}

// ─── No rule matched — redirect to fallback domain ────────────────────────────
$fallbackUrl  = rtrim(isset($_env['FALLBACK_URL']) ? $_env['FALLBACK_URL'] : 'https://example.com', '/');
$rawCode      = isset($_env['FALLBACK_CODE']) ? (int) $_env['FALLBACK_CODE'] : 301;
$fallbackCode = in_array($rawCode, array(301, 302)) ? $rawCode : 301;
unset($_env);

$fallbackDestination = $queryString !== ''
    ? $fallbackUrl . '?' . $queryString
    : $fallbackUrl;

header('Location: ' . $fallbackDestination, true, $fallbackCode);
exit;
