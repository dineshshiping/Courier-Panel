<?php
/**
 * Smoke टेस्ट: हर पेज खोलना और असली फॉर्म POST (PHP CLI + curl)
 *
 *   php tests/smoke_test.php <base-url> --allow-db-writes [--big] [--proxy-checks] [--expect-https]
 *
 * - एडमिन का पासवर्ड थोड़ी देर के लिए टेस्ट वाला कर देता है और आखिर में (shutdown में भी) पुराना वापस रखता है।
 * - अपना टेस्ट कस्टमर/पार्सल/पेमेंट/API key बनाकर आखिर में हटाता है।
 * - जांच: हर पेज 200, HTML में कोई PHP Warning/Notice/Deprecated/Fatal नहीं, exports सही, फॉर्म से बनाना/बदलना/हटाना।
 * --big          5000 रो वाली फाइल वेब फॉर्म से upload (सर्वर की memory/time सीमा में)
 * --proxy-checks config में trusted_proxies = 127.0.0.1 हो तब: Cloudflare के पीछे हर यूजर का अलग IP rate limit
 * --expect-https force_https + trusted proxy: Secure cookie, HSTS, बिना X-Forwarded-Proto के https redirect
 *   (इसके साथ env TEST_EXTRA_HEADERS="X-Forwarded-Proto: https" दें)
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('सिर्फ CLI से चलाएं।');
}
$base = '';
foreach (array_slice($argv, 1) as $a) {
    if ($base === '' && preg_match('#^https?://#i', $a)) {
        $base = rtrim($a, '/');
    }
}
$flag = static fn(string $f): bool => in_array($f, $GLOBALS['argv'], true);
if ($base === '' || !$flag('--allow-db-writes')) {
    fwrite(STDERR, "इस्तेमाल: php tests/smoke_test.php <base-url> --allow-db-writes [--big] [--proxy-checks] [--expect-https]\n");
    exit(2);
}

require dirname(__DIR__) . '/includes/bootstrap.php';
require APP_ROOT . '/includes/accounting.php';
require APP_ROOT . '/includes/import_service.php';
require APP_ROOT . '/includes/settlement_service.php';
require __DIR__ . '/http_client.php';

$PASS = 0;
$FAIL = 0;
$FAILED = [];
function ok(bool $c, string $label, string $detail = ''): bool
{
    global $PASS, $FAIL, $FAILED;
    if ($c) {
        $PASS++;
        echo "  ✔ पास: {$label}\n";
    } else {
        $FAIL++;
        $FAILED[] = $label;
        echo "  ✘ फेल: {$label}" . ($detail !== '' ? "\n      विवरण: " . mb_substr($detail, 0, 700) : '') . "\n";
    }
    return $c;
}
function section(string $t): void
{
    echo "\n=== {$t} ===\n";
}
/** HTML में PHP की कोई चेतावनी/एरर तो नहीं */
function php_leak(string $body): ?string
{
    if (preg_match('/(<b>(Warning|Notice|Deprecated|Fatal error|Parse error)<\/b>|(Warning|Notice|Deprecated|Fatal error): .* on line \d+|Uncaught |<pre class="debug">|माफ़ करें!)/u', $body, $m)) {
        $pos = strpos($body, $m[0]);
        return trim(strip_tags(substr($body, max(0, $pos - 50), 400)));
    }
    return null;
}
function page_ok(TestHttp $h, string $path, string $label = ''): array
{
    $r = $h->get($path);
    $leak = php_leak($r['body']);
    ok($r['code'] === 200 && $leak === null && strpos($r['body'], '<h1') !== false, ($label ?: $path) . " (HTTP {$r['code']})", $leak ?? mb_substr(strip_tags($r['body']), 0, 300));
    return $r;
}

