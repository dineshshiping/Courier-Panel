<?php
/**
 * API + सुरक्षा + हिसाब टेस्ट (PHP CLI + curl)
 *
 * चलाएं:  php tests/api_test.php http://localhost/courier-panel --allow-db-writes
 *
 * - यह स्क्रिप्ट अपने टेस्ट कस्टमर, API keys और पार्सल बनाती है और आखिर में (shutdown function में भी) सब हटा देती है।
 * - उसी सर्वर/कंप्यूटर पर चलाएं जहां config/config.php है (DB से सीधे setup और जांच होती है)।
 * - कोई भी टेस्ट फेल हो तो exit code 1.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('सिर्फ CLI से चलाएं।');
}
$args = array_slice($argv, 1);
$base = '';
$allow = false;
foreach ($args as $a) {
    if ($a === '--allow-db-writes') {
        $allow = true;
    } elseif ($base === '' && preg_match('#^https?://#i', $a)) {
        $base = rtrim($a, '/');
    }
}
if ($base === '' || !$allow) {
    fwrite(STDERR, "इस्तेमाल: php tests/api_test.php <base-url> --allow-db-writes\n"
        . "उदाहरण: php tests/api_test.php http://localhost/courier-panel --allow-db-writes\n"
        . "(--allow-db-writes जरूरी है क्योंकि टेस्ट DB में अस्थायी कस्टमर/पार्सल बनाता है और बाद में हटा देता है)\n");
    exit(2);
}
if (!function_exists('curl_init')) {
    fwrite(STDERR, "PHP curl extension चाहिए।\n");
    exit(2);
}

require dirname(__DIR__) . '/includes/bootstrap.php';
require APP_ROOT . '/includes/accounting.php';
require APP_ROOT . '/includes/parcel_service.php';
require APP_ROOT . '/includes/settlement_service.php';

$ENDPOINT = $base . '/api/sync_parcel.php';
$SFX = strtoupper(bin2hex(random_bytes(3)));
$PFX = 'TST' . $SFX;           // सभी टेस्ट AWB इसी से शुरू
$PASS = 0;
$FAIL = 0;
$FAILED = [];
$TEST = ['customers' => [], 'keys' => []];
$TODAY = date('Y-m-d');
$day = static fn(int $n): string => date('Y-m-d', strtotime(($n >= 0 ? '+' : '') . $n . ' days'));

// ======================================================================
// Helpers
// ======================================================================

function ok(bool $cond, string $label, string $detail = ''): bool
{
    global $PASS, $FAIL, $FAILED;
    if ($cond) {
        $PASS++;
        echo "  ✔ पास: {$label}\n";
    } else {
        $FAIL++;
        $FAILED[] = $label;
        echo "  ✘ फेल: {$label}" . ($detail !== '' ? "\n      विवरण: " . mb_substr($detail, 0, 800) : '') . "\n";
    }
    return $cond;
}

function section(string $t): void
{
    echo "\n=== {$t} ===\n";
}

function curl_opts(string $url, array $o): array
{
    $headers = $o['headers'] ?? [];
    if (array_key_exists('key', $o) && $o['key'] !== null) {
        $headers[] = ($o['key_header'] ?? 'X-API-KEY') . ': ' . $o['key'];
    }
    if (!array_key_exists('ctype', $o)) {
        $headers[] = 'Content-Type: application/json';
    } elseif ($o['ctype'] !== null) {
        $headers[] = 'Content-Type: ' . $o['ctype'];
    }
    $headers[] = 'Expect:';
    $method = $o['method'] ?? 'POST';
    $opts = [
        CURLOPT_URL => $url . (isset($o['query']) ? '?' . $o['query'] : ''),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 120,
        CURLOPT_CUSTOMREQUEST => $method,
    ];
    if ($method !== 'GET') {
        $body = $o['raw'] ?? (array_key_exists('body', $o) ? json_encode($o['body'], JSON_UNESCAPED_UNICODE) : '');
        $opts[CURLOPT_POSTFIELDS] = $body;
    }
    return $opts;
}

function parse_resp($ch, $raw): array
{
    $info = curl_getinfo($ch);
    $hs = (int) $info['header_size'];
    $head = substr((string) $raw, 0, $hs);
    $body = substr((string) $raw, $hs);
    return ['code' => (int) $info['http_code'], 'json' => json_decode($body, true), 'body' => $body, 'headers' => $head];
}

/** API request */
function api(array $o = []): array
{
    global $ENDPOINT;
    $ch = curl_init();
    curl_setopt_array($ch, curl_opts($ENDPOINT, $o));
    $raw = curl_exec($ch);
    $r = parse_resp($ch, $raw);
    curl_close($ch);
    return $r;
}

/** कई request एक साथ (curl_multi) */
function api_parallel(array $list): array
{
    global $ENDPOINT;
    $mh = curl_multi_init();
    $chs = [];
    foreach ($list as $i => $o) {
        $ch = curl_init();
        curl_setopt_array($ch, curl_opts($ENDPOINT, $o));
        curl_multi_add_handle($mh, $ch);
        $chs[$i] = $ch;
    }
    do {
        $st = curl_multi_exec($mh, $running);
        if ($running) {
            curl_multi_select($mh, 1.0);
        }
    } while ($running && $st === CURLM_OK);
    $out = [];
    foreach ($chs as $i => $ch) {
        $out[$i] = parse_resp($ch, curl_multi_getcontent($ch));
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
    }
    curl_multi_close($mh);
    return $out;
}

function brief(array $r): string
{
    return 'HTTP ' . $r['code'] . ' ' . mb_substr($r['body'], 0, 600);
}

function parcel_row(string $awb): ?array
{
    return q_one('SELECT * FROM parcels WHERE awb = ?', [$awb]);
}

function num_eq($a, $b, float $eps = 0.001): bool
{
    return abs((float) $a - (float) $b) < $eps;
}

/** वेब सेशन (कस्टमर लॉगिन) */
final class Web
{
    public string $jar;

    public function __construct(public string $base)
    {
        $this->jar = tempnam(sys_get_temp_dir(), 'cpt');
    }

    public function req(string $method, string $path, ?array $data = null): array
    {
        $ch = curl_init($this->base . '/' . ltrim($path, '/'));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIEJAR => $this->jar,
            CURLOPT_COOKIEFILE => $this->jar, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => ['Expect:']]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data ?? []));
        }
        $raw = curl_exec($ch);
        $r = parse_resp($ch, $raw);
        $r['url'] = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        curl_close($ch);
        return $r;
    }

    public function login(string $user, string $pass): array
    {
        $r = $this->req('GET', 'login.php');
        preg_match('/name="_csrf" value="([0-9a-f]+)"/', $r['body'], $m);
        return $this->req('POST', 'login.php', ['_csrf' => $m[1] ?? '', 'login' => $user, 'password' => $pass]);
    }

    public function __destruct()
    {
        @unlink($this->jar);
    }
}

// ======================================================================
// Cleanup (shutdown में भी)
// ======================================================================

