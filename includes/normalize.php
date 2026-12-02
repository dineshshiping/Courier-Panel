<?php
/**
 * इनपुट को साफ/मानक बनाना: कॉलम/key के अलग नाम (alias), तारीख, रकम, वेट, मोबाइल,
 * पिनकोड, कोरियर, पेमेंट, स्टेटस। Form, Import और API तीनों यही इस्तेमाल करते हैं।
 *
 * हर n_* function [value, error] लौटाता है; error null हो तो value सही है।
 */
declare(strict_types=1);

/** मानक फील्ड => पहचाने जाने वाले दूसरे नाम (norm_header के बाद) */
const PARCEL_FIELD_ALIASES = [
    'booking_date' => ['booking_date', 'date', 'booking_dt', 'book_date', 'pickup_date', 'manifest_date', 'shipment_date',
        'order_date', 'created_date', 'ship_date', 'dispatch_date', 'bukingdate'],
    'order_id' => ['order_id', 'order_no', 'order_number', 'orderid', 'order', 'ref_no', 'reference_no', 'reference_number',
        'client_order_id', 'invoice_no', 'channel_order_id'],
    'awb' => ['awb', 'awb_no', 'awb_number', 'awbno', 'awb_num', 'airwaybill', 'airway_bill', 'airway_bill_no', 'tracking_number',
        'tracking_no', 'tracking_id', 'tracking', 'waybill', 'waybill_no', 'way_bill_no', 'consignment_no', 'consignment_number',
        'cn_no', 'docket_no', 'docket_number', 'lr_no', 'shipment_id', 'awb_code'],
    'customer_code' => ['customer_code', 'client_code', 'customer_id', 'client_id', 'seller_code', 'account_code'],
    'receiver_name' => ['receiver_name', 'consignee_name', 'consignee', 'recipient_name', 'recipient', 'buyer_name', 'customer_name',
        'ship_to_name', 'delivery_name', 'receiver', 'name', 'to_name'],
    'receiver_mobile' => ['receiver_mobile', 'receiver_phone', 'consignee_mobile', 'consignee_phone', 'consignee_contact',
        'consignee_mobile_no', 'mobile', 'mobile_no', 'mobile_number', 'phone', 'phone_no', 'phone_number', 'contact', 'contact_no',
        'contact_number', 'customer_mobile', 'customer_phone', 'buyer_phone'],
    'receiver_city' => ['receiver_city', 'consignee_city', 'city', 'destination_city', 'destination', 'to_city', 'delivery_city', 'dest_city'],
    'receiver_pincode' => ['receiver_pincode', 'consignee_pincode', 'pincode', 'pin_code', 'pin', 'zip', 'zipcode', 'zip_code',
        'postal_code', 'postcode', 'destination_pincode', 'delivery_pincode', 'dest_pincode', 'to_pincode', 'consignee_pin'],
    'courier' => ['courier', 'courier_name', 'courier_company', 'carrier', 'carrier_name', 'courier_partner', 'logistics_partner',
        'shipping_partner', 'partner', 'service_provider', 'logistics'],
    'shipment_type' => ['shipment_type', 'b2b_b2c', 'b2c_b2b', 'business_type', 'shipment_category'],
    'payment_type' => ['payment_type', 'payment_mode', 'payment_method', 'payment', 'pay_type', 'cod_prepaid', 'prepaid_cod'],
    'cod_amount' => ['cod_amount', 'cod', 'cod_value', 'cod_amt', 'collectable_amount', 'collectable_value', 'collectable',
        'amount_to_collect', 'collect_amount'],
    'status' => ['status', 'current_status', 'shipment_status', 'delivery_status', 'latest_status', 'order_status', 'tracking_status'],
    'status_date' => ['status_date', 'status_updated_date', 'status_update_date', 'last_status_date', 'status_dt'],
    'delivered_date' => ['delivered_date', 'delivered_at', 'delivery_date', 'date_delivered', 'delivered_on'],
    'rto_date' => ['rto_date', 'rto_at', 'rto_delivered_date', 'return_date', 'rto_on', 'returned_date'],
    'actual_weight' => ['actual_weight_kg', 'actual_weight', 'weight_kg', 'weight', 'dead_weight', 'dead_weight_kg', 'gross_weight',
        'actual_wt', 'wt', 'wt_kg', 'weight_in_kg', 'actual_weight_in_kg'],
    'actual_weight_g' => ['actual_weight_g', 'actual_weight_gm', 'actual_weight_grams', 'weight_g', 'weight_gm', 'weight_gms',
        'weight_grams', 'weight_in_grams', 'weight_in_gm', 'dead_weight_g', 'wt_g', 'wt_gm'],
    'length_cm' => ['length_cm', 'length', 'l', 'l_cm', 'len', 'length_in_cm'],
    'width_cm' => ['width_cm', 'width', 'breadth', 'breadth_cm', 'b', 'w', 'b_cm', 'w_cm', 'width_in_cm'],
    'height_cm' => ['height_cm', 'height', 'h', 'h_cm', 'height_in_cm'],
    'vol_divisor' => ['vol_divisor', 'volumetric_divisor', 'divisor', 'dim_divisor', 'dim_factor', 'volumetric_factor'],
    'delivery_charge' => ['delivery_charge', 'delivery_charges', 'freight', 'freight_charge', 'freight_charges', 'shipping_charge',
        'shipping_charges', 'forward_charge', 'forward_charges', 'courier_charge', 'courier_charges', 'booking_charge', 'charges'],
    'rto_charge' => ['rto_charge', 'rto_charges', 'rto_freight', 'return_charge', 'return_charges', 'rto_fee'],
    'other_charge' => ['other_charge', 'other_charges', 'cod_fee', 'cod_charge', 'cod_charges', 'extra_charge', 'extra_charges',
        'handling_charge', 'misc_charge', 'additional_charge'],
    'remarks' => ['remarks', 'remark', 'notes', 'note', 'comments', 'comment', 'instructions', 'description'],
];

