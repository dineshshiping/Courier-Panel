<?php
/**
 * आम helper functions: escaping, URL, redirect, flash, फॉर्मेटिंग, IP, settings, pagination.
 */
declare(strict_types=1);

/** HTML escape */
function e($v): string
{
    if ($v === null) {
        return '';
    }
    if (is_bool($v)) {
        $v = $v ? '1' : '0';
    }
    return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
}

// ======================================================================
// URL / base path
// ======================================================================

/** ऐप का URL path (जैसे "" या "/panel"), अपने-आप पता लगता है। */
function base_path(): string
{
    static $bp = null;
    if ($bp === null) {
        $bp = detect_base_path($_SERVER, APP_ROOT, (string) config('app.base_url', ''));
    }
    return $bp;
}

/** base path का हिसाब (अलग function ताकि टेस्ट हो सके) */
function detect_base_path(array $server, string $appRoot, string $cfgBaseUrl = ''): string
{
    if ($cfgBaseUrl !== '') {
        $p = (string) (parse_url($cfgBaseUrl, PHP_URL_PATH) ?? '');
        return rtrim($p, '/');
    }
    $detected = '';
    $root = str_replace('\\', '/', (string) (@realpath($appRoot) ?: $appRoot));
    $scriptFile = isset($server['SCRIPT_FILENAME']) ? (string) (@realpath((string) $server['SCRIPT_FILENAME']) ?: $server['SCRIPT_FILENAME']) : '';
    $scriptFile = str_replace('\\', '/', $scriptFile);
    $scriptName = str_replace('\\', '/', (string) ($server['SCRIPT_NAME'] ?? ''));
    $found = false;
    // Windows (XAMPP) पर path में अक्षरों का case मायने नहीं रखता
    $ci = preg_match('#^[A-Za-z]:/#', $root) === 1;
    $startsWith = static fn(string $h, string $n): bool => $ci ? stripos($h, $n) === 0 : strpos($h, $n) === 0;
    $endsWith = static fn(string $h, string $n): bool => strlen($h) >= strlen($n)
        && ($ci ? strcasecmp(substr($h, -strlen($n)), $n) === 0 : substr($h, -strlen($n)) === $n);
    if ($scriptFile !== '' && $root !== '' && $startsWith($scriptFile, $root . '/')) {
        $rel = substr($scriptFile, strlen($root)); // जैसे /admin/parcels.php
        if ($rel !== '' && $endsWith($scriptName, $rel)) {
            $detected = substr($scriptName, 0, -strlen($rel));
            $found = true;
        }
    }
    if (!$found) {
        $doc = isset($server['DOCUMENT_ROOT']) ? str_replace('\\', '/', (string) (@realpath((string) $server['DOCUMENT_ROOT']) ?: $server['DOCUMENT_ROOT'])) : '';
        $doc = rtrim($doc, '/');
        if ($doc !== '' && ($root === $doc || $startsWith($root, $doc . '/'))) {
            $detected = substr($root, strlen($doc));
        }
    }
    $detected = rtrim($detected, '/');
    if ($detected !== '') {
        $detected = implode('/', array_map('rawurlencode', explode('/', $detected)));
    }
    return $detected;
}

/** ऐप के अंदर का URL */
function url(string $path = '', array $params = []): string
{
    $u = base_path() . '/' . ltrim($path, '/');
    $params = array_filter($params, static fn($v) => $v !== null && $v !== '');
    if ($params) {
        $u .= (strpos($u, '?') === false ? '?' : '&') . http_build_query($params);
    }
    return $u;
}

/** CSS/JS URL, फाइल बदलने पर cache अपने-आप टूटे */
function asset(string $path): string
{
    $file = APP_ROOT . '/' . ltrim($path, '/');
    $v = is_file($file) ? (string) filemtime($file) : '1';
    return url($path) . '?v=' . $v;
}

/** पूरा base URL (सिर्फ दिखाने के लिए, जैसे API endpoint) */
function full_base_url(): string
{
    $cfg = (string) config('app.base_url', '');
    if ($cfg !== '') {
        return rtrim($cfg, '/');
    }
    $host = preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
    return (is_https() ? 'https' : 'http') . '://' . $host . base_path();
}

function redirect(string $to): void
{
    if (!preg_match('#^https?://#i', $to) && strpos($to, base_path() . '/') !== 0) {
        $to = url($to);
    }
    header('Location: ' . $to, true, 303);
    exit;
}