function cleanup(): void
{
    global $TEST, $PFX;
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        $ids = array_values($TEST['customers']);
        $keys = array_values($TEST['keys']);
        $in = static fn(array $a) => $a ? implode(',', array_map('intval', $a)) : '0';
        q('DELETE FROM parcels WHERE awb LIKE ? OR customer_id IN (' . $in($ids) . ')', [$PFX . '%']);
        q('DELETE FROM settlements WHERE customer_id IN (' . $in($ids) . ')');
        q('DELETE FROM audit_log WHERE customer_id IN (' . $in($ids) . ') OR api_key_id IN (' . $in($keys) . ') OR entity_ref LIKE ?', [$PFX . '%']);
        q('DELETE FROM api_keys WHERE id IN (' . $in($keys) . ') OR customer_id IN (' . $in($ids) . ')');
        q('DELETE FROM login_attempts WHERE username LIKE ?', ['t_' . strtolower(substr($PFX, 3)) . '%']);
        q('DELETE FROM users WHERE id IN (' . $in($ids) . ") AND role = 'customer'");
        echo "\n(सफाई: टेस्ट कस्टमर, keys, पार्सल और उनकी audit entries हटा दी गईं)\n";
    } catch (Throwable $e) {
        fwrite(STDERR, 'सफाई में एरर: ' . $e->getMessage() . "\n");
    }
}
register_shutdown_function('cleanup');

// ======================================================================
// Setup
// ======================================================================

echo "Courier Panel API टेस्ट — {$ENDPOINT}\nटेस्ट prefix: {$PFX}\n";
$probe = @file_get_contents($base . '/login.php');
if ($probe === false) {
    fwrite(STDERR, "base-url पर पहुंच नहीं हुई: {$base}\n");
    exit(1);
}

$mkCustomer = static function (string $letter, int $active) use ($SFX): array {
    global $TEST;
    $code = 'T' . $letter . $SFX;
    $user = 't_' . strtolower($SFX) . '_' . strtolower($letter);
    q("INSERT INTO users (role, customer_code, name, company_name, username, email, phone, password_hash, must_change_password, is_active)
       VALUES ('customer', ?, ?, ?, ?, NULL, NULL, ?, 0, ?)",
        [$code, 'टेस्ट कस्टमर ' . $letter, 'Test Co ' . $letter, $user, password_hash('Test@12345', PASSWORD_DEFAULT), $active]);
    $id = (int) db()->lastInsertId();
    $TEST['customers'][$letter] = $id;
    return ['id' => $id, 'code' => $code, 'username' => $user];
};
$mkKey = static function (string $name, ?int $customerId, int $active): array {
    global $TEST;
    $key = 'cpk_' . bin2hex(random_bytes(24));
    q('INSERT INTO api_keys (name, key_prefix, key_hash, customer_id, is_active) VALUES (?,?,?,?,?)',
        [$name, substr($key, 0, 12), hash('sha256', $key), $customerId, $active]);
    $id = (int) db()->lastInsertId();
    $TEST['keys'][$name] = $id;
    return ['id' => $id, 'key' => $key];
};

$C1 = $mkCustomer('A', 1);
$C2 = $mkCustomer('B', 1);
$C3 = $mkCustomer('C', 0);
$KALL = $mkKey("test-all-{$SFX}", null, 1);
$KC1 = $mkKey("test-c1-{$SFX}", $C1['id'], 1);
$KOFF = $mkKey("test-off-{$SFX}", null, 0);
$KINACT = $mkKey("test-inactive-{$SFX}", $C3['id'], 1);
$DIV_B2C = vol_divisor_for('B2C');
$DIV_B2B = vol_divisor_for('B2B');
$n = 0;
$awb = static function () use ($PFX, &$n): string {
    $n++;
    return $PFX . str_pad((string) $n, 5, '0', STR_PAD_LEFT);
};
$valid = static function (string $a, array $extra = []) use ($C1): array {
    return array_merge(['awb' => $a, 'customer_code' => $C1['code'], 'courier' => 'delhivery', 'receiver_name' => 'Test Receiver',
        'receiver_mobile' => '9876543210', 'receiver_city' => 'Jaipur', 'receiver_pincode' => '302001', 'payment_type' => 'COD',
        'cod_amount' => 999, 'actual_weight' => 0.5, 'delivery_charge' => 60], $extra);
};

// ======================================================================
section('A. Method और API key');
// ======================================================================
$r = api(['method' => 'GET', 'key' => $KALL['key']]);
ok($r['code'] === 405 && stripos($r['headers'], "\nAllow: POST") !== false, 'GET पर 405 और Allow: POST header', brief($r));
$r = api(['method' => 'PUT', 'key' => $KALL['key'], 'body' => $valid($awb())]);
ok($r['code'] === 405, 'PUT पर 405', brief($r));
$r = api(['body' => $valid($awb())]);
ok($r['code'] === 401 && ($r['json']['status'] ?? '') === 'error', 'key नहीं तो 401', brief($r));
$r = api(['key' => 'cpk_' . bin2hex(random_bytes(24)), 'body' => $valid($awb())]);
ok($r['code'] === 401, 'गलत key पर 401', brief($r));
$r = api(['key' => 'cpk_' . strtoupper(substr($KALL['key'], 4)), 'body' => $valid($awb())]);
ok($r['code'] === 401, 'uppercase key पर 401', brief($r));
$r = api(['key' => 'garbage', 'body' => $valid($awb())]);
ok($r['code'] === 401, 'गलत format की key पर 401', brief($r));
$r = api(['key' => $KOFF['key'], 'body' => $valid($awb())]);
ok($r['code'] === 403, 'disabled key पर 403', brief($r));
$r = api(['key' => $KINACT['key'], 'body' => $valid($awb(), ['customer_code' => $C3['code']])]);
ok($r['code'] === 403, 'Inactive कस्टमर वाली सीमित key पर 403', brief($r));
$r = api(['query' => 'api_key=' . $KALL['key'], 'body' => $valid($awb())]);
ok($r['code'] === 401 && strpos($r['body'], 'URL') !== false, 'URL में key (header नहीं) पर 401', brief($r));
$r = api(['query' => 'key=' . $KALL['key'], 'key' => $KALL['key'], 'body' => $valid($awb())]);
ok($r['code'] === 401, 'header के साथ भी URL में key हो तो 401', brief($r));
$a = $awb();
$r = api(['key' => $KALL['key'], 'key_header' => 'x-api-key', 'body' => $valid($a)]);
ok($r['code'] === 200 && ($r['json']['inserted'] ?? 0) === 1, 'header नाम छोटे अक्षरों में (x-api-key) चलता है', brief($r));
$r = api(['key' => ' ' . $KALL['key'] . ' ', 'body' => $valid($a)]);
ok($r['code'] === 200, 'key के आगे-पीछे space trim होते हैं', brief($r));

