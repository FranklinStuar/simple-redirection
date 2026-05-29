<?php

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
require DATA_DIR . '/router.php';

// ─── Security headers ─────────────────────────────────────────────────────────
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin');
header('X-Robots-Tag: noindex, nofollow');

// ─── Route resolution ─────────────────────────────────────────────────────────
$uri     = parse_url(isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH);
if (!$uri) {
    $uri = '/';
}
$subPath = preg_replace('#^' . preg_quote(PANEL_PATH, '#') . '#', '', $uri);
if ($subPath === null) {
    $subPath = '';
}
$subPath = rtrim($subPath, '/');
if ($subPath === '') {
    $subPath = '/';
}
$method  = strtoupper(isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET');

// ─── Load config ─────────────────────────────────────────────────────────────
$passwordHash = env_get('PASSWORD_HASH');
$fallbackUrl  = env_get('FALLBACK_URL') ?: 'https://example.com';
$fallbackCode = in_array((int) env_get('FALLBACK_CODE'), array(301, 302)) ? (int) env_get('FALLBACK_CODE') : 301;

// ─── Setup route (only when no password is configured) ────────────────────────
if ($passwordHash === '' && $subPath !== '/setup') {
    panel_redirect(PANEL_PATH . '/setup');
}

// ─── Auth guard (skip for setup and login) ────────────────────────────────────
$publicPaths = array('/', '/login', '/setup');
if ($passwordHash !== '' && !in_array($subPath, $publicPaths, true) && !auth_is_logged_in()) {
    panel_redirect(PANEL_PATH);
}

// ─── Dispatch ────────────────────────────────────────────────────────────────
if ($subPath === '/setup') {
    route_setup($passwordHash);
} elseif (($subPath === '/' || $subPath === '/login') && $method === 'POST') {
    route_login($passwordHash);
} elseif ($subPath === '/logout') {
    route_logout();
} elseif ($subPath === '/add' && $method === 'GET') {
    route_add_form();
} elseif ($subPath === '/add' && $method === 'POST') {
    route_add_save();
} elseif (strpos($subPath, '/edit/') === 0) {
    route_edit($subPath, $method);
} elseif ($subPath === '/delete' && $method === 'POST') {
    route_delete();
} elseif ($subPath === '/check' && $method === 'GET') {
    route_check_redirect();
} elseif ($subPath === '/settings' && $method === 'GET') {
    route_settings_form($fallbackUrl, $fallbackCode);
} elseif ($subPath === '/settings' && $method === 'POST') {
    route_settings_save();
} else {
    route_dashboard();
}

// ═════════════════════════════════════════════════════════════════════════════
// ROUTE HANDLERS
// ═════════════════════════════════════════════════════════════════════════════

function route_setup($existingHash)
{
    if ($existingHash !== '') {
        // Already configured — nothing to do here
        panel_redirect(PANEL_PATH);
    }

    $error = '';
    if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $pw  = isset($_POST['password'])  ? $_POST['password']  : '';
        $pw2 = isset($_POST['password2']) ? $_POST['password2'] : '';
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
            $_SESSION['csrf_token']    = bin2hex(openssl_random_pseudo_bytes(32));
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
    <?php }, 'auth');
}

function route_login($hash)
{
    $password = isset($_POST['password']) ? $_POST['password'] : '';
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
    <?php }, 'auth');
}

function route_logout()
{
    auth_logout();
    panel_redirect(PANEL_PATH);
}