$SFX = strtoupper(bin2hex(random_bytes(3)));
$PFX = 'SMK' . $SFX;
$ADMIN_PASS = 'Smoke' . $SFX . 'a1';
$admin = q_one("SELECT id, password_hash, must_change_password FROM users WHERE role = 'admin' ORDER BY id LIMIT 1");
if (!$admin) {
    fwrite(STDERR, "एडमिन यूजर नहीं मिला (पहले database.sql import करें)।\n");
    exit(1);
}
$state = ['customer_ids' => [], 'start' => date('Y-m-d H:i:s', time() - 2)];
$cleanup = static function () use (&$state, $admin, $PFX): void {
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        q('UPDATE users SET password_hash = ?, must_change_password = ? WHERE id = ?', [$admin['password_hash'], $admin['must_change_password'], $admin['id']]);
        $ids = $state['customer_ids'] ?: [0];
        $in = implode(',', array_map('intval', $ids));
        q("DELETE FROM parcels WHERE awb LIKE ? OR customer_id IN ({$in})", [$PFX . '%']);
        q("DELETE FROM settlements WHERE customer_id IN ({$in})");
        q("DELETE FROM api_keys WHERE customer_id IN ({$in}) OR name LIKE ?", [$PFX . '%']);
        q("DELETE FROM audit_log WHERE customer_id IN ({$in}) OR entity_ref LIKE ? OR (entity = 'api_key' AND entity_ref LIKE ?)", [$PFX . '%', $PFX . '%']);
        q("DELETE FROM users WHERE id IN ({$in}) AND role = 'customer'");
        q("DELETE FROM login_attempts WHERE attempted_at >= ? AND (username LIKE ? OR ip LIKE '49.36.%')", [$state['start'], 'smk%']);
        echo "\n(सफाई: एडमिन पासवर्ड पहले जैसा, टेस्ट डेटा हटाया)\n";
    } catch (Throwable $e) {
        fwrite(STDERR, 'सफाई में एरर: ' . $e->getMessage() . "\n");
    }
};
register_shutdown_function($cleanup);
q('UPDATE users SET password_hash = ?, must_change_password = 0 WHERE id = ?', [password_hash($ADMIN_PASS, PASSWORD_DEFAULT), $admin['id']]);
q('DELETE FROM login_attempts');
$adminUser = (string) q_val('SELECT username FROM users WHERE id = ?', [$admin['id']]);

echo "Courier Panel smoke टेस्ट — {$base}\nटेस्ट prefix: {$PFX}\n";
$hasZip = class_exists(ZipArchive::class);

// ======================================================================
section('1. लॉगिन, सुरक्षा headers, HTTPS');
// ======================================================================
$A = new TestHttp($base);
$r = $A->get('login.php');
ok($r['code'] === 200 && php_leak($r['body']) === null, 'लॉगिन पेज खुला', mb_substr($r['body'], 0, 300));
ok((bool) preg_match("/Content-Security-Policy: .*script-src 'self'/i", $r['headers']) && stripos($r['headers'], 'X-Frame-Options: DENY') !== false,
    'Security headers', $r['headers']);
$sc = implode("\n", $A->setCookieLines);
ok(stripos($sc, 'HttpOnly') !== false && stripos($sc, 'SameSite=Lax') !== false, 'Session cookie: HttpOnly + SameSite=Lax', $sc);
if ($flag('--expect-https')) {
    ok(stripos($sc, 'secure') !== false, 'HTTPS (proxy के पीछे): cookie Secure', $sc);
    ok(stripos($r['headers'], 'Strict-Transport-Security') !== false, 'HTTPS: HSTS header', $r['headers']);
    $plain = (new TestHttp($base, []));
    $plain->extraHeaders = [];
    $pr = $plain->get('login.php', ['follow' => false]);
    ok(in_array($pr['code'], [301, 302], true) && preg_match('#^Location:\s*https://#mi', $pr['headers']) === 1,
        'force_https: बिना X-Forwarded-Proto वाली request https पर redirect', $pr['headers']);
} else {
    ok(stripos($sc, 'secure') === false, 'HTTP पर cookie Secure नहीं (वरना लॉगिन न चले)', $sc);
}
$r = $A->login($adminUser, 'गलत' . $ADMIN_PASS);
ok(strpos($r['body'], 'गलत है') !== false, 'गलत पासवर्ड पर एरर');
$r = $A->login($adminUser, $ADMIN_PASS);
ok(strpos($r['url'], 'admin/index.php') !== false, 'एडमिन लॉगिन', $r['url']);
$r = $A->req('POST', 'admin/settings.php', ['vol_divisor_b2c' => '5000', 'vol_divisor_b2b' => '5000']);
ok(strpos($r['body'], 'CSRF') !== false, 'CSRF token के बिना POST रद्द');

