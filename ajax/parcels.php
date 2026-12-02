<?php
/**
 * पार्सल लिस्ट JSON (AJAX)। कस्टमर को सिर्फ उसके पार्सल (customer_id session से, request से कभी नहीं)।
 */
declare(strict_types=1);
require dirname(__DIR__) . '/includes/bootstrap.php';
require APP_ROOT . '/includes/accounting.php';

$user = require_login();
$isAdmin = $user['role'] === 'admin';
$f = parcel_filters($_GET, $user);
[$where, $params] = parcel_where($f, $user);

$totals = parcel_totals($where, $params);
$per = (int) get_str('per_page', '50');
if (!in_array($per, [25, 50, 100, 200], true)) {
    $per = 50;
}
$pg = paginate($totals['count'], max(1, get_int('page', 1)), $per);

$rows = q_all(
    parcel_select_sql() . " WHERE {$where} ORDER BY p.booking_date DESC, p.id DESC LIMIT {$pg['per']} OFFSET {$pg['offset']}",
    $params
);

$out = [];
foreach ($rows as $r) {
    $item = [
        'id' => $isAdmin ? (int) $r['id'] : null,
        'booking_date' => fmt_date($r['booking_date']),
        'awb' => $r['awb'],
        'order_id' => (string) $r['order_id'],
        'receiver_name' => (string) $r['receiver_name'],
        'receiver_mobile' => (string) $r['receiver_mobile'],
        'receiver_city' => (string) $r['receiver_city'],
        'receiver_pincode' => (string) $r['receiver_pincode'],
        'courier' => $r['courier'],
        'shipment_type' => $r['shipment_type'],
        'payment_type' => $r['payment_type'],
        'cod_amount' => (float) $r['cod_amount'],
        'status' => $r['status'],
        'status_date' => fmt_date($r['status'] === 'Delivered' ? $r['delivered_at'] : ($r['status'] === 'RTO' ? $r['rto_at'] : null)),
        'actual_weight' => (float) $r['actual_weight'],
        'volumetric_weight' => (float) $r['volumetric_weight'],
        'charged_weight' => (float) $r['charged_weight'],
        'weight_basis' => $r['weight_basis'],
        'basis_label' => basis_label($r['weight_basis']),
        'delivery_charge' => (float) $r['delivery_charge'],
        'rto_charge' => (float) $r['rto_charge'],
        'other_charge' => (float) $r['other_charge'],
        'total_charge' => (float) $r['total_charge'],
        'remarks' => (string) $r['remarks'],
    ];
    if ($isAdmin) {
        $item['customer_code'] = $r['customer_code'];
        $item['customer_name'] = $r['customer_name'];
        $item['company_name'] = (string) $r['company_name'];
    }
    $out[] = $item;
}

json_out([
    'status' => 'ok',
    'rows' => $out,
    'totals' => $totals,
    'page' => $pg['page'],
    'pages' => $pg['pages'],
    'per_page' => $pg['per'],
    'q' => $f['q'],
]);
