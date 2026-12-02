<?php
/**
 * पेमेंट (COD सेटलमेंट) और कस्टमर से जुड़े service functions.
 */
declare(strict_types=1);

const SETTLEMENT_FIELDS = ['customer_id', 'payment_date', 'amount', 'direction', 'mode', 'reference_no', 'remarks'];

/**
 * फॉर्म इनपुट जांचें।
 * @return array{0: array, 1: array} [data, errors]
 */
function settlement_validate(array $in): array
{
    $errors = [];
    $d = [];
    $cid = req_str($in, 'customer_id');
    $cust = ctype_digit($cid) ? find_customer_by_id((int) $cid) : null;
    if (!$cust) {
        $errors[] = 'कस्टमर चुनें।';
    }
    $d['customer_id'] = $cust ? (int) $cust['id'] : 0;

    $dir = req_str($in, 'direction');
    if (!in_array($dir, ['paid', 'received'], true)) {
        $errors[] = 'टाइप चुनें (कस्टमर को दिया / कस्टमर से मिला)।';
    }
    $d['direction'] = $dir;

    [$amt, $err] = n_amount(req_str($in, 'amount'), 'अमाउंट');
    if ($err !== null || req_str($in, 'amount') === '') {
        $errors[] = $err ?? 'अमाउंट जरूरी है।';
    } elseif ($amt <= 0) {
        $errors[] = 'अमाउंट 0 से ज्यादा होना चाहिए।';
    }
    $d['amount'] = $amt !== null ? number_format((float) $amt, 2, '.', '') : '0.00';

    $date = req_str($in, 'payment_date');
    if (!valid_ymd($date)) {
        $errors[] = 'सही तारीख चुनें।';
    } elseif ($date > today()) {
        $errors[] = 'पेमेंट की तारीख आने वाले दिन की नहीं हो सकती।';
    } elseif ($date < '2000-01-01') {
        $errors[] = 'पेमेंट की तारीख बहुत पुरानी है।';
    }
    $d['payment_date'] = $date;

    $mode = req_str($in, 'mode');
    if (!in_array($mode, PAYMENT_MODES, true)) {
        $errors[] = 'पेमेंट मोड चुनें।';
    }
    $d['mode'] = $mode;

    [$ref] = n_text(req_str($in, 'reference_no'), 64, 'UTR/Ref');
    if ($ref === null) {
        $errors[] = 'UTR/Ref 64 अक्षर से लंबा नहीं हो सकता।';
    }
    $d['reference_no'] = ($ref === null || $ref === '') ? null : $ref;

    [$rem] = n_text(req_str($in, 'remarks'), 500, 'Remarks');
    if ($rem === null) {
        $errors[] = 'Remarks 500 अक्षर से लंबा नहीं हो सकता।';
    }
    $d['remarks'] = ($rem === null || $rem === '') ? null : $rem;
    return [$d, $errors];
}

function settlement_create(array $d, int $adminId): int
{
    return db_transaction(static function () use ($d, $adminId): int {
        q('INSERT INTO settlements (customer_id, payment_date, amount, direction, mode, reference_no, remarks, created_by) VALUES (?,?,?,?,?,?,?,?)',
            [$d['customer_id'], $d['payment_date'], $d['amount'], $d['direction'], $d['mode'], $d['reference_no'], $d['remarks'], $adminId]);
        $id = (int) db()->lastInsertId();
        audit_log('create', 'settlement', $id, $d['reference_no'] ?? ('₹' . $d['amount']), $d['customer_id'], audit_created($d, SETTLEMENT_FIELDS));
        return $id;
    }, 3, false);
}

/** @return array|null बदली फील्ड (null = कोई बदलाव नहीं) */
function settlement_update(int $id, array $d, string $reason): ?array
{
    return db_transaction(static function () use ($id, $d, $reason): ?array {
        $old = q_one('SELECT * FROM settlements WHERE id = ? FOR UPDATE', [$id]);
        if (!$old) {
            throw new RuntimeException('not found');
        }
        $diff = audit_diff($old, $d, SETTLEMENT_FIELDS);
        if (!$diff) {
            return null;
        }
        q('UPDATE settlements SET customer_id = ?, payment_date = ?, amount = ?, direction = ?, mode = ?, reference_no = ?, remarks = ? WHERE id = ?',
            [$d['customer_id'], $d['payment_date'], $d['amount'], $d['direction'], $d['mode'], $d['reference_no'], $d['remarks'], $id]);
        audit_log('update', 'settlement', $id, $d['reference_no'] ?? $old['reference_no'] ?? ('₹' . $d['amount']), $d['customer_id'], $diff, 'कारण: ' . $reason);
        return $diff;
    }, 3, false);
}

