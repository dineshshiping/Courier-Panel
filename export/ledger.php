<?php
/**
 * लेजर export (Excel + Summary शीट / CSV), वही तारीख और कैटेगरी फिल्टर।
 * कस्टमर: customer_id session से; एडमिन: ?customer_id=
 */
declare(strict_types=1);
require dirname(__DIR__) . '/includes/bootstrap.php';
require APP_ROOT . '/includes/accounting.php';
require APP_ROOT . '/includes/parcel_service.php';
require APP_ROOT . '/includes/spreadsheet.php';

$user = require_login();
if ($user['role'] === 'admin') {
    $cust = find_customer_by_id(get_int('customer_id'));
    if (!$cust) {
        not_found('कस्टमर नहीं मिला।');
    }
} else {
    $cust = $user;
}
$format = get_str('format') === 'csv' ? 'csv' : 'xlsx';
$lf = ledger_filters($_GET);
$L = ledger((int) $cust['id'], $lf['from'], $lf['to'], $lf['category']);

$header = ['तारीख', 'कैटेगरी', 'AWB / Ref', 'विवरण', 'Credit', 'Debit', 'बैलेंस'];
$rows = [[$lf['from'] ?: '', 'Opening बैलेंस', '', '', null, null, $L['opening']]];
foreach ($L['rows'] as $r) {
    $rows[] = [$r['d'], $r['cat_label'], (string) $r['ref'], (string) $r['descr'], $r['credit'] > 0 ? $r['credit'] : null, $r['debit'] > 0 ? $r['debit'] : null, $r['balance']];
}
$rows[] = ['', 'कुल / Closing', '', '', $L['filtered_credit'], $L['filtered_debit'], $L['closing']];
$fileBase = 'ledger_' . $cust['customer_code'] . '_' . date('Ymd_His');

if ($format === 'csv') {
    csv_send($fileBase . '.csv', $header, array_map(static fn($r) => array_map(static fn($v) => $v ?? '', $r), $rows));
}

$sum = [
    ['कस्टमर', $cust['customer_code'] . ' - ' . $cust['name'] . ($cust['company_name'] ? ' (' . $cust['company_name'] . ')' : '')],
    ['अवधि', ($lf['from'] ? fmt_date($lf['from']) : 'शुरू से') . ' — ' . ($lf['to'] ? fmt_date($lf['to']) : 'आज तक')],
    ['कैटेगरी फिल्टर', $lf['category'] ? LEDGER_CATEGORIES[$lf['category']] . ' (बैलेंस सभी एंट्री मिलाकर)' : 'सभी'],
    ['बनाई गई', date('d-m-Y h:i A')],
    ['', ''],
    ['Opening बैलेंस', $L['opening']],
    ['Credit (जमा)', $L['credit']],
    ['Debit (नामे)', $L['debit']],
    ['Closing बैलेंस', $L['closing']],
    ['स्थिति', balance_label($L['closing'])],
    ['', ''],
];
foreach ($L['cats'] as $c) {
    $sum[] = [$c['label'] . ' — गिनती', $c['count']];
    $sum[] = [$c['label'] . ' — Credit', $c['credit']];
    $sum[] = [$c['label'] . ' — Debit', $c['debit']];
}

xlsx_send($fileBase . '.xlsx', [
    ['name' => 'Ledger', 'header' => $header, 'rows' => $rows, 'types' => ['text', 'text', 'text', 'text', 'money', 'money', 'money'],
        'widths' => [12, 16, 20, 55, 14, 14, 16], 'bold_rows' => [0, count($rows) - 1]],
    ['name' => 'Summary', 'header' => ['विवरण', 'वैल्यू'], 'rows' => $sum, 'types' => ['text', 'money'], 'widths' => [40, 50]],
]);