// ======================================================================
section('2. हर एडमिन पेज');
// ======================================================================
foreach (['admin/index.php', 'admin/customers.php', 'admin/customers.php?balance=due', 'admin/customers.php?q=demo&active=1', 'admin/customer_form.php',
             'admin/parcels.php', 'admin/parcels.php?status=RTO&q=jaipur', 'admin/parcel_form.php', 'admin/import.php', 'admin/payments.php',
             'admin/payments.php?q=5%2C200&direction=paid', 'admin/ledger.php', 'admin/api_keys.php', 'admin/settings.php', 'admin/audit.php',
             'admin/audit.php?entity=parcel&action=update&source=api', 'change_password.php'] as $p) {
    page_ok($A, $p);
}
$r = $A->get('admin/parcel_form.php?id=999999999');
ok($r['code'] === 404 && php_leak($r['body']) === null, 'न मिलने वाला पार्सल: 404 पेज');
$demo = q_one("SELECT id FROM users WHERE customer_code = 'DEMO1'");
if ($demo) {
    page_ok($A, 'admin/ledger.php?customer_id=' . $demo['id'], 'डेमो कस्टमर का लेजर');
    page_ok($A, 'admin/ledger.php?customer_id=' . $demo['id'] . '&category=cod&from=' . date('Y-m-01'), 'लेजर कैटेगरी + तारीख');
    page_ok($A, 'admin/customer_form.php?id=' . $demo['id'], 'डेमो कस्टमर एडिट');
}

// ======================================================================
section('3. कस्टमर बनाना (फॉर्म से)');
// ======================================================================
$custUser = 'smk' . strtolower($SFX);
$r = $A->postForm('admin/customer_form.php', 'admin/customer_form.php', ['action' => 'save', 'customer_code' => '', 'name' => 'स्मोक कस्टमर',
    'company_name' => $PFX . ' Co', 'username' => $custUser, 'email' => $custUser . '@example.com', 'phone' => '+91 98765 00000', 'password' => 'Smoke@1234', 'is_active' => '1']);
$cust = q_one('SELECT * FROM users WHERE username = ?', [$custUser]);
if ($cust) {
    $state['customer_ids'][] = (int) $cust['id'];
}
ok($cust && preg_match('/^C\d{4,}$/', (string) $cust['customer_code']) === 1 && $cust['phone'] === '9876500000' && (int) $cust['must_change_password'] === 1,
    'कस्टमर बना: अपने-आप कोड ' . ($cust['customer_code'] ?? '?') . ', मोबाइल साफ, पहली लॉगिन पर पासवर्ड बदलना जरूरी', json_encode($cust, JSON_UNESCAPED_UNICODE));
$r = $A->postForm('admin/customer_form.php', 'admin/customer_form.php', ['action' => 'save', 'customer_code' => '12', 'name' => 'X', 'username' => $custUser, 'is_active' => '1']);
ok(strpos($r['body'], 'पहले से इस्तेमाल') !== false && strpos($r['body'], 'सिर्फ अंकों') !== false, 'डुप्लीकेट यूजरनेम और सिर्फ अंकों वाला कोड: एरर');
$code = (string) ($cust['customer_code'] ?? '');
$cid = (int) ($cust['id'] ?? 0);

// ======================================================================
section('4. पार्सल फॉर्म: बनाना, एडिट, इतिहास, डिलीट');
// ======================================================================
$awb = $PFX . 'P1';
$r = $A->postForm('admin/parcel_form.php', 'admin/parcel_form.php', ['customer_code' => $code, 'booking_date' => date('Y-m-d', strtotime('-4 days')),
    'order_id' => 'O1', 'awb' => $awb, 'receiver_name' => '<b>राम</b>', 'receiver_mobile' => '09876543210', 'receiver_city' => 'Pune',
    'receiver_pincode' => '411001', 'courier' => 'xpressbees', 'shipment_type' => 'B2C', 'payment_type' => 'COD', 'cod_amount' => '1,999',
    'status' => 'Booked', 'status_date' => '', 'actual_weight' => '700g', 'length_cm' => '30', 'width_cm' => '20', 'height_cm' => '10',
    'vol_divisor' => '', 'delivery_charge' => '₹60', 'rto_charge' => '60', 'other_charge' => '30', 'remarks' => 'स्मोक', 'after' => 'view']);
$p = q_one('SELECT * FROM parcels WHERE awb = ?', [$awb]);
ok($p && $p['courier'] === 'Xpressbees' && (float) $p['cod_amount'] === 1999.0 && (float) $p['actual_weight'] === 0.7 && $p['weight_basis'] === 'Volumetric'
    && strpos($r['url'], 'parcel_form.php?id=') !== false && strpos($r['body'], '&lt;b&gt;राम&lt;/b&gt;') !== false,
    'फॉर्म से पार्सल बना (Xpressbees, ₹1,999, 700g, Volumetric) और नाम HTML escape', json_encode($p, JSON_UNESCAPED_UNICODE));