// ======================================================================
section('B. Content-Type, JSON और साइज');
// ======================================================================
$r = api(['key' => $KALL['key'], 'ctype' => 'text/plain', 'body' => $valid($awb())]);
ok($r['code'] === 415, 'Content-Type text/plain पर 415', brief($r));
$r = api(['key' => $KALL['key'], 'ctype' => 'application/x-www-form-urlencoded', 'raw' => 'awb=1']);
ok($r['code'] === 415, 'form-urlencoded पर 415', brief($r));
$r = api(['key' => $KALL['key'], 'ctype' => 'application/json; charset=utf-8', 'body' => $valid($awb())]);
ok($r['code'] === 200, 'application/json; charset=utf-8 चलता है', brief($r));
foreach (['टूटा JSON' => '{"awb": "X1",', 'खाली body' => '', 'scalar number' => '123', 'scalar string' => '"abc"', 'null' => 'null',
             'true' => 'true', 'खाली list []' => '[]', 'खाली object {}' => '{}', '"parcels" string' => '{"parcels":"x"}', '"parcels" खाली' => '{"parcels":[]}'] as $label => $raw) {
    $r = api(['key' => $KALL['key'], 'raw' => $raw]);
    ok($r['code'] === 400 && is_array($r['json']) && ($r['json']['status'] ?? '') === 'error', "{$label} पर 400 (JSON जवाब)", brief($r));
}
$deep = str_repeat('{"a":', 40) . '1' . str_repeat('}', 40);
$r = api(['key' => $KALL['key'], 'raw' => $deep]);
ok($r['code'] === 400 && strpos($r['body'], 'गहरा') !== false, '40 लेवल गहरे JSON पर 400', brief($r));
$big = '{"parcels":[{"awb":"' . $PFX . 'BIG","remarks":"' . str_repeat('x', 2 * 1048576 + 100) . '"}]}';
$r = api(['key' => $KALL['key'], 'raw' => $big]);
ok($r['code'] === 413, '2 MB से बड़ी body पर 413', brief($r));
$recs = [];
for ($i = 0; $i < 501; $i++) {
    $recs[] = ['awb' => $PFX . 'X' . $i];
}
$r = api(['key' => $KALL['key'], 'body' => $recs]);
ok($r['code'] === 413, '501 records पर 413', brief($r));
$a = $awb();
$r = api(['key' => $KALL['key'], 'raw' => "\xEF\xBB\xBF" . json_encode($valid($a))]);
ok($r['code'] === 200 && ($r['json']['inserted'] ?? 0) === 1, 'UTF-8 BOM वाली body चलती है', brief($r));
$r = api(['key' => $KALL['key'], 'raw' => '[' . json_encode($valid($awb())) . ', 5, "x", null, [1,2]]']);
$res = $r['json']['results'] ?? [];
ok($r['code'] === 207 && ($r['json']['inserted'] ?? 0) === 1 && ($r['json']['failed'] ?? 0) === 4
    && ($res[1]['status'] ?? '') === 'error' && ($res[1]['index'] ?? -1) === 1 && ($res[4]['index'] ?? -1) === 4,
    'list में non-object records पर 207 और उनकी अलग error', brief($r));
$r = api(['key' => $KALL['key'], 'query' => 'mode=delete', 'body' => $valid($awb())]);
ok($r['code'] === 400, 'गलत ?mode= पर 400', brief($r));
ok(strpos($r['body'], 'SQLSTATE') === false, 'एरर में SQL नहीं दिखता');

// ======================================================================
section('C. नया पार्सल, unchanged, वेट, alias, हिंदी');
// ======================================================================
$a1 = $awb();
$r = api(['key' => $KALL['key'], 'body' => $valid($a1, ['order_id' => 'ORD-1', 'booking_date' => $day(-3)])]);
$row = parcel_row($a1);
ok($r['code'] === 200 && ($r['json']['inserted'] ?? 0) === 1 && ($r['json']['results'][0]['id'] ?? 0) === (int) ($row['id'] ?? -1),
    'नया पार्सल बना (200, inserted=1, सही id)', brief($r));
ok($row && $row['courier'] === 'Delhivery' && $row['source'] === 'api' && (int) $row['customer_id'] === $C1['id'] && $row['booking_date'] === $day(-3),
    'DB में सही वैल्यू (courier normalize, source=api, कस्टमर, तारीख)', json_encode($row, JSON_UNESCAPED_UNICODE));
$r = api(['key' => $KALL['key'], 'body' => $valid($a1, ['order_id' => 'ORD-1', 'booking_date' => $day(-3)])]);
ok($r['code'] === 200 && ($r['json']['unchanged'] ?? 0) === 1 && ($r['json']['affected'] ?? -1) === 0, 'वही data दोबारा भेजने पर unchanged', brief($r));
$auditCount = (int) q_val("SELECT COUNT(*) FROM audit_log WHERE entity='parcel' AND entity_id = ?", [$row['id']]);
ok($auditCount === 1, 'unchanged पर कोई नई audit entry नहीं (सिर्फ create वाली 1)', "count={$auditCount}");
$r = api(['key' => $KALL['key'], 'body' => $valid($a1, ['action' => 'create'])]);
ok($r['code'] === 422 && strpos($r['body'], 'पहले से') !== false, 'action=create पर मौजूदा AWB: 422', brief($r));
$r = api(['key' => $KALL['key'], 'query' => 'mode=create', 'body' => $valid($a1)]);
ok($r['code'] === 422, '?mode=create पर मौजूदा AWB: 422', brief($r));
$a = $awb();
$r = api(['key' => $KALL['key'], 'query' => 'mode=create', 'body' => $valid($a)]);
ok($r['code'] === 200 && ($r['json']['inserted'] ?? 0) === 1, '?mode=create पर नया AWB बनता है', brief($r));

$a = $awb();
api(['key' => $KALL['key'], 'body' => $valid($a, ['shipment_type' => 'b2b', 'actual_weight' => 2, 'length_cm' => 50, 'width_cm' => 40, 'height_cm' => 30])]);
$row = parcel_row($a);
$expVol = round(50 * 40 * 30 / $DIV_B2B, 3);
ok($row && (int) $row['vol_divisor'] === $DIV_B2B && num_eq($row['volumetric_weight'], $expVol) && $row['shipment_type'] === 'B2B',
    "B2B में सेटिंग वाला B2B डिवाइजर ({$DIV_B2B}) लगा, volumetric = {$expVol}", json_encode($row));
$a = $awb();
api(['key' => $KALL['key'], 'body' => $valid($a, ['vol_divisor' => 4000, 'actual_weight' => 1, 'length_cm' => 40, 'width_cm' => 30, 'height_cm' => 20])]);
$row = parcel_row($a);
ok($row && (int) $row['vol_divisor'] === 4000 && num_eq($row['volumetric_weight'], 6.0) && num_eq($row['charged_weight'], 6.0) && $row['weight_basis'] === 'Volumetric',
    'custom डिवाइजर 4000: 40×30×20/4000 = 6 kg, Volumetric Weight लगा', json_encode($row));
$a = $awb();
api(['key' => $KALL['key'], 'body' => $valid($a, ['actual_weight' => '7.5kg', 'length_cm' => 20, 'width_cm' => 20, 'height_cm' => 20])]);
$row = parcel_row($a);
ok($row && $row['weight_basis'] === 'Actual' && num_eq($row['charged_weight'], 7.5), 'Actual ज्यादा: Actual Weight लगा (7.5 kg)', json_encode($row));
$a = $awb();
api(['key' => $KALL['key'], 'body' => $valid($a, ['actual_weight' => 1.6, 'length_cm' => 20, 'width_cm' => 20, 'height_cm' => 20, 'vol_divisor' => 5000])]);
$row = parcel_row($a);
ok($row && $row['weight_basis'] === 'Actual' && num_eq($row['volumetric_weight'], 1.6), 'बराबर (1.6 = 1.6) हो तो Actual', json_encode($row));

$a = $awb();
$r = api(['key' => $KALL['key'], 'body' => [
    'Tracking Number' => $a, 'Client Code' => strtolower($C1['code']), 'Courier Name' => 'shadowfax', 'Consignee Name' => 'Ramesh',
    'Phone' => '+91 98765-43210', 'Pin Code' => '302 001', 'City' => 'Jaipur', 'Payment Mode' => 'cash on delivery',
    'COD Amount' => '₹1,299.50', 'Freight' => 'Rs. 65', 'COD Fee' => '30', 'Weight (g)' => '750g', 'Booking Date' => date('d/m/Y', strtotime('-1 day')),
    'unknown_col' => 'x',
]]);
$row = parcel_row($a);
ok($r['code'] === 200 && $row && $row['courier'] === 'Shadowfax' && $row['payment_type'] === 'COD' && num_eq($row['cod_amount'], 1299.5)
    && num_eq($row['delivery_charge'], 65) && num_eq($row['other_charge'], 30) && num_eq($row['actual_weight'], 0.75)
    && $row['receiver_mobile'] === '9876543210' && $row['receiver_pincode'] === '302001' && $row['booking_date'] === $day(-1),
    'alias keys + ₹/Rs/g/+91/DD/MM/YYYY फॉर्मेट सही समझे गए', brief($r) . ' ROW ' . json_encode($row, JSON_UNESCAPED_UNICODE));
