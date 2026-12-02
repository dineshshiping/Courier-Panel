<?php
/**
 * Courier Panel - कॉन्फ़िगरेशन का नमूना
 *
 * इस्तेमाल:
 *   1. इस फाइल की कॉपी config.php नाम से बनाएं (config/config.php)।
 *   2. नीचे DB की जानकारी भरें।
 * config.php न हो तो यही फाइल Environment Variables
 * (DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS, APP_BASE_URL, APP_DEBUG) के साथ पढ़ी जाती है।
 * config.php .gitignore में है, इसलिए पासवर्ड Git में नहीं जाएगा।
 */

$env = static function (string $key, $default = null) {
    $v = getenv($key);
    if ($v === false && isset($_SERVER[$key]) && is_string($_SERVER[$key])) {
        $v = $_SERVER[$key];
    }
    return ($v === false || $v === '') ? $default : $v;
};

return [
    'db' => [
        'host'    => $env('DB_HOST', 'localhost'),
        'port'    => (int) $env('DB_PORT', '3306'),
        'name'    => $env('DB_NAME', 'courier_panel'),
        'user'    => $env('DB_USER', 'root'),
        'pass'    => $env('DB_PASS', ''),
        // Unix socket (खाली रखें तो host/port इस्तेमाल होगा)
        'socket'  => $env('DB_SOCKET', ''),
    ],

    'app' => [
        'name'         => 'कोरियर पैनल',
        // खाली = अपने-आप पता लगाएं (सब-फोल्डर में भी)। जैसे: https://example.com/panel
        'base_url'     => $env('APP_BASE_URL', ''),
        // true सिर्फ लोकल पर। Live साइट पर false रखें (एरर का विवरण नहीं दिखेगा)।
        'debug'        => filter_var($env('APP_DEBUG', 'false'), FILTER_VALIDATE_BOOLEAN),
        'timezone'     => 'Asia/Kolkata',
        // HTTPS उपलब्ध हो तो true करें: सभी HTTP request HTTPS पर redirect होंगी।
        'force_https'  => filter_var($env('APP_FORCE_HTTPS', 'false'), FILTER_VALIDATE_BOOLEAN),
        'session_name' => 'CPSESSID',
        // बिना गतिविधि के कितने सेकंड बाद लॉगआउट (2 घंटे)
        'idle_timeout' => 7200,
        // एरर लॉग फाइल (खाली = PHP का डिफ़ॉल्ट error_log)
        'log_file'     => '',
    ],

    'security' => [
        // Login rate limit: 15 मिनट में
        'login_window_minutes' => 15,
        'login_max_per_user'   => 5,
        'login_max_per_ip'     => 20,

        // Reverse proxy जिन पर भरोसा है (IP या CIDR)। इनसे आई request में X-Forwarded-For पढ़ा जाता है।
        // जैसे: ['127.0.0.1', '10.0.0.0/8']
        // Environment Variable APP_TRUSTED_PROXIES में कॉमा से अलग भी दे सकते हैं: "127.0.0.1,10.0.0.0/8"
        'trusted_proxies' => array_values(array_filter(array_map('trim', explode(',', (string) $env('APP_TRUSTED_PROXIES', ''))))),

        // Cloudflare के पीछे साइट हो तो true रखें: Cloudflare IP से आई request में CF-Connecting-IP लिया जाएगा।
        'trust_cloudflare' => true,
        // स्रोत: https://www.cloudflare.com/ips/ (समय-समय पर मिलान करें)
        'cloudflare_ips' => [
            '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
            '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
            '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
            '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
            '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
            '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
        ],
    ],

    'import' => [
        'max_file_mb'  => 10,     // अपलोड फाइल की अधिकतम साइज
        'max_rows'     => 5000,   // एक फाइल में अधिकतम रो
        'max_xml_mb'   => 30,     // XLSX के अंदर एक XML फाइल की अधिकतम (unzipped) साइज - zip bomb से बचाव
    ],

    'api' => [
        'max_records'  => 500,
        'max_body_mb'  => 2,
        'max_depth'    => 32,
    ],
];