function route_dashboard()
{
    auth_start_session();
    if (!auth_is_logged_in()) {
        render_login_page();
        return;
    }

    $rules   = rules_load(REDIRECTS_FILE);
    $scheme  = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $baseUrl = $scheme . '://' . (isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'localhost');

    render_page('Rules', function () use ($rules, $baseUrl) { ?>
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
                            <th class="col-center">Code</th>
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
                                        <a href="<?= he($baseUrl . $from) ?>" target="_blank" rel="noopener" class="path-link">
                                            <code><?= he($from) ?></code>
                                        </a>
                                    <?php endforeach; ?>
                                </td>
                                <td class="col-dest">
                                    <a href="<?= he($rule['to']) ?>" target="_blank" rel="noopener">
                                        <?= he($rule['to']) ?>
                                    </a>
                                </td>
                                <td class="col-center">
                                    <?php $rCode = (int) (isset($rule['code']) ? $rule['code'] : 301); ?>
                                    <span class="badge <?= $rCode === 302 ? 'badge-orange' : 'badge-gray' ?>"><?= $rCode ?></span>
                                </td>
                                <td class="col-center">
                                    <?= $rule['pass_params'] ? '<span class="badge badge-green">Yes</span>' : '<span class="badge badge-gray">No</span>' ?>
                                </td>
                                <td class="col-note text-muted"><?= he(isset($rule['note']) ? $rule['note'] : '') ?></td>
                                <td class="col-actions">
                                    <button class="btn btn-sm btn-test"
                                            onclick="openTestModal(<?= he(json_encode(array_values((array) (isset($rule['from']) ? $rule['from'] : array())))) ?>, '<?= PANEL_PATH ?>')">
                                        Test
                                    </button>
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

            <div id="test-modal" class="modal-overlay" hidden>
                <div class="modal">
                    <div class="modal-header">
                        <h3 id="modal-title">Redirect Trace</h3>
                        <button class="modal-close" onclick="closeTestModal()">&times;</button>
                    </div>
                    <div class="modal-body" id="modal-body"></div>
                    <div class="modal-footer">
                        <a id="modal-dest-link" href="#" target="_blank" rel="noopener" class="btn btn-primary" hidden>
                            Open destination &#8599;
                        </a>
                        <button class="btn btn-ghost" onclick="closeTestModal()">Close</button>
                    </div>
                </div>
            </div>

            <script>
            function escHtml(str) {
                return String(str)
                    .replace(/&/g, '&amp;').replace(/</g, '&lt;')
                    .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
            }

            function openTestModal(paths, panelPath) {
                const modal = document.getElementById('test-modal');
                const body  = document.getElementById('modal-body');
                const link  = document.getElementById('modal-dest-link');
                const title = document.getElementById('modal-title');
                const path  = Array.isArray(paths) ? paths[0] : paths;

                title.textContent = 'Redirect Trace — ' + path;
                link.hidden = true;
                body.innerHTML = '<div class="modal-loading">Checking redirect…</div>';
                modal.hidden = false;

                fetch(panelPath + '/check?path=' + encodeURIComponent(path))
                    .then(r => r.json())
                    .then(data => {
                        if (data.error) {
                            body.innerHTML = '<div class="steps"><div class="step step-fail">'
                                + '<span class="step-num">!</span>'
                                + '<span class="step-icon">✗</span>'
                                + '<div class="step-content"><div class="step-label">Error</div>'
                                + '<div class="step-value">' + escHtml(data.error) + '</div>'
                                + '</div></div></div>';
                            return;
                        }
                        let html = '<div class="steps">';
                        data.steps.forEach((step, i) => {
                            const cls  = step.ok ? 'step-ok' : 'step-fail';
                            const icon = step.ok ? '✓' : '✗';
                            html += '<div class="step ' + cls + '">'
                                  + '<span class="step-num">' + (i + 1) + '</span>'
                                  + '<span class="step-icon">' + icon + '</span>'
                                  + '<div class="step-content">'
                                  + '<div class="step-label">' + escHtml(step.label) + '</div>'
                                  + '<div class="step-value">' + escHtml(step.value) + '</div>'
                                  + '</div></div>';
                        });
                        if (Array.isArray(paths) && paths.length > 1) {
                            html += '<div class="step-note">Showing trace for first path. '
                                  + (paths.length - 1) + ' more path(s) in this rule.</div>';
                        }
                        html += '</div>';
                        body.innerHTML = html;

                        if (data.destination) {
                            link.href = data.destination;
                            link.hidden = false;
                        }
                    })
                    .catch(err => {
                        body.innerHTML = '<div class="steps"><div class="step step-fail">'
                            + '<span class="step-num">!</span>'
                            + '<span class="step-icon">✗</span>'
                            + '<div class="step-content"><div class="step-label">Network error</div>'
                            + '<div class="step-value">' + escHtml(err.message) + '</div>'
                            + '</div></div></div>';
                    });
            }

            function closeTestModal() {
                document.getElementById('test-modal').hidden = true;
            }

            document.getElementById('test-modal').addEventListener('click', function(e) {
                if (e.target === this) closeTestModal();
            });

            document.addEventListener('keydown', function(e) {
                if (e.key === 'Escape') closeTestModal();
            });
            </script>
        <?php endif; ?>
    <?php });
}