ok(in_array('unknown_col', $r['json']['results'][0]['ignored_fields'] ?? [], true), 'न पहचानी गई key ignored_fields में बताई गई', brief($r));
$a = $awb();
$r = api(['key' => $KALL['key'], 'body' => $valid($a, ['receiver_name' => 'राम कुमार 😀', 'remarks' => 'नाजुक सामान 📦 — ध्यान से', 'receiver_city' => 'वाराणसी'])]);
$row = parcel_row($a);
ok($row && $row['receiver_name'] === 'राम कुमार 😀' && $row['remarks'] === 'नाजुक सामान 📦 — ध्यान से' && $row['receiver_city'] === 'वाराणसी',
    'हिंदी और emoji सही सेव (utf8mb4)', json_encode($row, JSON_UNESCAPED_UNICODE));
$statusCases = ['out for delivery' => 'In-Transit', 'RTO Delivered' => 'RTO', 'dlvd' => 'Delivered', 'picked up' => 'In-Transit',
    'manifested' => 'Booked', 'Returned to Origin' => 'RTO', 'DELIVERED' => 'Delivered', 'in-transit' => 'In-Transit', 'डिलीवर' => 'Delivered'];
$allOk = true;
$det = '';
foreach ($statusCases as $in => $exp) {
    $a = $awb();
    $r = api(['key' => $KALL['key'], 'body' => $valid($a, ['status' => $in, 'booking_date' => $day(-5)])]);
    $row = parcel_row($a);
    if (!$row || $row['status'] !== $exp) {
        $allOk = false;
        $det .= "{$in} => " . ($row['status'] ?? 'NONE') . ' ' . brief($r) . '; ';
    }
}
ok($allOk, 'स्टेटस के अलग नाम (out for delivery, RTO Delivered, dlvd, picked up, manifested, Returned to Origin, डिलीवर...)', $det);

// ======================================================================
section('D. गलत फील्ड पर साफ मैसेज');
// ======================================================================
$r = api(['key' => $KALL['key'], 'body' => [
    'awb' => $awb(), 'customer_code' => $C1['code'], 'courier' => 'Delhivery', 'receiver_mobile' => '12345', 'receiver_pincode' => '0123',
    'cod_amount' => 'abc', 'status' => 'xyz', 'payment_type' => 'credit', 'shipment_type' => 'B2X', 'booking_date' => '31-02-2026',
    'actual_weight' => '-5', 'vol_divisor' => '50', 'delivery_charge' => '-10', 'length_cm' => 'ten',
]]);
$errs = $r['json']['results'][0]['errors'] ?? [];
$joined = implode(' | ', $errs);
ok($r['code'] === 422 && count($errs) >= 11, 'सारी गलतियां एक साथ (' . count($errs) . ' errors)', brief($r));
foreach (['मोबाइल', 'पिनकोड', 'cod_amount', 'status', 'payment_type', 'shipment_type', 'booking_date', 'actual_weight', 'vol_divisor', 'delivery_charge', 'length_cm'] as $w) {
    if (strpos($joined, $w) === false) {
        ok(false, "error में '{$w}' का जिक्र", $joined);
    }
}
ok(strpos($joined, 'मोबाइल') !== false && strpos($joined, 'पिनकोड') !== false, 'हर गलत फील्ड का नाम मैसेज में', $joined);
foreach (['AWB में space' => 'AB 123', 'AWB में <script>' => '<script>alert(1)</script>', 'AWB 65 अक्षर' => str_repeat('A', 65),
             'AWB scientific' => '1.23E+11', 'AWB खाली' => '   '] as $label => $bad) {
    $r = api(['key' => $KALL['key'], 'body' => $valid('X', ['awb' => $bad])]);
    ok($r['code'] === 422 && strpos($r['body'], 'AWB') !== false, "{$label}: 422 और साफ मैसेज", brief($r));
}
$r = api(['key' => $KALL['key'], 'body' => $valid($awb(), ['cod_amount' => null])]);
ok($r['code'] === 422 && strpos($r['body'], 'cod_amount') !== false, 'COD बिना रकम: 422', brief($r));
$r = api(['key' => $KALL['key'], 'body' => $valid($awb(), ['payment_type' => 'Prepaid', 'cod_amount' => 500])]);
ok($r['code'] === 422 && strpos($r['body'], 'Prepaid') !== false, 'Prepaid में cod_amount: 422', brief($r));
$x = $valid($awb());
unset($x['customer_code']);
$r = api(['key' => $KALL['key'], 'body' => $x]);
ok($r['code'] === 422 && strpos($r['body'], 'customer_code') !== false, '"सभी कस्टमर" key से नए पार्सल में customer_code जरूरी', brief($r));
$r = api(['key' => $KALL['key'], 'body' => $valid($awb(), ['customer_code' => 'NOPE999'])]);
ok($r['code'] === 422 && strpos($r['body'], 'NOPE999') !== false, 'अनजान customer_code: 422', brief($r));
$r = api(['key' => $KALL['key'], 'body' => $valid($awb(), ['customer_code' => $C3['code']])]);
ok($r['code'] === 422 && strpos($r['body'], 'Inactive') !== false, 'Inactive कस्टमर का नया पार्सल API से नहीं बनता', brief($r));
$r = api(['key' => $KALL['key'], 'body' => $valid($awb(), ['booking_date' => $day(2)])]);
ok($r['code'] === 422, 'भविष्य की booking_date: 422', brief($r));
$r = api(['key' => $KALL['key'], 'body' => $valid($awb(), ['courier' => ['x' => 1], 'receiver_name' => true, 'cod_amount' => ['a']])]);
ok($r['code'] === 422 && strpos($r['body'], 'courier') !== false && strpos($r['body'], 'cod_amount') !== false,
    'object/array/true को वैल्यू "नहीं दी" माना गया (courier/cod_amount जरूरी)', brief($r));
$r = api(['key' => $KALL['key'], 'body' => $valid($awb(), ['action' => 'destroy'])]);
ok($r['code'] === 422 && strpos($r['body'], 'action') !== false, 'गलत action: 422', brief($r));

// ======================================================================
section('E. अपडेट');
// ======================================================================
$u = $awb();
api(['key' => $KALL['key'], 'body' => $valid($u, ['booking_date' => $day(-5), 'actual_weight' => 0.5, 'length_cm' => 30, 'width_cm' => 30, 'height_cm' => 30,
    'cod_amount' => 1500, 'remarks' => 'पहला'])]);
$orig = parcel_row($u);
ok($orig && $orig['weight_basis'] === 'Volumetric', 'अपडेट टेस्ट पार्सल बना (Volumetric)', json_encode($orig));
$r = api(['key' => $KALL['key'], 'body' => ['awb' => $u, 'status' => 'Delivered', 'status_date' => $day(-2)]]);
$row = parcel_row($u);
ok($r['code'] === 200 && ($r['json']['updated'] ?? 0) === 1 && $row['status'] === 'Delivered' && $row['delivered_at'] === $day(-2) && $row['rto_at'] === null,
    'status + status_date से Delivered और delivered_at सही', brief($r));
