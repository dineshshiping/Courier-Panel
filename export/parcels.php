<?php
/**
 * पार्सल export (Excel + Summary शीट / CSV) — वही फिल्टर जो लिस्ट में।
 * कस्टमर को सिर्फ उसके पार्सल (customer_id session से)।
 */
declare(strict_types=1);
require dirname(__DIR__) . '/includes/bootstrap.php';
require APP_ROOT . '/includes/accounting.php';
require APP_ROOT . '/includes/spreadsheet.php';

$user = require_login();
$isAdmin = $user['role'] === 'admin';
$format = get_str('format') === 'csv' ? 'csv' : 'xlsx';
$f = parcel_filters($_GET, $user);
[$where, $params] = parcel_where($f, $user);
$totals = parcel_totals($where, $params);
$maxXlsx = 50000;

$header = ['booking_date', 'awb', 'order_id'];
if ($isAdmin) {
    array_push($header, 'customer_code', 'customer_name');
}
array_push($header, 'receiver_name', 'receiver_mobile', 'receiver_city', 'receiver_pincode', 'courier', 'shipment_type', 'payment_type',
    'cod_amount', 'status', 'status_date', 'actual_weight_kg', 'length_cm', 'width_cm', 'height_cm', 'vol_divisor', 'volumetric_weight_kg',
    'charged_weight_kg', 'weight_basis', 'delivery_charge', 'rto_charge', 'other_charge', 'total_charge', 'remarks');

$toRow = static function (array $r) use ($isAdmin): array {
    $row = [$r['booking_date'], $r['awb'], (string) $r['order_id']];
    if ($isAdmin) {
        array_push($row, $r['customer_code'], $r['customer_name']);
    }
    $statusDate = $r['status'] === 'Delivered' ? $r['delivered_at'] : ($r['status'] === 'RTO' ? $r['rto_at'] : '');
    array_push($row, (string) $r['receiver_name'], (string) $r['receiver_mobile'], (string) $r['receiver_city'], (string) $r['receiver_pincode'],
        $r['courier'], $r['shipment_type'], $r['payment_type'], (float) $r['cod_amount'], $r['status'], (string) $statusDate,
        (float) $r['actual_weight'], (float) $r['length_cm'], (float) $r['width_cm'], (float) $r['height_cm'], (int) $r['vol_divisor'],
        (float) $r['volumetric_weight'], (float) $r['charged_weight'], basis_label($r['weight_basis']),
        (float) $r['delivery_charge'], (float) $r['rto_charge'], (float) $r['other_charge'], (float) $r['total_charge'], (string) $r['remarks']);
    return $row;
};

$sql = parcel_select_sql() . " WHERE {$where} ORDER BY p.booking_date DESC, p.id DESC";
$fileBase = 'parcels_' . ($isAdmin ? '' : $user['customer_code'] . '_') . date('Ymd_His');

if ($format === 'csv') {
    // बड़ी फाइल के लिए unbuffered: एक-एक रो पढ़कर भेजें
    db()->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    $st = db()->prepare($sql);
    $st->execute($params);
    $gen = (static function () use ($st, $toRow) {
        while ($r = $st->fetch()) {
            yield $toRow($r);
        }
    })();
    csv_send($fileBase . '.csv', $header, $gen);
}

$rows = [];
$st = q($sql . ' LIMIT ' . ($maxXlsx + 1), $params);
while ($r = $st->fetch()) {
    $rows[] = $toRow($r);
}
$truncated = count($rows) > $maxXlsx;
if ($truncated) {
    array_pop($rows);
}

$types = [];
foreach ($header as $h) {
    $types[] = in_array($h, ['cod_amount', 'delivery_charge', 'rto_charge', 'other_charge', 'total_charge'], true) ? 'money'
        : (strpos($h, 'weight_kg') !== false ? 'weight' : 'text');
}

// Summary शीट
$fl = [];
$fl[] = ['रिपोर्ट', 'पार्सल लिस्ट'];
$fl[] = ['बनाई गई', date('d-m-Y h:i A')];
$fl[] = ['यूजर', $user['name'] . ($isAdmin ? ' (एडमिन)' : ' (' . $user['customer_code'] . ')')];
if ($isAdmin && $f['customer_id']) {
    $c = q_one('SELECT customer_code, name FROM users WHERE id = ?', [$f['customer_id']]);
    $fl[] = ['कस्टमर', $c ? $c['customer_code'] . ' - ' . $c['name'] : ''];
}
$labels = ['q' => 'सर्च', 'from' => 'तारीख से', 'to' => 'तारीख तक', 'courier' => 'कोरियर', 'shipment_type' => 'B2B/B2C', 'status' => 'स्टेटस',
    'payment_type' => 'पेमेंट टाइप', 'weight_basis' => 'वेट बेसिस'];
foreach ($labels as $k => $lbl) {
    if ($f[$k] !== '') {
        $fl[] = ['फिल्टर: ' . $lbl, $f[$k]];
    }
}
$fl[] = ['', ''];
$fl[] = ['कुल पार्सल', $totals['count']];
$fl[] = ['कुल COD (सभी)', $totals['cod_total']];
$fl[] = ['डिलीवर हुआ COD', $totals['cod_delivered']];
$fl[] = ['कुल कोरियर चार्ज (delivery + other + RTO पार्सल का rto)', $totals['charges']];
$fl[] = ['कुल Charged Weight (kg)', $totals['weight']];
if ($truncated) {
    $fl[] = ['ध्यान दें', "Excel में सिर्फ पहले {$maxXlsx} पार्सल हैं। पूरा डेटा CSV से डाउनलोड करें।"];
}

xlsx_send($fileBase . '.xlsx', [
    ['name' => 'Parcels', 'header' => $header, 'rows' => $rows, 'types' => $types],
    ['name' => 'Summary', 'header' => ['विवरण', 'वैल्यू'], 'rows' => $fl, 'types' => ['text', 'money'], 'widths' => [55, 30]],
]);