function route_add_form($error = '', $old = array())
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

function route_add_save()
{
    if (!auth_verify_csrf(isset($_POST['csrf_token']) ? $_POST['csrf_token'] : '')) {
        panel_redirect(PANEL_PATH);
    }

    $froms = parse_paths_textarea(isset($_POST['from']) ? $_POST['from'] : '');
    $rule  = array(
        'from'        => $froms,
        'to'          => trim(isset($_POST['to']) ? $_POST['to'] : ''),
        'code'        => (int) (isset($_POST['code']) ? $_POST['code'] : 301),
        'pass_params' => isset($_POST['pass_params']),
        'note'        => isset($_POST['note']) ? $_POST['note'] : '',
    );

    if ($selfErr = self_redirect_error($froms, $rule['to'])) {
        route_add_form($selfErr, $rule);
        return;
    }

    try {
        $rules = rules_load(REDIRECTS_FILE);
        $rules = rules_add($rules, $rule);
        rules_save($rules, REDIRECTS_FILE);
        panel_redirect(PANEL_PATH);
    } catch (InvalidArgumentException $e) {
        route_add_form($e->getMessage(), $rule);
    }
}

function route_edit($subPath, $method)
{
    $id    = basename($subPath);
    $rules = rules_load(REDIRECTS_FILE);
    $filtered = array_values(array_filter($rules, function ($r) use ($id) {
        return (isset($r['id']) ? $r['id'] : '') === $id;
    }));
    $rule = isset($filtered[0]) ? $filtered[0] : null;

    if ($rule === null) {
        panel_redirect(PANEL_PATH);
    }

    if ($method === 'POST') {
        if (!auth_verify_csrf(isset($_POST['csrf_token']) ? $_POST['csrf_token'] : '')) {
            panel_redirect(PANEL_PATH);
        }

        $updates = array(
            'from'        => parse_paths_textarea(isset($_POST['from']) ? $_POST['from'] : ''),
            'to'          => trim(isset($_POST['to']) ? $_POST['to'] : ''),
            'code'        => (int) (isset($_POST['code']) ? $_POST['code'] : 301),
            'pass_params' => isset($_POST['pass_params']),
            'note'        => isset($_POST['note']) ? $_POST['note'] : '',
        );

        if ($selfErr = self_redirect_error($updates['from'], $updates['to'])) {
            render_edit_form($id, array_merge($rule, $updates), $selfErr);
            return;
        }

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

function render_edit_form($id, $rule, $error = '')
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

function route_delete()
{
    if (!auth_verify_csrf(isset($_POST['csrf_token']) ? $_POST['csrf_token'] : '')) {
        panel_redirect(PANEL_PATH);
    }

    $id    = isset($_POST['id']) ? $_POST['id'] : '';
    $rules = rules_load(REDIRECTS_FILE);
    $rules = rules_delete($rules, $id);
    rules_save($rules, REDIRECTS_FILE);
    panel_redirect(PANEL_PATH);
}

function route_check_redirect()
{
    header('Content-Type: application/json');

    if (!auth_is_logged_in()) {
        http_response_code(403);
        echo json_encode(array('error' => 'Unauthorized'));
        exit;
    }

    $path = trim(isset($_GET['path']) ? $_GET['path'] : '');
    if ($path === '' || substr($path, 0, 1) !== '/') {
        echo json_encode(array('error' => 'Invalid path — must start with /'));
        exit;
    }

    $rules = rules_load(REDIRECTS_FILE);
    $rule  = router_find_rule($path, $rules);

    $steps   = array();
    $steps[] = array('label' => 'Request path', 'value' => $path, 'ok' => true);

    if ($rule === null) {
        $fallbackUrl  = env_get('FALLBACK_URL') ?: 'https://example.com';
        $fallbackCode = in_array((int) env_get('FALLBACK_CODE'), array(301, 302)) ? (int) env_get('FALLBACK_CODE') : 301;
        $steps[] = array('label' => 'No rule matched', 'value' => 'No redirect rule configured for this path', 'ok' => false);
        $steps[] = array('label' => "HTTP {$fallbackCode} — fallback redirect", 'value' => $fallbackUrl, 'ok' => false);
        echo json_encode(array('steps' => $steps, 'ok' => false));
        exit;
    }

    $destination = router_build_url($rule['to'], (bool) (isset($rule['pass_params']) ? $rule['pass_params'] : false), '');
    $noteVal     = isset($rule['note']) ? $rule['note'] : '';
    $note        = $noteVal !== '' ? "\"{$noteVal}\"" : '(no note)';
    $code        = (int) (isset($rule['code']) ? $rule['code'] : 301);
    $steps[] = array('label' => 'Rule matched', 'value' => $note, 'ok' => true);
    $steps[] = array('label' => "HTTP {$code} redirect", 'value' => $destination, 'ok' => true);

    echo json_encode(array('steps' => $steps, 'ok' => true, 'destination' => $destination));
    exit;
}

function route_settings_form($fallbackUrl, $fallbackCode, $error = '', $success = '')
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

function route_settings_save()
{
    if (!auth_verify_csrf(isset($_POST['csrf_token']) ? $_POST['csrf_token'] : '')) {
        panel_redirect(PANEL_PATH);
    }

    $action = isset($_POST['action']) ? $_POST['action'] : '';

    if ($action === 'fallback') {
        $url  = trim(isset($_POST['fallback_url']) ? $_POST['fallback_url'] : '');
        $code = (int) (isset($_POST['fallback_code']) ? $_POST['fallback_code'] : 301);

        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            route_settings_form(
                env_get('FALLBACK_URL') ?: 'https://example.com',
                in_array((int) env_get('FALLBACK_CODE'), array(301, 302)) ? (int) env_get('FALLBACK_CODE') : 301,
                'Invalid URL.'
            );
            return;
        }

        config_set_fallback($url, $code);
        route_settings_form($url, $code, '', 'Fallback URL updated.');
        return;
    }

    if ($action === 'password') {
        $current = isset($_POST['current_password']) ? $_POST['current_password'] : '';
        $new     = isset($_POST['new_password'])     ? $_POST['new_password']     : '';
        $new2    = isset($_POST['new_password2'])    ? $_POST['new_password2']    : '';
        $curFallbackUrl  = env_get('FALLBACK_URL') ?: 'https://example.com';
        $curFallbackCode = in_array((int) env_get('FALLBACK_CODE'), array(301, 302)) ? (int) env_get('FALLBACK_CODE') : 301;

        if (!password_verify($current, env_get('PASSWORD_HASH'))) {
            route_settings_form($curFallbackUrl, $curFallbackCode, 'Current password is incorrect.');
            return;
        }
        if (strlen($new) < 10) {
            route_settings_form($curFallbackUrl, $curFallbackCode, 'New password must be at least 10 characters.');
            return;
        }
        if ($new !== $new2) {
            route_settings_form($curFallbackUrl, $curFallbackCode, 'New passwords do not match.');
            return;
        }

        config_set_password(password_hash($new, PASSWORD_BCRYPT));
        route_settings_form($curFallbackUrl, $curFallbackCode, '', 'Password updated successfully.');
        return;
    }

    panel_redirect(PANEL_PATH . '/settings');
}

// ═════════════════════════════════════════════════════════════════════════════
// HELPERS
// ═════════════════════════════════════════════════════════════════════════════

function render_login_page()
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
    <?php }, 'auth');
}