$aud = q_one("SELECT * FROM audit_log WHERE entity='parcel' AND entity_id=? AND action='update' ORDER BY id DESC LIMIT 1", [$row['id']]);
$ch = json_decode((string) ($aud['changes'] ?? ''), true) ?: [];
ok($aud && $aud['source'] === 'api' && $aud['actor_type'] === 'api' && (int) $aud['api_key_id'] === $KALL['id']
    && ($ch['status'] ?? null) === ['Booked', 'Delivered'] && ($ch['delivered_at'] ?? null) === [null, $day(-2)] && !isset($ch['remarks']),
    'audit में सिर्फ बदली फील्ड: status [Booked, Delivered], delivered_at [null, तारीख], key का नाम/स्रोत api', json_encode($aud, JSON_UNESCAPED_UNICODE));
$r = api(['key' => $KALL['key'], 'body' => ['awb' => $u, 'status' => 'Delivered']]);
ok($r['code'] === 200 && ($r['json']['unchanged'] ?? 0) === 1 && parcel_row($u)['delivered_at'] === $day(-2),
    'वही स्टेटस बिना तारीख दोबारा: पुरानी delivered_at वैसी ही (unchanged)', brief($r));
$r = api(['key' => $KALL['key'], 'body' => ['awb' => $u, 'status_date' => $day(-7)]]);
ok($r['code'] === 422 && strpos($r['body'], 'बुकिंग') !== false && parcel_row($u)['delivered_at'] === $day(-2), 'बुकिंग से पहले की तारीख पर 422 (डेटा नहीं बदला)', brief($r));
$r = api(['key' => $KALL['key'], 'body' => ['awb' => $u, 'status_date' => $day(1)]]);
ok($r['code'] === 422 && strpos($r['body'], 'आने वाले') !== false, 'भविष्य की status_date पर 422', brief($r));
$r = api(['key' => $KALL['key'], 'body' => ['awb' => $u, 'status' => 'delivered', 'status_date' => date('d-m-Y', strtotime('-1 day'))]]);
ok($r['code'] === 200 && parcel_row($u)['delivered_at'] === $day(-1), 'DD-MM-YYYY वाली status_date से तारीख बदली', brief($r));
$r = api(['key' => $KALL['key'], 'body' => ['awb' => $u, 'receiver_name' => '', 'cod_amount' => null, 'remarks' => '  ', 'courier' => [], 'receiver_mobile' => false]]);
$row = parcel_row($u);
ok($r['code'] === 200 && ($r['json']['unchanged'] ?? 0) === 1 && $row['receiver_name'] === 'Test Receiver' && num_eq($row['cod_amount'], 1500)
    && $row['remarks'] === 'पहला' && $row['receiver_mobile'] === '9876543210', 'खाली/null/[]/false फील्ड से पुराना डेटा नहीं मिटा', brief($r));
$r = api(['key' => $KALL['key'], 'body' => ['awb' => $u, 'customer_code' => $C2['code'], 'remarks' => 'दूसरा']]);
$row = parcel_row($u);
ok($r['code'] === 422 && (int) $row['customer_id'] === $C1['id'] && $row['remarks'] === 'पहला', 'अपडेट में कस्टमर नहीं बदलता (422, कुछ भी सेव नहीं)', brief($r));
$r = api(['key' => $KALL['key'], 'body' => ['awb' => $u, 'actual_weight' => '25 kg']]);
$row = parcel_row($u);
ok($r['code'] === 200 && $row['weight_basis'] === 'Actual' && num_eq($row['charged_weight'], 25), 'वेट बदलने पर basis Volumetric से Actual हुआ', json_encode($row));
$r = api(['key' => $KALL['key'], 'body' => ['awb' => $u, 'payment_type' => 'Prepaid']]);
$row = parcel_row($u);
ok($r['code'] === 200 && $row['payment_type'] === 'Prepaid' && num_eq($row['cod_amount'], 0), 'COD -> Prepaid पर cod_amount 0 हुआ', json_encode($row));
$r = api(['key' => $KALL['key'], 'body' => ['awb' => $u, 'status' => 'In-Transit']]);
$row = parcel_row($u);
ok($r['code'] === 200 && $row['delivered_at'] === null && $row['rto_at'] === null, 'स्टेटस Delivered से हटा तो delivered_at NULL', json_encode($row));
$r = api(['key' => $KALL['key'], 'body' => ['awb' => $u, 'status' => 'RTO']]);
$row = parcel_row($u);
ok($r['code'] === 200 && $row['rto_at'] === $TODAY, 'RTO बिना तारीख (स्टेटस अभी बदला): rto_at = आज', json_encode($row));
$r = api(['key' => $KALL['key'], 'body' => ['awb' => $u, 'rto_date' => $day(-1)]]);
ok($r['code'] === 200 && parcel_row($u)['rto_at'] === $day(-1), 'rto_date से RTO तारीख बदली', brief($r));
$r = api(['key' => $KALL['key'], 'body' => ['awb' => $PFX . 'NOTEXIST', 'status' => 'Delivered', 'action' => 'update']]);
ok($r['code'] === 422 && strpos($r['body'], 'नहीं मिला') !== false, 'action=update पर अनजान AWB: 422', brief($r));
$r = api(['key' => $KALL['key'], 'body' => ['awb' => $PFX . 'NOTEXIST2', 'status' => 'Delivered']]);
ok($r['code'] === 422 && strpos($r['body'], 'customer_code') !== false, 'upsert में अनजान AWB सिर्फ स्टेटस के साथ: नया नहीं बनता (customer_code/courier जरूरी)', brief($r));
$aud = q_one("SELECT changes FROM audit_log WHERE entity='parcel' AND entity_id=? AND action='update' AND changes LIKE '%payment_type%' ORDER BY id DESC LIMIT 1", [$row['id']]);
$ch = json_decode((string) ($aud['changes'] ?? ''), true) ?: [];
ok(($ch['payment_type'] ?? null) === ['COD', 'Prepaid'] && ($ch['cod_amount'][0] ?? null) == 1500 && ($ch['cod_amount'][1] ?? null) == 0,
    'audit में पुराना/नया मान: payment_type [COD, Prepaid], cod_amount [1500, 0]', json_encode($ch));

// ======================================================================
section('F. बल्क');
// ======================================================================
$b1 = [$awb(), $awb(), $awb()];
$r = api(['key' => $KALL['key'], 'body' => ['parcels' => array_map($valid, $b1)]]);
ok($r['code'] === 200 && ($r['json']['inserted'] ?? 0) === 3 && ($r['json']['total'] ?? 0) === 3, '{"parcels": [...]} फॉर्मेट: 3 inserted', brief($r));
$r = api(['key' => $KALL['key'], 'body' => array_map(static fn($a) => ['awb' => $a, 'status' => 'In-Transit'], $b1)]);
ok($r['code'] === 200 && ($r['json']['updated'] ?? 0) === 3, 'सीधा array फॉर्मेट: 3 updated', brief($r));
$r = api(['key' => $KALL['key'], 'body' => ['awb' => $b1[0], 'status' => 'In-Transit']]);
ok($r['code'] === 200 && ($r['json']['unchanged'] ?? 0) === 1 && count($r['json']['results'] ?? []) === 1, 'एक object फॉर्मेट', brief($r));
$newA = $awb();
$r = api(['key' => $KALL['key'], 'raw' => json_encode(['parcels' => [
    $valid($newA),                                   // 0 inserted
    ['awb' => 'bad awb'],                            // 1 failed
    ['awb' => $b1[1], 'status' => 'Delivered'],      // 2 updated
    'नहीं',                                          // 3 failed
    ['awb' => $b1[2], 'status' => 'In-Transit'],     // 4 unchanged
]], JSON_UNESCAPED_UNICODE)]);
$j = $r['json'];
$res = $j['results'] ?? [];
ok($r['code'] === 207 && $j['partial'] === true && $j['inserted'] === 1 && $j['updated'] === 1 && $j['unchanged'] === 1 && $j['failed'] === 2
    && $j['affected'] === 2 && $j['total'] === 5 && $res[0]['action'] === 'inserted' && $res[1]['status'] === 'error' && $res[1]['index'] === 1
    && $res[2]['action'] === 'updated' && $res[3]['index'] === 3 && $res[4]['action'] === 'unchanged',
    'mixed batch: 207, सही गिनती और index', brief($r));
