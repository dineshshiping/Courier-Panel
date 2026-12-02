<?php
/**
 * पार्सल validation + save: Form, Excel Import और API तीनों यही function इस्तेमाल करते हैं।
 *
 * parcel_save($input, $ctx) — $input में मानक फील्ड (map_record_keys के बाद) होते हैं।
 * $ctx:
 *   mode                 upsert (डिफ़ॉल्ट) | create | update
 *   source               manual | import | api
 *   id                   (form edit) इसी id वाला पार्सल बदलें
 *   default_customer_id  (import) जिन रो में customer_code खाली हो
 *   restrict_customer_id (API सीमित key) सिर्फ इसी कस्टमर के पार्सल
 *   allow_customer_change (form) मौजूदा पार्सल का कस्टमर बदला जा सके
 *   allow_inactive_customer
 *   note                 audit note (फाइल + रो नंबर / API key)
 */
declare(strict_types=1);

require_once __DIR__ . '/normalize.php';

/** audit/तुलना में शामिल फील्ड */
const PARCEL_FIELDS = [
    'customer_id', 'booking_date', 'order_id', 'awb', 'receiver_name', 'receiver_mobile', 'receiver_city', 'receiver_pincode',
    'courier', 'shipment_type', 'payment_type', 'cod_amount', 'status', 'actual_weight', 'length_cm', 'width_cm', 'height_cm',
    'vol_divisor', 'volumetric_weight', 'charged_weight', 'weight_basis', 'delivery_charge', 'rto_charge', 'other_charge',
    'remarks', 'delivered_at', 'rto_at',
];

/**
 * Volumetric = L × B × H / डिवाइजर ; Charged = max(Actual, Volumetric) ; बराबर हो तो Actual
 * @return array{volumetric_weight: float, charged_weight: float, weight_basis: string}
 */
function weight_calc(float $actual, float $l, float $w, float $h, int $divisor): array
{
    $vol = ($l > 0 && $w > 0 && $h > 0 && $divisor > 0) ? round(($l * $w * $h) / $divisor, 3) : 0.0;
    $actual = round($actual, 3);
    $basis = $vol > $actual ? 'Volumetric' : 'Actual';
    return [
        'volumetric_weight' => $vol,
        'charged_weight' => $basis === 'Volumetric' ? $vol : $actual,
        'weight_basis' => $basis,
    ];
}

/** customer_code से कस्टमर (सिर्फ code से; अंदरूनी id नहीं) */
function find_customer_by_code(string $code): ?array
{
    return q_one("SELECT id, customer_code, name, company_name, is_active FROM users WHERE role = 'customer' AND customer_code = ?", [$code]);
}

function find_customer_by_id(int $id): ?array
{
    return q_one("SELECT id, customer_code, name, company_name, is_active FROM users WHERE role = 'customer' AND id = ?", [$id]);
}

/**
 * इनपुट की हर फील्ड को normalize करें।
 * @return array{0: array, 1: array} [मानक वैल्यू (सिर्फ दी गई फील्ड), errors]
 */
function parcel_parse_input(array $in): array
{
    $p = [];
    $errors = [];
    $take = static function (string $field, callable $fn) use ($in, &$p, &$errors): void {
        if (!array_key_exists($field, $in) || !is_provided($in[$field])) {
            return;
        }
        [$v, $err] = $fn($in[$field]);
        if ($err !== null) {
            $errors[$field] = $err;
        } else {
            $p[$field] = $v;
        }
    };

    if (!array_key_exists('awb', $in) || !is_provided($in['awb'])) {
        $errors['awb'] = 'AWB जरूरी है।';
    } else {
        $take('awb', 'n_awb');
    }
    $take('booking_date', static fn($v) => n_date($v, 'booking_date'));
    $take('order_id', 'n_order_id');
    $take('customer_code', 'n_customer_code');
    $take('receiver_name', static fn($v) => n_text($v, 120, 'receiver_name'));
    $take('receiver_mobile', 'n_mobile');
    $take('receiver_city', static fn($v) => n_text($v, 80, 'receiver_city'));
    $take('receiver_pincode', 'n_pincode');
    $take('courier', 'n_courier');
    $take('shipment_type', 'n_shipment');
    $take('payment_type', 'n_payment');
    $take('cod_amount', static fn($v) => n_amount($v, 'cod_amount'));
    $take('status', 'n_status');
    $take('status_date', static fn($v) => n_date($v, 'status_date'));
    $take('delivered_date', static fn($v) => n_date($v, 'delivered_date'));
    $take('rto_date', static fn($v) => n_date($v, 'rto_date'));
    $take('actual_weight', static fn($v) => n_weight_kg($v, 'actual_weight'));
    if (!isset($p['actual_weight']) && !isset($errors['actual_weight'])) {
        $take('actual_weight_g', 'n_weight_g');
        if (isset($p['actual_weight_g'])) {
            $p['actual_weight'] = $p['actual_weight_g'];
        }
    }
    unset($p['actual_weight_g']);
    $take('length_cm', static fn($v) => n_dim($v, 'length_cm'));
    $take('width_cm', static fn($v) => n_dim($v, 'width_cm'));
    $take('height_cm', static fn($v) => n_dim($v, 'height_cm'));
    $take('vol_divisor', 'n_divisor');
    $take('delivery_charge', static fn($v) => n_amount($v, 'delivery_charge'));
    $take('rto_charge', static fn($v) => n_amount($v, 'rto_charge'));
    $take('other_charge', static fn($v) => n_amount($v, 'other_charge'));
    $take('remarks', static fn($v) => n_text($v, 500, 'remarks'));

    return [$p, $errors];
}

