<?php
/**
 * हिसाब-किताब: डैशबोर्ड समरी, कस्टमर-वार बैलेंस, लेजर (running balance), पार्सल फिल्टर।
 *
 * नियम:
 *   COD (डिलीवर)  = status Delivered वाले पार्सल का cod_amount
 *   कोरियर चार्ज  = सभी पार्सल का delivery_charge + other_charge  +  सिर्फ RTO पार्सल का rto_charge
 *   दिया गया पेमेंट = paid − received
 *   नेट          = COD − कोरियर चार्ज − दिया गया पेमेंट
 *                  (+) = कस्टमर को देना बाकी (COD Payable), (−) = कस्टमर से लेना बाकी (Courier Due)
 */
declare(strict_types=1);

const LEDGER_CATEGORIES = [
    'booking' => 'बुकिंग चार्ज',
    'cod'     => 'COD डिलीवर',
    'rto'     => 'RTO चार्ज',
    'payment' => 'पेमेंट',
];

/** एक कस्टमर (या null = सभी) की समरी */
function account_summary(?int $customerId = null): array
{
    $w = $customerId ? 'WHERE customer_id = ?' : '';
    $params = $customerId ? [$customerId] : [];
    $p = q_one(
        "SELECT COUNT(*) AS total,
                COALESCE(SUM(status = 'Booked'), 0) AS booked,
                COALESCE(SUM(status = 'In-Transit'), 0) AS in_transit,
                COALESCE(SUM(status = 'Delivered'), 0) AS delivered,
                COALESCE(SUM(status = 'RTO'), 0) AS rto,
                COALESCE(SUM(CASE WHEN status = 'Delivered' THEN cod_amount ELSE 0 END), 0) AS cod_delivered,
                COALESCE(SUM(CASE WHEN payment_type = 'COD' AND status IN ('Booked','In-Transit') THEN cod_amount ELSE 0 END), 0) AS cod_pending,
                COALESCE(SUM(delivery_charge), 0) AS delivery_charges,
                COALESCE(SUM(other_charge), 0) AS other_charges,
                COALESCE(SUM(CASE WHEN status = 'RTO' THEN rto_charge ELSE 0 END), 0) AS rto_charges
         FROM parcels {$w}",
        $params
    );
    $s = q_one(
        "SELECT COALESCE(SUM(CASE WHEN direction = 'paid' THEN amount ELSE 0 END), 0) AS paid,
                COALESCE(SUM(CASE WHEN direction = 'received' THEN amount ELSE 0 END), 0) AS received
         FROM settlements {$w}",
        $params
    );
    $cod = round((float) $p['cod_delivered'], 2);
    $charges = round((float) $p['delivery_charges'] + (float) $p['other_charges'] + (float) $p['rto_charges'], 2);
    $paid = round((float) $s['paid'], 2);
    $received = round((float) $s['received'], 2);
    $paidNet = round($paid - $received, 2);
    $net = round($cod - $charges - $paidNet, 2);
    return [
        'counts' => [
            'total' => (int) $p['total'], 'Booked' => (int) $p['booked'], 'In-Transit' => (int) $p['in_transit'],
            'Delivered' => (int) $p['delivered'], 'RTO' => (int) $p['rto'],
        ],
        'cod_delivered' => $cod,
        'cod_pending' => round((float) $p['cod_pending'], 2),
        'delivery_charges' => round((float) $p['delivery_charges'], 2),
        'other_charges' => round((float) $p['other_charges'], 2),
        'rto_charges' => round((float) $p['rto_charges'], 2),
        'charges' => $charges,
        'paid' => $paid,
        'received' => $received,
        'paid_net' => $paidNet,
        'net' => $net,
    ];
}

function balance_label(float $net): string
{
    if (abs($net) < 0.005) {
        return 'हिसाब बराबर';
    }
    return $net > 0 ? 'कस्टमर को देना बाकी (COD Payable)' : 'कस्टमर से लेना बाकी (Courier Due)';
}

function balance_class(float $net): string
{
    if (abs($net) < 0.005) {
        return 'bal-zero';
    }
    return $net > 0 ? 'bal-pos' : 'bal-neg';
}

