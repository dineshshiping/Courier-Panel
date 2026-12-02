<?php
/** लॉगआउट: सिर्फ POST + CSRF (CSRF जांच bootstrap में) */
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

if (!is_post()) {
    http_response_code(405);
    header('Allow: POST');
    $u = current_user();
    redirect($u ? home_url_for($u) : 'login.php');
}

$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $p = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires' => time() - 42000, 'path' => $p['path'], 'domain' => $p['domain'],
        'secure' => $p['secure'], 'httponly' => true, 'samesite' => 'Lax',
    ]);
}
session_destroy();
start_secure_session();
session_regenerate_id(true);
flash('success', 'आप लॉगआउट हो गए।');
redirect('login.php');