function parcel_fail(array $errors, ?string $awb, string $code = 'validation', ?int $id = null): array
{
    return ['ok' => false, 'action' => 'failed', 'code' => $code, 'errors' => array_values($errors), 'awb' => $awb, 'id' => $id];
}

/**
 * पार्सल बनाएं/बदलें (एक transaction में, AWB row lock के साथ, duplicate/deadlock पर retry)।
 * @return array{ok:bool, action:string, id?:int|null, awb?:string|null, errors?:array, code?:string}
 */
function parcel_save(array $input, array $ctx = []): array
{
    $mode = $ctx['mode'] ?? 'upsert';
    if (!in_array($mode, ['upsert', 'create', 'update'], true)) {
        return parcel_fail(["action '{$mode}' मान्य नहीं (upsert, create या update)।"], null);
    }
    [$p, $errors] = parcel_parse_input($input);
    $awb = $p['awb'] ?? null;
    if ($awb === null) {
        $raw = isset($input['awb']) && is_scalar($input['awb']) ? mb_substr((string) $input['awb'], 0, 80) : null;
        return parcel_fail($errors, $raw);
    }

    // फॉर्म में खाली छोड़ी गई फील्ड (form_mode में इन्हें खाली/0 किया जाता है)
    $ctx['blank_fields'] = [];
    foreach ($input as $k => $v) {
        if (!is_provided($v)) {
            $ctx['blank_fields'][] = (string) $k;
        }
    }

    try {
        return db_transaction(static function (PDO $pdo) use ($p, $errors, $ctx, $mode, $awb): array {
            return parcel_save_locked($p, $errors, $ctx, $mode, $awb);
        });
    } catch (PDOException $e) {
        if (db_error_code($e) === 1062) {
            // बार-बार retry के बाद भी duplicate: साफ एरर
            return parcel_fail(['यह AWB पहले से मौजूद है।'], $awb, 'duplicate');
        }
        throw $e;
    }
}

