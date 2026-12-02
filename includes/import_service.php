<?php
/**
 * Excel/CSV से पार्सल इम्पोर्ट: हेडर पहचानना, हर रो को parcel_save() से सेव करना, रिपोर्ट बनाना।
 */
declare(strict_types=1);

require_once __DIR__ . '/parcel_service.php';
require_once __DIR__ . '/spreadsheet.php';

/** टेम्पलेट के कॉलम (क्रम में) और उनका विवरण */
const IMPORT_TEMPLATE_COLUMNS = [
    'booking_date' => 'बुकिंग की तारीख (YYYY-MM-DD या DD-MM-YYYY)। खाली = आज (सिर्फ नए पार्सल में)',
    'order_id' => 'आपका ऑर्डर नंबर (वैकल्पिक)',
    'awb' => 'AWB / Tracking नंबर — जरूरी। यही पार्सल की पहचान है। मौजूदा AWB = अपडेट',
    'customer_code' => 'कस्टमर कोड (जैसे C0001)। नए पार्सल में जरूरी, या फॉर्म में "डिफ़ॉल्ट कस्टमर" चुनें',
    'receiver_name' => 'प्राप्तकर्ता का नाम',
    'receiver_mobile' => 'मोबाइल (10 अंक; +91/0 अपने-आप हटेगा)',
    'receiver_city' => 'शहर',
    'receiver_pincode' => 'पिनकोड (6 अंक)',
    'courier' => 'कोरियर कंपनी (Delhivery, Blue Dart, DTDC...) — नए पार्सल में जरूरी',
    'shipment_type' => 'B2C या B2B (खाली = B2C)',
    'payment_type' => 'Prepaid या COD (खाली = Prepaid)',
    'cod_amount' => 'COD रकम (COD में जरूरी; ₹ / Rs / कॉमा चलेंगे)',
    'status' => 'Booked / In-Transit / Delivered / RTO (delivered, out for delivery, RTO Delivered भी चलेंगे)',
    'status_date' => 'Delivered/RTO होने की तारीख (खाली = स्टेटस अभी बदला तो आज)',
    'actual_weight_kg' => 'असली वजन kg में (500g या 1.2kg भी लिख सकते हैं)',
    'length_cm' => 'लंबाई (cm)',
    'width_cm' => 'चौड़ाई (cm)',
    'height_cm' => 'ऊंचाई (cm)',
    'vol_divisor' => 'वॉल्यूमैट्रिक डिवाइजर (खाली = सेटिंग वाला, B2C/B2B अलग)',
    'delivery_charge' => 'डिलीवरी / Freight चार्ज',
    'rto_charge' => 'RTO चार्ज (सिर्फ RTO पार्सल पर हिसाब में जुड़ता है)',
    'other_charge' => 'दूसरे चार्ज (COD Fee आदि)',
    'remarks' => 'टिप्पणी',
];

/**
 * @param array $opts default_customer_id, mode (upsert|create|update)
 * @return array रिपोर्ट
 */
