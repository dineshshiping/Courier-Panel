<?php
/** एडमिन: किसी कस्टमर का लाइव बैलेंस (पेमेंट फॉर्म में कस्टमर चुनते ही) */
declare(strict_types=1);
require dirname(__DIR__) . '/includes/bootstrap.php';
require APP_ROOT . '/includes/accounting.php';
require APP_ROOT . '/includes/parcel_service.php';

require_login('admin');
$cid = get_int('customer_id');
$c = $cid > 0 ? find_customer_by_id($cid) : null;
if (!$c) {
    json_out(['status' => 'error', 'message' => 'कस्टमर नहीं मिला।'], 404);
}
$s = account_summary($cid);
json_out([
    'status' => 'ok',
    'customer' => ['id' => (int) $c['id'], 'code' => $c['customer_code'], 'name' => $c['name']],
    'cod_delivered' => $s['cod_delivered'],
    'charges' => $s['charges'],
    'paid_net' => $s['paid_net'],
    'net' => $s['net'],
    'label' => balance_label($s['net']),
    'text' => sprintf('COD %s − चार्ज %s − दिया %s = %s', inr($s['cod_delivered']), inr($s['charges']), inr($s['paid_net']), inr($s['net'])),
]);