/** transaction के अंदर का हिस्सा */
function parcel_save_locked(array $p, array $errors, array $ctx, string $mode, string $awb): array
{
    $editId = isset($ctx['id']) ? (int) $ctx['id'] : 0;
    $source = $ctx['source'] ?? 'manual';
    $today = today();

    // ---------- मौजूदा पार्सल (row lock) ----------
    if ($editId > 0) {
        $existing = q_one('SELECT * FROM parcels WHERE id = ? FOR UPDATE', [$editId]);
        if (!$existing) {
            return parcel_fail(['यह पार्सल नहीं मिला (शायद हटा दिया गया)।'], $awb, 'not_found');
        }
        if (strcasecmp((string) $existing['awb'], $awb) !== 0) {
            $other = q_one('SELECT id FROM parcels WHERE awb = ? FOR UPDATE', [$awb]);
            if ($other) {
                $errors['awb'] = "AWB {$awb} पहले से दूसरे पार्सल में है।";
            }
        }
    } else {
        $existing = q_one('SELECT * FROM parcels WHERE awb = ? FOR UPDATE', [$awb]);
    }

    if ($existing && $mode === 'create') {
        return parcel_fail(['यह AWB पहले से मौजूद है (action=create में सिर्फ नया पार्सल बनता है)।'], $awb, 'duplicate', (int) $existing['id']);
    }
    if (!$existing && $mode === 'update') {
        return parcel_fail(['यह AWB नहीं मिला (action=update सिर्फ मौजूदा पार्सल बदलता है)।'], $awb, 'not_found');
    }

    // ---------- कस्टमर ----------
    $restrict = isset($ctx['restrict_customer_id']) ? (int) $ctx['restrict_customer_id'] : 0;
    $codeCustomer = null;
    if (isset($p['customer_code'])) {
        $codeCustomer = find_customer_by_code($p['customer_code']);
        if (!$codeCustomer) {
            $errors['customer_code'] = "customer_code '{$p['customer_code']}' वाला कोई कस्टमर नहीं मिला।";
        }
    }
    if ($restrict > 0) {
        if ($existing && (int) $existing['customer_id'] !== $restrict) {
            return parcel_fail(['यह AWB इस API key के कस्टमर का नहीं है, इसे बदला नहीं जा सकता।'], $awb, 'forbidden');
        }
        if ($codeCustomer && (int) $codeCustomer['id'] !== $restrict) {
            $errors['customer_code'] = 'यह API key सिर्फ एक कस्टमर के लिए है; दूसरे कस्टमर का customer_code नहीं दिया जा सकता।';
        } elseif (isset($p['customer_code']) && !$codeCustomer) {
            $errors['customer_code'] = 'यह API key सिर्फ एक कस्टमर के लिए है; customer_code मेल नहीं खाता।';
        }
    }

    if ($existing) {
        $customerId = (int) $existing['customer_id'];
        if ($codeCustomer && (int) $codeCustomer['id'] !== $customerId) {
            if (!empty($ctx['allow_customer_change'])) {
                $customerId = (int) $codeCustomer['id'];
            } elseif (!isset($errors['customer_code'])) {
                $errors['customer_code'] = 'मौजूदा पार्सल का कस्टमर नहीं बदला जा सकता।';
            }
        }
    } else {
        $customerId = 0;
        if ($codeCustomer) {
            $customerId = (int) $codeCustomer['id'];
        } elseif ($restrict > 0 && !isset($p['customer_code'])) {
            $customerId = $restrict;
        } elseif (!isset($p['customer_code']) && !empty($ctx['default_customer_id'])) {
            $customerId = (int) $ctx['default_customer_id'];
        }
        if ($customerId === 0 && !isset($errors['customer_code'])) {
            $errors['customer_code'] = 'नए पार्सल के लिए customer_code जरूरी है।';
        }
    }
    if ($customerId > 0 && !isset($errors['customer_code'])) {
        $cust = ($codeCustomer && (int) $codeCustomer['id'] === $customerId) ? $codeCustomer : find_customer_by_id($customerId);
        if (!$cust) {
            $errors['customer_code'] = 'कस्टमर नहीं मिला।';
        } elseif (!(int) $cust['is_active'] && empty($ctx['allow_inactive_customer']) && (!$existing || (int) $existing['customer_id'] !== $customerId)) {
            $errors['customer_code'] = "कस्टमर {$cust['customer_code']} Inactive है, उसके लिए नया पार्सल नहीं बन सकता।";
        }
    }

    // ---------- पुरानी + नई वैल्यू मिलाएं ----------
    $row = $existing ?: [
        'customer_id' => $customerId,
        'booking_date' => $today,
        'order_id' => null,
        'awb' => $awb,
        'receiver_name' => null,
        'receiver_mobile' => null,
        'receiver_city' => null,
        'receiver_pincode' => null,
        'courier' => null,
        'shipment_type' => 'B2C',
        'payment_type' => 'Prepaid',
        'cod_amount' => 0,
        'status' => 'Booked',
        'actual_weight' => 0,
        'length_cm' => 0,
        'width_cm' => 0,
        'height_cm' => 0,
        'vol_divisor' => null,
        'delivery_charge' => 0,
        'rto_charge' => 0,
        'other_charge' => 0,
        'remarks' => null,
        'delivered_at' => null,
        'rto_at' => null,
    ];
    $new = $row;
    $new['customer_id'] = $customerId;
    $new['awb'] = $awb;
    foreach (['booking_date', 'order_id', 'receiver_name', 'receiver_mobile', 'receiver_city', 'receiver_pincode', 'courier',
                 'shipment_type', 'payment_type', 'cod_amount', 'status', 'actual_weight', 'length_cm', 'width_cm', 'height_cm',
                 'delivery_charge', 'rto_charge', 'other_charge', 'remarks'] as $f) {
        if (array_key_exists($f, $p)) {
            $new[$f] = $p[$f];
        }
    }

    // मैन्युअल फॉर्म: खाली छोड़ी गई फील्ड सच में खाली हो (Import/API में खाली = पुरानी वैल्यू)
    if (!empty($ctx['form_mode'])) {
        foreach ($ctx['blank_fields'] ?? [] as $bf) {
            if (in_array($bf, ['order_id', 'receiver_name', 'receiver_mobile', 'receiver_city', 'receiver_pincode', 'remarks'], true)) {
                $new[$bf] = null;
            } elseif (in_array($bf, ['cod_amount', 'actual_weight', 'length_cm', 'width_cm', 'height_cm', 'delivery_charge', 'rto_charge', 'other_charge'], true)) {
                $new[$bf] = 0;
            }
        }
    }

    if (!$existing && (string) ($new['courier'] ?? '') === '' && !isset($errors['courier'])) {
        $errors['courier'] = 'नए पार्सल के लिए courier जरूरी है।';
    }

    // बुकिंग तारीख: नए पार्सल में न दी हो और Delivered/RTO की पुरानी तारीख दी हो, तो वही बुकिंग तारीख
    if (!$existing && !isset($p['booking_date'])) {
        $sd = $new['status'] === 'Delivered' ? ($p['delivered_date'] ?? ($p['status_date'] ?? null))
            : ($new['status'] === 'RTO' ? ($p['rto_date'] ?? ($p['status_date'] ?? null)) : null);
        if ($sd !== null && $sd < $today) {
            $new['booking_date'] = $sd;
        }
    }
    if (isset($p['booking_date'])) {
        if ($p['booking_date'] > $today) {
            $errors['booking_date'] = 'booking_date आने वाले दिन की नहीं हो सकती।';
        }
    }

    // ---------- डिवाइजर ----------
    if (isset($p['vol_divisor'])) {
        $new['vol_divisor'] = $p['vol_divisor'];
    } elseif (!$existing || (int) $existing['vol_divisor'] <= 0) {
        $new['vol_divisor'] = vol_divisor_for((string) $new['shipment_type']);
    } elseif ($existing['shipment_type'] !== $new['shipment_type']) {
        // टाइप बदला और डिवाइजर नहीं दिया: नए टाइप का सेटिंग वाला डिवाइजर
        $new['vol_divisor'] = vol_divisor_for((string) $new['shipment_type']);
    }
    $new['vol_divisor'] = (int) $new['vol_divisor'];

    // ---------- पेमेंट / COD ----------
    if ($new['payment_type'] === 'COD') {
        if ((float) $new['cod_amount'] <= 0 && !isset($errors['cod_amount'])) {
            $errors['cod_amount'] = 'COD पार्सल के लिए cod_amount 0 से ज्यादा होना चाहिए।';
        }
    } else {
        if (isset($p['cod_amount']) && (float) $p['cod_amount'] > 0) {
            $errors['cod_amount'] = 'Prepaid पार्सल में cod_amount नहीं हो सकता (या payment_type COD करें)।';
        }
        $new['cod_amount'] = 0;
    }

    // ---------- वेट ----------
    $w = weight_calc((float) $new['actual_weight'], (float) $new['length_cm'], (float) $new['width_cm'], (float) $new['height_cm'], (int) $new['vol_divisor']);
    $new = array_merge($new, $w);

    // ---------- Delivered / RTO की तारीख ----------
    $statusChanged = !$existing || $existing['status'] !== $new['status'];
    if ($new['status'] === 'Delivered') {
        $given = $p['delivered_date'] ?? ($p['status_date'] ?? null);
        $new['delivered_at'] = $given ?? (($statusChanged || empty($existing['delivered_at'])) ? $today : $existing['delivered_at']);
        $new['rto_at'] = null;
        $dateField = 'delivered_at';
    } elseif ($new['status'] === 'RTO') {
        $given = $p['rto_date'] ?? ($p['status_date'] ?? null);
        $new['rto_at'] = $given ?? (($statusChanged || empty($existing['rto_at'])) ? $today : $existing['rto_at']);
        $new['delivered_at'] = null;
        $dateField = 'rto_at';
    } else {
        $new['delivered_at'] = null;
        $new['rto_at'] = null;
        $dateField = null;
    }
    $dateParseError = isset($errors['status_date']) || isset($errors['delivered_date']) || isset($errors['rto_date']);
    if ($dateField !== null && !$dateParseError) {
        $d = (string) $new[$dateField];
        $label = $dateField === 'delivered_at' ? 'डिलीवरी' : 'RTO';
        if ($d > $today) {
            $errors['status_date'] = "{$label} की तारीख ({$d}) आने वाले दिन की नहीं हो सकती।";
        } elseif ($d < (string) $new['booking_date']) {
            $errors['status_date'] = "{$label} की तारीख ({$d}) बुकिंग तारीख ({$new['booking_date']}) से पहले की नहीं हो सकती।";
        }
    }

    if ($errors) {
        return parcel_fail($errors, $awb, 'validation', $existing ? (int) $existing['id'] : null);
    }

    $dbVals = parcel_db_values($new);

    // ---------- अपडेट ----------
    if ($existing) {
        $diff = audit_diff($existing, $dbVals, PARCEL_FIELDS);
        if (!$diff) {
            return ['ok' => true, 'action' => 'unchanged', 'id' => (int) $existing['id'], 'awb' => $awb];
        }
        $sets = [];
        $params = [];
        foreach (PARCEL_FIELDS as $f) {
            $sets[] = "`{$f}` = ?";
            $params[] = $dbVals[$f];
        }
        if ($statusChanged) {
            $sets[] = '`status_updated_at` = NOW()';
        }
        $params[] = (int) $existing['id'];
        q('UPDATE parcels SET ' . implode(', ', $sets) . ' WHERE id = ?', $params);
        audit_log('update', 'parcel', (int) $existing['id'], $awb, $customerId, $diff, $ctx['note'] ?? null, $source);
        return ['ok' => true, 'action' => 'updated', 'id' => (int) $existing['id'], 'awb' => $awb, 'changes' => $diff];
    }

    // ---------- नया ----------
    $cols = PARCEL_FIELDS;
    $params = array_map(static fn($f) => $dbVals[$f], $cols);
    $cols[] = 'source';
    $params[] = $source;
    $cols[] = 'status_updated_at';
    $sql = 'INSERT INTO parcels (`' . implode('`, `', $cols) . '`) VALUES (' . implode(', ', array_fill(0, count($cols) - 1, '?')) . ', NOW())';
    q($sql, $params);
    $id = (int) db()->lastInsertId();
    audit_log('create', 'parcel', $id, $awb, $customerId, audit_created($dbVals, PARCEL_FIELDS), $ctx['note'] ?? null, $source);
    return ['ok' => true, 'action' => 'inserted', 'id' => $id, 'awb' => $awb];
}