$pid = (int) ($p['id'] ?? 0);
$edit = "admin/parcel_form.php?id={$pid}";
$form = q_one('SELECT * FROM parcels WHERE id = ?', [$pid]) ?: [];
$post = ['customer_code' => $code, 'booking_date' => $form['booking_date'] ?? '', 'order_id' => '', 'awb' => $awb, 'receiver_name' => 'राम',
    'receiver_mobile' => '9876543210', 'receiver_city' => 'Pune', 'receiver_pincode' => '411001', 'courier' => 'Xpressbees', 'shipment_type' => 'B2C',
    'payment_type' => 'COD', 'cod_amount' => '1999', 'status' => 'Delivered', 'status_date' => date('Y-m-d', strtotime('-1 day')), 'actual_weight' => '0.7',
    'length_cm' => '30', 'width_cm' => '20', 'height_cm' => '10', 'vol_divisor' => '', 'delivery_charge' => '60', 'rto_charge' => '60',
    'other_charge' => '30', 'remarks' => '', 'after' => 'view'];
$r = $A->postForm($edit, $edit, $post);
$p = q_one('SELECT * FROM parcels WHERE id = ?', [$pid]);
ok($p && $p['status'] === 'Delivered' && $p['delivered_at'] === date('Y-m-d', strtotime('-1 day')) && $p['order_id'] === null && $p['remarks'] === null,
    'एडिट: Delivered + तारीख; फॉर्म में खाली की गई फील्ड (order_id, remarks) सच में खाली', json_encode($p, JSON_UNESCAPED_UNICODE));
ok(strpos($r['body'], 'class="old"') !== false && strpos($r['body'], 'class="new"') !== false, 'एडिट पेज पर इतिहास में पुराना/नया मान');
$post['status_date'] = date('Y-m-d', strtotime('+2 days'));
$r = $A->postForm($edit, $edit, $post);
ok(strpos($r['body'], 'आने वाले दिन') !== false && php_leak($r['body']) === null, 'भविष्य की तारीख: फॉर्म में हिंदी एरर');
$r = $A->postForm($edit, $edit, ['action' => 'delete']);
ok(!q_one('SELECT id FROM parcels WHERE id = ?', [$pid]) && strpos($r['url'], 'admin/parcels.php') !== false, 'पार्सल डिलीट');
$aud = q_one("SELECT * FROM audit_log WHERE entity = 'parcel' AND entity_id = ? AND action = 'delete'", [$pid]);
ok($aud && strpos((string) $aud['changes'], $awb) !== false && $aud['actor_type'] === 'admin', 'डिलीट का पूरा snapshot audit में');

// ======================================================================
section('5. Import (वेब upload) + template');
// ======================================================================
$csv = "\xEF\xBB\xBFAWB No,Client Code,Courier Name,Consignee Name,Phone,Pin Code,Payment Mode,COD Amount,Current Status,Weight (g),Freight,Unknown Col\n"
    . "{$PFX}I1,{$code},shadowfax,इम्पोर्ट,+91 98765 43210,302 001,cod,\"₹1,250\",out for delivery,750,Rs 55,x\n"
    . "{$PFX}I2,{$code},dtdc,X,123,1,credit,abc,zzz,-1,,\n";
$tmp = tempnam(sys_get_temp_dir(), 'smk');
file_put_contents($tmp, $csv);
$page = $A->get('admin/import.php');
$r = $A->req('POST', 'admin/import.php', ['_csrf' => TestHttp::csrf($page['body']), 'mode' => 'upsert', 'default_customer_id' => '',
    'file' => new CURLFile($tmp, 'text/csv', 'smoke.csv')], ['multipart' => true]);
@unlink($tmp);
ok(strpos($r['url'], 'done=1') !== false && preg_match('/<b>1<\/b>नए पार्सल/u', $r['body']) === 1 && preg_match('/<b>1<\/b>एरर/u', $r['body']) === 1
    && strpos($r['body'], 'Unknown Col') !== false && php_leak($r['body']) === null, 'CSV upload: 1 नया, 1 एरर, न पहचाना कॉलम', mb_substr(strip_tags($r['body']), 0, 500));