$dupA = $awb();
$r = api(['key' => $KALL['key'], 'body' => [$valid($dupA), $valid($dupA, ['status' => 'In-Transit'])]]);
ok($r['code'] === 200 && $r['json']['inserted'] === 1 && $r['json']['updated'] === 1 && (int) q_val('SELECT COUNT(*) FROM parcels WHERE awb = ?', [$dupA]) === 1,
    'एक batch में वही AWB दो बार: 1 inserted + 1 updated, DB में 1 row', brief($r));
$bulk = [];
for ($i = 0; $i < 500; $i++) {
    $bulk[] = $valid($PFX . 'B' . str_pad((string) $i, 4, '0', STR_PAD_LEFT), ['cod_amount' => 100 + $i]);
}
$t0 = microtime(true);
$r = api(['key' => $KALL['key'], 'body' => ['parcels' => $bulk]]);
$secs = round(microtime(true) - $t0, 1);
ok($r['code'] === 200 && ($r['json']['inserted'] ?? 0) === 500, "500 records एक request में ({$secs} सेकंड)", brief($r));

// ======================================================================
section('G. एक कस्टमर तक सीमित key');
// ======================================================================
$g1 = $awb();
$x = $valid($g1);
unset($x['customer_code']);
$r = api(['key' => $KC1['key'], 'body' => $x]);
ok($r['code'] === 200 && (int) (parcel_row($g1)['customer_id'] ?? 0) === $C1['id'], 'सीमित key: customer_code बिना नया पार्सल उसी कस्टमर में', brief($r));
$r = api(['key' => $KC1['key'], 'body' => $valid($awb(), ['customer_code' => $C2['code']])]);
ok($r['code'] === 422, 'सीमित key: दूसरे कस्टमर का customer_code नहीं चलता', brief($r));
$r = api(['key' => $KC1['key'], 'body' => $valid($awb(), ['customer_code' => (string) $C2['id']])]);
ok($r['code'] === 422, 'सीमित key: customer_code में दूसरे कस्टमर का अंदरूनी id नहीं चलता', brief($r));
$r = api(['key' => $KC1['key'], 'body' => $valid($awb(), ['customer_code' => (string) $C1['id']])]);
ok($r['code'] === 422, 'सीमित key: अपने कस्टमर का अंदरूनी id भी customer_code नहीं माना जाता', brief($r));
$r = api(['key' => $KALL['key'], 'body' => $valid($awb(), ['customer_code' => (string) $C2['id']])]);
ok($r['code'] === 422 && strpos($r['body'], 'नहीं मिला') !== false, '"सभी कस्टमर" key: अंदरूनी id को customer_code नहीं माना जाता', brief($r));
$r = api(['key' => $KALL['key'], 'body' => $valid($awb(), ['customer_id' => $C2['id'], 'customer_code' => null])]);
ok($r['code'] === 422, 'customer_id (अंदरूनी id) key भी code की तरह ही जांची जाती है', brief($r));
$g2 = $awb();
api(['key' => $KALL['key'], 'body' => $valid($g2, ['customer_code' => $C2['code']])]);
$r = api(['key' => $KC1['key'], 'body' => ['awb' => $g2, 'status' => 'Delivered']]);
ok($r['code'] === 422 && parcel_row($g2)['status'] === 'Booked', 'सीमित key दूसरे कस्टमर का पार्सल नहीं बदल सकती', brief($r));
$r = api(['key' => $KC1['key'], 'body' => ['awb' => $g1, 'status' => 'In-Transit']]);
ok($r['code'] === 200 && parcel_row($g1)['status'] === 'In-Transit', 'सीमित key अपने कस्टमर का पार्सल बदल सकती है', brief($r));

// ======================================================================
section('H. SQL injection, XSS और कस्टमर का डेटा अलग');
// ======================================================================
$r = api(['key' => $KALL['key'], 'body' => $valid("X' OR '1'='1")]);
ok($r['code'] === 422 && strpos($r['body'], 'SQL') === false, "AWB में SQL injection: 422 (500 नहीं)", brief($r));
$h1 = $awb();
$inj = "Robert'); DROP TABLE parcels;--";
$r = api(['key' => $KALL['key'], 'body' => $valid($h1, ['receiver_name' => $inj, 'remarks' => '" OR 1=1 --'])]);
ok($r['code'] === 200 && parcel_row($h1)['receiver_name'] === $inj && (int) q_val('SELECT COUNT(*) FROM parcels') > 0, 'नाम में SQL टेक्स्ट जैसा का तैसा सेव, टेबल सुरक्षित', brief($r));
$xss = '<img src=x onerror=alert(1)>';
$h2 = $awb();
api(['key' => $KALL['key'], 'body' => $valid($h2, ['receiver_name' => $xss, 'remarks' => '<script>alert("x")</script>', 'booking_date' => $TODAY])]);
$c2awb = $awb();
api(['key' => $KALL['key'], 'body' => $valid($c2awb, ['customer_code' => $C2['code'], 'receiver_name' => 'C2 Secret Person', 'receiver_mobile' => '9123456789'])]);

$web = new Web($base);
$lr = $web->login($C1['username'], 'Test@12345');
ok(strpos($lr['url'], 'customer/index.php') !== false, 'टेस्ट कस्टमर लॉगिन हुआ', $lr['url']);
$dash = $web->req('GET', 'customer/index.php');
ok(strpos($dash['body'], $xss) === false && strpos($dash['body'], '&lt;img src=x onerror=alert(1)&gt;') !== false, 'XSS: डैशबोर्ड HTML में नाम escape होकर दिखा', mb_substr($dash['body'], 0, 300));
$csp = (bool) preg_match("/Content-Security-Policy: .*script-src 'self'/i", $dash['headers']);
ok($csp && stripos($dash['headers'], 'X-Frame-Options: DENY') !== false && stripos($dash['headers'], 'nosniff') !== false, 'Security headers (CSP, X-Frame-Options, nosniff)', $dash['headers']);
$j = json_decode($web->req('GET', 'ajax/parcels.php?per_page=200&customer_id=' . $C2['id'])['body'], true);
$awbs = array_column($j['rows'] ?? [], 'awb');
ok(is_array($j) && $awbs && !in_array($c2awb, $awbs, true) && (int) $j['totals']['count'] === (int) q_val('SELECT COUNT(*) FROM parcels WHERE customer_id = ?', [$C1['id']]),
    'JSON: customer_id=दूसरे कस्टमर देने पर भी सिर्फ अपने पार्सल', json_encode($j['totals'] ?? null));
