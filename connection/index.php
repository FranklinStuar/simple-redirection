<?php
declare(strict_types=1);

// ─── Bootstrap ────────────────────────────────────────────────────────────────
// Las constantes APP_ROOT / DATA_DIR / ENV_FILE / PANEL_PATH pueden venir
// ya definidas cuando este archivo es incluido desde index.php.
defined('APP_ROOT')   || define('APP_ROOT',   dirname(__DIR__));
defined('DATA_DIR')   || define('DATA_DIR',   APP_ROOT . '/_app_data_');
defined('ENV_FILE')   || define('ENV_FILE',   DATA_DIR . '/.env');
defined('PANEL_PATH') || define('PANEL_PATH', '/' . ltrim(env_get('PANEL_PATH') ?: 'connection', '/'));

define('RATE_LIMIT_FILE', DATA_DIR . '/rate_limit.json');
define('REDIRECTS_FILE',  DATA_DIR . '/redirects.php');
define('CONFIG_FILE',     DATA_DIR . '/config.php');

require DATA_DIR . '/auth.php';
require DATA_DIR . '/rules.php';

// ─── Security headers ─────────────────────────────────────────────────────────
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin');
header('X-Robots-Tag: noindex, nofollow');

// ─── Route resolution ─────────────────────────────────────────────────────────
$uri     = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$subPath = preg_replace('#^' . preg_quote(PANEL_PATH, '#') . '#', '', $uri) ?? '';
$subPath = rtrim($subPath, '/') ?: '/';
$method  = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

// ─── Load config ─────────────────────────────────────────────────────────────
$config       = require CONFIG_FILE;
$passwordHash = env_get('PASSWORD_HASH');
$fallbackUrl  = (string) ($config['fallback_url'] ?? 'https://example.com');
$fallbackCode = (int)    ($config['fallback_code'] ?? 301);

// ─── Setup route (only when no password is configured) ────────────────────────
if ($passwordHash === '' && $subPath !== '/setup') {
    panel_redirect(PANEL_PATH . '/setup');
}

// ─── Auth guard (skip for setup and login) ────────────────────────────────────
$publicPaths = ['/', '/login', '/setup'];
if ($passwordHash !== '' && !in_array($subPath, $publicPaths, true) && !auth_is_logged_in()) {
    panel_redirect(PANEL_PATH);
}

// ─── Dispatch ────────────────────────────────────────────────────────────────
match (true) {
    $subPath === '/setup'                        => route_setup($passwordHash),
    $subPath === '/' && $method === 'POST'       => route_login($passwordHash),
    $subPath === '/login' && $method === 'POST'  => route_login($passwordHash),
    $subPath === '/logout'                       => route_logout(),
    $subPath === '/add'   && $method === 'GET'   => route_add_form(),
    $subPath === '/add'   && $method === 'POST'  => route_add_save(),
    str_starts_with($subPath, '/edit/')          => route_edit($subPath, $method),
    $subPath === '/delete' && $method === 'POST' => route_delete(),
    $subPath === '/settings' && $method === 'GET'  => route_settings_form($fallbackUrl, $fallbackCode),
    $subPath === '/settings' && $method === 'POST' => route_settings_save(),
    default                                      => route_dashboard(),
};

// ═════════════════════════════════════════════════════════════════════════════
// ROUTE HANDLERS
// ═════════════════════════════════════════════════════════════════════════════