$i1 = q_one('SELECT * FROM parcels WHERE awb = ?', [$PFX . 'I1']);
ok($i1 && $i1['status'] === 'In-Transit' && $i1['receiver_pincode'] === '302001' && (float) $i1['actual_weight'] === 0.75, 'import की वैल्यू सही (out for delivery, 302 001, 750g)');
$tmp = tempnam(sys_get_temp_dir(), 'smk');
file_put_contents($tmp, "<?php echo 'x';");
$page = $A->get('admin/import.php');
$r = $A->req('POST', 'admin/import.php', ['_csrf' => TestHttp::csrf($page['body']), 'mode' => 'upsert',
    'file' => new CURLFile($tmp, 'application/x-php', 'shell.php')], ['multipart' => true]);
@unlink($tmp);
ok(strpos($r['body'], 'सिर्फ .xlsx या .csv') !== false, '.php फाइल upload रद्द');
$t = $A->get('admin/template.php?format=csv');
ok($t['code'] === 200 && strncmp($t['body'], "\xEF\xBB\xBF", 3) === 0 && strpos($t['body'], 'booking_date,order_id,awb') !== false, 'CSV टेम्पलेट (BOM + कॉलम)');
$t = $A->get('admin/template.php?format=xlsx');
if ($hasZip) {
    $tf = tempnam(sys_get_temp_dir(), 'smk');
    file_put_contents($tf, $t['body']);
    $sh = xlsx_read($tf, 100, 30 * 1048576);
    $z = new ZipArchive();
    $z->open($tf);
    $wb = (string) $z->getFromName('xl/workbook.xml');
    $z->close();
    @unlink($tf);
    ok($sh['sheet'] === 'Parcels' && ($sh['rows'][0]['cells'][2] ?? '') === 'awb' && strpos($wb, 'Instructions') !== false, 'XLSX टेम्पलेट (Parcels + Instructions शीट)');
} else {
    ok(strpos($t['body'], 'zip extension') !== false && php_leak($t['body']) === null, 'zip नहीं: XLSX टेम्पलेट पर साफ मैसेज (500 नहीं)');
}

// ======================================================================
section('6. पेमेंट: बनाना, एडिट (कारण), डिलीट, लाइव बैलेंस');
// ======================================================================
$r = $A->get('ajax/balance.php?customer_id=' . $cid, ['headers' => ['Accept: application/json', 'X-Requested-With: fetch']]);
ok(($r['json']['status'] ?? '') === 'ok' && isset($r['json']['net']), 'लाइव बैलेंस JSON', $r['body']);
$ref = $PFX . 'UTR';
$r = $A->postForm('admin/payments.php', 'admin/payments.php', ['customer_id' => (string) $cid, 'direction' => 'paid', 'amount' => '1,000.50',
    'payment_date' => date('Y-m-d'), 'mode' => 'UPI', 'reference_no' => $ref, 'remarks' => 'स्मोक']);
$s = q_one('SELECT * FROM settlements WHERE reference_no = ?', [$ref]);
ok($s && (float) $s['amount'] === 1000.5, 'पेमेंट एंट्री (₹1,000.50)');
$r = $A->postForm('admin/payments.php', 'admin/payments.php', ['customer_id' => (string) $cid, 'direction' => 'paid', 'amount' => '5',
    'payment_date' => date('Y-m-d', strtotime('+1 day')), 'mode' => 'UPI']);
ok(strpos($r['body'], 'आने वाले दिन') !== false, 'भविष्य की पेमेंट तारीख: एरर');
$sid = (int) ($s['id'] ?? 0);
$pf = "admin/payment_form.php?id={$sid}";
$base5 = ['action' => 'save', 'customer_id' => (string) $cid, 'direction' => 'paid', 'amount' => '1200', 'payment_date' => date('Y-m-d'), 'mode' => 'UPI',
    'reference_no' => $ref, 'remarks' => 'स्मोक'];
$r = $A->postForm($pf, $pf, $base5 + ['reason' => '']);
ok(strpos($r['body'], 'कारण') !== false && (float) q_val('SELECT amount FROM settlements WHERE id = ?', [$sid]) === 1000.5, 'बिना कारण एडिट रद्द (server-side)');
$r = $A->postForm($pf, $pf, $base5 + ['reason' => 'स्मोक सुधार']);
$au = q_one("SELECT * FROM audit_log WHERE entity = 'settlement' AND entity_id = ? AND action = 'update'", [$sid]);
ok($au && strpos((string) $au['note'], 'स्मोक सुधार') !== false && strpos((string) $au['changes'], '"amount"') !== false, 'एडिट का कारण audit में');
$r = $A->get('admin/payments.php?q=' . urlencode('1,200'));
ok(strpos($r['body'], $ref) !== false, 'पेमेंट सर्च "1,200" (कॉमा वाला अमाउंट)');
$r = $A->postForm($pf, $pf, ['action' => 'delete', 'reason' => 'स्मोक']);
ok(!q_one('SELECT id FROM settlements WHERE id = ?', [$sid]), 'पेमेंट डिलीट');