function import_run(string $path, string $type, string $originalName, array $opts = []): array
{
    if (function_exists('set_time_limit')) {
        @set_time_limit(600);
    }
    $maxRows = (int) config('import.max_rows', 5000);
    $maxXml = (int) config('import.max_xml_mb', 30) * 1048576;
    $sheet = spreadsheet_read($path, $type, $maxRows, $maxXml);
    $rows = $sheet['rows'];

    $report = [
        'file' => $originalName,
        'sheet' => $sheet['sheet'],
        'total' => 0,
        'inserted' => 0,
        'updated' => 0,
        'unchanged' => 0,
        'failed' => 0,
        'errors' => [],
        'unknown_columns' => [],
        'duplicate_columns' => [],
        'mapped_columns' => [],
        'fatal' => null,
    ];
    if (!$rows) {
        $report['fatal'] = 'फाइल में कोई डेटा नहीं मिला।';
        return $report;
    }

    // ---------- हेडर ----------
    $headerRow = array_shift($rows);
    $colMap = [];
    $seen = [];
    foreach ($headerRow['cells'] as $idx => $title) {
        $title = trim((string) $title);
        if ($title === '') {
            continue;
        }
        $canon = canonical_field($title);
        if ($canon === null) {
            $report['unknown_columns'][] = $title;
            continue;
        }
        if (isset($seen[$canon]) && !in_array($canon, SUMMABLE_FIELDS, true)) {
            $report['duplicate_columns'][] = $title . ' (' . $canon . ' पहले से "' . $seen[$canon] . '" से लिया गया)';
            continue;
        }
        $seen[$canon] = $seen[$canon] ?? $title;
        $colMap[$idx] = $canon;
        $report['mapped_columns'][$title] = $canon;
    }
    if (!in_array('awb', $colMap, true)) {
        $report['fatal'] = 'फाइल में awb (AWB / Tracking Number) कॉलम नहीं मिला। पहली रो में कॉलम के नाम होने चाहिए।';
        return $report;
    }
    if (count($rows) > $maxRows) {
        $report['fatal'] = "फाइल में {$maxRows} से ज्यादा रो हैं। फाइल को छोटे हिस्सों में बांटें।";
        return $report;
    }

    $ctxBase = [
        'mode' => $opts['mode'] ?? 'upsert',
        'source' => 'import',
        'default_customer_id' => !empty($opts['default_customer_id']) ? (int) $opts['default_customer_id'] : null,
        'allow_inactive_customer' => true,
    ];

    // ---------- हर रो ----------
    foreach ($rows as $row) {
        $rec = [];
        foreach ($colMap as $idx => $canon) {
            $val = $row['cells'][$idx] ?? null;
            if ($val === null || trim((string) $val) === '') {
                continue;
            }
            if (isset($rec[$canon]) && in_array($canon, SUMMABLE_FIELDS, true)) {
                [$a, $e1] = n_amount($rec[$canon], $canon);
                [$b, $e2] = n_amount($val, $canon);
                $rec[$canon] = ($e1 === null && $e2 === null) ? $a + $b : $rec[$canon] . '+' . $val;
                continue;
            }
            $rec[$canon] = $val;
        }
        if (!$rec) {
            continue;
        }
        $report['total']++;
        $ctx = $ctxBase + ['note' => 'फाइल: ' . mb_substr($originalName, 0, 120) . ', रो ' . $row['r']];
        try {
            $res = parcel_save($rec, $ctx);
        } catch (Throwable $e) {
            error_log('[courier-panel] import row ' . $row['r'] . ': ' . $e->getMessage());
            $res = ['ok' => false, 'errors' => ['सर्वर एरर: यह रो सेव नहीं हुई।'], 'awb' => $rec['awb'] ?? null];
        }
        if ($res['ok']) {
            $report[$res['action']]++;
        } else {
            $report['failed']++;
            $report['errors'][] = [
                'row' => $row['r'],
                'awb' => isset($rec['awb']) ? mb_substr((string) $rec['awb'], 0, 70) : '',
                'messages' => $res['errors'],
            ];
        }
    }
    return $report;
}

/** सैंपल टेम्पलेट की उदाहरण रो */
function import_sample_rows(): array
{
    $d1 = date('Y-m-d', strtotime('-3 days'));
    $d2 = date('Y-m-d', strtotime('-6 days'));
    $d3 = date('Y-m-d', strtotime('-1 day'));
    return [
        [$d2, 'ORD-1001', 'SAMPLE10001', 'C0001', 'राहुल शर्मा', '9876543210', 'Jaipur', '302001', 'Delhivery', 'B2C', 'COD', 1499,
            'Delivered', $d3, 0.8, 30, 25, 10, '', 65, 0, 25, 'उदाहरण: COD डिलीवर'],
        [$d1, 'ORD-1002', 'SAMPLE10002', 'C0001', 'Priya Verma', '+91 98765-43211', 'Pune', '411001', 'Blue Dart', 'B2C', 'Prepaid', '',
            'In-Transit', '', '500g', 20, 15, 10, '', 55, 0, 0, 'उदाहरण: ग्राम में वेट'],
        [$d1, 'ORD-1003', 'SAMPLE10003', 'C0001', 'Kumar Traders', '9123456780', 'Surat', '395003', 'DTDC', 'B2B', 'Prepaid', '',
            'RTO', $d3, 12, 60, 40, 40, 4500, 380, 150, 0, 'उदाहरण: B2B, custom डिवाइजर, RTO'],
    ];
}