/** पिछले पेज पर वापस (सिर्फ अपनी साइट का) */
function redirect_back(string $fallback = 'index.php'): void
{
    $ref = (string) ($_SERVER['HTTP_REFERER'] ?? '');
    if ($ref !== '') {
        $refHost = parse_url($ref, PHP_URL_HOST);
        $host = parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST);
        $path = (string) (parse_url($ref, PHP_URL_PATH) ?? '');
        if ($refHost && $host && strcasecmp((string) $refHost, (string) $host) === 0 && strpos($path, base_path() . '/') === 0) {
            $q = parse_url($ref, PHP_URL_QUERY);
            header('Location: ' . $path . ($q ? '?' . $q : ''), true, 303);
            exit;
        }
    }
    redirect($fallback);
}

// ======================================================================
// Flash messages
// ======================================================================

function flash(string $type, string $msg): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['_flash'][] = ['type' => $type, 'msg' => $msg];
    }
}

function flashes(): array
{
    $f = $_SESSION['_flash'] ?? [];
    unset($_SESSION['_flash']);
    return is_array($f) ? $f : [];
}

// ======================================================================
// Request helpers (array injection से बचाव: हमेशा string)
// ======================================================================

function req_str(array $src, string $key, string $default = ''): string
{
    if (!isset($src[$key]) || is_array($src[$key])) {
        return $default;
    }
    return trim((string) $src[$key]);
}

function get_str(string $key, string $default = ''): string
{
    return req_str($_GET, $key, $default);
}

function post_str(string $key, string $default = ''): string
{
    return req_str($_POST, $key, $default);
}

function get_int(string $key, int $default = 0): int
{
    $v = get_str($key);
    return ($v !== '' && ctype_digit($v)) ? (int) $v : $default;
}

function post_int(string $key, int $default = 0): int
{
    $v = post_str($key);
    return ($v !== '' && ctype_digit($v)) ? (int) $v : $default;
}

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

function is_fetch_request(): bool
{
    return (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch')
        || strpos((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false;
}

function json_out($data, int $code = 200): void
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}

/** YYYY-MM-DD सही है? */
function valid_ymd(string $s): bool
{
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m)) {
        return false;
    }
    return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
}

function today(): string
{
    return date('Y-m-d');
}

// ======================================================================
// फॉर्मेटिंग
// ======================================================================

/** भारतीय ढंग से अंक: 1,23,456.00 */
function num_in($n, int $dec = 2): string
{
    $n = round((float) $n, $dec);
    $neg = $n < 0;
    $n = abs($n);
    $s = number_format($n, $dec, '.', '');
    $parts = explode('.', $s);
    $int = $parts[0];
    $frac = $parts[1] ?? '';
    if (strlen($int) > 3) {
        $last3 = substr($int, -3);
        $rest = substr($int, 0, -3);
        $rest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest);
        $int = $rest . ',' . $last3;
    }
    return ($neg ? '-' : '') . $int . ($dec > 0 ? '.' . $frac : '');
}

/** ₹1,23,456.00 */
function inr($n): string
{
    $s = num_in($n, 2);
    return $s[0] === '-' ? '-₹' . substr($s, 1) : '₹' . $s;
}

/** 3.500 -> "3.5 kg" */
function fmt_kg($w): string
{
    $s = rtrim(rtrim(number_format((float) $w, 3, '.', ''), '0'), '.');
    return ($s === '' ? '0' : $s) . ' kg';
}

/** YYYY-MM-DD -> DD-MM-YYYY */
function fmt_date(?string $d): string
{
    if ($d === null || $d === '' || $d === '0000-00-00') {
        return '';
    }
    $ts = strtotime($d);
    return $ts ? date('d-m-Y', $ts) : $d;
}

function fmt_dt(?string $d): string
{
    if ($d === null || $d === '') {
        return '';
    }
    $ts = strtotime($d);
    return $ts ? date('d-m-Y h:i A', $ts) : $d;
}

// ======================================================================
// HTTPS / Client IP
// ======================================================================