// ======================================================================
section('7. API key, सेटिंग्स');
// ======================================================================
$r = $A->postForm('admin/api_keys.php', 'admin/api_keys.php', ['action' => 'create', 'name' => $PFX . ' key', 'customer_id' => (string) $cid]);
ok(preg_match('/value="(cpk_[0-9a-f]{48})"/', $r['body'], $km) === 1, 'API key बनी और एक बार दिखी');
$key = $km[1] ?? '';
$krow = q_one('SELECT * FROM api_keys WHERE name = ?', [$PFX . ' key']);
ok($krow && $krow['key_hash'] === hash('sha256', $key) && strpos((string) json_encode($krow), $key) === false, 'DB में सिर्फ sha256 hash');
$r = $A->get('admin/api_keys.php');
ok(strpos($r['body'], $key) === false, 'key दोबारा पेज पर नहीं दिखती');
$api = static function (array $body) use ($base, $key): array {
    $ch = curl_init($base . '/api/sync_parcel.php');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => array_merge(test_extra_headers(), ['Content-Type: application/json', 'X-API-KEY: ' . $key, 'Expect:'])]);
    $b = (string) curl_exec($ch);
    $c = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$c, json_decode($b, true)];
};
[$c, $j] = $api(['awb' => $PFX . 'A1', 'courier' => 'Ekart', 'receiver_name' => 'API']);
ok($c === 200 && ($j['inserted'] ?? 0) === 1, 'वेब से बनी सीमित key से API काम करती है', json_encode($j, JSON_UNESCAPED_UNICODE));
$A->postForm('admin/api_keys.php', 'admin/api_keys.php', ['action' => 'toggle', 'id' => (string) ($krow['id'] ?? 0)]);
[$c] = $api(['awb' => $PFX . 'A2', 'courier' => 'Ekart']);
ok($c === 403, 'Disable के बाद 403');
$A->postForm('admin/api_keys.php', 'admin/api_keys.php', ['action' => 'delete', 'id' => (string) ($krow['id'] ?? 0)]);
[$c] = $api(['awb' => $PFX . 'A3', 'courier' => 'Ekart']);
ok($c === 401 && !q_one('SELECT id FROM api_keys WHERE id = ?', [$krow['id'] ?? 0]), 'Delete के बाद 401');
$cur = [setting('vol_divisor_b2c', '5000'), setting('vol_divisor_b2b', '5000')];
$r = $A->postForm('admin/settings.php', 'admin/settings.php', ['vol_divisor_b2c' => $cur[0], 'vol_divisor_b2b' => $cur[1]]);
ok(strpos($r['body'], 'कोई बदलाव नहीं') !== false, 'सेटिंग्स: बिना बदलाव सेव = कोई audit नहीं');
$r = $A->postForm('admin/settings.php', 'admin/settings.php', ['vol_divisor_b2c' => '50', 'vol_divisor_b2b' => 'abc']);
ok(substr_count($r['body'], '100 से 100000') >= 2, 'सेटिंग्स: गलत डिवाइजर पर एरर');

// ======================================================================
section('8. Exports');
// ======================================================================
foreach (['export/parcels.php?format=csv&status=Delivered', 'export/ledger.php?format=csv&customer_id=' . $cid] as $p) {
    $r = $A->get($p);
    ok($r['code'] === 200 && strpos($r['content_type'], 'text/csv') === 0 && strncmp($r['body'], "\xEF\xBB\xBF", 3) === 0
        && stripos($r['headers'], 'Content-Disposition: attachment') !== false, "CSV: {$p}", $r['content_type']);
}
foreach (['export/parcels.php?format=xlsx&q=jaipur', 'export/ledger.php?format=xlsx&customer_id=' . ($demo['id'] ?? $cid)] as $p) {
    $r = $A->get($p);
    if ($hasZip) {
        $tf = tempnam(sys_get_temp_dir(), 'smk');
        file_put_contents($tf, $r['body']);
        $okx = false;
        try {
            $sh = xlsx_read($tf, 100000, 30 * 1048576);
            $okx = count($sh['rows']) >= 2;
        } catch (Throwable $e) {
            $okx = false;
        }
        @unlink($tf);
        ok($r['code'] === 200 && strpos($r['content_type'], 'spreadsheetml') !== false && $okx, "XLSX: {$p}");
    } else {
        ok($r['code'] === 200 && strpos($r['body'], 'zip extension') !== false, "zip नहीं: {$p} पर साफ मैसेज");
    }
}