/** कस्टमर-वार बैलेंस SQL (customers पेज और डैशबोर्ड) */
function customer_balance_sql(): string
{
    return "SELECT u.id, u.customer_code, u.name, u.company_name, u.username, u.email, u.phone, u.is_active, u.last_login_at, u.created_at,
                   COALESCE(pa.cnt, 0) AS parcels,
                   COALESCE(pa.cod, 0) AS cod_delivered,
                   COALESCE(pa.charges, 0) AS charges,
                   COALESCE(st.paid_net, 0) AS paid_net,
                   ROUND(COALESCE(pa.cod, 0) - COALESCE(pa.charges, 0) - COALESCE(st.paid_net, 0), 2) AS net
            FROM users u
            LEFT JOIN (
                SELECT customer_id, COUNT(*) AS cnt,
                       SUM(CASE WHEN status = 'Delivered' THEN cod_amount ELSE 0 END) AS cod,
                       SUM(delivery_charge + other_charge + CASE WHEN status = 'RTO' THEN rto_charge ELSE 0 END) AS charges
                FROM parcels GROUP BY customer_id
            ) pa ON pa.customer_id = u.id
            LEFT JOIN (
                SELECT customer_id, SUM(CASE WHEN direction = 'paid' THEN amount ELSE -amount END) AS paid_net
                FROM settlements GROUP BY customer_id
            ) st ON st.customer_id = u.id
            WHERE u.role = 'customer'";
}

// ======================================================================
// लेजर
// ======================================================================

/** लेजर की सभी एंट्री (UNION) — हर एंट्री अपनी असली तारीख पर */
function ledger_union_sql(): string
{
    return "
        SELECT 'booking' AS cat, p.booking_date AS d, 1 AS ord, p.id AS ref_id, p.awb AS ref,
               CONCAT_WS(' • ', p.courier, NULLIF(p.receiver_name, ''), NULLIF(p.receiver_city, ''), CONCAT(TRIM(TRAILING '.' FROM TRIM(TRAILING '0' FROM p.charged_weight)), ' kg')) AS descr,
               0 AS credit, (p.delivery_charge + p.other_charge) AS debit
        FROM parcels p WHERE p.customer_id = ? AND (p.delivery_charge + p.other_charge) > 0
        UNION ALL
        SELECT 'cod', COALESCE(p.delivered_at, DATE(p.status_updated_at), p.booking_date), 2, p.id, p.awb,
               CONCAT_WS(' • ', p.courier, NULLIF(p.receiver_name, ''), NULLIF(p.receiver_city, '')),
               p.cod_amount, 0
        FROM parcels p WHERE p.customer_id = ? AND p.status = 'Delivered' AND p.cod_amount > 0
        UNION ALL
        SELECT 'rto', COALESCE(p.rto_at, DATE(p.status_updated_at), p.booking_date), 3, p.id, p.awb,
               CONCAT_WS(' • ', p.courier, NULLIF(p.receiver_name, ''), NULLIF(p.receiver_city, '')),
               0, p.rto_charge
        FROM parcels p WHERE p.customer_id = ? AND p.status = 'RTO' AND p.rto_charge > 0
        UNION ALL
        SELECT 'payment', s.payment_date, 4, s.id, s.reference_no,
               CONCAT_WS(' • ', CASE WHEN s.direction = 'paid' THEN 'कस्टमर को दिया' ELSE 'कस्टमर से मिला' END, s.mode, NULLIF(s.remarks, '')),
               CASE WHEN s.direction = 'received' THEN s.amount ELSE 0 END,
               CASE WHEN s.direction = 'paid' THEN s.amount ELSE 0 END
        FROM settlements s WHERE s.customer_id = ?";
}

/**
 * लेजर: opening, entries (running balance), category totals, closing.
 * बैलेंस हमेशा सभी कैटेगरी मिलाकर; $category सिर्फ दिखने वाली एंट्री छांटता है।
 */