function route_setup(string $existingHash): void
{
    if ($existingHash !== '') {
        // Already configured — nothing to do here
        panel_redirect(PANEL_PATH);
    }

    $error = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $pw  = $_POST['password']  ?? '';
        $pw2 = $_POST['password2'] ?? '';
        if (strlen($pw) < 10) {
            $error = 'Password must be at least 10 characters.';
        } elseif ($pw !== $pw2) {
            $error = 'Passwords do not match.';
        } else {
            config_set_password(password_hash($pw, PASSWORD_BCRYPT));
            auth_start_session();
            session_regenerate_id(true);
            $_SESSION['logged_in']     = true;
            $_SESSION['last_activity'] = time();
            $_SESSION['csrf_token']    = bin2hex(random_bytes(32));
            panel_redirect(PANEL_PATH);
        }
    }

    render_page('Setup — Create Password', function () use ($error) { ?>
        <div class="auth-card">
            <div class="auth-icon">🔐</div>
            <h1>Create Admin Password</h1>
            <p class="auth-subtitle">Set a strong password to protect the redirect panel.</p>
            <?= $error ? '<div class="alert alert-error">' . he($error) . '</div>' : '' ?>
            <form method="POST" action="<?= PANEL_PATH ?>/setup">
                <div class="field">
                    <label for="password">Password <span class="req">*</span></label>
                    <input type="password" id="password" name="password" minlength="10"
                           placeholder="Minimum 10 characters" required autofocus>
                </div>
                <div class="field">
                    <label for="password2">Confirm Password <span class="req">*</span></label>
                    <input type="password" id="password2" name="password2" minlength="10"
                           placeholder="Repeat password" required>
                </div>
                <button type="submit" class="btn btn-primary btn-full">Set Password & Enter</button>
            </form>
        </div>
    <?php }, layout: 'auth');
}

function route_login(string $hash): void
{
    $password = $_POST['password'] ?? '';
    if (auth_login($password, $hash, RATE_LIMIT_FILE)) {
        panel_redirect(PANEL_PATH);
    }

    $rateLimited = auth_is_rate_limited(RATE_LIMIT_FILE);
    $error = $rateLimited
        ? 'Too many failed attempts. Try again in 15 minutes.'
        : 'Incorrect password.';

    render_page('Login', function () use ($error) { ?>
        <div class="auth-card">
            <div class="auth-icon">↩️</div>
            <h1>Redirect Manager</h1>
            <p class="auth-subtitle">Enter your password to manage redirects.</p>
            <div class="alert alert-error"><?= he($error) ?></div>
            <form method="POST" action="<?= PANEL_PATH ?>/login">
                <div class="field">
                    <label for="password">Password</label>
                    <input type="password" id="password" name="password" autofocus required>
                </div>
                <button type="submit" class="btn btn-primary btn-full">Sign In</button>
            </form>
        </div>
    <?php }, layout: 'auth');
}

function route_logout(): void
{
    auth_logout();
    panel_redirect(PANEL_PATH);
}

function route_dashboard(): void
{
    auth_start_session();
    if (!auth_is_logged_in()) {
        render_login_page();
        return;
    }

    $rules = rules_load(REDIRECTS_FILE);

    render_page('Rules', function () use ($rules) { ?>
        <div class="page-header">
            <div>
                <h2>Redirect Rules</h2>
                <p class="subtitle"><?= count($rules) ?> rule<?= count($rules) !== 1 ? 's' : '' ?> configured</p>
            </div>
            <a href="<?= PANEL_PATH ?>/add" class="btn btn-primary">+ Add Rule</a>
        </div>

        <?php if (empty($rules)): ?>
            <div class="empty-state">
                <div class="empty-icon">🔀</div>
                <h3>No rules yet</h3>
                <p>Add your first redirect rule to get started.</p>
                <a href="<?= PANEL_PATH ?>/add" class="btn btn-primary">Add First Rule</a>
            </div>
        <?php else: ?>
            <div class="card">
                <table>
                    <thead>
                        <tr>
                            <th>Source Path(s)</th>
                            <th>Destination</th>
                            <th class="col-center">Pass Params</th>
                            <th>Note</th>
                            <th class="col-actions">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rules as $rule): ?>
                            <tr>
                                <td class="col-paths">
                                    <?php foreach ((array) $rule['from'] as $from): ?>
                                        <code><?= he($from) ?></code>
                                    <?php endforeach; ?>
                                </td>
                                <td class="col-dest">
                                    <a href="<?= he($rule['to']) ?>" target="_blank" rel="noopener">
                                        <?= he($rule['to']) ?>
                                    </a>
                                </td>
                                <td class="col-center">
                                    <?= $rule['pass_params'] ? '<span class="badge badge-green">Yes</span>' : '<span class="badge badge-gray">No</span>' ?>
                                </td>
                                <td class="col-note text-muted"><?= he($rule['note'] ?? '') ?></td>
                                <td class="col-actions">
                                    <a href="<?= PANEL_PATH ?>/edit/<?= he($rule['id']) ?>" class="btn btn-sm">Edit</a>
                                    <form method="POST" action="<?= PANEL_PATH ?>/delete"
                                          onsubmit="return confirm('Delete this rule?')" class="inline">
                                        <input type="hidden" name="csrf_token" value="<?= he(auth_csrf_token()) ?>">
                                        <input type="hidden" name="id" value="<?= he($rule['id']) ?>">
                                        <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    <?php });
}