/** इन फील्ड के कई कॉलम हों तो जोड़ दिए जाते हैं (जैसे COD Fee + Other Charges) */
const SUMMABLE_FIELDS = ['other_charge'];

/** हेडर/key को मानक रूप में: "AWB No." -> "awb_no", "Weight (g)" -> "weight_g" */
function norm_header($h): string
{
    $h = (string) $h;
    $h = preg_replace('/^\xEF\xBB\xBF/', '', $h);
    $h = mb_strtolower(trim($h));
    $h = str_replace(['₹', '#'], ['', '_no'], $h);
    $h = preg_replace('/[^a-z0-9]+/u', '_', $h);
    return trim((string) $h, '_');
}

function alias_lookup(): array
{
    static $map = null;
    if ($map === null) {
        $map = [];
        foreach (PARCEL_FIELD_ALIASES as $canon => $aliases) {
            $map[$canon] = $canon;
            foreach ($aliases as $a) {
                if (!isset($map[$a])) {
                    $map[$a] = $canon;
                }
            }
        }
    }
    return $map;
}

/** एक हेडर/key का मानक नाम, न पहचाना जाए तो null */
function canonical_field(string $key): ?string
{
    $n = norm_header($key);
    return alias_lookup()[$n] ?? null;
}

/**
 * किसी record (API JSON / import row) की keys को मानक फील्ड में बदलें।
 * @param array $unknown न पहचानी गई keys यहां भरती हैं
 */
function map_record_keys(array $rec, array &$unknown = []): array
{
    $out = [];
    foreach ($rec as $k => $v) {
        $k = (string) $k;
        if (in_array(norm_header($k), ['action', '_row'], true)) {
            continue;
        }
        $canon = canonical_field($k);
        if ($canon === null) {
            $unknown[] = $k;
            continue;
        }
        if (in_array($canon, SUMMABLE_FIELDS, true) && isset($out[$canon]) && is_provided($out[$canon]) && is_provided($v)) {
            [$a, $e1] = n_amount($out[$canon], $canon);
            [$b, $e2] = n_amount($v, $canon);
            if ($e1 === null && $e2 === null) {
                $out[$canon] = $a + $b;
                continue;
            }
        }
        if (!isset($out[$canon]) || !is_provided($out[$canon])) {
            $out[$canon] = $v;
        }
    }
    return $out;
}

