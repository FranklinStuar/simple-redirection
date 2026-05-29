<?php

define('AUTH_SESSION_LIFETIME', 1800);  // 30 minutes of inactivity
define('AUTH_MAX_ATTEMPTS',     5);     // failed attempts before lockout
define('AUTH_LOCKOUT_DURATION', 900);   // 15 minutes lockout

// ─── Session helpers ─────────────────────────────────────────────────────────

/**
 * Start the session with secure cookie settings (idempotent).
 */
function auth_start_session()
{
    if (session_status() !== PHP_SESSION_NONE) {
        return;
    }

    $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    session_set_cookie_params(0, '/', '', $secure, true);

    session_start();
}

/**
 * Check whether the current request has an authenticated, non-expired session.
 */
function auth_is_logged_in()
{
    auth_start_session();

    if (empty($_SESSION['logged_in'])) {
        return false;
    }

    // Expire by inactivity
    $lastActivity = isset($_SESSION['last_activity']) ? (int) $_SESSION['last_activity'] : 0;
    if ((time() - $lastActivity) > AUTH_SESSION_LIFETIME) {
        auth_logout();
        return false;
    }

    $_SESSION['last_activity'] = time();

    return true;
}

/**
 * Attempt to log in with the supplied password.
 * Returns true on success, false on wrong password or rate-limited.
 *
 * @param string $password       Plain-text password submitted by the user
 * @param string $hash           bcrypt hash stored in config
 * @param string $rateLimitFile  Writable path to track failed attempts
 */
function auth_login($password, $hash, $rateLimitFile)
{
    if (auth_is_rate_limited($rateLimitFile)) {
        return false;
    }

    if (password_verify($password, $hash)) {
        auth_start_session();
        session_regenerate_id(true);
        $_SESSION['logged_in']     = true;
        $_SESSION['last_activity'] = time();
        $_SESSION['csrf_token']    = bin2hex(openssl_random_pseudo_bytes(32));
        auth_clear_rate_limit($rateLimitFile);
        return true;
    }

    auth_record_failed_attempt($rateLimitFile);
    return false;
}

/**
 * Destroy the current session.
 */
function auth_logout()
{
    auth_start_session();
    $_SESSION = array();
    session_destroy();
}

// ─── CSRF helpers ─────────────────────────────────────────────────────────────

/**
 * Get (or create) the CSRF token for the current session.
 */
function auth_csrf_token()
{
    auth_start_session();

    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(openssl_random_pseudo_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

/**
 * Verify a submitted CSRF token against the session token (timing-safe).
 */
function auth_verify_csrf($token)
{
    auth_start_session();
    $expected = isset($_SESSION['csrf_token']) ? $_SESSION['csrf_token'] : '';

    return $expected !== '' && hash_equals($expected, $token);
}

// ─── Rate limiting (file-based) ───────────────────────────────────────────────

/**
 * Check whether the IP/session is currently locked out.
 * If the lockout window has passed, it resets automatically.
 */
function auth_is_rate_limited($rateLimitFile)
{
    if (!file_exists($rateLimitFile)) {
        return false;
    }

    $decoded    = json_decode(file_get_contents($rateLimitFile), true);
    $data       = is_array($decoded) ? $decoded : array();
    $lockedUntil = isset($data['locked_until']) ? (int) $data['locked_until'] : 0;
    $attempts   = isset($data['attempts']) ? (int) $data['attempts'] : 0;

    // Lockout window expired — reset file
    if ($lockedUntil > 0 && $lockedUntil <= time()) {
        auth_clear_rate_limit($rateLimitFile);
        return false;
    }

    return $lockedUntil > time() || $attempts >= AUTH_MAX_ATTEMPTS;
}

/**
 * Increment the failed-attempt counter; trigger lockout when the limit is reached.
 */
function auth_record_failed_attempt($rateLimitFile)
{
    $data = array();
    if (file_exists($rateLimitFile)) {
        $decoded = json_decode(file_get_contents($rateLimitFile), true);
        $data = is_array($decoded) ? $decoded : array();
    }

    $attempts    = (isset($data['attempts']) ? (int) $data['attempts'] : 0) + 1;
    $lockedUntil = $attempts >= AUTH_MAX_ATTEMPTS ? time() + AUTH_LOCKOUT_DURATION : 0;

    file_put_contents(
        $rateLimitFile,
        json_encode(array(
            'attempts'     => $attempts,
            'locked_until' => $lockedUntil,
            'last_attempt' => time(),
        )),
        LOCK_EX
    );
}

/**
 * Remove the rate-limit file (reset counter / end lockout).
 */
function auth_clear_rate_limit($rateLimitFile)
{
    if (file_exists($rateLimitFile)) {
        unlink($rateLimitFile);
    }
}