function route_add_form(string $error = '', array $old = []): void
{
    render_page('Add Rule', function () use ($error, $old) { ?>
        <div class="page-header">
            <div>
                <h2>Add Redirect Rule</h2>
                <p class="subtitle">Map one or more old paths to a new destination.</p>
            </div>
            <a href="<?= PANEL_PATH ?>" class="btn btn-ghost">← Back</a>
        </div>

        <?= $error ? '<div class="alert alert-error">' . he($error) . '</div>' : '' ?>

        <div class="card card-form">
            <form method="POST" action="<?= PANEL_PATH ?>/add">
                <input type="hidden" name="csrf_token" value="<?= he(auth_csrf_token()) ?>">
                <?= render_rule_fields($old) ?>
                <div class="form-actions">
                    <button type="submit" class="btn btn-primary">Save Rule</button>
                    <a href="<?= PANEL_PATH ?>" class="btn btn-ghost">Cancel</a>
                </div>
            </form>
        </div>
    <?php });
}

function route_add_save(): void
{
    if (!auth_verify_csrf($_POST['csrf_token'] ?? '')) {
        panel_redirect(PANEL_PATH);
    }

    $froms = parse_paths_textarea($_POST['from'] ?? '');
    $rule  = [
        'from'        => $froms,
        'to'          => trim($_POST['to'] ?? ''),
        'pass_params' => isset($_POST['pass_params']),
        'note'        => $_POST['note'] ?? '',
    ];

    try {
        $rules = rules_load(REDIRECTS_FILE);
        $rules = rules_add($rules, $rule);
        rules_save($rules, REDIRECTS_FILE);
        panel_redirect(PANEL_PATH);
    } catch (InvalidArgumentException $e) {
        route_add_form($e->getMessage(), $rule);
    }
}

function route_edit(string $subPath, string $method): void
{
    $id    = basename($subPath);
    $rules = rules_load(REDIRECTS_FILE);
    $rule  = array_values(array_filter($rules, fn ($r) => ($r['id'] ?? '') === $id))[0] ?? null;

    if ($rule === null) {
        panel_redirect(PANEL_PATH);
    }

    if ($method === 'POST') {
        if (!auth_verify_csrf($_POST['csrf_token'] ?? '')) {
            panel_redirect(PANEL_PATH);
        }

        $updates = [
            'from'        => parse_paths_textarea($_POST['from'] ?? ''),
            'to'          => trim($_POST['to'] ?? ''),
            'pass_params' => isset($_POST['pass_params']),
            'note'        => $_POST['note'] ?? '',
        ];

        try {
            $updated = rules_update($rules, $id, $updates);
            rules_save($updated, REDIRECTS_FILE);
            panel_redirect(PANEL_PATH);
        } catch (InvalidArgumentException $e) {
            render_edit_form($id, array_merge($rule, $updates), $e->getMessage());
        }
        return;
    }

    render_edit_form($id, $rule);
}