/** वैल्यू दी गई है? null/खाली/array/object/true/false = नहीं दी */
function is_provided($v): bool
{
    if ($v === null || is_array($v) || is_object($v) || is_bool($v)) {
        return false;
    }
    if (is_string($v)) {
        return trim($v) !== '';
    }
    return is_int($v) || is_float($v);
}

/** किसी भी scalar को साफ string में (control chars हटाकर, spaces समेटकर) */
function clean_text($v): string
{
    if (is_float($v)) {
        $v = float_to_plain($v);
    }
    $s = (string) $v;
    if (!mb_check_encoding($s, 'UTF-8')) {
        $s = mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
    }
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s) ?? '';
    $s = str_replace("\xC2\xA0", ' ', $s);
    $s = preg_replace('/\s+/u', ' ', $s) ?? '';
    return trim($s);
}

/** float को बिना scientific notation के string में */
function float_to_plain(float $f): string
{
    if (floor($f) === $f && abs($f) < 1e18) {
        return sprintf('%.0f', $f);
    }
    $s = rtrim(rtrim(sprintf('%.6F', $f), '0'), '.');
    return $s === '' ? '0' : $s;
}

/** "1.23456789012E+11" -> "123456789012" (string गणित, कोई precision नुकसान नहीं) */
function sci_to_plain(string $s): string
{
    $t = trim($s);
    if (!preg_match('/^([+-]?)(\d+)(?:\.(\d+))?[eE]([+-]?\d+)$/', $t, $m)) {
        return $s;
    }
    $sign = $m[1] === '-' ? '-' : '';
    $int = $m[2];
    $frac = $m[3] ?? '';
    $exp = (int) $m[4];
    $digits = $int . $frac;
    $point = strlen($int) + $exp;
    if ($point <= 0) {
        $res = '0.' . str_repeat('0', -$point) . $digits;
    } elseif ($point >= strlen($digits)) {
        $res = $digits . str_repeat('0', $point - strlen($digits));
    } else {
        $res = substr($digits, 0, $point) . '.' . substr($digits, $point);
    }
    if (strpos($res, '.') !== false) {
        $res = rtrim(rtrim($res, '0'), '.');
    }
    $res = ltrim($res, '0');
    if ($res === '' || $res[0] === '.') {
        $res = '0' . $res;
    }
    return $sign . $res;
}

function is_sci(string $s): bool
{
    return (bool) preg_match('/^[+-]?\d+(\.\d+)?[eE][+-]?\d+$/', trim($s));
}

// ======================================================================
// Normalizers
// ======================================================================

function n_text($v, int $max, string $label): array
{
    $s = clean_text($v);
    if (mb_strlen($s) > $max) {
        return [null, "{$label} {$max} अक्षर से लंबा नहीं हो सकता।"];
    }
    return [$s, null];
}

function n_awb($v): array
{
    $raw = is_float($v) ? float_to_plain($v) : (string) $v;
    $s = trim(str_replace("\xC2\xA0", ' ', $raw));
    if ($s === '') {
        return [null, 'AWB जरूरी है।'];
    }
    if (is_sci($s)) {
        return [null, "AWB '{$s}' scientific format में है (Excel ने अंक छोटे कर दिए)। कॉलम को Text बनाकर फाइल दोबारा सेव करें।"];
    }
    if (preg_match('/\s/u', $s)) {
        return [null, 'AWB में space नहीं हो सकता।'];
    }
    if (mb_strlen($s) > 64) {
        return [null, 'AWB 64 अक्षर से लंबा नहीं हो सकता।'];
    }
    if (mb_strlen($s) < 3) {
        return [null, 'AWB कम से कम 3 अक्षर का होना चाहिए।'];
    }
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9\-_\/]*$/', $s)) {
        return [null, 'AWB में सिर्फ अंग्रेजी अक्षर, अंक, - _ / हो सकते हैं।'];
    }
    return [strtoupper($s), null];
}