$j = json_decode($web->req('GET', 'ajax/parcels.php?q=' . urlencode($c2awb))['body'], true);
ok(($j['totals']['count'] ?? -1) === 0, 'सर्च: दूसरे कस्टमर का AWB नहीं मिलता', json_encode($j['totals'] ?? null));
$j = json_decode($web->req('GET', 'ajax/parcels.php?q=' . urlencode('C2 Secret'))['body'], true);
ok(($j['totals']['count'] ?? -1) === 0, 'सर्च: दूसरे कस्टमर का प्राप्तकर्ता नहीं मिलता');
$j = json_decode($web->req('GET', 'ajax/parcels.php?q=' . urlencode($C1['code']))['body'], true);
ok(($j['totals']['count'] ?? -1) === 0, 'कस्टमर अपने customer code से सर्च नहीं कर सकता (सिर्फ एडमिन)');
$j = json_decode($web->req('GET', 'ajax/parcels.php?q=' . urlencode("' OR 1=1 -- "))['body'], true);
ok(is_array($j) && ($j['status'] ?? '') === 'ok' && ($j['totals']['count'] ?? -1) === 0, "सर्च में SQL injection (' OR 1=1 --): 0 नतीजे, कोई एरर नहीं", json_encode($j));
$j = json_decode($web->req('GET', 'ajax/parcels.php?q=' . urlencode('+91 98765-43210'))['body'], true);
ok(($j['totals']['count'] ?? 0) > 0, 'मोबाइल सर्च "+91 98765-43210" फॉर्मेट में भी मिलता है', json_encode($j['totals'] ?? null));
$j = json_decode($web->req('GET', 'ajax/parcels.php?q=' . urlencode($xss))['body'], true);
ok(($j['rows'][0]['receiver_name'] ?? '') === $xss, 'JSON में डेटा कच्चा (JS textContent से दिखाता है, HTML नहीं बनाता)');
api(['key' => $KALL['key'], 'body' => $valid($awb(), ['remarks' => '=HYPERLINK("http://evil","x")', 'order_id' => '@SUM(1)'])]);
$csv = $web->req('GET', 'export/parcels.php?format=csv&customer_id=' . $C2['id']);
ok($csv['code'] === 200 && strpos($csv['body'], $c2awb) === false && strpos($csv['body'], $h1) !== false && strncmp($csv['body'], "\xEF\xBB\xBF", 3) === 0,
    'CSV export: सिर्फ अपने पार्सल, UTF-8 BOM के साथ', substr($csv['body'], 0, 200));
ok(strpos($csv['body'], "'=HYPERLINK") !== false && strpos($csv['body'], "'@SUM(1)") !== false && strpos($csv['body'], ',=HYPERLINK') === false,
    "CSV formula injection से बचाव (= और @ से शुरू वाले टेक्स्ट के आगे ')");
$xl = $web->req('GET', 'export/parcels.php?format=xlsx&customer_id=' . $C2['id']);
$tmp = tempnam(sys_get_temp_dir(), 'xl');
file_put_contents($tmp, $xl['body']);
require_once APP_ROOT . '/includes/spreadsheet.php';
$sheet = xlsx_read($tmp, 100000, 30 * 1048576);
@unlink($tmp);
$flat = json_encode($sheet['rows'], JSON_UNESCAPED_UNICODE);
ok(strpos($flat, $c2awb) === false && strpos($flat, $h1) !== false, 'Excel export: सिर्फ अपने पार्सल (और फाइल हमारे reader से पढ़ी गई)');
$lcsv = $web->req('GET', 'export/ledger.php?format=csv&customer_id=' . $C2['id']);
ok($lcsv['code'] === 200 && strpos($lcsv['body'], $c2awb) === false, 'लेजर export: customer_id देने पर भी सिर्फ अपना लेजर');
$adm = $web->req('GET', 'admin/index.php');
ok($adm['code'] === 403, 'कस्टमर को एडमिन पेज पर 403');
$adm = $web->req('GET', 'admin/audit.php');
ok($adm['code'] === 403, 'कस्टमर को बदलाव रिकॉर्ड (audit) पर 403');
$bal = $web->req('GET', 'ajax/balance.php?customer_id=' . $C2['id']);
ok($bal['code'] === 403, 'कस्टमर को दूसरे का बैलेंस (ajax/balance) नहीं मिलता: 403');
$lo = $web->req('GET', 'logout.php');
$still = $web->req('GET', 'customer/index.php');
ok(strpos($still['url'], 'customer/index.php') !== false, 'GET logout.php से लॉगआउट नहीं होता (सिर्फ POST + CSRF)');
$po = $web->req('POST', 'logout.php', ['_csrf' => 'wrong']);
$still = $web->req('GET', 'customer/index.php');
ok(strpos($still['url'], 'customer/index.php') !== false, 'गलत CSRF से POST logout नहीं होता');

// Inactive करते ही बाहर
q('UPDATE users SET is_active = 0 WHERE id = ?', [$C1['id']]);
$out = $web->req('GET', 'customer/index.php');
ok(strpos($out['url'], 'login.php') !== false, 'कस्टमर Inactive होते ही अगली request पर लॉगिन पेज', $out['url']);
q('UPDATE users SET is_active = 1 WHERE id = ?', [$C1['id']]);

// ======================================================================
section('I. एक साथ कई request (curl_multi)');
// ======================================================================
$ca = $awb();
$res = api_parallel(array_fill(0, 20, ['key' => $KALL['key'], 'body' => $valid($ca)]));
$codes = array_count_values(array_map(static fn($x) => $x['code'], $res));
$ins = array_sum(array_map(static fn($x) => (int) ($x['json']['inserted'] ?? 0), $res));
ok((int) q_val('SELECT COUNT(*) FROM parcels WHERE awb = ?', [$ca]) === 1 && $ins === 1 && ($codes[200] ?? 0) === 20,
    '20 parallel upsert (नया AWB): DB में 1 row, 1 inserted, सब 200', json_encode($codes) . " inserted={$ins}");
$cb = $awb();
$res = api_parallel(array_fill(0, 15, ['key' => $KALL['key'], 'body' => $valid($cb, ['action' => 'create'])]));
$codes = array_count_values(array_map(static fn($x) => $x['code'], $res));
ok(($codes[200] ?? 0) === 1 && ($codes[422] ?? 0) === 14 && (int) q_val('SELECT COUNT(*) FROM parcels WHERE awb = ?', [$cb]) === 1,
    '15 parallel create: 1 सफल, 14 × 422', json_encode($codes));
$list = [];
$sts = ['In-Transit', 'Delivered', 'RTO', 'Booked'];
for ($i = 0; $i < 16; $i++) {
    $list[] = ['key' => $KALL['key'], 'body' => ['awb' => $ca, 'status' => $sts[$i % 4], 'remarks' => 'p' . $i]];
}
$res = api_parallel($list);
$codes = array_count_values(array_map(static fn($x) => $x['code'], $res));
$row = parcel_row($ca);
$dateOk = ($row['status'] === 'Delivered' && $row['delivered_at'] !== null && $row['rto_at'] === null)
    || ($row['status'] === 'RTO' && $row['rto_at'] !== null && $row['delivered_at'] === null)
    || (in_array($row['status'], ['Booked', 'In-Transit'], true) && $row['delivered_at'] === null && $row['rto_at'] === null);
