<?php
/**
 * हर पेज की शुरुआत: config, error handling, DB, session, security headers, CSRF.
 *
 * पेज इसे शामिल करने से पहले ये constant तय कर सकते हैं:
 *   CP_API     = true  -> API endpoint (session/CSRF नहीं, एरर JSON में)
 *   CP_NO_SESSION = true -> session शुरू न करें
 */
declare(strict_types=1);

if (PHP_VERSION_ID < 80000) {
    http_response_code(500);
    echo 'PHP 8.0 या नया वर्जन चाहिए। अभी: ' . PHP_VERSION;
    exit;
}

define('APP_ROOT', dirname(__DIR__));
define('CP_IS_CLI', PHP_SAPI === 'cli');
if (!defined('CP_API')) {
    define('CP_API', false);
}

// ---------- Config ----------
$__cfgFile = APP_ROOT . '/config/config.php';
if (!is_file($__cfgFile)) {
    $__cfgFile = APP_ROOT . '/config/config.example.php';
}
$GLOBALS['CP_CONFIG'] = require $__cfgFile;
unset($__cfgFile);

/** ini_set, अगर होस्ट ने disable_functions में बंद न किया हो */
function safe_ini_set(string $key, string $value): void
{
    if (function_exists('ini_set')) {
        @ini_set($key, $value);
    }
}

/** config('db.host') जैसी dotted key से वैल्यू */
function config(string $key, $default = null)
{
    $cur = $GLOBALS['CP_CONFIG'];
    foreach (explode('.', $key) as $part) {
        if (!is_array($cur) || !array_key_exists($part, $cur)) {
            return $default;
        }
        $cur = $cur[$part];
    }
    return $cur;
}

date_default_timezone_set((string) config('app.timezone', 'Asia/Kolkata'));
mb_internal_encoding('UTF-8');

// ---------- Error handling ----------
error_reporting(E_ALL);
safe_ini_set('display_errors', (config('app.debug') && !CP_API) ? '1' : '0');
safe_ini_set('log_errors', '1');
if ($lf = (string) config('app.log_file', '')) {
    safe_ini_set('error_log', $lf);
}

set_error_handler(static function (int $no, string $str, string $file, int $line): bool {
    if (!(error_reporting() & $no)) {
        return false;
    }
    if ($no & (E_DEPRECATED | E_USER_DEPRECATED)) {
        error_log('[courier-panel] Deprecated: ' . $str . ' @ ' . $file . ':' . $line);
        return true;
    }
    throw new ErrorException($str, 0, $no, $file, $line);
});

set_exception_handler(static function (Throwable $e): void {
    error_log('[courier-panel] ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine()
        . "\n" . $e->getTraceAsString());
    if (CP_IS_CLI) {
        fwrite(STDERR, 'एरर: ' . $e->getMessage() . "\n");
        exit(1);
    }
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    if (!headers_sent()) {
        http_response_code(500);
    }
    $isDbError = $e instanceof PDOException;
    $msg = $isDbError
        ? 'डेटाबेस से जुड़ने या पढ़ने में समस्या है। कृपया थोड़ी देर बाद कोशिश करें।'
        : 'सर्वर पर एक अनपेक्षित एरर हुआ। कृपया थोड़ी देर बाद कोशिश करें।';
    $wantsJson = CP_API
        || (isset($_SERVER['HTTP_ACCEPT']) && strpos((string) $_SERVER['HTTP_ACCEPT'], 'application/json') !== false)
        || (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && $_SERVER['HTTP_X_REQUESTED_WITH'] === 'fetch');
    if ($wantsJson) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode(['status' => 'error', 'message' => $msg], JSON_UNESCAPED_UNICODE);
        return;
    }
    if (!headers_sent()) {
        header('Content-Type: text/html; charset=utf-8');
    }
    $detail = config('app.debug')
        ? '<pre class="debug">' . htmlspecialchars($e->getMessage() . "\n" . $e->getFile() . ':' . $e->getLine(), ENT_QUOTES, 'UTF-8') . '</pre>'
        : '';
    echo '<!doctype html><html lang="hi"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>एरर</title></head><body>'
        . '<h1>माफ़ करें!</h1><p>' . $msg . '</p>' . $detail . '</body></html>';
});

// ---------- Includes ----------
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/auth.php';

if (CP_IS_CLI) {
    return;
}

// ---------- HTTPS redirect ----------
if (config('app.force_https') && !is_https()) {
    $host = preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', (string) ($_SERVER['HTTP_HOST'] ?? ''));
    if ($host !== '') {
        header('Location: https://' . $host . ($_SERVER['REQUEST_URI'] ?? '/'), true, 301);
        exit;
    }
}

send_security_headers();

if (CP_API || defined('CP_NO_SESSION')) {
    return;
}

// ---------- Session + CSRF (वेब पेज) ----------
start_secure_session();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    // post_max_size से बड़ी फाइल पर PHP $_POST खाली कर देता है
    if (empty($_POST) && empty($_FILES) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        flash('error', 'भेजा गया डेटा/फाइल बहुत बड़ी है (सर्वर की post_max_size सीमा: ' . ini_get('post_max_size') . ')।');
        redirect_back();
    }
    if (!csrf_check()) {
        http_response_code(400);
        if (is_fetch_request()) {
            json_out(['status' => 'error', 'message' => 'सुरक्षा टोकन (CSRF) अमान्य है। पेज रिफ्रेश करके दोबारा करें।'], 400);
        }
        flash('error', 'सुरक्षा टोकन (CSRF) अमान्य या पुराना है। कृपया दोबारा कोशिश करें।');
        redirect_back();
    }
}