function render_edit_form(string $id, array $rule, string $error = ''): void
{
    render_page('Edit Rule', function () use ($id, $rule, $error) { ?>
        <div class="page-header">
            <div>
                <h2>Edit Redirect Rule</h2>
                <p class="subtitle">Update paths or destination for this rule.</p>
            </div>
            <a href="<?= PANEL_PATH ?>" class="btn btn-ghost">← Back</a>
        </div>

        <?= $error ? '<div class="alert alert-error">' . he($error) . '</div>' : '' ?>

        <div class="card card-form">
            <form method="POST" action="<?= PANEL_PATH ?>/edit/<?= he($id) ?>">
                <input type="hidden" name="csrf_token" value="<?= he(auth_csrf_token()) ?>">
                <?= render_rule_fields($rule) ?>
                <div class="form-actions">
                    <button type="submit" class="btn btn-primary">Update Rule</button>
                    <a href="<?= PANEL_PATH ?>" class="btn btn-ghost">Cancel</a>
                </div>
            </form>
        </div>
    <?php });
}

function route_delete(): void
{
    if (!auth_verify_csrf($_POST['csrf_token'] ?? '')) {
        panel_redirect(PANEL_PATH);
    }

    $id    = $_POST['id'] ?? '';
    $rules = rules_load(REDIRECTS_FILE);
    $rules = rules_delete($rules, $id);
    rules_save($rules, REDIRECTS_FILE);
    panel_redirect(PANEL_PATH);
}

function route_settings_form(string $fallbackUrl, int $fallbackCode, string $error = '', string $success = ''): void
{
    render_page('Settings', function () use ($fallbackUrl, $fallbackCode, $error, $success) { ?>
        <div class="page-header">
            <div>
                <h2>Settings</h2>
                <p class="subtitle">Configure fallback destination and admin password.</p>
            </div>
        </div>

        <?= $error   ? '<div class="alert alert-error">'   . he($error)   . '</div>' : '' ?>
        <?= $success ? '<div class="alert alert-success">' . he($success) . '</div>' : '' ?>

        <div class="card card-form">
            <h3>Fallback Redirect</h3>
            <p class="text-muted">Where to send visitors whose URL doesn't match any rule.</p>
            <form method="POST" action="<?= PANEL_PATH ?>/settings">
                <input type="hidden" name="csrf_token" value="<?= he(auth_csrf_token()) ?>">
                <input type="hidden" name="action" value="fallback">
                <div class="field">
                    <label for="fallback_url">New Domain URL <span class="req">*</span></label>
                    <input type="url" id="fallback_url" name="fallback_url"
                           value="<?= he($fallbackUrl) ?>" placeholder="https://newdomain.com" required>
                </div>
                <div class="field">
                    <label for="fallback_code">HTTP Code</label>
                    <select id="fallback_code" name="fallback_code">
                        <option value="301" <?= $fallbackCode === 301 ? 'selected' : '' ?>>301 — Permanent</option>
                        <option value="302" <?= $fallbackCode === 302 ? 'selected' : '' ?>>302 — Temporary</option>
                    </select>
                </div>
                <button type="submit" class="btn btn-primary">Save Fallback</button>
            </form>

            <hr class="divider">

            <h3>Change Password</h3>
            <form method="POST" action="<?= PANEL_PATH ?>/settings">
                <input type="hidden" name="csrf_token" value="<?= he(auth_csrf_token()) ?>">
                <input type="hidden" name="action" value="password">
                <div class="field">
                    <label for="current_password">Current Password <span class="req">*</span></label>
                    <input type="password" id="current_password" name="current_password" required>
                </div>
                <div class="field">
                    <label for="new_password">New Password <span class="req">*</span></label>
                    <input type="password" id="new_password" name="new_password" minlength="10"
                           placeholder="Minimum 10 characters" required>
                </div>
                <div class="field">
                    <label for="new_password2">Confirm New Password <span class="req">*</span></label>
                    <input type="password" id="new_password2" name="new_password2" required>
                </div>
                <button type="submit" class="btn btn-primary">Update Password</button>
            </form>
        </div>
    <?php });
}