function ledger(int $customerId, string $from = '', string $to = '', string $category = ''): array
{
    $union = ledger_union_sql();
    $base = [$customerId, $customerId, $customerId, $customerId];
    $opening = 0.0;
    if ($from !== '') {
        $opening = (float) q_val("SELECT COALESCE(SUM(credit - debit), 0) FROM ({$union}) t WHERE t.d < ?", array_merge($base, [$from]));
    }
    $where = [];
    $params = $base;
    if ($from !== '') {
        $where[] = 't.d >= ?';
        $params[] = $from;
    }
    if ($to !== '') {
        $where[] = 't.d <= ?';
        $params[] = $to;
    }
    $sql = "SELECT * FROM ({$union}) t" . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY t.d, t.ord, t.ref_id';
    $all = q_all($sql, $params);

    $cats = [];
    foreach (LEDGER_CATEGORIES as $k => $label) {
        $cats[$k] = ['label' => $label, 'count' => 0, 'credit' => 0.0, 'debit' => 0.0];
    }
    $bal = round($opening, 2);
    $credit = 0.0;
    $debit = 0.0;
    $rows = [];
    $fCredit = 0.0;
    $fDebit = 0.0;
    foreach ($all as $r) {
        $c = round((float) $r['credit'], 2);
        $d = round((float) $r['debit'], 2);
        $bal = round($bal + $c - $d, 2);
        $credit += $c;
        $debit += $d;
        $cats[$r['cat']]['count']++;
        $cats[$r['cat']]['credit'] += $c;
        $cats[$r['cat']]['debit'] += $d;
        if ($category === '' || $r['cat'] === $category) {
            $r['credit'] = $c;
            $r['debit'] = $d;
            $r['balance'] = $bal;
            $r['cat_label'] = LEDGER_CATEGORIES[$r['cat']] ?? $r['cat'];
            $rows[] = $r;
            $fCredit += $c;
            $fDebit += $d;
        }
    }
    foreach ($cats as &$cv) {
        $cv['credit'] = round($cv['credit'], 2);
        $cv['debit'] = round($cv['debit'], 2);
    }
    unset($cv);
    return [
        'opening' => round($opening, 2),
        'credit' => round($credit, 2),
        'debit' => round($debit, 2),
        'closing' => round($opening + $credit - $debit, 2),
        'rows' => $rows,
        'cats' => $cats,
        'filtered_credit' => round($fCredit, 2),
        'filtered_debit' => round($fDebit, 2),
        'count' => count($all),
    ];
}

/** लेजर फिल्टर (GET से) */
function ledger_filters(array $src): array
{
    $from = req_str($src, 'from');
    $to = req_str($src, 'to');
    $cat = req_str($src, 'category');
    return [
        'from' => valid_ymd($from) ? $from : '',
        'to' => valid_ymd($to) ? $to : '',
        'category' => isset(LEDGER_CATEGORIES[$cat]) ? $cat : '',
    ];
}

// ======================================================================
// पार्सल फिल्टर + सर्च (list, JSON, export सब यही)
// ======================================================================

/**
 * GET params से फिल्टर। कस्टमर के लिए customer_id हमेशा session से (request की वैल्यू अनदेखी)।
 */
function parcel_filters(array $src, array $user): array
{
    $pick = static function (string $k, array $allowed) use ($src): string {
        $v = req_str($src, $k);
        return in_array($v, $allowed, true) ? $v : '';
    };
    $from = req_str($src, 'from');
    $to = req_str($src, 'to');
    $f = [
        'q' => mb_substr(req_str($src, 'q'), 0, 100),
        'from' => valid_ymd($from) ? $from : '',
        'to' => valid_ymd($to) ? $to : '',
        'courier' => mb_substr(req_str($src, 'courier'), 0, 50),
        'shipment_type' => $pick('shipment_type', SHIPMENT_TYPES),
        'status' => $pick('status', PARCEL_STATUSES),
        'payment_type' => $pick('payment_type', PAYMENT_TYPES),
        'weight_basis' => $pick('weight_basis', WEIGHT_BASES),
        'customer_id' => 0,
    ];
    if ($user['role'] === 'admin') {
        $cid = req_str($src, 'customer_id');
        $f['customer_id'] = ctype_digit($cid) ? (int) $cid : 0;
    } else {
        $f['customer_id'] = (int) $user['id'];
    }
    return $f;
}

/**
 * LIKE pattern: %, _ और ! को ! से escape (SQL में हमेशा LIKE ? ESCAPE '!' के साथ)।
 * backslash की जगह ! इसलिए कि NO_BACKSLASH_ESCAPES वाले MySQL में भी एक जैसा चले।
 */