// ======================================================================
section('9. कस्टमर पैनल');
// ======================================================================
$C = new TestHttp($base);
$r = $C->login($custUser, 'Smoke@1234');
ok(strpos($r['url'], 'change_password.php') !== false, 'नया कस्टमर: पहली लॉगिन पर पासवर्ड बदलने का पेज');
$r = $C->get('customer/parcels.php');
ok(strpos($r['url'], 'change_password.php') !== false, 'पासवर्ड बदले बिना कोई पेज नहीं');
$r = $C->postForm('change_password.php', 'change_password.php', ['current_password' => 'Smoke@1234', 'new_password' => 'Smoke@5678', 'confirm_password' => 'Smoke@5678']);
ok(strpos($r['url'], 'customer/index.php') !== false, 'पासवर्ड बदला -> डैशबोर्ड');
foreach (['customer/index.php', 'customer/parcels.php?status=Delivered', 'customer/ledger.php', 'customer/ledger.php?category=booking', 'change_password.php'] as $p) {
    page_ok($C, $p);
}
$j = $C->get('ajax/parcels.php?per_page=200')['json'];
$awbs = array_column($j['rows'] ?? [], 'awb');
ok($awbs && count(array_filter($awbs, static fn($a) => strpos($a, $PFX) !== 0)) === 0, 'कस्टमर JSON में सिर्फ अपने पार्सल');
$r = $C->get('admin/customers.php');
ok($r['code'] === 403, 'कस्टमर को एडमिन पेज 403');
$A->postForm("admin/customer_form.php?id={$cid}", "admin/customer_form.php?id={$cid}", ['action' => 'toggle_active']);
$r = $C->get('customer/index.php');
ok(strpos($r['url'], 'login.php') !== false && strpos($r['body'], 'Inactive') !== false, 'एडमिन ने Inactive किया: कस्टमर तुरंत बाहर');
$A->postForm("admin/customer_form.php?id={$cid}", "admin/customer_form.php?id={$cid}", ['action' => 'reset_password', 'new_password' => 'Reset@9999']);
q('UPDATE users SET is_active = 1 WHERE id = ?', [$cid]);
$r = $C->login($custUser, 'Smoke@5678');
ok(strpos($r['body'], 'गलत') !== false, 'पासवर्ड रीसेट के बाद पुराना पासवर्ड नहीं चलता');
$r = $A->get('admin/audit.php?q=' . urlencode($code));
ok(substr_count($r['body'], 'badge a-') >= 4 && php_leak($r['body']) === null, 'बदलाव रिकॉर्ड में कस्टमर की entries (create, deactivate, password reset...)');

// ======================================================================
section('10. Idle timeout और logout');
// ======================================================================
$r = $A->postForm('admin/index.php', 'logout.php', []);
ok(strpos($r['url'], 'login.php') !== false && strpos($r['body'], 'लॉगआउट') !== false, 'Logout (POST + CSRF)');
$r = $A->get('admin/index.php');
ok(strpos($r['url'], 'login.php') !== false, 'Logout के बाद एडमिन पेज नहीं खुलता');

// ======================================================================
if ($flag('--proxy-checks')) {
    section('11. Cloudflare के पीछे: हर यूजर का अपना IP (rate limit)');
    $cfHop = '173.245.48.10';
    $ipA = '49.36.' . random_int(1, 254) . '.' . random_int(1, 254);
    $ipB = '49.36.' . random_int(1, 254) . '.' . random_int(1, 254);
    $mk = static fn(string $ip) => new TestHttp($base, ['X-Forwarded-For: ' . $cfHop, 'CF-Connecting-IP: ' . $ip]);
    for ($i = 0; $i < 20; $i++) {
        $mk($ipA)->login('smk_nouser_' . $i, 'wrongpass1');
    }
    $r = $mk($ipA)->login($adminUser, $ADMIN_PASS);
    ok(strpos($r['body'], 'बहुत ज्यादा') !== false, 'IP-A से 20 गलत प्रयास के बाद IP-A रुका (सही पासवर्ड पर भी)');
    $r = $mk($ipB)->login($adminUser, $ADMIN_PASS);
    ok(strpos($r['url'], 'admin/index.php') !== false, 'उसी Cloudflare hop से आया दूसरा यूजर (IP-B) नहीं रुका', $r['url']);
    $cnt = (int) q_val('SELECT COUNT(*) FROM login_attempts WHERE ip = ?', [$ipA]);
    ok($cnt === 20, "login_attempts में असली client IP ({$ipA}) दर्ज, proxy/Cloudflare IP नहीं", "count={$cnt}");
}