/** Parse a textarea (one path per line) into a clean array of paths. */
function parse_paths_textarea($raw)
{
    $lines = explode("\n", str_replace("\r", '', $raw));
    return array_values(array_filter(array_map('trim', $lines)));
}

/**
 * Return an error message if any source path resolves to the same URL as the destination.
 * Returns empty string when there is no conflict.
 */
function self_redirect_error($froms, $to)
{
    if ($to === '') {
        return '';
    }
    $scheme  = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $baseUrl = $scheme . '://' . (isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'localhost');
    $toNorm  = rtrim($to, '/');

    foreach ($froms as $from) {
        if (rtrim($baseUrl . $from, '/') === $toNorm) {
            return "The source path \"{$from}\" and the destination point to the same URL. A redirect cannot point to itself.";
        }
    }

    return '';
}

/** Render the shared rule form fields. */
function render_rule_fields($rule)
{
    $scheme   = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $baseUrl  = rtrim($scheme . '://' . (isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'localhost'), '/');
    $fromText = implode("\n", (array) (isset($rule['from']) ? $rule['from'] : array()));
    ob_start(); ?>
    <div id="client-self-redirect-err" class="alert alert-error" hidden></div>
    <div class="field">
        <label for="from">Source Paths <span class="req">*</span></label>
        <textarea id="from" name="from" rows="4" required
                  placeholder="/old-page&#10;/also-old&#10;/another-old"><?= he($fromText) ?></textarea>
        <span class="field-hint">One path per line. All will redirect to the destination below.</span>
    </div>
    <div class="field">
        <label for="to">Destination URL <span class="req">*</span></label>
        <input type="url" id="to" name="to" value="<?= he(isset($rule['to']) ? $rule['to'] : '') ?>"
               placeholder="https://newdomain.com/new-page" required>
    </div>
    <div class="field">
        <label for="code">HTTP Code</label>
        <select id="code" name="code">
            <option value="301" <?= (int) (isset($rule['code']) ? $rule['code'] : 301) === 301 ? 'selected' : '' ?>>301 — Permanent (cached by browsers)</option>
            <option value="302" <?= (int) (isset($rule['code']) ? $rule['code'] : 301) === 302 ? 'selected' : '' ?>>302 — Temporary (not cached)</option>
        </select>
        <span class="field-hint">Use 302 while testing. Switch to 301 only when the destination is final.</span>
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
        <input type="text" id="note" name="note" value="<?= he(isset($rule['note']) ? $rule['note'] : '') ?>"
               placeholder="e.g. Merged product pages into single landing" maxlength="200">
    </div>
    <script>
    (function () {
        const baseUrl = <?= json_encode($baseUrl) ?>;
        const fromTA  = document.getElementById('from');
        const toInput = document.getElementById('to');
        const errDiv  = document.getElementById('client-self-redirect-err');

        function selfMatch() {
            const to    = toInput.value.trim().replace(/\/+$/, '');
            const paths = fromTA.value.split('\n').map(l => l.trim()).filter(Boolean);
            for (const p of paths) {
                if (baseUrl + p.replace(/\/+$/, '') === to) return p;
            }
            return null;
        }

        fromTA.closest('form').addEventListener('submit', function (e) {
            const bad = selfMatch();
            if (bad) {
                e.preventDefault();
                errDiv.textContent = 'The source path "' + bad + '" and the destination point to the same URL. A redirect cannot point to itself.';
                errDiv.hidden = false;
                errDiv.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            } else {
                errDiv.hidden = true;
            }
        });

        [fromTA, toInput].forEach(el => el.addEventListener('input', () => { errDiv.hidden = true; }));
    })();
    </script>
    <?php
    return ob_get_clean();
}