function route_settings_save(): void
{
    if (!auth_verify_csrf($_POST['csrf_token'] ?? '')) {
        panel_redirect(PANEL_PATH);
    }

    $action = $_POST['action'] ?? '';

    if ($action === 'fallback') {
        $url  = trim($_POST['fallback_url'] ?? '');
        $code = (int) ($_POST['fallback_code'] ?? 301);

        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            $config = require CONFIG_FILE;
            route_settings_form($config['fallback_url'], $config['fallback_code'], 'Invalid URL.');
            return;
        }

        config_set_fallback($url, $code);
        $config = require CONFIG_FILE;
        route_settings_form($config['fallback_url'], $config['fallback_code'], success: 'Fallback URL updated.');
        return;
    }

    if ($action === 'password') {
        $config  = require CONFIG_FILE;
        $current = $_POST['current_password'] ?? '';
        $new     = $_POST['new_password']     ?? '';
        $new2    = $_POST['new_password2']    ?? '';

        if (!password_verify($current, env_get('PASSWORD_HASH'))) {
            route_settings_form($config['fallback_url'], $config['fallback_code'], 'Current password is incorrect.');
            return;
        }
        if (strlen($new) < 10) {
            route_settings_form($config['fallback_url'], $config['fallback_code'], 'New password must be at least 10 characters.');
            return;
        }
        if ($new !== $new2) {
            route_settings_form($config['fallback_url'], $config['fallback_code'], 'New passwords do not match.');
            return;
        }

        config_set_password(password_hash($new, PASSWORD_BCRYPT));
        $config = require CONFIG_FILE;
        route_settings_form($config['fallback_url'], $config['fallback_code'], success: 'Password updated successfully.');
        return;
    }

    panel_redirect(PANEL_PATH . '/settings');
}

// ═════════════════════════════════════════════════════════════════════════════
// HELPERS
// ═════════════════════════════════════════════════════════════════════════════

function render_login_page(): void
{
    render_page('Login', function () { ?>
        <div class="auth-card">
            <div class="auth-icon">↩️</div>
            <h1>Redirect Manager</h1>
            <p class="auth-subtitle">Enter your password to manage redirects.</p>
            <form method="POST" action="<?= PANEL_PATH ?>/login">
                <div class="field">
                    <label for="password">Password</label>
                    <input type="password" id="password" name="password" autofocus required>
                </div>
                <button type="submit" class="btn btn-primary btn-full">Sign In</button>
            </form>
        </div>
    <?php }, layout: 'auth');
}

/** Parse a textarea (one path per line) into a clean array of paths. */
function parse_paths_textarea(string $raw): array
{
    $lines = explode("\n", str_replace("\r", '', $raw));
    return array_values(array_filter(array_map('trim', $lines)));
}

/** Render the shared rule form fields. */
function render_rule_fields(array $rule): string
{
    $fromText = implode("\n", (array) ($rule['from'] ?? []));
    ob_start(); ?>
    <div class="field">
        <label for="from">Source Paths <span class="req">*</span></label>
        <textarea id="from" name="from" rows="4" required
                  placeholder="/old-page&#10;/also-old&#10;/another-old"><?= he($fromText) ?></textarea>
        <span class="field-hint">One path per line. All will redirect to the destination below.</span>
    </div>
    <div class="field">
        <label for="to">Destination URL <span class="req">*</span></label>
        <input type="url" id="to" name="to" value="<?= he($rule['to'] ?? '') ?>"
               placeholder="https://newdomain.com/new-page" required>
    </div>
    <div class="field field-row">
        <label class="checkbox-label">
            <input type="checkbox" name="pass_params" value="1"
                   <?= !empty($rule['pass_params']) ? 'checked' : '' ?>>
            <span>Forward query string to destination</span>
        </label>
        <span class="field-hint">e.g. <code>?utm=email</code> will be appended to the destination URL</span>
    </div>
    <div class="field">
        <label for="note">Note <span class="text-muted">(optional)</span></label>
        <input type="text" id="note" name="note" value="<?= he($rule['note'] ?? '') ?>"
               placeholder="e.g. Merged product pages into single landing" maxlength="200">
    </div>
    <?php
    return ob_get_clean();
}