// ======================================================================
if ($flag('--big')) {
    section('12. बड़ी फाइल वेब से upload (5000 रो, सर्वर: memory_limit/max_execution_time)');
    $B = new TestHttp($base);
    $B->login($adminUser, $ADMIN_PASS);
    $fmt = $hasZip ? 'xlsx' : 'csv';
    $hdr = array_keys(IMPORT_TEMPLATE_COLUMNS);
    $rows = [];
    for ($i = 0; $i < 5000; $i++) {
        $rows[] = [date('Y-m-d', strtotime('-' . ($i % 50 + 3) . ' days')), 'BO' . $i, $PFX . 'B' . str_pad((string) $i, 5, '0', STR_PAD_LEFT), $code,
            'Bulk ' . $i, '97' . str_pad((string) $i, 8, '0', STR_PAD_LEFT), 'Delhi', '110001', ['Delhivery', 'DTDC', 'Ekart'][$i % 3], 'B2C',
            $i % 2 ? 'COD' : 'Prepaid', $i % 2 ? 500 + $i : '', ['Booked', 'In-Transit', 'Delivered', 'RTO'][$i % 4], '', 1 + ($i % 5) / 10,
            20, 15, 10, '', 60, 60, 0, ''];
    }
    $tf = tempnam(sys_get_temp_dir(), 'smk') . '.' . $fmt;
    if ($fmt === 'xlsx') {
        xlsx_write([['name' => 'Parcels', 'header' => $hdr, 'rows' => $rows]], $tf);
    } else {
        $fh = fopen($tf, 'wb');
        fputcsv($fh, $hdr, ',', '"', '');
        foreach ($rows as $rr) {
            fputcsv($fh, array_map('strval', $rr), ',', '"', '');
        }
        fclose($fh);
    }
    unset($rows);
    $kb = round(filesize($tf) / 1024);
    foreach (['पहली बार' => '5,000</b>नए पार्सल', 'दोबारा' => '5,000</b>बिना बदलाव'] as $label => $needle) {
        $page = $B->get('admin/import.php');
        $t0 = microtime(true);
        $r = $B->req('POST', 'admin/import.php', ['_csrf' => TestHttp::csrf($page['body']), 'mode' => 'upsert',
            'file' => new CURLFile($tf, 'application/octet-stream', "big.{$fmt}")], ['multipart' => true]);
        $sec = round(microtime(true) - $t0, 1);
        ok(strpos($r['body'], '<b>' . $needle) !== false && php_leak($r['body']) === null, "{$label}: {$kb} KB {$fmt} upload — {$sec} सेकंड",
            mb_substr(strip_tags($r['body']), 0, 600));
    }
    @unlink($tf);
    ok((int) q_val('SELECT COUNT(*) FROM parcels WHERE awb LIKE ?', [$PFX . 'B%']) === 5000, 'DB में ठीक 5000 पार्सल');
    $t0 = microtime(true);
    $r = $B->get('admin/parcels.php');
    $j = $B->get('ajax/parcels.php?per_page=200&customer_id=' . $cid, ['headers' => ['Accept: application/json']])['json'];
    $sec = round(microtime(true) - $t0, 2);
    ok(($j['totals']['count'] ?? 0) >= 5000, "5000+ पार्सल वाले कस्टमर की लिस्ट ({$sec} सेकंड)");
    $t0 = microtime(true);
    $r = $B->get('admin/ledger.php?customer_id=' . $cid);
    $sec = round(microtime(true) - $t0, 2);
    ok($r['code'] === 200 && php_leak($r['body']) === null, "5000+ एंट्री वाला लेजर पेज ({$sec} सेकंड)");
    $r = $B->get('export/parcels.php?format=csv&customer_id=' . $cid);
    ok($r['code'] === 200 && substr_count($r['body'], "\n") >= 5001, 'बड़ा CSV export (' . round(strlen($r['body']) / 1024) . ' KB)');
}

echo "\n==============================\nकुल: {$PASS} पास, {$FAIL} फेल\n";
if ($FAIL) {
    echo "फेल टेस्ट:\n - " . implode("\n - ", $FAILED) . "\n";
}
$cleanup();
exit($FAIL ? 1 : 0);