/** IP किसी CIDR/IP list में है? (IPv4 + IPv6) */
function ip_in_list(string $ip, array $list): bool
{
    $bin = @inet_pton($ip);
    if ($bin === false) {
        return false;
    }
    foreach ($list as $cidr) {
        $cidr = trim((string) $cidr);
        if ($cidr === '') {
            continue;
        }
        if (strpos($cidr, '/') === false) {
            $c = @inet_pton($cidr);
            if ($c !== false && $c === $bin) {
                return true;
            }
            continue;
        }
        [$net, $bits] = explode('/', $cidr, 2);
        $netBin = @inet_pton($net);
        if ($netBin === false || strlen($netBin) !== strlen($bin) || !ctype_digit($bits)) {
            continue;
        }
        $bits = (int) $bits;
        $bytes = intdiv($bits, 8);
        $rem = $bits % 8;
        if ($bytes > 0 && substr($bin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
            continue;
        }
        if ($rem > 0) {
            $mask = chr((0xFF << (8 - $rem)) & 0xFF);
            if ((($bin[$bytes] ?? "\0") & $mask) !== (($netBin[$bytes] ?? "\0") & $mask)) {
                continue;
            }
        }
        return true;
    }
    return false;
}

/** REMOTE_ADDR भरोसेमंद proxy/Cloudflare है? */
function remote_is_trusted_proxy(): bool
{
    $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    if ($remote === '') {
        return false;
    }
    if (ip_in_list($remote, (array) config('security.trusted_proxies', []))) {
        return true;
    }
    return config('security.trust_cloudflare') && ip_in_list($remote, (array) config('security.cloudflare_ips', []));
}

function is_https(): bool
{
    $https = strtolower((string) ($_SERVER['HTTPS'] ?? ''));
    if ($https !== '' && $https !== 'off') {
        return true;
    }
    if ((string) ($_SERVER['SERVER_PORT'] ?? '') === '443' || strtolower((string) ($_SERVER['REQUEST_SCHEME'] ?? '')) === 'https') {
        return true;
    }
    if (remote_is_trusted_proxy()) {
        if (strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') {
            return true;
        }
        if (strpos((string) ($_SERVER['HTTP_CF_VISITOR'] ?? ''), 'https') !== false) {
            return true;
        }
    }
    return false;
}

/**
 * असली client IP.
 * - सामान्य: REMOTE_ADDR
 * - REMOTE_ADDR Cloudflare की range में हो: CF-Connecting-IP
 * - REMOTE_ADDR trusted proxy हो: X-Forwarded-For में दाएं से पहला untrusted IP
 */
function client_ip(): string
{
    static $ip = null;
    if ($ip === null) {
        $ip = resolve_client_ip(
            $_SERVER,
            (array) config('security.trusted_proxies', []),
            config('security.trust_cloudflare') ? (array) config('security.cloudflare_ips', []) : []
        );
    }
    return $ip;
}

/** client IP का हिसाब (अलग function ताकि टेस्ट हो सके) */
function resolve_client_ip(array $server, array $trusted, array $cfList): string
{
    $remote = (string) ($server['REMOTE_ADDR'] ?? '0.0.0.0');
    $cfHeader = trim((string) ($server['HTTP_CF_CONNECTING_IP'] ?? ''));
    $cfValid = $cfHeader !== '' && filter_var($cfHeader, FILTER_VALIDATE_IP) !== false;

    if ($cfList && $cfValid && ip_in_list($remote, $cfList)) {
        return $cfHeader;
    }
    if ($trusted && ip_in_list($remote, $trusted)) {
        $xff = (string) ($server['HTTP_X_FORWARDED_FOR'] ?? '');
        if ($xff !== '') {
            $hops = array_reverse(array_map('trim', explode(',', $xff)));
            foreach ($hops as $hop) {
                if (filter_var($hop, FILTER_VALIDATE_IP) === false) {
                    break;
                }
                if (ip_in_list($hop, $trusted)) {
                    continue;
                }
                if ($cfList && $cfValid && ip_in_list($hop, $cfList)) {
                    return $cfHeader;
                }
                return $hop;
            }
        }
        $real = trim((string) ($server['HTTP_X_REAL_IP'] ?? ''));
        if ($real !== '' && filter_var($real, FILTER_VALIDATE_IP) !== false) {
            return $real;
        }
    }
    return filter_var($remote, FILTER_VALIDATE_IP) !== false ? $remote : '0.0.0.0';
}

function send_security_headers(): void
{
    if (headers_sent()) {
        return;
    }
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; "
        . "connect-src 'self'; font-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'self'; object-src 'none'");
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header('Cache-Control: no-store, no-cache, must-revalidate, private');
    if (config('app.force_https') && is_https()) {
        header('Strict-Transport-Security: max-age=31536000');
    }
    if (function_exists('header_remove')) {
        header_remove('X-Powered-By');
    }
}

// ======================================================================
// Settings
// ======================================================================

function setting(string $name, string $default = ''): string
{
    static $cache = null;
    if ($cache === null || $name === '__reset__') {
        $cache = [];
        foreach (db()->query('SELECT name, value FROM settings') as $r) {
            $cache[$r['name']] = (string) $r['value'];
        }
        if ($name === '__reset__') {
            return '';
        }
    }
    return $cache[$name] ?? $default;
}