function settlement_delete(int $id, string $reason = ''): bool
{
    return db_transaction(static function () use ($id, $reason): bool {
        $old = q_one('SELECT * FROM settlements WHERE id = ? FOR UPDATE', [$id]);
        if (!$old) {
            return false;
        }
        q('DELETE FROM settlements WHERE id = ?', [$id]);
        audit_log('delete', 'settlement', $id, $old['reference_no'] ?? ('₹' . $old['amount']), (int) $old['customer_id'],
            audit_deleted($old, array_merge(SETTLEMENT_FIELDS, ['created_by', 'created_at'])), $reason !== '' ? 'कारण: ' . $reason : null);
        return true;
    }, 3, false);
}

// ======================================================================
// कस्टमर
// ======================================================================

const CUSTOMER_AUDIT_FIELDS = ['customer_code', 'name', 'company_name', 'username', 'email', 'phone', 'is_active'];

/** अगला कस्टमर कोड: C0001, C0002 ... */
function next_customer_code(): string
{
    $max = (int) q_val("SELECT COALESCE(MAX(CAST(SUBSTRING(customer_code, 2) AS UNSIGNED)), 0) FROM users WHERE customer_code REGEXP '^C[0-9]+$'");
    return 'C' . str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
}

/**
 * कस्टमर फॉर्म जांचें।
 * @return array{0: array, 1: array}
 */
function customer_validate(array $in, ?array $existing): array
{
    $errors = [];
    $d = [];
    $code = strtoupper(req_str($in, 'customer_code'));
    if ($code !== '' && !preg_match('/^[A-Z0-9_\-]{2,20}$/', $code)) {
        $errors[] = 'कस्टमर कोड में 2-20 अंग्रेजी अक्षर/अंक (- _) ही हो सकते हैं।';
    }
    if ($code !== '' && ctype_digit($code)) {
        $errors[] = 'कस्टमर कोड सिर्फ अंकों का नहीं हो सकता (अंदरूनी ID से गड़बड़ी से बचने के लिए), जैसे C0012 लिखें।';
    }
    $d['customer_code'] = $code;

    [$name] = n_text(req_str($in, 'name'), 100, 'नाम');
    if ($name === null || $name === '') {
        $errors[] = 'नाम जरूरी है (100 अक्षर तक)।';
    }
    $d['name'] = (string) $name;
    [$company] = n_text(req_str($in, 'company_name'), 150, 'कंपनी');
    $d['company_name'] = ($company === null || $company === '') ? null : $company;

    $username = strtolower(req_str($in, 'username'));
    if (!preg_match('/^[a-z0-9._\-]{3,50}$/', $username)) {
        $errors[] = 'यूजरनेम 3-50 अक्षर का हो (a-z, 0-9, . _ -)।';
    }
    $d['username'] = $username;

    $email = strtolower(req_str($in, 'email'));
    if ($email !== '' && (filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 150)) {
        $errors[] = 'ईमेल सही नहीं है।';
    }
    $d['email'] = $email === '' ? null : $email;

    $phone = req_str($in, 'phone');
    if ($phone !== '') {
        [$ph, $err] = n_mobile($phone);
        if ($err) {
            $errors[] = 'मोबाइल नंबर सही नहीं है (10 अंक)।';
        }
        $d['phone'] = $ph;
    } else {
        $d['phone'] = null;
    }
    $d['is_active'] = req_str($in, 'is_active') === '1' ? 1 : 0;

    // unique जांच
    $selfId = $existing ? (int) $existing['id'] : 0;
    if ($username !== '' && q_val('SELECT id FROM users WHERE username = ? AND id <> ?', [$username, $selfId])) {
        $errors[] = 'यह यूजरनेम पहले से इस्तेमाल में है।';
    }
    if ($d['email'] && q_val('SELECT id FROM users WHERE email = ? AND id <> ?', [$d['email'], $selfId])) {
        $errors[] = 'यह ईमेल पहले से इस्तेमाल में है।';
    }
    if ($code !== '' && q_val('SELECT id FROM users WHERE customer_code = ? AND id <> ?', [$code, $selfId])) {
        $errors[] = 'यह कस्टमर कोड पहले से इस्तेमाल में है।';
    }
    return [$d, $errors];
}