function n_order_id($v): array
{
    $s = clean_text($v);
    if (is_sci($s)) {
        return [null, "order_id '{$s}' scientific format में है। कॉलम को Text बनाकर फाइल दोबारा सेव करें।"];
    }
    if (mb_strlen($s) > 64) {
        return [null, 'order_id 64 अक्षर से लंबा नहीं हो सकता।'];
    }
    return [$s, null];
}

function n_customer_code($v): array
{
    $s = clean_text($v);
    if (mb_strlen($s) > 20 || !preg_match('/^[A-Za-z0-9_\-]+$/', $s)) {
        return [null, "customer_code '" . mb_substr($s, 0, 30) . "' मान्य नहीं है।"];
    }
    return [strtoupper($s), null];
}

/** तारीख: Excel serial, YYYY-MM-DD, DD-MM-YYYY, DD/MM/YYYY, DD.MM.YYYY, 20-Nov-2026, YYYYMMDD */
function n_date($v, string $label): array
{
    $err = "{$label} की तारीख '" . mb_substr(clean_text($v), 0, 30) . "' समझ नहीं आई (YYYY-MM-DD या DD-MM-YYYY लिखें)।";
    if (is_int($v) || is_float($v) || (is_string($v) && preg_match('/^\d+(\.\d+)?$/', trim($v)))) {
        $num = (string) $v;
        if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $num, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return ["{$m[1]}-{$m[2]}-{$m[3]}", null];
        }
        $f = (float) $v;
        if ($f >= 20000 && $f < 80000) { // Excel serial (1954 - 2119)
            $days = (int) floor($f);
            $d = (new DateTimeImmutable('1899-12-30'))->modify("+{$days} days");
            return [$d->format('Y-m-d'), null];
        }
        return [null, $err];
    }
    $s = clean_text($v);
    $y = $mo = $d = 0;
    if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})(?:$|[ T])/', $s, $m)) {
        [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
    } elseif (preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{4})(?:$|[ T])/', $s, $m)) {
        [$d, $mo, $y] = [(int) $m[1], (int) $m[2], (int) $m[3]];
    } elseif (preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{2})$/', $s, $m)) {
        [$d, $mo, $y] = [(int) $m[1], (int) $m[2], 2000 + (int) $m[3]];
    } elseif (preg_match('/^(\d{1,2})[-\s\/.]*([A-Za-z]{3,9})[-\s\/.,]*(\d{2,4})$/', $s, $m)) {
        $months = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8,
            'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];
        $mk = strtolower(substr($m[2], 0, 3));
        if (!isset($months[$mk])) {
            return [null, $err];
        }
        [$d, $mo, $y] = [(int) $m[1], $months[$mk], (int) $m[3]];
        if ($y < 100) {
            $y += 2000;
        }
    } else {
        return [null, $err];
    }
    if (!checkdate($mo, $d, $y) || $y < 2000 || $y > 2100) {
        return [null, $err];
    }
    return [sprintf('%04d-%02d-%02d', $y, $mo, $d), null];
}

/** रकम: ₹, Rs, INR, कॉमा, /- हटाकर */
function n_amount($v, string $label): array
{
    if (is_int($v) || is_float($v)) {
        $f = (float) $v;
    } else {
        $s = clean_text($v);
        $s = preg_replace('/(₹|rs\.?|inr|\/-|,|\s)/iu', '', $s) ?? '';
        if (is_sci($s)) {
            $s = sci_to_plain($s);
        }
        if (!preg_match('/^-?\d+(\.\d+)?$/', $s) && !preg_match('/^-?\.\d+$/', $s)) {
            return [null, "{$label} '" . mb_substr(clean_text($v), 0, 30) . "' सही रकम नहीं है।"];
        }
        $f = (float) $s;
    }
    if (!is_finite($f)) {
        return [null, "{$label} सही रकम नहीं है।"];
    }
    if ($f < 0) {
        return [null, "{$label} माइनस में नहीं हो सकता।"];
    }
    if ($f > 99999999.99) {
        return [null, "{$label} बहुत बड़ी रकम है।"];
    }
    return [round($f, 2), null];
}

