<?php
declare(strict_types=1);

require_once __DIR__ . '/../_app_data_/auth.php';

// Note: session-dependent functions (auth_is_logged_in, auth_login, auth_logout,
// auth_csrf_token) are not unit-tested here — they require an HTTP context.
// These tests cover the pure file-based rate-limiting helpers.

$tmpDir = sys_get_temp_dir() . '/auth_test_' . uniqid();
mkdir($tmpDir);
$rateLimitFile = $tmpDir . '/rate_limit.json';

// ─── Rate limiting ────────────────────────────────────────────────────────────

test('auth: not rate limited when file does not exist', function () use ($rateLimitFile) {
    expect(auth_is_rate_limited($rateLimitFile))->toBeFalse();
});

test('auth: records failed attempt correctly', function () use ($rateLimitFile) {
    auth_record_failed_attempt($rateLimitFile);
    $data = json_decode(file_get_contents($rateLimitFile), true);
    expect($data['attempts'])->toBe(1);
    expect($data['locked_until'])->toBe(0);
});

test('auth: not rate limited after 1 attempt', function () use ($rateLimitFile) {
    expect(auth_is_rate_limited($rateLimitFile))->toBeFalse();
});

test('auth: locks after MAX_ATTEMPTS failed attempts', function () use ($rateLimitFile) {
    // Already have 1 attempt — add 4 more to reach MAX_ATTEMPTS (5)
    for ($i = 0; $i < 4; $i++) {
        auth_record_failed_attempt($rateLimitFile);
    }
    expect(auth_is_rate_limited($rateLimitFile))->toBeTrue();
});

test('auth: locked_until is set after lockout', function () use ($rateLimitFile) {
    $data = json_decode(file_get_contents($rateLimitFile), true);
    expect($data['locked_until'] > time())->toBeTrue();
});

test('auth: clear_rate_limit removes the file', function () use ($rateLimitFile) {
    auth_clear_rate_limit($rateLimitFile);
    expect(file_exists($rateLimitFile))->toBeFalse();
});

test('auth: not rate limited after clearing', function () use ($rateLimitFile) {
    expect(auth_is_rate_limited($rateLimitFile))->toBeFalse();
});

test('auth: lockout expires when locked_until is in the past', function () use ($tmpDir) {
    $expiredFile = $tmpDir . '/expired.json';
    file_put_contents($expiredFile, json_encode([
        'attempts'     => 5,
        'locked_until' => time() - 1, // already past
        'last_attempt' => time() - 1000,
    ]));
    expect(auth_is_rate_limited($expiredFile))->toBeFalse();
    // auth_is_rate_limited auto-deletes expired files — only unlink if still present
    if (file_exists($expiredFile)) {
        unlink($expiredFile);
    }
});

// ─── Password hashing (pure PHP, no session) ─────────────────────────────────

test('auth: password_verify works with bcrypt hash', function () {
    $hash = password_hash('s3cur3P@ss!', PASSWORD_BCRYPT);
    expect(password_verify('s3cur3P@ss!', $hash))->toBeTrue();
    expect(password_verify('wrong', $hash))->toBeFalse();
});

// Cleanup
array_map('unlink', glob($tmpDir . '/*'));
rmdir($tmpDir);