/** Persist config changes (atomic rewrite). */
function config_save(array $config): void
{
    $export  = var_export($config, true);
    $content = "<?php\n// Auto-generated by redirect manager.\nreturn {$export};\n";
    file_put_contents(CONFIG_FILE, $content, LOCK_EX);
}

function config_set_password(string $hash): void
{
    env_set('PASSWORD_HASH', $hash);
}

function config_set_fallback(string $url, int $code): void
{
    $config                 = require CONFIG_FILE;
    $config['fallback_url'] = $url;
    $config['fallback_code'] = $code;
    config_save($config);
}

// ─── .env helpers ─────────────────────────────────────────────────────────────

/**
 * Read a value from _app_data_/.env (simple KEY=VALUE parser).
 * Returns empty string if the key doesn't exist or the file is missing.
 */
function env_get(string $key): string
{
    if (!file_exists(ENV_FILE)) {
        return '';
    }
    foreach (file(ENV_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$k, $v] = explode('=', $line, 2);
        if (trim($k) === $key) {
            return trim($v);
        }
    }
    return '';
}

/**
 * Write or update a KEY=VALUE pair in _app_data_/.env.
 */
function env_set(string $key, string $value): void
{
    $lines = file_exists(ENV_FILE)
        ? file(ENV_FILE, FILE_IGNORE_NEW_LINES)
        : [];

    $found = false;
    foreach ($lines as &$line) {
        if (str_starts_with(trim($line), $key . '=')) {
            $line  = $key . '=' . $value;
            $found = true;
            break;
        }
    }
    unset($line);

    if (!$found) {
        $lines[] = $key . '=' . $value;
    }

    file_put_contents(ENV_FILE, implode("\n", $lines) . "\n", LOCK_EX);
}

