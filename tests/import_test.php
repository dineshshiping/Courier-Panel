<?php
/**
 * XLSX/CSV reader, normalize और Excel import टेस्ट (PHP CLI)
 *
 *   php tests/import_test.php                    -> सिर्फ reader/normalize (DB में कुछ नहीं लिखता)
 *   php tests/import_test.php --allow-db-writes  -> import_run() भी (टेस्ट कस्टमर/पार्सल बनाकर आखिर में हटाता है)
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('सिर्फ CLI से चलाएं।');
}
$withDb = in_array('--allow-db-writes', $argv, true);
$big = in_array('--big', $argv, true);
require dirname(__DIR__) . '/includes/bootstrap.php';
require APP_ROOT . '/includes/import_service.php';

$PASS = 0;
$FAIL = 0;
$FAILED = [];
$TMP = [];
function ok(bool $c, string $label, string $detail = ''): void
{
    global $PASS, $FAIL, $FAILED;
    if ($c) {
        $PASS++;
        echo "  ✔ पास: {$label}\n";
    } else {
        $FAIL++;
        $FAILED[] = $label;
        echo "  ✘ फेल: {$label}" . ($detail !== '' ? "\n      विवरण: " . mb_substr($detail, 0, 600) : '') . "\n";
    }
}
function tmpfile_path(string $ext): string
{
    global $TMP;
    $p = tempnam(sys_get_temp_dir(), 'cpi') . '.' . $ext;
    $TMP[] = $p;
    return $p;
}
register_shutdown_function(static function () {
    global $TMP;
    foreach ($TMP as $t) {
        @unlink($t);
        @unlink(preg_replace('/\.[a-z]+$/', '', $t));
    }
});

/** हाथ से XLSX बनाएं (अलग-अलग टूल जैसी बनावट) */
function make_xlsx(string $sheetXml, ?string $sharedXml = null, array $opt = []): string
{
    $p = tmpfile_path('xlsx');
    $z = new ZipArchive();
    $z->open($p, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $z->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/></Types>');
    $z->addFromString('_rels/.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $prefix = $opt['prefix'] ?? '';
    $ns = $prefix !== '' ? "xmlns:{$prefix}=\"" . XLSX_NS_MAIN . '"' : 'xmlns="' . XLSX_NS_MAIN . '"';
    $pp = $prefix !== '' ? $prefix . ':' : '';
    $sheets = $opt['sheets'] ?? [['Parcels', 'rId1']];
    $sx = '';
    $i = 1;
    foreach ($sheets as [$nm, $rid]) {
        $sx .= "<{$pp}sheet name=\"{$nm}\" sheetId=\"" . $i++ . "\" r:id=\"{$rid}\"/>";
    }
    $z->addFromString('xl/workbook.xml', "<?xml version=\"1.0\"?><{$pp}workbook {$ns} xmlns:r=\"" . XLSX_NS_REL . "\"><{$pp}sheets>{$sx}</{$pp}sheets></{$pp}workbook>");
    $rels = '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="' . ($opt['target'] ?? 'worksheets/sheet1.xml') . '"/>';
    if (isset($opt['sheet2'])) {
        $rels .= '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/>';
        $z->addFromString('xl/worksheets/sheet2.xml', $opt['sheet2']);
    }
    if ($sharedXml !== null) {
        $rels .= '<Relationship Id="rId9" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/>';
        $z->addFromString('xl/sharedStrings.xml', $sharedXml);
    }
    $z->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $rels . '</Relationships>');
    $z->addFromString(ltrim($opt['sheet_path'] ?? 'xl/worksheets/sheet1.xml', '/'), $sheetXml);
    $z->close();
    return $p;
}
function cells_of(array $sheet): array
{
    return array_map(static fn($r) => $r['cells'], $sheet['rows']);
}
$MAXX = 30 * 1048576;
$HAS_ZIP = class_exists(ZipArchive::class);

echo "Courier Panel — XLSX/CSV/Import टेस्ट\n";

// ======================================================================
echo "\n=== 1. XLSX reader ===\n";
// ======================================================================
if (!$HAS_ZIP) {
    echo "  (PHP zip extension नहीं है: XLSX टेस्ट की जगह साफ एरर की जांच)\n";
    $err = '';
    $p = tmpfile_path('xlsx');
    file_put_contents($p, "PK\x03\x04" . str_repeat("\0", 200));
    try {
        xlsx_read($p, 100, $MAXX);
    } catch (SpreadsheetException $e) {
        $err = $e->getMessage();
    }
    ok(strpos($err, 'zip') !== false, 'zip नहीं: XLSX पढ़ने पर साफ एरर (' . $err . ')');
    $err = '';
    try {
        xlsx_write([['name' => 'x', 'rows' => [[1]]]], tmpfile_path('xlsx'));
    } catch (SpreadsheetException $e) {
        $err = $e->getMessage();
    }
    ok(strpos($err, 'zip') !== false, 'zip नहीं: XLSX बनाने पर साफ एरर');
} else {
    // a) अपना writer -> reader
    $p = tmpfile_path('xlsx');
    xlsx_write([['name' => 'Parcels', 'header' => ['awb', 'cod_amount', 'receiver_name'], 'rows' => [['A1', 1499.5, 'राम <b>&'], ['00123', 20, '😀']], 'types' => ['text', 'money', 'text']],
        ['name' => 'Instructions', 'header' => ['x'], 'rows' => [['y']]]], $p);
    $s = xlsx_read($p, 100, $MAXX);
    $c = cells_of($s);
    ok($s['sheet'] === 'Parcels' && $c[1] === [0 => 'A1', 1 => '1499.5', 2 => 'राम <b>&'] && $c[2][0] === '00123' && $c[2][2] === '😀',
        'अपनी बनाई XLSX वापस सही पढ़ी (हिंदी, emoji, 00123 जैसा टेक्स्ट, नंबर)', json_encode($c, JSON_UNESCAPED_UNICODE));

    // b) openpyxl जैसी: sharedStrings.xml नहीं, inlineStr, Excel serial date, बड़ा नंबर E+11
    $sheet = '<?xml version="1.0"?><worksheet xmlns="' . XLSX_NS_MAIN . '"><sheetData>'
        . '<row r="1"><c r="A1" t="inlineStr"><is><t>AWB No</t></is></c><c r="B1" t="inlineStr"><is><t>Booking Date</t></is></c><c r="C1" t="inlineStr"><is><t>Phone</t></is></c><c r="E1" t="inlineStr"><is><t>Weight (g)</t></is></c></row>'
        . '<row r="2"><c r="A2"><v>1.23456789012E+11</v></c><c r="B2" s="1"><v>46000</v></c><c r="C2"><v>919876543210</v></c><c r="E2"><v>750</v></c></row>'
        . '<row r="4"><c r="A4" t="str"><f>CONCAT("X","1")</f><v>X1</v></c><c r="B4" t="b"><v>1</v></c><c r="C4" t="e"><v>#N/A</v></c></row>'
        . '</sheetData></worksheet>';
    $s = xlsx_read(make_xlsx($sheet), 100, $MAXX);
    $c = $s['rows'];
    ok(($c[0]['cells'][4] ?? '') === 'Weight (g)' && !isset($c[0]['cells'][3]) && $c[1]['cells'][0] === '123456789012' && $c[1]['cells'][1] === '46000' && $c[1]['r'] === 2 && $c[2]['r'] === 4
        && $c[2]['cells'][0] === 'X1' && $c[2]['cells'][1] === 'TRUE' && !isset($c[2]['cells'][2]),
        'बिना sharedStrings.xml (openpyxl जैसी), inlineStr, 1.23E+11 -> पूरे अंक, formula string, bool, error cell, रो नंबर', json_encode($c));
    ok(n_date('46000', 'd')[0] === '2025-12-09', 'Excel serial date 46000 = 2025-12-09', (string) n_date('46000', 'd')[0]);

    // c) shared strings + rich text + x: prefix + attribute बिना namespace + r attribute नहीं
    $shared = '<?xml version="1.0"?><x:sst xmlns:x="' . XLSX_NS_MAIN . '" count="4"><x:si><x:t>awb</x:t></x:si><x:si><x:r><x:rPr><x:b/></x:rPr><x:t>Consignee </x:t></x:r><x:r><x:t>Name</x:t></x:r></x:si>'
        . '<x:si><x:t xml:space="preserve"> SF123FPL </x:t></x:si><x:si><x:r><x:t>सुरेश</x:t></x:r><x:r><x:t> कुमार</x:t></x:r><x:rPh><x:t>ignored</x:t></x:rPh></x:si></x:sst>';
    $sheet = '<?xml version="1.0"?><x:worksheet xmlns:x="' . XLSX_NS_MAIN . '"><x:sheetData>'
        . '<x:row><x:c t="s"><x:v>0</x:v></x:c><x:c t="s"><x:v>1</x:v></x:c></x:row>'
        . '<x:row><x:c t="s"><x:v>2</x:v></x:c><x:c t="s"><x:v>3</x:v></x:c></x:row></x:sheetData></x:worksheet>';
    $s = xlsx_read(make_xlsx($sheet, $shared, ['prefix' => 'x']), 100, $MAXX);
    $c = cells_of($s);
    ok($c[0] === [0 => 'awb', 1 => 'Consignee Name'] && $c[1] === [0 => ' SF123FPL ', 1 => 'सुरेश कुमार'] && $s['rows'][1]['r'] === 2,
        'shared strings, rich text, x: prefix namespace, बिना r attribute वाले cell/row', json_encode($c, JSON_UNESCAPED_UNICODE));

    // d) Instructions पहली शीट हो तब भी डेटा वाली शीट चुनी जाए, absolute target
    $s2 = '<?xml version="1.0"?><worksheet xmlns="' . XLSX_NS_MAIN . '"><sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>awb</t></is></c></row><row r="2"><c r="A2" t="inlineStr"><is><t>Z1</t></is></c></row></sheetData></worksheet>';
    $s1 = '<?xml version="1.0"?><worksheet xmlns="' . XLSX_NS_MAIN . '"><sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>help</t></is></c></row></sheetData></worksheet>';
    $s = xlsx_read(make_xlsx($s1, null, ['sheets' => [['Instructions', 'rId1'], ['Data', 'rId2']], 'sheet2' => $s2, 'target' => '/xl/worksheets/sheet1.xml']), 100, $MAXX);
    ok($s['sheet'] === 'Data' && $s['rows'][1]['cells'][0] === 'Z1', 'Instructions शीट छोड़कर डेटा शीट पढ़ी');

    // e) zip bomb
    $huge = '<?xml version="1.0"?><worksheet xmlns="' . XLSX_NS_MAIN . '"><sheetData>' . str_repeat('<row><c t="inlineStr"><is><t>AAAAAAAAAA</t></is></c></row>', 700000) . '</sheetData></worksheet>';
    $bomb = make_xlsx($huge);
    unset($huge);
    $err = '';
    try {
        xlsx_read($bomb, 100000, 5 * 1048576);
    } catch (SpreadsheetException $e) {
        $err = $e->getMessage();
    }
    ok($err !== '' && filesize($bomb) < 1048576, 'zip bomb (छोटी फाइल, अंदर ' . '~38 MB XML) रोकी गई: ' . $err, 'size=' . filesize($bomb));

    // f) DOCTYPE / entity
    $err = '';
    try {
        xlsx_read(make_xlsx('<?xml version="1.0"?><!DOCTYPE x [<!ENTITY a "aaaa">]><worksheet xmlns="' . XLSX_NS_MAIN . '"><sheetData/></worksheet>'), 100, $MAXX);
    } catch (SpreadsheetException $e) {
        $err = $e->getMessage();
    }
    ok($err !== '', 'DOCTYPE/ENTITY वाली XML रोकी गई (XXE / billion laughs)');

    // g) रो सीमा
    $rowsXml = '';
    for ($i = 1; $i <= 30; $i++) {
        $rowsXml .= "<row r=\"{$i}\"><c r=\"A{$i}\"><v>{$i}</v></c></row>";
    }
    $err = '';
    try {
        xlsx_read(make_xlsx('<?xml version="1.0"?><worksheet xmlns="' . XLSX_NS_MAIN . '"><sheetData>' . $rowsXml . '</sheetData></worksheet>'), 10, $MAXX);
    } catch (SpreadsheetException $e) {
        $err = $e->getMessage();
    }
    ok($err !== '', 'अधिकतम रो से ज्यादा पर साफ एरर');

}

// ======================================================================
echo "\n=== 2. फाइल टाइप (extension + magic bytes) ===\n";
// ======================================================================
$txt = tmpfile_path('xlsx');
file_put_contents($txt, "awb,status\nA1,Delivered\n");
$cases = [
    ['.xlsx नाम पर टेक्स्ट फाइल', $txt, 'x.xlsx', true],
    ['.csv नाम पर zip फाइल', $p, 'x.csv', true],
    ['.xls (OLE) फाइल', (static function () { $f = tmpfile_path('xls'); file_put_contents($f, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\0", 100)); return $f; })(), 'old.xlsx', true],
    ['.php extension', $txt, 'shell.php', true],
    ['.txt extension', $txt, 'a.txt', true],
    ['सही CSV', $txt, 'ok.csv', false],
    ['सही XLSX', $p, 'ok.XLSX', false],
];
foreach ($cases as [$label, $path, $name, $expectErr]) {
    $err = null;
    try {
        spreadsheet_detect($path, $name);
    } catch (SpreadsheetException $e) {
        $err = $e->getMessage();
    }
    ok(($err !== null) === $expectErr, $label . ($expectErr ? ' रोकी गई' : ' स्वीकार') . ($err ? ": {$err}" : ''));
}

// ======================================================================
echo "\n=== 3. CSV reader ===\n";
// ======================================================================
$f = tmpfile_path('csv');
file_put_contents($f, "\xEF\xBB\xBFawb;receiver_name;cod_amount\r\nA1;\"राम; कुमार\";\"1,299\"\r\n\r\nA2;\"Line \"\"quoted\"\"\";5\r\n");
$s = csv_read($f, 100);
$c = cells_of($s);
ok($c[0][0] === 'awb' && $c[1][1] === 'राम; कुमार' && $c[1][2] === '1,299' && $c[2][1] === 'Line "quoted"' && $s['rows'][2]['r'] === 4,
    'CSV: BOM, ; delimiter, quotes, खाली लाइन छोड़ी, सही रो नंबर', json_encode($c, JSON_UNESCAPED_UNICODE));
$f = tmpfile_path('csv');
file_put_contents($f, "awb\treceiver_name\nA1\tJos\xE9\n");
$c = cells_of(csv_read($f, 100));
ok($c[1][1] === 'José', 'CSV: tab delimiter + Windows-1252 encoding', json_encode($c));
$f = tmpfile_path('csv');
file_put_contents($f, "\xFF\xFE" . mb_convert_encoding("awb,receiver_name\nA1,सीमा\n", 'UTF-16LE', 'UTF-8'));
$c = cells_of(csv_read($f, 100));
ok(($c[1][1] ?? '') === 'सीमा', 'CSV: UTF-16 (Excel "Unicode Text")', json_encode($c, JSON_UNESCAPED_UNICODE));

// ======================================================================
echo "\n=== 4. Normalize ===\n";
// ======================================================================
$checks = [
    ['तारीख YYYY-MM-DD', n_date('2026-11-05', 'd')[0], '2026-11-05'],
    ['तारीख DD-MM-YYYY', n_date('05-11-2026', 'd')[0], '2026-11-05'],
    ['तारीख DD/MM/YYYY', n_date('5/11/2026', 'd')[0], '2026-11-05'],
    ['तारीख DD.MM.YY', n_date('05.11.26', 'd')[0], '2026-11-05'],
    ['तारीख 05-Nov-2026', n_date('05-Nov-2026', 'd')[0], '2026-11-05'],
    ['तारीख समय के साथ', n_date('2026-11-05 14:30:00', 'd')[0], '2026-11-05'],
    ['गलत तारीख 31-02-2026', n_date('31-02-2026', 'd')[0], null],
    ['रकम ₹1,23,456.50', n_amount('₹1,23,456.50', 'x')[0], 123456.5],
    ['रकम Rs. 500/-', n_amount('Rs. 500/-', 'x')[0], 500.0],
    ['रकम INR 99', n_amount('INR 99', 'x')[0], 99.0],
    ['रकम abc', n_amount('abc', 'x')[0], null],
    ['रकम -5', n_amount('-5', 'x')[0], null],
    ['मोबाइल +91 98765-43210', n_mobile('+91 98765-43210')[0], '9876543210'],
    ['मोबाइल 09876543210', n_mobile('09876543210')[0], '9876543210'],
    ['मोबाइल 919876543210 (Excel नंबर)', n_mobile('919876543210')[0], '9876543210'],
    ['मोबाइल 12345', n_mobile('12345')[0], null],
    ['मोबाइल 1.23E+11', n_mobile('1.23E+11')[0], null],
    ['पिनकोड 302 001', n_pincode('302 001')[0], '302001'],
    ['पिनकोड 302001.0', n_pincode('302001.0')[0], '302001'],
    ['पिनकोड 012345', n_pincode('012345')[0], null],
    ['वेट 500g', n_weight_kg('500g')[0], 0.5],
    ['वेट 1.2kg', n_weight_kg('1.2kg')[0], 1.2],
    ['वेट 1,5 kgs', n_weight_kg('1,5 kgs')[0], 1.5],
    ['वेट ग्राम कॉलम 750', n_weight_g('750')[0], 0.75],
    ['वेट -1', n_weight_kg('-1')[0], null],
    ['कोरियर shadowfax', n_courier('shadowfax')[0], 'Shadowfax'],
    ['कोरियर BLUE DART', n_courier('BLUE DART')[0], 'Blue Dart'],
    ['कोरियर xpress-bees', n_courier('xpress-bees')[0], 'Xpressbees'],
    ['कोरियर अनजान "speedy cargo"', n_courier('speedy cargo')[0], 'Speedy Cargo'],
    ['पेमेंट cash on delivery', n_payment('cash on delivery')[0], 'COD'],
    ['पेमेंट PPD', n_payment('PPD')[0], 'Prepaid'],
    ['पेमेंट C.O.D.', n_payment('C.O.D.')[0], 'COD'],
    ['टाइप b2b', n_shipment('b2b')[0], 'B2B'],
    ['स्टेटस out for delivery', n_status('Out For Delivery')[0], 'In-Transit'],
    ['स्टेटस RTO Delivered', n_status('RTO Delivered')[0], 'RTO'],
    ['स्टेटस RTO-In Transit', n_status('RTO-In Transit')[0], 'RTO'],
    ['स्टेटस returned', n_status('returned')[0], 'RTO'],
    ['स्टेटस picked up', n_status('Picked Up')[0], 'In-Transit'],
    ['स्टेटस manifested', n_status('Manifested')[0], 'Booked'],
    ['स्टेटस pickup pending', n_status('Pickup Pending')[0], 'Booked'],
    ['स्टेटस delivered', n_status('delivered')[0], 'Delivered'],
    ['स्टेटस undelivered (NDR)', n_status('Undelivered')[0], 'In-Transit'],
    ['स्टेटस अनजान', n_status('cancelled maybe')[0], null],
    ['sci_to_plain 1.23456789012E+11', sci_to_plain('1.23456789012E+11'), '123456789012'],
    ['sci_to_plain 9.87654321E+9', sci_to_plain('9.87654321E+9'), '9876543210'],
    ['sci_to_plain 1.5E-3', sci_to_plain('1.5E-3'), '0.0015'],
    ['हेडर "AWB No."', canonical_field('AWB No.'), 'awb'],
    ['हेडर "Tracking Number"', canonical_field('Tracking Number'), 'awb'],
    ['हेडर "Consignee Name"', canonical_field('Consignee Name'), 'receiver_name'],
    ['हेडर "Weight (g)"', canonical_field('Weight (g)'), 'actual_weight_g'],
    ['हेडर "Weight (KG)"', canonical_field('Weight (KG)'), 'actual_weight'],
    ['हेडर "Pin Code"', canonical_field('Pin Code'), 'receiver_pincode'],
    ['हेडर "Freight"', canonical_field('Freight'), 'delivery_charge'],
    ['हेडर "COD Fee"', canonical_field('COD Fee'), 'other_charge'],
    ['हेडर "actual_weight_kg"', canonical_field('actual_weight_kg'), 'actual_weight'],
    ['हेडर अनजान', canonical_field('Seller GSTIN'), null],
];
foreach ($checks as [$label, $got, $exp]) {
    ok($got === $exp, $label . ' -> ' . var_export($exp, true), 'मिला: ' . var_export($got, true));
}

// ======================================================================
if (!$withDb) {
    echo "\n(DB वाला import टेस्ट छोड़ा गया — चलाने के लिए --allow-db-writes दें)\n";
} else {
    echo "\n=== 5. Excel import (DB) ===\n";
    require_once APP_ROOT . '/includes/accounting.php';
    $sfx = strtoupper(bin2hex(random_bytes(3)));
    $pfx = 'IMP' . $sfx;
    $ids = [];
    $cleanup = static function () use (&$ids, $pfx): void {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        $in = $ids ? implode(',', array_map('intval', $ids)) : '0';
        q("DELETE FROM parcels WHERE awb LIKE ? OR customer_id IN ({$in})", [$pfx . '%']);
        q("DELETE FROM audit_log WHERE customer_id IN ({$in}) OR entity_ref LIKE ?", [$pfx . '%']);
        q("DELETE FROM users WHERE id IN ({$in}) AND role = 'customer'");
        echo "  (सफाई: import टेस्ट का डेटा हटाया)\n";
    };
    register_shutdown_function($cleanup);
    foreach (['A', 'B'] as $L) {
        q("INSERT INTO users (role, customer_code, name, username, password_hash, must_change_password, is_active) VALUES ('customer', ?, ?, ?, ?, 0, 1)",
            ['I' . $L . $sfx, 'Import ' . $L, 'imp_' . strtolower($sfx) . '_' . strtolower($L), password_hash('x1234567', PASSWORD_DEFAULT)]);
        $ids[$L] = (int) db()->lastInsertId();
    }
    $codeA = 'IA' . $sfx;
    $codeB = 'IB' . $sfx;
    $d5 = date('Y-m-d', strtotime('-5 days'));
    $d2 = date('d-m-Y', strtotime('-2 days'));
    set_actor('admin', null, 'import-test');

    // पहला फाइल: कोरियर वाले हेडर, नए पार्सल, एरर
    $hdr = ['Booking Date', 'AWB No', 'Client Code', 'Consignee Name', 'Phone', 'Pin Code', 'Courier Name', 'Payment Mode', 'COD Amount', 'Status', 'Weight (g)',
        'Length', 'Width', 'Height', 'Freight', 'COD Fee', 'Other Charges', 'Seller GSTIN'];
    $rows = [
        [$d5, $pfx . '001', $codeA, 'Ravi', '+91 98765 11111', '302001', 'delhivery', 'cod', '₹1,500', 'manifested', '600', 30, 20, 10, 'Rs 70', 30, 5, 'X'],
        [$d5, $pfx . '002', '', 'Default Cust', '9876522222', '110001', 'dtdc', 'prepaid', '', 'in transit', '1200', '', '', '', 80, '', '', ''],
        [$d5, $pfx . '003', (string) $ids['B'], 'Wrong code is id', '9876533333', '110001', 'dtdc', 'prepaid', '', 'booked', '500', '', '', '', 50, '', '', ''],
        [$d5, 'bad awb', $codeA, 'X', '123', '0000', 'dtdc', 'credit', 'abc', 'zzz', '-5', '', '', '', '', '', '', ''],
        ['', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', ''],
        [46000, $pfx . '004', $codeB, 'Serial Date', '9876544444', '400001', 'Ekart', 'Prepaid', '', 'Delivered', '900', '', '', '', 60, '', '', ''],
    ];
    if ($HAS_ZIP) {
        $f1 = tmpfile_path('xlsx');
        xlsx_write([['name' => 'Sheet1', 'header' => $hdr, 'rows' => $rows]], $f1);
        $rep = import_run($f1, 'xlsx', 'courier_mis.xlsx', ['default_customer_id' => $ids['A']]);
    } else {
        $f1 = tmpfile_path('csv');
        $fh = fopen($f1, 'wb');
        fputcsv($fh, $hdr, ',', '"', '');
        foreach ($rows as $rr) {
            fputcsv($fh, array_map('strval', $rr), ',', '"', '');
        }
        fclose($fh);
        $rep = import_run($f1, 'csv', 'courier_mis.xlsx', ['default_customer_id' => $ids['A']]);
    }
    $errRows = array_column($rep['errors'], 'row');
    $row4 = array_values(array_filter($rep['errors'], static fn($e) => $e['row'] === 5))[0] ?? ['messages' => []];
    ok($rep['inserted'] === 3 && $rep['failed'] === 2 && $rep['total'] === 5 && $errRows === [4, 5], 'रिपोर्ट: 3 नए, 2 एरर, खाली रो छोड़ी, सही रो नंबर', json_encode($rep, JSON_UNESCAPED_UNICODE));
    ok(count($row4['messages']) >= 6, 'एक रो की सभी गलतियां एक साथ (' . count($row4['messages']) . ')', json_encode($row4, JSON_UNESCAPED_UNICODE));
    ok(in_array('Seller GSTIN', $rep['unknown_columns'], true), 'न पहचाना कॉलम रिपोर्ट में: Seller GSTIN', json_encode($rep['unknown_columns']));
    $e3 = array_values(array_filter($rep['errors'], static fn($e) => $e['row'] === 4))[0]['messages'][0] ?? '';
    ok(strpos($e3, 'customer_code') !== false, 'customer_code में अंदरूनी id लिखा = एरर (दूसरे कस्टमर में नहीं गया)', $e3);
    $r1 = q_one('SELECT * FROM parcels WHERE awb = ?', [$pfx . '001']);
    ok($r1 && (int) $r1['customer_id'] === $ids['A'] && $r1['courier'] === 'Delhivery' && $r1['receiver_mobile'] === '9876511111' && num_in($r1['cod_amount']) === '1,500.00'
        && (float) $r1['other_charge'] === 35.0 && (float) $r1['actual_weight'] === 0.6 && $r1['status'] === 'Booked' && $r1['source'] === 'import',
        'कोरियर हेडर से सही वैल्यू (COD Fee + Other जुड़े, ग्राम -> kg, +91 हटाया)', json_encode($r1, JSON_UNESCAPED_UNICODE));
    $r2 = q_one('SELECT * FROM parcels WHERE awb = ?', [$pfx . '002']);
    ok($r2 && (int) $r2['customer_id'] === $ids['A'], 'खाली customer_code वाली रो डिफ़ॉल्ट कस्टमर में गई');
    $r4 = q_one('SELECT * FROM parcels WHERE awb = ?', [$pfx . '004']);
    ok($r4 && $r4['booking_date'] === '2025-12-09' && (int) $r4['customer_id'] === $ids['B'] && $r4['delivered_at'] === today(),
        'Excel serial तारीख (46000) से booking_date, नया Delivered बिना तारीख = आज', json_encode($r4));
    $aud = q_one("SELECT * FROM audit_log WHERE entity='parcel' AND entity_ref = ? ORDER BY id DESC LIMIT 1", [$pfx . '001']);
    ok($aud && $aud['source'] === 'import' && strpos((string) $aud['note'], 'courier_mis.xlsx') !== false && strpos((string) $aud['note'], 'रो 2') !== false,
        'audit में फाइल का नाम और रो नंबर', json_encode($aud, JSON_UNESCAPED_UNICODE));

    // दूसरी फाइल (CSV): सिर्फ awb + status (+ status_date), खाली सेल = पुरानी वैल्यू, कस्टमर नहीं बदलता
    $f2 = tmpfile_path('csv');
    file_put_contents($f2, "\xEF\xBB\xBFTracking Number,Current Status,Status Date,Consignee Name,Client Code\n"
        . "{$pfx}001,Delivered,{$d2},,\n"
        . "{$pfx}002,RTO Delivered,,,{$codeB}\n"
        . "{$pfx}001,Delivered,{$d2},,\n"
        . "{$pfx}999,Delivered,,,\n");
    $rep = import_run($f2, 'csv', 'status.csv', ['mode' => 'upsert']);
    $r1 = q_one('SELECT * FROM parcels WHERE awb = ?', [$pfx . '001']);
    $r2 = q_one('SELECT * FROM parcels WHERE awb = ?', [$pfx . '002']);
    ok($rep['updated'] === 1 && $rep['unchanged'] === 1 && $rep['failed'] === 2, 'सिर्फ awb+status वाली शीट: 1 अपडेट, 1 बिना बदलाव, 2 एरर', json_encode($rep, JSON_UNESCAPED_UNICODE));
    ok($r1['status'] === 'Delivered' && $r1['delivered_at'] === date('Y-m-d', strtotime('-2 days')) && $r1['receiver_name'] === 'Ravi',
        'status_date से delivered_at, खाली सेल से नाम नहीं मिटा', json_encode($r1, JSON_UNESCAPED_UNICODE));
    ok($r2['status'] === 'In-Transit' && (int) $r2['customer_id'] === $ids['A'], 'दूसरे कस्टमर का code देने पर अपडेट नहीं (कस्टमर नहीं बदला)', json_encode($r2));

    // mode=create / update
    $rep = import_run($f2, 'csv', 'status.csv', ['mode' => 'create']);
    ok($rep['inserted'] === 0 && $rep['failed'] === 4, 'तरीका "सिर्फ नए": मौजूदा AWB पर एरर');
    $f3 = tmpfile_path('csv');
    file_put_contents($f3, "awb,status\n{$pfx}NEW1,Booked\n");
    $rep = import_run($f3, 'csv', 'x.csv', ['mode' => 'update']);
    ok($rep['failed'] === 1 && strpos(json_encode($rep['errors'], JSON_UNESCAPED_UNICODE), 'नहीं मिला') !== false, 'तरीका "सिर्फ अपडेट": नया AWB पर एरर');
    $f4 = tmpfile_path('csv');
    file_put_contents($f4, "name,city\nA,B\n");
    $rep = import_run($f4, 'csv', 'x.csv');
    ok($rep['fatal'] !== null && strpos($rep['fatal'], 'awb') !== false, 'awb कॉलम न हो तो साफ एरर');

    // टेम्पलेट खुद import हो सके
    if ($HAS_ZIP) {
    $tpl = tmpfile_path('xlsx');
    $sample = import_sample_rows();
    foreach ($sample as &$sr) {
        $sr[2] = $pfx . 'T' . substr($sr[2], -1);
        $sr[3] = $codeA;
    }
    unset($sr);
    xlsx_write([['name' => 'Parcels', 'header' => array_keys(IMPORT_TEMPLATE_COLUMNS), 'rows' => $sample], ['name' => 'Instructions', 'header' => ['a'], 'rows' => [['b']]]], $tpl);
    $rep = import_run($tpl, 'xlsx', 'template.xlsx');
    $t3 = q_one('SELECT * FROM parcels WHERE awb = ?', [$pfx . 'T3']);
    ok($rep['inserted'] === 3 && $rep['failed'] === 0 && !$rep['unknown_columns'], 'सैंपल टेम्पलेट की उदाहरण रो बिना एरर import', json_encode($rep, JSON_UNESCAPED_UNICODE));
    ok($t3 && (int) $t3['vol_divisor'] === 4500 && $t3['shipment_type'] === 'B2B' && $t3['status'] === 'RTO' && $t3['weight_basis'] === 'Volumetric',
        'टेम्पलेट रो 3: B2B, custom डिवाइजर 4500, RTO, Volumetric', json_encode($t3));
    }
    $cleanup();
}

// ======================================================================
// 6. बड़ी फाइल (5000 रो) — --allow-db-writes --big
// ======================================================================
if ($withDb && $big) {
    echo "\n=== 6. बड़ी फाइल: 5000 रो (memory_limit=" . ini_get('memory_limit') . ") ===\n";
    $bsfx = strtoupper(bin2hex(random_bytes(3)));
    $bpfx = 'BIG' . $bsfx;
    q("INSERT INTO users (role, customer_code, name, username, password_hash, must_change_password, is_active) VALUES ('customer', ?, 'Big Import', ?, 'x', 0, 1)",
        ['BG' . $bsfx, 'big_' . strtolower($bsfx)]);
    $bid = (int) db()->lastInsertId();
    $bigClean = static function () use ($bid, $bpfx): void {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        q('DELETE FROM parcels WHERE customer_id = ? OR awb LIKE ?', [$bid, $bpfx . '%']);
        q('DELETE FROM audit_log WHERE customer_id = ? OR entity_ref LIKE ?', [$bid, $bpfx . '%']);
        q("DELETE FROM users WHERE id = ? AND role = 'customer'", [$bid]);
        echo "  (सफाई: बड़ी फाइल का डेटा हटाया)\n";
    };
    register_shutdown_function($bigClean);
    set_actor('admin', null, 'big-import-test');
    $hdr = array_keys(IMPORT_TEMPLATE_COLUMNS);
    $mk = static function (int $n, string $tag) use ($bpfx, $bsfx): array {
        $rows = [];
        $couriers = ['Delhivery', 'Blue Dart', 'DTDC', 'Ekart', 'Xpressbees', 'Shadowfax', 'Ecom Express'];
        for ($i = 0; $i < $n; $i++) {
            $cod = $i % 3 !== 0;
            $rows[] = [date('Y-m-d', strtotime('-' . ($i % 60 + 5) . ' days')), 'O' . $i, $bpfx . $tag . str_pad((string) $i, 5, '0', STR_PAD_LEFT), 'BG' . $bsfx,
                'नाम ' . $i, '98' . str_pad((string) ($i % 100000000), 8, '0', STR_PAD_LEFT), 'Jaipur', '302001', $couriers[$i % 7], $i % 5 ? 'B2C' : 'B2B',
                $cod ? 'COD' : 'Prepaid', $cod ? 100 + $i : '', ['Booked', 'In-Transit', 'Delivered', 'RTO'][$i % 4], '', 0.5 + ($i % 10) / 10,
                10 + $i % 30, 10, 10, '', 50 + $i % 40, 40, $cod ? 25 : 0, ''];
        }
        return $rows;
    };
    $formats = $HAS_ZIP ? ['xlsx', 'csv'] : ['csv'];
    foreach ($formats as $fmt) {
        $rows = $mk(5000, strtoupper($fmt[0]));
        $path = tmpfile_path($fmt);
        if ($fmt === 'xlsx') {
            xlsx_write([['name' => 'Parcels', 'header' => $hdr, 'rows' => $rows]], $path);
        } else {
            $fh = fopen($path, 'wb');
            fwrite($fh, "\xEF\xBB\xBF");
            fputcsv($fh, $hdr, ',', '"', '');
            foreach ($rows as $rr) {
                fputcsv($fh, array_map('strval', $rr), ',', '"', '');
            }
            fclose($fh);
        }
        unset($rows);
        $size = round(filesize($path) / 1024);
        memory_reset_peak_usage_compat();
        $t0 = microtime(true);
        $rep = import_run($path, $fmt, "big.{$fmt}");
        $t1 = round(microtime(true) - $t0, 1);
        $mem = round(memory_get_peak_usage(true) / 1048576);
        ok($rep['inserted'] === 5000 && $rep['failed'] === 0, "{$fmt}: 5000 नए पार्सल ({$size} KB फाइल, {$t1} सेकंड, peak memory {$mem} MB)",
            json_encode(array_slice($rep['errors'], 0, 3), JSON_UNESCAPED_UNICODE));
        $t0 = microtime(true);
        $rep = import_run($path, $fmt, "big.{$fmt}");
        $t2 = round(microtime(true) - $t0, 1);
        ok($rep['unchanged'] === 5000 && $rep['inserted'] === 0, "{$fmt}: वही फाइल दोबारा = 5000 बिना बदलाव ({$t2} सेकंड)");
    }
    $over = tmpfile_path('csv');
    $fh = fopen($over, 'wb');
    fputcsv($fh, ['awb', 'status'], ',', '"', '');
    for ($i = 0; $i <= 5000; $i++) {
        fputcsv($fh, [$bpfx . 'X' . $i, 'Booked'], ',', '"', '');
    }
    fclose($fh);
    $err = '';
    try {
        $rep = import_run($over, 'csv', 'over.csv');
        $err = (string) $rep['fatal'];
    } catch (SpreadsheetException $e) {
        $err = $e->getMessage();
    }
    ok(strpos($err, '5000') !== false, '5001 रो वाली फाइल पर साफ सीमा वाला एरर: ' . $err);
    ok((int) q_val('SELECT COUNT(*) FROM parcels WHERE customer_id = ?', [$bid]) === 5000 * count($formats), 'DB में ठीक उतने ही पार्सल (कोई डुप्लीकेट नहीं)');
    $bigClean();
}

/** PHP 8.2 से पहले memory_reset_peak_usage नहीं है */
function memory_reset_peak_usage_compat(): void
{
    if (function_exists('memory_reset_peak_usage')) {
        memory_reset_peak_usage();
    }
}

echo "\n==============================\nकुल: {$PASS} पास, {$FAIL} फेल\n";
if ($FAIL) {
    echo "फेल टेस्ट:\n - " . implode("\n - ", $FAILED) . "\n";
}
exit($FAIL ? 1 : 0);