ok(($codes[200] ?? 0) === 16 && $dateOk, '16 parallel status update: सब 200, आखिरी स्टेटस और तारीखें आपस में सही', json_encode($codes) . ' ' . json_encode($row));
$set = [];
for ($i = 0; $i < 40; $i++) {
    $set[] = $PFX . 'R' . str_pad((string) $i, 3, '0', STR_PAD_LEFT);
}
api(['key' => $KALL['key'], 'body' => array_map($valid, $set)]);
$fwd = array_map(static fn($a) => ['awb' => $a, 'status' => 'In-Transit', 'remarks' => 'fwd'], $set);
$rev = array_reverse(array_map(static fn($a) => ['awb' => $a, 'status' => 'Delivered', 'remarks' => 'rev'], $set));
$res = api_parallel([
    ['key' => $KALL['key'], 'body' => $fwd], ['key' => $KALL['key'], 'body' => $rev],
    ['key' => $KALL['key'], 'body' => array_reverse($fwd)], ['key' => $KALL['key'], 'body' => array_reverse($rev)],
]);
$codes = array_map(static fn($x) => $x['code'], $res);
$fails = array_sum(array_map(static fn($x) => (int) ($x['json']['failed'] ?? 99), $res));
ok($codes === [200, 200, 200, 200] && $fails === 0, 'उल्टे क्रम वाले 4 bulk साथ में: कोई 500/deadlock नहीं, सब सफल', json_encode($codes) . " failed={$fails}");

// ======================================================================
section('J. हिसाब (समरी, लेजर)');
// ======================================================================
$cid = $C1['id'];
settlement_create(['customer_id' => $cid, 'payment_date' => $day(-3), 'amount' => '1000.00', 'direction' => 'paid', 'mode' => 'UPI', 'reference_no' => $PFX . 'UTR1', 'remarks' => null], 0);
settlement_create(['customer_id' => $cid, 'payment_date' => $day(-1), 'amount' => '250.50', 'direction' => 'received', 'mode' => 'Cheque', 'reference_no' => $PFX . 'CHQ1', 'remarks' => null], 0);
$s = account_summary($cid);
$sqlCod = (float) q_val("SELECT COALESCE(SUM(cod_amount),0) FROM parcels WHERE customer_id=? AND status='Delivered'", [$cid]);
$sqlCh = (float) q_val("SELECT COALESCE(SUM(delivery_charge+other_charge),0) + COALESCE(SUM(CASE WHEN status='RTO' THEN rto_charge END),0) FROM parcels WHERE customer_id=?", [$cid]);
$sqlPaid = (float) q_val("SELECT COALESCE(SUM(CASE WHEN direction='paid' THEN amount ELSE -amount END),0) FROM settlements WHERE customer_id=?", [$cid]);
ok(num_eq($s['cod_delivered'], $sqlCod, 0.005) && num_eq($s['charges'], $sqlCh, 0.005) && num_eq($s['paid_net'], $sqlPaid, 0.005)
    && num_eq($s['net'], $sqlCod - $sqlCh - $sqlPaid, 0.005) && num_eq($s['paid_net'], 749.5, 0.005),
    'कस्टमर समरी = सीधा SQL (COD, चार्ज, पेमेंट, नेट)', json_encode($s));
$L = ledger($cid);
ok(num_eq($L['closing'], $s['net'], 0.005), 'बिना तारीख लेजर closing = डैशबोर्ड नेट (' . inr($s['net']) . ')', "closing={$L['closing']} net={$s['net']}");
$catSum = 0.0;
foreach ($L['cats'] as $c) {
    $catSum += $c['credit'] - $c['debit'];
}
ok(num_eq($catSum, $L['closing'], 0.005), 'सभी कैटेगरी का जोड़ = closing', "sum={$catSum}");
$mid = $day(-2);
$Lp = ledger($cid, $mid);
ok(num_eq($Lp['opening'] + $Lp['credit'] - $Lp['debit'], $L['closing'], 0.005) && num_eq($Lp['closing'], $L['closing'], 0.005),
    'opening + अवधि (credit − debit) = closing', json_encode(['opening' => $Lp['opening'], 'credit' => $Lp['credit'], 'debit' => $Lp['debit']]));
$Lr = ledger($cid, '', '', 'rto');
$lastBal = end($Lr['rows'])['balance'] ?? null;
ok(count($Lr['rows']) === $L['cats']['rto']['count'] && num_eq($Lr['closing'], $L['closing'], 0.005), 'कैटेगरी फिल्टर: सिर्फ RTO एंट्री, closing वही');
$all = ledger($cid)['rows'];
$okBal = true;
$run = 0.0;
foreach ($all as $row) {
    $run = round($run + $row['credit'] - $row['debit'], 2);
    if (!num_eq($run, $row['balance'], 0.005)) {
        $okBal = false;
    }
}
ok($okBal && count($all) > 0, 'running balance हर रो पर सही (' . count($all) . ' एंट्री)');
$okDates = true;
foreach ($all as $row) {
    if ($row['cat'] === 'cod') {
        $p = q_one('SELECT delivered_at FROM parcels WHERE id = ?', [$row['ref_id']]);
        $okDates = $okDates && $p['delivered_at'] === $row['d'];
    }
    if ($row['cat'] === 'booking') {
        $p = q_one('SELECT booking_date FROM parcels WHERE id = ?', [$row['ref_id']]);
        $okDates = $okDates && $p['booking_date'] === $row['d'];
    }
}
ok($okDates, 'लेजर एंट्री अपनी असली तारीख पर (बुकिंग -> booking_date, COD -> delivered_at)');
$gs = account_summary(null);
$gCod = (float) q_val("SELECT COALESCE(SUM(cod_amount),0) FROM parcels WHERE status='Delivered'");
$gCh = (float) q_val("SELECT COALESCE(SUM(delivery_charge+other_charge+CASE WHEN status='RTO' THEN rto_charge ELSE 0 END),0) FROM parcels");
ok(num_eq($gs['cod_delivered'], $gCod, 0.01) && num_eq($gs['charges'], $gCh, 0.01), 'एडमिन (सभी) समरी = सीधा SQL');
$web2 = new Web($base);
$web2->login($C1['username'], 'Test@12345');
$dash = $web2->req('GET', 'customer/index.php');
ok(strpos($dash['body'], e(inr(abs($s['net'])))) !== false, 'कस्टमर डैशबोर्ड पर नेट बैलेंस भारतीय फॉर्मेट में (' . inr(abs($s['net'])) . ')');
$led = $web2->req('GET', 'customer/ledger.php');
ok(strpos($led['body'], e(inr($L['closing']))) !== false, 'कस्टमर लेजर पेज पर closing = नेट');
ok(inr(123456) === '₹1,23,456.00' && inr(-1234.5) === '-₹1,234.50' && inr(10000000) === '₹1,00,00,000.00', 'भारतीय रकम फॉर्मेट (₹1,23,456.00)');

// ======================================================================
section('K. API key का इस्तेमाल दर्ज');
// ======================================================================
$k = q_one('SELECT last_used_at, last_used_ip FROM api_keys WHERE id = ?', [$KALL['id']]);
ok($k && $k['last_used_at'] !== null && strtotime($k['last_used_at']) >= time() - 600 && $k['last_used_ip'] !== null && $k['last_used_ip'] !== '',
    'last_used_at और last_used_ip अपडेट हुए', json_encode($k));
$k = q_one('SELECT last_used_at FROM api_keys WHERE id = ?', [$KOFF['id']]);
ok($k && $k['last_used_at'] === null, 'disabled key का last_used_at नहीं बदला');

// ======================================================================
echo "\n==============================\n";
echo "कुल: {$PASS} पास, {$FAIL} फेल\n";
if ($FAIL > 0) {
    echo "फेल टेस्ट:\n - " . implode("\n - ", $FAILED) . "\n";
}
cleanup();
exit($FAIL > 0 ? 1 : 0);
