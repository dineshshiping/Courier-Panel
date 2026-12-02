<?php
/**
 * Unit टेस्ट (सर्वर या DB की जरूरत नहीं): ₹ फॉर्मेट, base URL पहचान, client IP (Cloudflare/proxy),
 * HTTPS पहचान, पासवर्ड नियम, वेट कैलकुलेशन, audit diff, CSV formula injection, XLSX col letters.
 *
 *   php tests/unit_test.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('सिर्फ CLI से चलाएं।');
}
require dirname(__DIR__) . '/includes/bootstrap.php';
require APP_ROOT . '/includes/parcel_service.php';
require APP_ROOT . '/includes/spreadsheet.php';
require APP_ROOT . '/includes/accounting.php';

$PASS = 0;
$FAIL = 0;
$FAILED = [];
function eq($got, $exp, string $label): void
{
    global $PASS, $FAIL, $FAILED;
    if ($got === $exp) {
        $PASS++;
        echo "  ✔ पास: {$label}\n";
    } else {
        $FAIL++;
        $FAILED[] = $label;
        echo "  ✘ फेल: {$label}\n      चाहिए: " . var_export($exp, true) . "\n      मिला:  " . var_export($got, true) . "\n";
    }
}

echo "Courier Panel — Unit टेस्ट (PHP " . PHP_VERSION . ")\n";

echo "\n=== 1. रकम का भारतीय फॉर्मेट ===\n";
foreach ([[0, '₹0.00'], [5, '₹5.00'], [999.999, '₹1,000.00'], [1234.5, '₹1,234.50'], [123456, '₹1,23,456.00'],
             [1234567.891, '₹12,34,567.89'], [10000000, '₹1,00,00,000.00'], [-1234.5, '-₹1,234.50'], [-0.001, '₹0.00'], ['5200', '₹5,200.00']] as [$in, $out]) {
    eq(inr($in), $out, "inr(" . var_export($in, true) . ")");
}
eq(num_in(1234567, 0), '12,34,567', 'num_in बिना दशमलव');
eq(fmt_kg('1.500'), '1.5 kg', 'fmt_kg 1.500');
eq(fmt_kg(0), '0 kg', 'fmt_kg 0');
eq(fmt_date('2026-11-05'), '05-11-2026', 'fmt_date');

echo "\n=== 2. Base URL अपने-आप पहचानना ===\n";
$root = sys_get_temp_dir() . '/cpbase_' . bin2hex(random_bytes(3));
@mkdir($root . '/admin', 0777, true);
touch($root . '/login.php');
touch($root . '/admin/parcels.php');
$cases = [
    ['root में (/)', ['SCRIPT_FILENAME' => $root . '/login.php', 'SCRIPT_NAME' => '/login.php'], ''],
    ['सब-फोल्डर /panel', ['SCRIPT_FILENAME' => $root . '/admin/parcels.php', 'SCRIPT_NAME' => '/panel/admin/parcels.php'], '/panel'],
    ['गहरा सब-फोल्डर /a/b/courier', ['SCRIPT_FILENAME' => $root . '/login.php', 'SCRIPT_NAME' => '/a/b/courier/login.php'], '/a/b/courier'],
    ['फोल्डर नाम में space', ['SCRIPT_FILENAME' => $root . '/login.php', 'SCRIPT_NAME' => '/my panel/login.php'], '/my%20panel'],
    ['~user (userdir)', ['SCRIPT_FILENAME' => $root . '/admin/parcels.php', 'SCRIPT_NAME' => '/~dinesh/cp/admin/parcels.php'], '/~dinesh/cp'],
    ['SCRIPT_NAME न मिले तो DOCUMENT_ROOT से', ['SCRIPT_FILENAME' => '/elsewhere/x.php', 'SCRIPT_NAME' => '/x.php', 'DOCUMENT_ROOT' => dirname($root)], '/' . basename($root)],
];
foreach ($cases as [$label, $server, $exp]) {
    eq(detect_base_path($server, $root), $exp, $label);
}
eq(detect_base_path([], $root, 'https://example.com/panel/'), '/panel', 'APP_BASE_URL दिया हो तो वही');
eq(detect_base_path(['SCRIPT_FILENAME' => 'C:/xampp/htdocs/cp/login.php', 'SCRIPT_NAME' => '/cp/login.php'], 'c:/XAMPP/htdocs/cp'), '/cp', 'Windows/XAMPP: path का case अलग');
@unlink($root . '/login.php');
@unlink($root . '/admin/parcels.php');
@rmdir($root . '/admin');
@rmdir($root);

echo "\n=== 3. Client IP: सीधा, Cloudflare, trusted proxy ===\n";
$cf = (array) config('security.cloudflare_ips');
$tp = ['10.0.0.0/8', '127.0.0.1'];
$ipCases = [
    ['सीधा request', ['REMOTE_ADDR' => '203.0.113.5'], [], $cf, '203.0.113.5'],
    ['नकली CF-Connecting-IP (Cloudflare से नहीं आया) अनदेखा', ['REMOTE_ADDR' => '203.0.113.5', 'HTTP_CF_CONNECTING_IP' => '1.2.3.4'], [], $cf, '203.0.113.5'],
    ['Cloudflare IPv4 से आया: CF-Connecting-IP', ['REMOTE_ADDR' => '172.64.10.20', 'HTTP_CF_CONNECTING_IP' => '49.36.1.2'], [], $cf, '49.36.1.2'],
    ['Cloudflare IPv6 से आया', ['REMOTE_ADDR' => '2606:4700:10::ac43:1', 'HTTP_CF_CONNECTING_IP' => '2409:4040::5'], [], $cf, '2409:4040::5'],
    ['Cloudflare से पर CF header गलत', ['REMOTE_ADDR' => '172.64.10.20', 'HTTP_CF_CONNECTING_IP' => 'abc'], [], $cf, '172.64.10.20'],
    ['trust_cloudflare बंद', ['REMOTE_ADDR' => '172.64.10.20', 'HTTP_CF_CONNECTING_IP' => '49.36.1.2'], [], [], '172.64.10.20'],
    ['trusted proxy: X-Forwarded-For दाएं से पहला untrusted', ['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => '6.6.6.6, 49.36.9.9, 10.0.0.7'], $tp, $cf, '49.36.9.9'],
    ['untrusted से X-Forwarded-For अनदेखा', ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '1.1.1.1'], $tp, $cf, '203.0.113.9'],
    ['proxy -> Cloudflare -> client', ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '173.245.48.5', 'HTTP_CF_CONNECTING_IP' => '49.36.7.7'], $tp, $cf, '49.36.7.7'],
    ['trusted proxy: X-Real-IP', ['REMOTE_ADDR' => '10.1.2.3', 'HTTP_X_REAL_IP' => '49.36.3.3'], $tp, $cf, '49.36.3.3'],
    ['गलत REMOTE_ADDR', ['REMOTE_ADDR' => 'junk'], [], $cf, '0.0.0.0'],
];
foreach ($ipCases as [$label, $server, $trusted, $cfl, $exp]) {
    eq(resolve_client_ip($server, $trusted, $cfl), $exp, $label);
}
eq(ip_in_list('104.16.0.1', ['104.16.0.0/13']), true, 'ip_in_list: /13 के अंदर');
eq(ip_in_list('104.24.0.1', ['104.16.0.0/13']), false, 'ip_in_list: /13 के बाहर');
eq(ip_in_list('2a06:98c7::1', ['2a06:98c0::/29']), true, 'ip_in_list: IPv6 /29');
eq(ip_in_list('192.168.1.1', ['2a06:98c0::/29']), false, 'ip_in_list: IPv4 बनाम IPv6 range');

echo "\n=== 4. HTTPS पहचान ===\n";
$saved = $_SERVER;
$GLOBALS['CP_CONFIG']['security']['trusted_proxies'] = ['127.0.0.1'];
$httpsCases = [
    ['HTTPS=on', ['HTTPS' => 'on', 'REMOTE_ADDR' => '1.1.1.1'], true],
    ['HTTPS=off', ['HTTPS' => 'off', 'REMOTE_ADDR' => '1.1.1.1'], false],
    ['port 443', ['SERVER_PORT' => '443', 'REMOTE_ADDR' => '1.1.1.1'], true],
    ['trusted proxy + X-Forwarded-Proto https', ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_PROTO' => 'https'], true],
    ['untrusted + X-Forwarded-Proto https (नकली)', ['REMOTE_ADDR' => '203.0.113.5', 'HTTP_X_FORWARDED_PROTO' => 'https'], false],
    ['Cloudflare Flexible SSL (CF-Visitor)', ['REMOTE_ADDR' => '162.158.1.1', 'HTTP_CF_VISITOR' => '{"scheme":"https"}'], true],
];
foreach ($httpsCases as [$label, $server, $exp]) {
    $_SERVER = $server;
    eq(is_https(), $exp, $label);
}
$_SERVER = $saved;

echo "\n=== 5. पासवर्ड नियम ===\n";
eq(password_rule_error('Admin@123') === null, true, 'Admin@123 नियम के हिसाब से सही');
eq(password_rule_error('abc12') !== null, true, '8 से छोटा: एरर');
eq(password_rule_error('abcdefgh') !== null, true, 'सिर्फ letters: एरर');
eq(password_rule_error('12345678') !== null, true, 'सिर्फ numbers: एरर');
eq(password_rule_error('पासवर्ड1234') !== null, true, 'हिंदी अक्षर + अंक (अंग्रेजी letter नहीं): एरर');
eq(password_verify('x', DUMMY_PASSWORD_HASH), false, 'dummy hash किसी पासवर्ड से मेल नहीं खाता');
eq(strlen(pw_fingerprint('abc')), 24, 'session fingerprint');

echo "\n=== 6. वेट कैलकुलेशन ===\n";
eq(weight_calc(0.5, 30, 30, 30, 5000), ['volumetric_weight' => 5.4, 'charged_weight' => 5.4, 'weight_basis' => 'Volumetric'], '30×30×30/5000 = 5.4, Volumetric');
eq(weight_calc(8, 30, 30, 30, 5000)['weight_basis'], 'Actual', 'Actual ज्यादा');
eq(weight_calc(1.6, 20, 20, 20, 5000)['weight_basis'], 'Actual', 'बराबर = Actual');
eq(weight_calc(2, 0, 30, 30, 5000)['volumetric_weight'], 0.0, 'कोई नाप 0 हो तो volumetric 0');
eq(weight_calc(1, 40, 30, 20, 4000)['charged_weight'], 6.0, 'custom डिवाइजर 4000');

echo "\n=== 7. Audit diff ===\n";
eq(audit_diff(['a' => '12.50', 'b' => 'x', 'c' => null], ['a' => 12.5, 'b' => 'y', 'c' => ''], ['a', 'b', 'c']), ['b' => ['x', 'y']], 'सिर्फ बदली फील्ड ("12.50" = 12.5, null = "")');
eq(audit_created(['a' => 'x', 'b' => '', 'c' => '0.00'], ['a', 'b', 'c']), ['a' => [null, 'x'], 'c' => [null, '0']], 'create: भरी फील्ड [null, new]');
eq(audit_deleted(['a' => 'x', 'b' => null], ['a', 'b']), ['a' => ['x', null], 'b' => [null, null]], 'delete: पूरा snapshot');
$h = audit_changes_html(json_encode(['receiver_name' => ['<b>old</b>', '<img src=x>']]));
eq(strpos($h, '<img') === false && strpos($h, '&lt;img src=x&gt;') !== false && strpos($h, '<del class="old">') !== false, true, 'audit HTML: escape + पुराना <del>, नया <ins>');

echo "\n=== 8. CSV / XLSX helpers ===\n";
eq(csv_safe('=SUM(A1)'), "'=SUM(A1)", 'CSV: = के आगे \'');
eq(csv_safe('+91 9876'), "'+91 9876", 'CSV: + के आगे \'');
eq(csv_safe('-5'), "'-5", 'CSV: - वाला टेक्स्ट');
eq(csv_safe('@cmd'), "'@cmd", 'CSV: @ के आगे \'');
eq(csv_safe(-5.5), '-5.5', 'CSV: असली नंबर नहीं बदलता');
eq(csv_safe('Normal text'), 'Normal text', 'CSV: सामान्य टेक्स्ट');
eq([xlsx_col_letter(0), xlsx_col_letter(25), xlsx_col_letter(26), xlsx_col_letter(701), xlsx_col_letter(702)], ['A', 'Z', 'AA', 'ZZ', 'AAA'], 'XLSX कॉलम अक्षर');
eq([xlsx_col_index('A1'), xlsx_col_index('Z9'), xlsx_col_index('AA10'), xlsx_col_index('ZZ1')], [0, 25, 26, 701], 'XLSX कॉलम index');
eq(xml_esc("a\x01b<&>"), 'ab&lt;&amp;&gt;', 'XML escape + control chars हटे');
eq(like_escape('50%_off!'), '%50!%!_off!!%', 'LIKE escape (ESCAPE !)');
eq(search_digits('+91 98765-43210'), '9876543210', 'मोबाइल सर्च digits');

echo "\n==============================\nकुल: {$PASS} पास, {$FAIL} फेल\n";
if ($FAIL) {
    echo "फेल टेस्ट:\n - " . implode("\n - ", $FAILED) . "\n";
}
exit($FAIL ? 1 : 0);