function vol_divisor_for(string $shipmentType): int
{
    $key = $shipmentType === 'B2B' ? 'vol_divisor_b2b' : 'vol_divisor_b2c';
    $v = (int) setting($key, '5000');
    return $v > 0 ? $v : 5000;
}

// ======================================================================
// Pagination
// ======================================================================

/** @return array{page:int, per:int, offset:int, pages:int, total:int} */
function paginate(int $total, int $page, int $per = 50): array
{
    $per = max(1, min(200, $per));
    $pages = max(1, (int) ceil($total / $per));
    $page = max(1, min($pages, $page));
    return ['page' => $page, 'per' => $per, 'offset' => ($page - 1) * $per, 'pages' => $pages, 'total' => $total];
}

/** पेज लिंक (मौजूदा GET फिल्टर बनाए रखते हुए) */
function pagination_html(array $p): string
{
    if ($p['pages'] <= 1) {
        return '';
    }
    $q = $_GET;
    $link = static function (int $n) use ($q): string {
        $q['page'] = $n;
        return '?' . http_build_query($q);
    };
    $h = '<nav class="pagination" aria-label="पेज">';
    if ($p['page'] > 1) {
        $h .= '<a href="' . e($link($p['page'] - 1)) . '">&laquo; पिछला</a>';
    }
    $start = max(1, $p['page'] - 2);
    $end = min($p['pages'], $p['page'] + 2);
    if ($start > 1) {
        $h .= '<a href="' . e($link(1)) . '">1</a>' . ($start > 2 ? '<span>…</span>' : '');
    }
    for ($i = $start; $i <= $end; $i++) {
        $h .= $i === $p['page'] ? '<span class="current">' . $i . '</span>' : '<a href="' . e($link($i)) . '">' . $i . '</a>';
    }
    if ($end < $p['pages']) {
        $h .= ($end < $p['pages'] - 1 ? '<span>…</span>' : '') . '<a href="' . e($link($p['pages'])) . '">' . $p['pages'] . '</a>';
    }
    if ($p['page'] < $p['pages']) {
        $h .= '<a href="' . e($link($p['page'] + 1)) . '">अगला &raquo;</a>';
    }
    return $h . '<span class="muted">कुल ' . num_in($p['total'], 0) . '</span></nav>';
}

// ======================================================================
// Labels
// ======================================================================

const PARCEL_STATUSES = ['Booked', 'In-Transit', 'Delivered', 'RTO'];
const SHIPMENT_TYPES = ['B2C', 'B2B'];
const PAYMENT_TYPES = ['Prepaid', 'COD'];
const WEIGHT_BASES = ['Actual', 'Volumetric'];
const PAYMENT_MODES = ['Bank Transfer', 'UPI', 'Cheque', 'Cash', 'Adjustment'];

function status_label(string $s): string
{
    return [
        'Booked' => 'बुक (Booked)',
        'In-Transit' => 'रास्ते में (In-Transit)',
        'Delivered' => 'डिलीवर (Delivered)',
        'RTO' => 'वापस (RTO)',
    ][$s] ?? $s;
}

function status_badge(string $s): string
{
    $cls = ['Booked' => 'b-booked', 'In-Transit' => 'b-transit', 'Delivered' => 'b-delivered', 'RTO' => 'b-rto'][$s] ?? '';
    return '<span class="badge ' . $cls . '">' . e($s) . '</span>';
}

function basis_label(string $b): string
{
    return $b === 'Volumetric' ? 'Volumetric Weight लगा' : 'Actual Weight लगा';
}

function direction_label(string $d): string
{
    return $d === 'received' ? 'कस्टमर से मिला' : 'कस्टमर को दिया';
}

function options_html(array $options, string $selected, bool $assoc = false): string
{
    $h = '';
    foreach ($options as $k => $v) {
        $val = $assoc ? (string) $k : (string) $v;
        $h .= '<option value="' . e($val) . '"' . ($val === $selected ? ' selected' : '') . '>' . e($v) . '</option>';
    }
    return $h;
}

/**
 * Temp फाइलों का फोल्डर। open_basedir वाले होस्ट पर /tmp की अनुमति न हो तो upload_tmp_dir, फिर ऐप का tmp/ फोल्डर।
 */
function app_temp_dir(): string
{
    static $dir = null;
    if ($dir !== null) {
        return $dir;
    }
    $candidates = [sys_get_temp_dir(), (string) ini_get('upload_tmp_dir'), APP_ROOT . '/tmp'];
    foreach ($candidates as $c) {
        if ($c !== '' && @is_dir($c) && @is_writable($c)) {
            return $dir = rtrim($c, '/\\');
        }
    }
    return $dir = APP_ROOT . '/tmp';
}