function config_set_password($hash)
{
    env_set('PASSWORD_HASH', $hash);
}

function config_set_fallback($url, $code)
{
    env_set('FALLBACK_URL', $url);
    env_set('FALLBACK_CODE', (string) $code);
}

// ─── .env helpers ─────────────────────────────────────────────────────────────

/**
 * Read a value from _app_data_/.env (simple KEY=VALUE parser).
 * Returns empty string if the key doesn't exist or the file is missing.
 */
function env_get($key)
{
    if (!file_exists(ENV_FILE)) {
        return '';
    }
    foreach (file(ENV_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || substr($line, 0, 1) === '#' || strpos($line, '=') === false) {
            continue;
        }
        list($k, $v) = explode('=', $line, 2);
        if (trim($k) === $key) {
            return trim($v);
        }
    }
    return '';
}

/**
 * Write or update a KEY=VALUE pair in _app_data_/.env.
 */
function env_set($key, $value)
{
    $lines = file_exists(ENV_FILE)
        ? file(ENV_FILE, FILE_IGNORE_NEW_LINES)
        : array();

    $found = false;
    foreach ($lines as &$line) {
        if (strpos(trim($line), $key . '=') === 0) {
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
function he($s)
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Issue an internal redirect and exit. */
function panel_redirect($path)
{
    header('Location: ' . $path, true, 303);
    exit;
}

// ═════════════════════════════════════════════════════════════════════════════
// LAYOUT RENDERER
// ═════════════════════════════════════════════════════════════════════════════

function render_page($title, $content, $layout = 'panel')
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
        [hidden] { display: none !important; }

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
        .badge-green  { background: var(--c-badge-green); color: var(--c-success); }
        .badge-gray   { background: var(--c-badge-gray);  color: var(--c-muted); }
        .badge-orange { background: #FEF3C7; color: #92400E; }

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

        /* ── Path links ──────────────────────────────────────────────────── */
        .path-link { text-decoration: none; display: inline-block; }
        .path-link code { cursor: pointer; transition: background 0.15s, color 0.15s; }
        .path-link:hover code { background: #dbeafe; color: var(--c-primary); }

        /* ── Test button ─────────────────────────────────────────────────── */
        .btn-test { background: #f0fdf4; color: #166534; border-color: #bbf7d0; }
        .btn-test:hover { background: #dcfce7; }

        /* ── Modal ───────────────────────────────────────────────────────── */
        .modal-overlay {
            position: fixed;
            inset: 0;
            background: rgba(0,0,0,.45);
            display: grid;
            place-items: center;
            z-index: 100;
            padding: 1rem;
        }
        .modal {
            background: var(--c-surface);
            border-radius: var(--radius);
            box-shadow: var(--shadow-md);
            width: 100%;
            max-width: 32rem;
            max-height: 85vh;
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }
        .modal-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 1rem 1.25rem;
            border-bottom: 1px solid var(--c-border);
            flex-shrink: 0;
        }
        .modal-header h3 { font-size: 1rem; margin: 0; }
        .modal-close {
            background: none;
            border: none;
            font-size: 1.375rem;
            cursor: pointer;
            color: var(--c-muted);
            line-height: 1;
            padding: 0.25rem 0.5rem;
            border-radius: 0.25rem;
        }
        .modal-close:hover { background: var(--c-bg); color: var(--c-text); }
        .modal-body { padding: 1.25rem; overflow-y: auto; flex: 1; }
        .modal-footer {
            padding: 0.875rem 1.25rem;
            border-top: 1px solid var(--c-border);
            display: flex;
            justify-content: flex-end;
            gap: 0.5rem;
            flex-shrink: 0;
        }
        .modal-loading { text-align: center; color: var(--c-muted); padding: 2rem; }

        /* ── Redirect trace steps ─────────────────────────────────────────── */
        .steps { display: flex; flex-direction: column; gap: 0.625rem; }
        .step {
            display: flex;
            align-items: flex-start;
            gap: 0.75rem;
            padding: 0.75rem 1rem;
            border-radius: var(--radius);
            font-size: 0.875rem;
        }
        .step-ok   { background: #f0fdf4; border: 1px solid #bbf7d0; }
        .step-fail { background: #fef2f2; border: 1px solid #fecaca; }
        .step-num {
            font-size: 0.6875rem;
            font-weight: 700;
            min-width: 1.375rem;
            height: 1.375rem;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            margin-top: 0.0625rem;
        }
        .step-ok   .step-num { background: #bbf7d0; color: #166534; }
        .step-fail .step-num { background: #fecaca; color: var(--c-danger); }
        .step-icon { font-weight: 700; flex-shrink: 0; margin-top: 0.125rem; }
        .step-ok   .step-icon { color: var(--c-success); }
        .step-fail .step-icon { color: var(--c-danger); }
        .step-content { flex: 1; min-width: 0; }
        .step-label { font-weight: 600; margin-bottom: 0.125rem; }
        .step-ok   .step-label { color: #166534; }
        .step-fail .step-label { color: #991b1b; }
        .step-value { color: var(--c-muted); word-break: break-all; font-size: 0.8125rem; }
        .step-note { font-size: 0.8125rem; color: var(--c-muted); text-align: center; margin-top: 0.375rem; font-style: italic; }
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
            $reqUri      = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/';
            $currentPath = parse_url($reqUri, PHP_URL_PATH);
            $isSettings  = ($currentPath !== null && $currentPath !== false) && strpos($currentPath, '/settings') !== false;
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
