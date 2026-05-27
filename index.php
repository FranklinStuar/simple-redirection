<?php
declare(strict_types=1);

// ─── Security headers ─────────────────────────────────────────────────────────
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');

// ─── Bootstrap ────────────────────────────────────────────────────────────────
define('APP_ROOT',  __DIR__);
define('DATA_DIR',  APP_ROOT . '/_app_data_');

require DATA_DIR . '/router.php';

// ─── Load config ─────────────────────────────────────────────────────────────
$config  = require DATA_DIR . '/config.php';
$rules   = require DATA_DIR . '/redirects.php';
$rules   = $rules['rules'] ?? [];

// ─── Resolve current path ─────────────────────────────────────────────────────
$path        = router_get_path();
$queryString = $_SERVER['QUERY_STRING'] ?? '';

// ─── Find matching rule ───────────────────────────────────────────────────────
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

// Pass query string to fallback as well
$fallbackDestination = $queryString !== ''
    ? $fallbackUrl . '?' . $queryString
    : $fallbackUrl;

header('Location: ' . $fallbackDestination, true, $fallbackCode);
exit;