/** वेट kg में: "1.2", "1.2kg", "500g", "500 gm" */
function n_weight_kg($v, string $label = 'actual_weight'): array
{
    if (is_int($v) || is_float($v)) {
        $kg = (float) $v;
    } else {
        $s = mb_strtolower(clean_text($v));
        $s = str_replace(',', '.', $s);
        if (!preg_match('/^(\d+(?:\.\d+)?|\.\d+)\s*(kg|kgs|kilo|kilos|kilogram|kilograms|g|gm|gms|gram|grams|gr|grm)?$/', $s, $m)) {
            return [null, "{$label} '" . mb_substr(clean_text($v), 0, 30) . "' सही वेट नहीं है (जैसे 1.5, 1.5kg या 500g)।"];
        }
        $kg = (float) $m[1];
        $unit = $m[2] ?? '';
        if ($unit !== '' && $unit[0] === 'g') {
            $kg /= 1000;
        }
    }
    if (!is_finite($kg) || $kg < 0) {
        return [null, "{$label} माइनस में नहीं हो सकता।"];
    }
    if ($kg > 50000) {
        return [null, "{$label} बहुत ज्यादा है (अधिकतम 50000 kg)।"];
    }
    return [round($kg, 3), null];
}

/** वेट ग्राम में -> kg */
function n_weight_g($v): array
{
    if (is_int($v) || is_float($v)) {
        $g = (float) $v;
    } else {
        $s = mb_strtolower(clean_text($v));
        if (!preg_match('/^(\d+(?:\.\d+)?)\s*(g|gm|gms|gram|grams|gr)?$/', $s, $m)) {
            return [null, "actual_weight_g '" . mb_substr(clean_text($v), 0, 30) . "' सही वेट (ग्राम) नहीं है।"];
        }
        $g = (float) $m[1];
    }
    if ($g < 0) {
        return [null, 'actual_weight_g माइनस में नहीं हो सकता।'];
    }
    return n_weight_kg($g / 1000, 'actual_weight_g');
}

function n_dim($v, string $label): array
{
    if (is_int($v) || is_float($v)) {
        $f = (float) $v;
    } else {
        $s = mb_strtolower(clean_text($v));
        if (!preg_match('/^(\d+(?:\.\d+)?)\s*(cm|cms)?$/', $s, $m)) {
            return [null, "{$label} '" . mb_substr(clean_text($v), 0, 30) . "' सही नाप (cm) नहीं है।"];
        }
        $f = (float) $m[1];
    }
    if ($f < 0 || $f > 9999) {
        return [null, "{$label} 0 से 9999 cm के बीच होना चाहिए।"];
    }
    return [round($f, 2), null];
}

function n_divisor($v): array
{
    $s = is_float($v) ? float_to_plain($v) : clean_text($v);
    if (!preg_match('/^\d+(\.0+)?$/', $s) || (int) $s < 100 || (int) $s > 100000) {
        return [null, "vol_divisor '" . mb_substr($s, 0, 20) . "' मान्य नहीं (100 से 100000 के बीच पूरा अंक, जैसे 5000)।"];
    }
    return [(int) $s, null];
}

