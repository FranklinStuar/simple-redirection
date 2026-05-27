<?php
declare(strict_types=1);

// ─── Security headers ─────────────────────────────────────────────────────────
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');

// ─── Bootstrap ────────────────────────────────────────────────────────────────
define('APP_ROOT', __DIR__);
define('DATA_DIR',  APP_ROOT . '/_app_data_');
define('ENV_FILE',  DATA_DIR . '/.env');

// ─── Read PANEL_PATH from .env ────────────────────────────────────────────────
// (inline reader — no dependency on the panel's env_get() helper)
$_panelSlug = 'connection'; // default fallback
if (file_exists(ENV_FILE)) {
    foreach (file(ENV_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $_envLine) {
        if (str_starts_with(trim($_envLine), 'PANEL_PATH=')) {
            $_panelSlug = trim(explode('=', $_envLine, 2)[1] ?? 'connection');
            break;
        }
    }
}
define('PANEL_PATH', '/' . ltrim($_panelSlug, '/'));
unset($_panelSlug, $_envLine);

// ─── Panel dispatch ───────────────────────────────────────────────────────────
$_reqPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if ($_reqPath === PANEL_PATH || str_starts_with($_reqPath, PANEL_PATH . '/')) {
    require __DIR__ . '/connection/index.php';
    exit;
}
unset($_reqPath);

// ─── Redirect router ─────────────────────────────────────────────────────────
require DATA_DIR . '/router.php';

$config  = require DATA_DIR . '/config.php';
$rules   = require DATA_DIR . '/redirects.php';
$rules   = $rules['rules'] ?? [];

$path        = router_get_path();
$queryString = $_SERVER['QUERY_STRING'] ?? '';

$rule = router_find_rule($path, $rules);

if ($rule !== null) {
    $destination = router_build_url(
        $rule['to'],
        (bool) ($rule['pass_params'] ?? false),
        $queryString
    );
    header('Location: ' . $destination, true, 301);
    exit;
}

// ─── No rule matched — redirect to new domain ─────────────────────────────────
$fallbackUrl  = rtrim((string) ($config['fallback_url'] ?? 'https://example.com'), '/');
$fallbackCode = (int) ($config['fallback_code'] ?? 301);

$fallbackDestination = $queryString !== ''
    ? $fallbackUrl . '?' . $queryString
    : $fallbackUrl;

header('Location: ' . $fallbackDestination, true, $fallbackCode);
exit;
