<?php
/**
 * Session, लॉगिन, CSRF, पासवर्ड नियम, रोल जांच।
 */
declare(strict_types=1);

/** यूजर न मिलने पर भी password_verify चले (timing attack से बचाव) */
const DUMMY_PASSWORD_HASH = '$2y$10$iY5ZqrDiTA4CmSZeg5R4iOy7CwOxbkrluNtSmhI.gwti2KLGvXsu2';

function start_secure_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $idle = (int) config('app.idle_timeout', 7200);
    safe_ini_set('session.use_strict_mode', '1');
    safe_ini_set('session.use_only_cookies', '1');
    safe_ini_set('session.use_trans_sid', '0');
    safe_ini_set('session.cookie_httponly', '1');
    safe_ini_set('session.gc_maxlifetime', (string) max($idle + 600, 7800));
    session_name((string) config('app.session_name', 'CPSESSID'));
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => base_path() . '/',
        'secure'   => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

// ======================================================================
// CSRF
// ======================================================================

function csrf_token(): string
{
    if (empty($_SESSION['_csrf']) || !is_string($_SESSION['_csrf'])) {
        $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['_csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

function csrf_check(): bool
{
    $sent = $_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($sent) || $sent === '' || empty($_SESSION['_csrf']) || !is_string($_SESSION['_csrf'])) {
        return false;
    }
    return hash_equals($_SESSION['_csrf'], $sent);
}

// ======================================================================
// पासवर्ड
// ======================================================================

/** नियम: कम से कम 8 अक्षर, कम से कम एक letter और एक number. सही हो तो null */
function password_rule_error(string $pw): ?string
{
    if (mb_strlen($pw) < 8) {
        return 'पासवर्ड कम से कम 8 अक्षर का होना चाहिए।';
    }
    if (mb_strlen($pw) > 72) {
        return 'पासवर्ड 72 अक्षर से लंबा नहीं हो सकता।';
    }
    if (!preg_match('/[A-Za-z]/', $pw) || !preg_match('/\d/', $pw)) {
        return 'पासवर्ड में कम से कम एक अक्षर (letter) और एक अंक (number) होना चाहिए।';
    }
    return null;
}

/** session में hash की छाप: पासवर्ड बदलते/रीसेट होते ही पुराने session बाहर */
function pw_fingerprint(string $hash): string
{
    return substr(hash('sha256', $hash), 0, 24);
}

// ======================================================================
// लॉगिन
// ======================================================================

/**
 * @return array{ok:bool, error?:string, user?:array}
 */
function attempt_login(string $login, string $password): array
{
    $login = trim($login);
    $ip = client_ip();
    $window = (int) config('security.login_window_minutes', 15);
    $maxUser = (int) config('security.login_max_per_user', 5);
    $maxIp = (int) config('security.login_max_per_ip', 20);

    if (random_int(1, 50) === 1) {
        q('DELETE FROM login_attempts WHERE attempted_at < NOW() - INTERVAL 1 DAY');
    }

    $user = null;
    if ($login !== '' && mb_strlen($login) <= 150) {
        $user = q_one('SELECT * FROM users WHERE username = ? OR (email IS NOT NULL AND email = ?) ORDER BY username = ? DESC LIMIT 1', [$login, $login, $login]);
    }
    // username/email दोनों से गिनती एक ही key पर
    $key = $user ? mb_strtolower((string) $user['username']) : mb_strtolower(mb_substr($login, 0, 150));

    $userFails = (int) q_val(
        'SELECT COUNT(*) FROM login_attempts WHERE username = ? AND attempted_at > NOW() - INTERVAL ' . $window . ' MINUTE',
        [$key]
    );
    $ipFails = (int) q_val(
        'SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND attempted_at > NOW() - INTERVAL ' . $window . ' MINUTE',
        [$ip]
    );
    if ($userFails >= $maxUser || $ipFails >= $maxIp) {
        return ['ok' => false, 'error' => "बहुत ज्यादा गलत प्रयास हुए हैं। कृपया {$window} मिनट बाद कोशिश करें।"];
    }

    $hash = $user ? (string) $user['password_hash'] : DUMMY_PASSWORD_HASH;
    $valid = password_verify($password, $hash) && $user !== null;

    if (!$valid) {
        q('INSERT INTO login_attempts (username, ip) VALUES (?, ?)', [$key, $ip]);
        return ['ok' => false, 'error' => 'यूजरनेम/ईमेल या पासवर्ड गलत है।'];
    }
    if (!(int) $user['is_active']) {
        return ['ok' => false, 'error' => 'आपका अकाउंट Inactive है। कृपया एडमिन से संपर्क करें।'];
    }

    if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        q('UPDATE users SET password_hash = ? WHERE id = ?', [$hash, $user['id']]);
        $user['password_hash'] = $hash;
    }
    q('DELETE FROM login_attempts WHERE username = ?', [$key]);
    q('UPDATE users SET last_login_at = NOW() WHERE id = ?', [$user['id']]);

    session_regenerate_id(true);
    $_SESSION['uid'] = (int) $user['id'];
    $_SESSION['pwfp'] = pw_fingerprint((string) $user['password_hash']);
    $_SESSION['last_activity'] = time();
    $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    return ['ok' => true, 'user' => $user];
}

/** लॉगिन हुआ यूजर (हर request पर DB से जांच) */
function current_user(): ?array
{
    if (array_key_exists('CP_USER', $GLOBALS)) {
        return $GLOBALS['CP_USER'];
    }
    $GLOBALS['CP_USER'] = null;
    if (session_status() !== PHP_SESSION_ACTIVE || !isset($_SESSION['uid']) || !is_int($_SESSION['uid'])) {
        return null;
    }
    $idle = (int) config('app.idle_timeout', 7200);
    if (time() - (int) ($_SESSION['last_activity'] ?? 0) > $idle) {
        clear_login_session();
        flash('error', 'काफी देर से कोई गतिविधि नहीं हुई, सुरक्षा के लिए लॉगआउट कर दिया गया। कृपया दोबारा लॉगिन करें।');
        return null;
    }
    $u = q_one('SELECT * FROM users WHERE id = ?', [$_SESSION['uid']]);
    if (!$u) {
        clear_login_session();
        return null;
    }
    if (!(int) $u['is_active']) {
        clear_login_session();
        flash('error', 'आपका अकाउंट Inactive कर दिया गया है। कृपया एडमिन से संपर्क करें।');
        return null;
    }
    if (!hash_equals((string) ($_SESSION['pwfp'] ?? ''), pw_fingerprint((string) $u['password_hash']))) {
        clear_login_session();
        flash('error', 'पासवर्ड बदल दिया गया है। कृपया नए पासवर्ड से लॉगिन करें।');
        return null;
    }
    $_SESSION['last_activity'] = time();
    set_actor($u['role'] === 'admin' ? 'admin' : 'customer', (int) $u['id'], (string) $u['username']);
    return $GLOBALS['CP_USER'] = $u;
}

function clear_login_session(): void
{
    unset($_SESSION['uid'], $_SESSION['pwfp'], $_SESSION['last_activity'], $_SESSION['after_login']);
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
    $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    $GLOBALS['CP_USER'] = null;
}

function is_admin(): bool
{
    $u = current_user();
    return $u !== null && $u['role'] === 'admin';
}

function home_url_for(array $u): string
{
    return $u['role'] === 'admin' ? 'admin/index.php' : 'customer/index.php';
}

/** लॉगिन जरूरी; $role दिया हो तो वही रोल */
function require_login(?string $role = null): array
{
    $u = current_user();
    if (!$u) {
        if (is_fetch_request()) {
            json_out(['status' => 'error', 'message' => 'सेशन खत्म हो गया है। कृपया दोबारा लॉगिन करें।', 'login' => url('login.php')], 401);
        }
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
            $_SESSION['after_login'] = (string) ($_SERVER['REQUEST_URI'] ?? '');
        }
        redirect('login.php');
    }
    $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    if ((int) $u['must_change_password'] && !in_array($script, ['change_password.php', 'logout.php'], true)) {
        if (is_fetch_request()) {
            json_out(['status' => 'error', 'message' => 'पहले अपना पासवर्ड बदलें।'], 403);
        }
        redirect('change_password.php');
    }
    if ($role !== null && $u['role'] !== $role) {
        forbidden();
    }
    return $u;
}