/** मोबाइल: +91/0 हटाकर 10 अंक */
function n_mobile($v): array
{
    $raw = is_float($v) ? float_to_plain($v) : clean_text($v);
    if (is_sci($raw)) {
        return [null, "मोबाइल '{$raw}' scientific format में है। कॉलम को Text बनाकर फाइल दोबारा सेव करें।"];
    }
    $d = preg_replace('/\D+/', '', $raw) ?? '';
    if (strlen($d) === 12 && strpos($d, '91') === 0) {
        $d = substr($d, 2);
    } elseif (strlen($d) === 11 && $d[0] === '0') {
        $d = substr($d, 1);
    } elseif (strlen($d) === 13 && strpos($d, '091') === 0) {
        $d = substr($d, 3);
    }
    if (!preg_match('/^[6-9]\d{9}$/', $d)) {
        return [null, "मोबाइल नंबर '" . mb_substr($raw, 0, 20) . "' सही नहीं है (10 अंक, 6-9 से शुरू)।"];
    }
    return [$d, null];
}

function n_pincode($v): array
{
    $raw = is_float($v) ? float_to_plain($v) : clean_text($v);
    $d = preg_replace('/\s+/', '', $raw) ?? '';
    $d = preg_replace('/\.0+$/', '', $d) ?? '';
    if (!preg_match('/^[1-9]\d{5}$/', $d)) {
        return [null, "पिनकोड '" . mb_substr($raw, 0, 20) . "' सही नहीं है (6 अंक)।"];
    }
    return [$d, null];
}

/** कोरियर नाम मानक: shadowfax -> Shadowfax, bluedart -> Blue Dart */
function n_courier($v): array
{
    $s = clean_text($v);
    $key = preg_replace('/[^a-z0-9]/', '', mb_strtolower($s)) ?? '';
    $known = [
        'delhivery' => 'Delhivery', 'delhiverysurface' => 'Delhivery', 'delhiveryexpress' => 'Delhivery',
        'bluedart' => 'Blue Dart', 'bluedartexpress' => 'Blue Dart', 'bluedartsurface' => 'Blue Dart',
        'dtdc' => 'DTDC', 'dtdcexpress' => 'DTDC', 'dtdcsurface' => 'DTDC',
        'ekart' => 'Ekart', 'ekartlogistics' => 'Ekart', 'flipkartekart' => 'Ekart',
        'xpressbees' => 'Xpressbees', 'expressbees' => 'Xpressbees', 'xpressbeessurface' => 'Xpressbees',
        'shadowfax' => 'Shadowfax', 'shadowfaxtechnologies' => 'Shadowfax',
        'ecomexpress' => 'Ecom Express', 'ecom' => 'Ecom Express',
        'indiapost' => 'India Post', 'speedpost' => 'India Post', 'indianpost' => 'India Post',
        'amazonshipping' => 'Amazon Shipping', 'amazon' => 'Amazon Shipping', 'atsamazon' => 'Amazon Shipping',
        'dhl' => 'DHL', 'fedex' => 'FedEx', 'gati' => 'Gati', 'smartr' => 'Smartr', 'trackon' => 'Trackon',
        'professional' => 'Professional Couriers', 'professionalcouriers' => 'Professional Couriers', 'professionalcourier' => 'Professional Couriers',
        'shreemaruti' => 'Shree Maruti', 'shreemaruticourier' => 'Shree Maruti', 'dotzot' => 'Dotzot', 'safexpress' => 'Safexpress',
        'tciexpress' => 'TCI Express', 'spoton' => 'Spoton', 'vxpress' => 'V-Xpress', 'rivigo' => 'Rivigo',
    ];
    if ($key === '') {
        return [null, 'courier जरूरी है।'];
    }
    if (isset($known[$key])) {
        return [$known[$key], null];
    }
    if (mb_strlen($s) > 50) {
        return [null, 'courier का नाम 50 अक्षर से लंबा नहीं हो सकता।'];
    }
    if (!preg_match('/^[\p{L}\p{N}][\p{L}\p{N} .&\-]*$/u', $s)) {
        return [null, "courier का नाम '" . mb_substr($s, 0, 30) . "' मान्य नहीं है।"];
    }
    // छोटे अक्षरों वाला नाम हो तो Title Case
    if ($s === mb_strtolower($s)) {
        $s = mb_convert_case($s, MB_CASE_TITLE, 'UTF-8');
    }
    return [$s, null];
}