function like_escape(string $s): string
{
    return '%' . strtr($s, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
}

/** मोबाइल सर्च के लिए: "+91 98765-43210" -> "9876543210" */
function search_digits(string $q): string
{
    $d = preg_replace('/\D+/', '', $q) ?? '';
    if (strlen($d) === 12 && strpos($d, '91') === 0) {
        $d = substr($d, 2);
    } elseif (strlen($d) === 11 && $d[0] === '0') {
        $d = substr($d, 1);
    }
    return $d;
}

/** @return array{0:string, 1:array} WHERE sql (p = parcels, u = users) और params */
function parcel_where(array $f, array $user): array
{
    $w = ['1=1'];
    $params = [];
    if ($user['role'] !== 'admin') {
        $w[] = 'p.customer_id = ?';
        $params[] = (int) $user['id'];
    } elseif ($f['customer_id'] > 0) {
        $w[] = 'p.customer_id = ?';
        $params[] = $f['customer_id'];
    }
    if ($f['from'] !== '') {
        $w[] = 'p.booking_date >= ?';
        $params[] = $f['from'];
    }
    if ($f['to'] !== '') {
        $w[] = 'p.booking_date <= ?';
        $params[] = $f['to'];
    }
    foreach (['courier', 'shipment_type', 'status', 'payment_type', 'weight_basis'] as $k) {
        if ($f[$k] !== '') {
            $w[] = "p.{$k} = ?";
            $params[] = $f[$k];
        }
    }
    $q = trim($f['q']);
    if ($q !== '') {
        $like = like_escape($q);
        $or = [];
        foreach (['p.awb', 'p.order_id', 'p.receiver_name', 'p.receiver_city', 'p.receiver_pincode', 'p.courier', 'p.remarks', 'p.receiver_mobile'] as $col) {
            $or[] = "{$col} LIKE ? ESCAPE '!'";
            $params[] = $like;
        }
        $digits = search_digits($q);
        if (strlen($digits) >= 4 && $digits !== $q) {
            $or[] = "p.receiver_mobile LIKE ? ESCAPE '!'";
            $params[] = like_escape($digits);
        }
        if ($user['role'] === 'admin') {
            foreach (['u.customer_code', 'u.name', 'u.company_name'] as $col) {
                $or[] = "{$col} LIKE ? ESCAPE '!'";
                $params[] = $like;
            }
        }
        $w[] = '(' . implode(' OR ', $or) . ')';
    }
    return [implode(' AND ', $w), $params];
}

/** फिल्टर के हिसाब से कुल */
function parcel_totals(string $where, array $params): array
{
    $t = q_one(
        "SELECT COUNT(*) AS cnt,
                COALESCE(SUM(p.cod_amount), 0) AS cod_total,
                COALESCE(SUM(CASE WHEN p.status = 'Delivered' THEN p.cod_amount ELSE 0 END), 0) AS cod_delivered,
                COALESCE(SUM(p.delivery_charge + p.other_charge + CASE WHEN p.status = 'RTO' THEN p.rto_charge ELSE 0 END), 0) AS charges,
                COALESCE(SUM(p.charged_weight), 0) AS weight
         FROM parcels p JOIN users u ON u.id = p.customer_id WHERE {$where}",
        $params
    );
    return [
        'count' => (int) $t['cnt'],
        'cod_total' => round((float) $t['cod_total'], 2),
        'cod_delivered' => round((float) $t['cod_delivered'], 2),
        'charges' => round((float) $t['charges'], 2),
        'weight' => round((float) $t['weight'], 3),
    ];
}

/** लिस्ट/एक्सपोर्ट के कॉलम */
function parcel_select_sql(): string
{
    return 'SELECT p.*, (p.delivery_charge + p.other_charge + CASE WHEN p.status = \'RTO\' THEN p.rto_charge ELSE 0 END) AS total_charge,
                   u.customer_code, u.name AS customer_name, u.company_name
            FROM parcels p JOIN users u ON u.id = p.customer_id';
}

/** कोरियर की सूची (फिल्टर dropdown) */
function courier_list(?int $customerId = null): array
{
    if ($customerId) {
        return q('SELECT DISTINCT courier FROM parcels WHERE customer_id = ? ORDER BY courier', [$customerId])->fetchAll(PDO::FETCH_COLUMN);
    }
    return q('SELECT DISTINCT courier FROM parcels ORDER BY courier')->fetchAll(PDO::FETCH_COLUMN);
}

/** कस्टमर dropdown */
function customer_options(bool $activeOnly = false): array
{
    return q_all("SELECT id, customer_code, name, company_name, is_active FROM users WHERE role = 'customer'"
        . ($activeOnly ? ' AND is_active = 1' : '') . ' ORDER BY customer_code');
}

function customer_option_label(array $c): string
{
    return $c['customer_code'] . ' - ' . $c['name'] . ($c['company_name'] ? ' (' . $c['company_name'] . ')' : '') . ((int) $c['is_active'] ? '' : ' [Inactive]');
}
