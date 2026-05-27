<?php
declare(strict_types=1);

const AUTH_SESSION_LIFETIME = 1800;  // 30 minutes of inactivity
const AUTH_MAX_ATTEMPTS     = 5;     // failed attempts before lockout
const AUTH_LOCKOUT_DURATION = 900;   // 15 minutes lockout

// ─── Session helpers ─────────────────────────────────────────────────────────

/**
 * Start the session with secure cookie settings (idempotent).
 */
function auth_start_session(): void
{
    if (session_status() !== PHP_SESSION_NONE) {
        return;
    }

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Strict',
    ]);

    session_start();
}

/**
 * Check whether the current request has an authenticated, non-expired session.
 */
function auth_is_logged_in(): bool
{
    auth_start_session();

    if (empty($_SESSION['logged_in'])) {
        return false;
    }

    // Expire by inactivity
    if ((time() - (int) ($_SESSION['last_activity'] ?? 0)) > AUTH_SESSION_LIFETIME) {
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
function auth_login(string $password, string $hash, string $rateLimitFile): bool
{
    if (auth_is_rate_limited($rateLimitFile)) {
        return false;
    }

    if (password_verify($password, $hash)) {
        auth_start_session();
        session_regenerate_id(true);
        $_SESSION['logged_in']    = true;
        $_SESSION['last_activity'] = time();
        $_SESSION['csrf_token']   = bin2hex(random_bytes(32));
        auth_clear_rate_limit($rateLimitFile);
        return true;
    }

    auth_record_failed_attempt($rateLimitFile);
    return false;
}

/**
 * Destroy the current session.
 */
function auth_logout(): void
{
    auth_start_session();
    $_SESSION = [];
    session_destroy();
}

// ─── CSRF helpers ─────────────────────────────────────────────────────────────

/**
 * Get (or create) the CSRF token for the current session.
 */
function auth_csrf_token(): string
{
    auth_start_session();

    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

/**
 * Verify a submitted CSRF token against the session token (timing-safe).
 */
function auth_verify_csrf(string $token): bool
{
    auth_start_session();
    $expected = $_SESSION['csrf_token'] ?? '';

    return $expected !== '' && hash_equals($expected, $token);
}

// ─── Rate limiting (file-based) ───────────────────────────────────────────────

/**
 * Check whether the IP/session is currently locked out.
 * If the lockout window has passed, it resets automatically.
 */
function auth_is_rate_limited(string $rateLimitFile): bool
{
    if (!file_exists($rateLimitFile)) {
        return false;
    }

    $data       = json_decode(file_get_contents($rateLimitFile), true) ?? [];
    $lockedUntil = (int) ($data['locked_until'] ?? 0);
    $attempts   = (int) ($data['attempts'] ?? 0);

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
function auth_record_failed_attempt(string $rateLimitFile): void
{
    $data = [];
    if (file_exists($rateLimitFile)) {
        $data = json_decode(file_get_contents($rateLimitFile), true) ?? [];
    }

    $attempts    = (int) ($data['attempts'] ?? 0) + 1;
    $lockedUntil = $attempts >= AUTH_MAX_ATTEMPTS ? time() + AUTH_LOCKOUT_DURATION : 0;

    file_put_contents(
        $rateLimitFile,
        json_encode([
            'attempts'     => $attempts,
            'locked_until' => $lockedUntil,
            'last_attempt' => time(),
        ]),
        LOCK_EX
    );
}

/**
 * Remove the rate-limit file (reset counter / end lockout).
 */
function auth_clear_rate_limit(string $rateLimitFile): void
{
    if (file_exists($rateLimitFile)) {
        unlink($rateLimitFile);
    }
}