function n_payment($v): array
{
    $s = clean_text($v);
    $k = preg_replace('/[^a-z]/', '', mb_strtolower($s)) ?? '';
    $cod = ['cod', 'cashondelivery', 'cash', 'collect', 'topay', 'codpayment', 'payondelivery', 'cashcollect'];
    $pre = ['prepaid', 'ppd', 'paid', 'online', 'pp', 'prepay', 'prepaidorder', 'nocod', 'noncod'];
    if (in_array($k, $cod, true) || $s === 'कैश ऑन डिलीवरी') {
        return ['COD', null];
    }
    if (in_array($k, $pre, true) || $s === 'प्रीपेड') {
        return ['Prepaid', null];
    }
    return [null, "payment_type '" . mb_substr($s, 0, 30) . "' मान्य नहीं (Prepaid या COD लिखें)।"];
}

function n_shipment($v): array
{
    $s = clean_text($v);
    $k = preg_replace('/[^a-z0-9]/', '', mb_strtolower($s)) ?? '';
    if (in_array($k, ['b2c', 'btoc', 'businesstocustomer', 'businesstoconsumer', 'retail', 'd2c', 'ecom', 'ecommerce'], true)) {
        return ['B2C', null];
    }
    if (in_array($k, ['b2b', 'btob', 'businesstobusiness', 'bulk', 'cargo', 'heavy', 'ltl'], true)) {
        return ['B2B', null];
    }
    return [null, "shipment_type '" . mb_substr($s, 0, 30) . "' मान्य नहीं (B2C या B2B लिखें)।"];
}

/** कोरियर के अलग-अलग स्टेटस नाम -> Booked / In-Transit / Delivered / RTO */
function n_status($v): array
{
    $s = clean_text($v);
    $k = trim(preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower($s)) ?? '');
    $hindi = [
        'बुक' => 'Booked', 'बुक्ड' => 'Booked', 'रास्ते में' => 'In-Transit', 'ट्रांजिट' => 'In-Transit',
        'डिलीवर' => 'Delivered', 'डिलीवर्ड' => 'Delivered', 'डिलीवर हुआ' => 'Delivered', 'वापस' => 'RTO', 'आरटीओ' => 'RTO',
    ];
    if (isset($hindi[$s])) {
        return [$hindi[$s], null];
    }
    if ($k === '') {
        return [null, 'status खाली है।'];
    }
    // RTO पहले जांचें ("RTO Delivered" = RTO, Delivered नहीं)
    if (preg_match('/^(rto|rts)\b|\brto\b|return(ed)? to (origin|shipper|seller)|^returned?\b|\breturn(ed)? (delivered|received|in transit|initiated)|^undelivered returned/', $k)) {
        return ['RTO', null];
    }
    if (preg_match('/^(delivered|dlvd|dl|delivery done|delivered successfully|successfully delivered|shipment delivered|deliverd)$/', $k)) {
        return ['Delivered', null];
    }
    if (preg_match('/^(booked|manifested|manifest|new|created|order placed|order created|pickup pending|pending pickup|pickup scheduled|'
        . 'ready to ship|ready for pickup|not picked|not picked up|pickup awaited|awb assigned|label generated|open|pending)$/', $k)) {
        return ['Booked', null];
    }
    if (preg_match('/^(in transit|intransit|transit|picked|picked up|pickedup|shipped|dispatched|out for delivery|ofd|'
        . 'reached (at )?destination( hub)?|at destination hub|reached hub|at hub|in hub|connected|undelivered|ndr|'
        . 'delivery attempted|attempted|out for pickup|pickup done|on the way|lost in transit|delayed|misrouted|in-transit)$/', $k)) {
        return ['In-Transit', null];
    }
    return [null, "status '" . mb_substr($s, 0, 40) . "' पहचाना नहीं गया (Booked, In-Transit, Delivered या RTO लिखें)।"];
}