function forbidden(string $msg = 'आपको इस पेज को देखने की अनुमति नहीं है।'): void
{
    http_response_code(403);
    if (is_fetch_request()) {
        json_out(['status' => 'error', 'message' => $msg], 403);
    }
    $GLOBALS['page_title'] = 'अनुमति नहीं (403)';
    require APP_ROOT . '/includes/layout_header.php';
    echo '<div class="card"><h2>403 - अनुमति नहीं</h2><p>' . e($msg) . '</p><p><a class="btn" href="' . e(url('index.php')) . '">मुख्य पेज</a></p></div>';
    require APP_ROOT . '/includes/layout_footer.php';
    exit;
}

function not_found(string $msg = 'यह रिकॉर्ड नहीं मिला।'): void
{
    http_response_code(404);
    if (is_fetch_request()) {
        json_out(['status' => 'error', 'message' => $msg], 404);
    }
    $GLOBALS['page_title'] = 'नहीं मिला (404)';
    require APP_ROOT . '/includes/layout_header.php';
    echo '<div class="card"><h2>404 - नहीं मिला</h2><p>' . e($msg) . '</p><p><a class="btn" href="' . e(url('index.php')) . '">मुख्य पेज</a></p></div>';
    require APP_ROOT . '/includes/layout_footer.php';
    exit;
}