/** HTML-escape shorthand. */
function he(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Issue an internal redirect and exit. */
function panel_redirect(string $path): never
{
    header('Location: ' . $path, true, 303);
    exit;
}

// ═════════════════════════════════════════════════════════════════════════════
// LAYOUT RENDERER
// ═════════════════════════════════════════════════════════════════════════════

function render_page(string $title, callable $content, string $layout = 'panel'): never
{
    $isAuth = $layout === 'auth';
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex,nofollow">
    <title><?= he($title) ?> — Redirect Manager</title>
    <style>
        /* ── Reset & tokens ──────────────────────────────────────────────── */
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

        :root {
            --c-bg:        #F8FAFC;
            --c-surface:   #FFFFFF;
            --c-border:    #E2E8F0;
            --c-text:      #1E293B;
            --c-muted:     #64748B;
            --c-primary:   #2563EB;
            --c-primary-h: #1D4ED8;
            --c-danger:    #DC2626;
            --c-danger-h:  #B91C1C;
            --c-success:   #059669;
            --c-success-bg:#D1FAE5;
            --c-error-bg:  #FEE2E2;
            --c-badge-gray:#F1F5F9;
            --c-badge-green:#D1FAE5;
            --c-code-bg:   #F1F5F9;
            --radius:      0.5rem;
            --shadow:      0 1px 3px rgba(0,0,0,.08), 0 1px 2px rgba(0,0,0,.06);
            --shadow-md:   0 4px 6px -1px rgba(0,0,0,.1), 0 2px 4px -2px rgba(0,0,0,.1);
        }

        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            font-size: 0.9375rem;
            background: var(--c-bg);
            color: var(--c-text);
            min-height: 100vh;
            line-height: 1.6;
        }

        /* ── Auth layout ─────────────────────────────────────────────────── */
        .auth-wrap {
            min-height: 100vh;
            display: grid;
            place-items: center;
            padding: 1.5rem;
        }
        .auth-card {
            background: var(--c-surface);
            border: 1px solid var(--c-border);
            border-radius: var(--radius);
            box-shadow: var(--shadow-md);
            padding: 2.5rem 2rem;
            width: 100%;
            max-width: 22rem;
            text-align: center;
        }
        .auth-icon { font-size: 2rem; margin-bottom: 0.75rem; }
        .auth-card h1 { font-size: 1.375rem; margin-bottom: 0.25rem; }
        .auth-subtitle { color: var(--c-muted); margin-bottom: 1.5rem; font-size: 0.875rem; }
        .auth-card form { text-align: left; }
        .btn-full { width: 100%; }

        /* ── Panel layout ────────────────────────────────────────────────── */
        .panel-header {
            background: var(--c-surface);
            border-bottom: 1px solid var(--c-border);
            padding: 0 2rem;
            display: flex;
            align-items: center;
            justify-content: space-between;
            height: 3.5rem;
            position: sticky;
            top: 0;
            z-index: 10;
        }
        .panel-logo {
            font-weight: 700;
            font-size: 1rem;
            color: var(--c-text);
            text-decoration: none;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }
        .panel-logo span { color: var(--c-primary); }
        .panel-nav {
            display: flex;
            align-items: center;
            gap: 0.25rem;
        }
        .panel-nav a {
            padding: 0.375rem 0.75rem;
            border-radius: var(--radius);
            text-decoration: none;
            color: var(--c-muted);
            font-size: 0.875rem;
            transition: background 0.15s, color 0.15s;
        }
        .panel-nav a:hover,
        .panel-nav a.active { background: var(--c-bg); color: var(--c-text); }

        .panel-main { padding: 2rem; max-width: 64rem; margin: 0 auto; }

        /* ── Components ──────────────────────────────────────────────────── */
        .page-header {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            margin-bottom: 1.5rem;
            gap: 1rem;
        }
        .page-header h2 { font-size: 1.375rem; line-height: 1.3; }
        .subtitle { color: var(--c-muted); font-size: 0.875rem; margin-top: 0.125rem; }

        .card {
            background: var(--c-surface);
            border: 1px solid var(--c-border);
            border-radius: var(--radius);
            box-shadow: var(--shadow);
            overflow: hidden;
        }
        .card-form { padding: 1.5rem; }

        table { width: 100%; border-collapse: collapse; font-size: 0.875rem; }
        th {
            background: var(--c-bg);
            border-bottom: 1px solid var(--c-border);
            padding: 0.625rem 1rem;
            text-align: left;
            font-size: 0.75rem;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: var(--c-muted);
            font-weight: 600;
        }
        td {
            padding: 0.75rem 1rem;
            border-bottom: 1px solid var(--c-border);
            vertical-align: top;
        }
        tr:last-child td { border-bottom: none; }
        tr:hover td { background: var(--c-bg); }

        .col-center { text-align: center; }
        .col-actions { text-align: right; white-space: nowrap; }
        .col-paths code {
            display: inline-block;
            background: var(--c-code-bg);
            border-radius: 0.25rem;
            padding: 0.125rem 0.375rem;
            font-size: 0.8125rem;
            margin: 0.125rem 0;
        }
        .col-dest a { color: var(--c-primary); text-decoration: none; word-break: break-all; }
        .col-dest a:hover { text-decoration: underline; }
        .col-note { color: var(--c-muted); max-width: 14rem; }

        .badge {
            display: inline-block;
            padding: 0.125rem 0.5rem;
            border-radius: 9999px;
            font-size: 0.75rem;
            font-weight: 500;
        }
        .badge-green { background: var(--c-badge-green); color: var(--c-success); }
        .badge-gray  { background: var(--c-badge-gray);  color: var(--c-muted); }

        .empty-state {
            text-align: center;
            padding: 4rem 2rem;
            color: var(--c-muted);
        }
        .empty-icon { font-size: 2.5rem; margin-bottom: 1rem; }
        .empty-state h3 { font-size: 1.125rem; color: var(--c-text); margin-bottom: 0.5rem; }
        .empty-state p  { margin-bottom: 1.5rem; }

        /* ── Forms ───────────────────────────────────────────────────────── */
        .field { margin-bottom: 1.25rem; }
        .field label {
            display: block;
            font-size: 0.875rem;
            font-weight: 500;
            margin-bottom: 0.375rem;
        }
        .field input[type="text"],
        .field input[type="url"],
        .field input[type="password"],
        .field textarea,
        .field select {
            width: 100%;
            padding: 0.5rem 0.75rem;
            border: 1px solid var(--c-border);
            border-radius: var(--radius);
            font-size: 0.9375rem;
            font-family: inherit;
            background: var(--c-surface);
            color: var(--c-text);
            transition: border-color 0.15s, box-shadow 0.15s;
        }
        .field input:focus,
        .field textarea:focus,
        .field select:focus {
            outline: none;
            border-color: var(--c-primary);
            box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.12);
        }
        .field textarea { resize: vertical; min-height: 6rem; font-family: ui-monospace, monospace; font-size: 0.875rem; }
        .field-hint { display: block; font-size: 0.8125rem; color: var(--c-muted); margin-top: 0.375rem; }
        .field-row { display: flex; flex-direction: column; gap: 0.375rem; }
        .checkbox-label { display: flex; align-items: center; gap: 0.5rem; cursor: pointer; font-weight: 500; font-size: 0.875rem; }
        .checkbox-label input { width: auto; accent-color: var(--c-primary); }

        .form-actions { display: flex; gap: 0.75rem; margin-top: 1.5rem; flex-wrap: wrap; }

        .req { color: var(--c-danger); }
        .divider { border: none; border-top: 1px solid var(--c-border); margin: 1.75rem 0; }
        .card-form h3 { font-size: 1rem; margin-bottom: 0.25rem; }
        .card-form > p { color: var(--c-muted); font-size: 0.875rem; margin-bottom: 1.25rem; }

        /* ── Buttons ─────────────────────────────────────────────────────── */
        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 0.5rem 1rem;
            border-radius: var(--radius);
            font-size: 0.875rem;
            font-weight: 500;
            cursor: pointer;
            border: 1px solid transparent;
            text-decoration: none;
            transition: background 0.15s, color 0.15s, border-color 0.15s;
            white-space: nowrap;
            font-family: inherit;
            line-height: 1;
        }
        .btn-primary  { background: var(--c-primary); color: #fff; }
        .btn-primary:hover { background: var(--c-primary-h); }
        .btn-danger   { background: var(--c-danger);  color: #fff; border: none; }
        .btn-danger:hover { background: var(--c-danger-h); }
        .btn-ghost    { background: transparent; color: var(--c-muted); border-color: var(--c-border); }
        .btn-ghost:hover { background: var(--c-bg); color: var(--c-text); }
        .btn-sm       { padding: 0.3125rem 0.625rem; font-size: 0.8125rem; }
        .inline       { display: inline; }

        /* ── Alerts ──────────────────────────────────────────────────────── */
        .alert {
            padding: 0.75rem 1rem;
            border-radius: var(--radius);
            font-size: 0.875rem;
            margin-bottom: 1.25rem;
        }
        .alert-error   { background: var(--c-error-bg);   color: var(--c-danger);  }
        .alert-success { background: var(--c-success-bg); color: var(--c-success); }

        .text-muted { color: var(--c-muted); }
    </style>
</head>
<body>
<?php if ($isAuth): ?>
    <div class="auth-wrap">
        <?php $content(); ?>
    </div>
<?php else: ?>
    <header class="panel-header">
        <a href="<?= PANEL_PATH ?>" class="panel-logo">↩️ <span>Redirect</span>&nbsp;Manager</a>
        <nav class="panel-nav">
            <?php
            $currentPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
            $isSettings  = str_contains($currentPath ?? '', '/settings');
            ?>
            <a href="<?= PANEL_PATH ?>" class="<?= !$isSettings ? 'active' : '' ?>">Rules</a>
            <a href="<?= PANEL_PATH ?>/settings" class="<?= $isSettings ? 'active' : '' ?>">Settings</a>
            <a href="<?= PANEL_PATH ?>/logout">Sign out</a>
        </nav>
    </header>
    <main class="panel-main">
        <?php $content(); ?>
    </main>
<?php endif; ?>
</body>
</html>
<?php
    exit;
}