/** DB में लिखने लायक वैल्यू (decimal string, खाली = NULL) */
function parcel_db_values(array $n): array
{
    $str = static function ($v): ?string {
        $v = $v === null ? '' : trim((string) $v);
        return $v === '' ? null : $v;
    };
    $dec = static fn($v, int $d) => number_format(round((float) $v, $d), $d, '.', '');
    return [
        'customer_id' => (int) $n['customer_id'],
        'booking_date' => (string) $n['booking_date'],
        'order_id' => $str($n['order_id']),
        'awb' => (string) $n['awb'],
        'receiver_name' => $str($n['receiver_name']),
        'receiver_mobile' => $str($n['receiver_mobile']),
        'receiver_city' => $str($n['receiver_city']),
        'receiver_pincode' => $str($n['receiver_pincode']),
        'courier' => (string) $n['courier'],
        'shipment_type' => (string) $n['shipment_type'],
        'payment_type' => (string) $n['payment_type'],
        'cod_amount' => $dec($n['cod_amount'], 2),
        'status' => (string) $n['status'],
        'actual_weight' => $dec($n['actual_weight'], 3),
        'length_cm' => $dec($n['length_cm'], 2),
        'width_cm' => $dec($n['width_cm'], 2),
        'height_cm' => $dec($n['height_cm'], 2),
        'vol_divisor' => (int) $n['vol_divisor'],
        'volumetric_weight' => $dec($n['volumetric_weight'], 3),
        'charged_weight' => $dec($n['charged_weight'], 3),
        'weight_basis' => (string) $n['weight_basis'],
        'delivery_charge' => $dec($n['delivery_charge'], 2),
        'rto_charge' => $dec($n['rto_charge'], 2),
        'other_charge' => $dec($n['other_charge'], 2),
        'remarks' => $str($n['remarks']),
        'delivered_at' => $str($n['delivered_at']),
        'rto_at' => $str($n['rto_at']),
    ];
}

/** पार्सल हटाएं (पूरा snapshot audit log में) */
function parcel_delete(int $id, ?string $note = null): bool
{
    return db_transaction(static function () use ($id, $note): bool {
        $old = q_one('SELECT * FROM parcels WHERE id = ? FOR UPDATE', [$id]);
        if (!$old) {
            return false;
        }
        q('DELETE FROM parcels WHERE id = ?', [$id]);
        audit_log('delete', 'parcel', $id, (string) $old['awb'], (int) $old['customer_id'],
            audit_deleted($old, array_merge(PARCEL_FIELDS, ['source', 'status_updated_at', 'created_at'])), $note, 'manual');
        return true;
    });
}
