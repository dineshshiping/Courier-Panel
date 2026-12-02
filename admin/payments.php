<?php
/** एडमिन: पेमेंट (COD सेटलमेंट) — नई एंट्री + हिस्ट्री (फिल्टर, सर्च) */
declare(strict_types=1);
require dirname(__DIR__) . '/includes/bootstrap.php';
require APP_ROOT . '/includes/accounting.php';
require APP_ROOT . '/includes/parcel_service.php';
require APP_ROOT . '/includes/settlement_service.php';

$user = require_login('admin');
$errors = [];
$v = ['customer_id' => get_str('customer_id'), 'direction' => 'paid', 'amount' => '', 'payment_date' => today(), 'mode' => 'Bank Transfer', 'reference_no' => '', 'remarks' => ''];

if (is_post()) {
    [$d, $errors] = settlement_validate($_POST);
    if (!$errors) {
        $newId = settlement_create($d, (int) $user['id']);
        flash('success', 'पेमेंट एंट्री सेव हो गई (' . direction_label($d['direction']) . ' ' . inr($d['amount']) . ')।');
        redirect(url('admin/payments.php', ['customer_id' => $d['customer_id'], 'hl' => $newId]));
    }
    foreach ($v as $k => $_) {
        $v[$k] = post_str($k);
    }
}

// ---------- हिस्ट्री फिल्टर ----------
$fc = get_int('customer_id');
$from = valid_ymd(get_str('from')) ? get_str('from') : '';
$to = valid_ymd(get_str('to')) ? get_str('to') : '';
$dir = in_array(get_str('direction'), ['paid', 'received'], true) ? get_str('direction') : '';
$q = mb_substr(get_str('q'), 0, 100);
$where = ['1=1'];
$params = [];
if ($fc > 0) {
    $where[] = 's.customer_id = ?';
    $params[] = $fc;
}
if ($from !== '') {
    $where[] = 's.payment_date >= ?';
    $params[] = $from;
}
if ($to !== '') {
    $where[] = 's.payment_date <= ?';
    $params[] = $to;
}
if ($dir !== '') {
    $where[] = 's.direction = ?';
    $params[] = $dir;
}
if ($q !== '') {
    $like = like_escape($q);
    $or = ["s.reference_no LIKE ? ESCAPE '!'", "s.remarks LIKE ? ESCAPE '!'", "s.mode LIKE ? ESCAPE '!'", "u.customer_code LIKE ? ESCAPE '!'", "u.name LIKE ? ESCAPE '!'", "u.company_name LIKE ? ESCAPE '!'"];
    array_push($params, $like, $like, $like, $like, $like, $like);
    $amt = str_replace([',', '₹', ' '], '', $q);
    if (preg_match('/^\d+(\.\d{1,2})?$/', $amt)) {
        $or[] = 's.amount = ?';
        $params[] = $amt;
    }
    $where[] = '(' . implode(' OR ', $or) . ')';
}
$w = implode(' AND ', $where);
$tot = q_one("SELECT COUNT(*) AS c,
                     COALESCE(SUM(CASE WHEN s.direction='paid' THEN s.amount ELSE 0 END),0) AS paid,
                     COALESCE(SUM(CASE WHEN s.direction='received' THEN s.amount ELSE 0 END),0) AS received
              FROM settlements s JOIN users u ON u.id = s.customer_id WHERE {$w}", $params);
$pg = paginate((int) $tot['c'], max(1, get_int('page', 1)), 50);
$rows = q_all("SELECT s.*, u.customer_code, u.name AS customer_name, u.company_name, a.username AS created_by_name
               FROM settlements s JOIN users u ON u.id = s.customer_id LEFT JOIN users a ON a.id = s.created_by
               WHERE {$w} ORDER BY s.payment_date DESC, s.id DESC LIMIT {$pg['per']} OFFSET {$pg['offset']}", $params);
$customers = customer_options();
$hl = get_int('hl');

$GLOBALS['page_title'] = 'पेमेंट (COD सेटलमेंट)';
$GLOBALS['active_nav'] = 'payments';
$GLOBALS['page_scripts'] = ['payments.js'];
require APP_ROOT . '/includes/layout_header.php';
?>
<?php if ($errors): ?>
<div class="alert alert-error" role="alert"><strong>एंट्री सेव नहीं हुई:</strong><ul><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>

<form method="post" class="card" id="paymentForm" data-balance="<?= e(url('ajax/balance.php')) ?>">
    <?= csrf_field() ?>
    <h2>नई पेमेंट एंट्री</h2>
    <div class="grid-4">
        <div>
            <label for="p_customer">कस्टमर *</label>
            <select id="p_customer" name="customer_id" required class="js-balance-customer">
                <option value="">— कस्टमर चुनें —</option>
                <?php foreach ($customers as $c): ?><option value="<?= (int) $c['id'] ?>"<?= (string) $c['id'] === (string) $v['customer_id'] ? ' selected' : '' ?>><?= e(customer_option_label($c)) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div>
            <label for="p_direction">टाइप *</label>
            <select id="p_direction" name="direction"><?= options_html(['paid' => 'कस्टमर को दिया (COD पेमेंट)', 'received' => 'कस्टमर से मिला (Courier Due)'], (string) $v['direction'], true) ?></select>
        </div>
        <div>
            <label for="p_amount">अमाउंट (₹) *</label>
            <input type="text" id="p_amount" name="amount" value="<?= e($v['amount']) ?>" required inputmode="decimal" maxlength="15">
        </div>
        <div>
            <label for="p_date">तारीख *</label>
            <input type="date" id="p_date" name="payment_date" value="<?= e($v['payment_date']) ?>" max="<?= e(today()) ?>" required>
        </div>
        <div>
            <label for="p_mode">मोड *</label>
            <select id="p_mode" name="mode"><?= options_html(PAYMENT_MODES, (string) $v['mode']) ?></select>
        </div>
        <div>
            <label for="p_ref">UTR / Ref नंबर</label>
            <input type="text" id="p_ref" name="reference_no" value="<?= e($v['reference_no']) ?>" maxlength="64">
        </div>
        <div class="span-2">
            <label for="p_remarks">Remarks</label>
            <input type="text" id="p_remarks" name="remarks" value="<?= e($v['remarks']) ?>" maxlength="500">
        </div>
    </div>
    <div class="live-balance" id="liveBalance" aria-live="polite"></div>
    <div class="form-actions"><button type="submit" class="btn btn-primary">एंट्री सेव करें</button></div>
</form>

<form method="get" class="card filters">
    <h2>पेमेंट हिस्ट्री</h2>
    <div class="filter-grid">
        <div class="f-search"><label for="h_q">सर्च</label><input type="search" id="h_q" name="q" value="<?= e($q) ?>" placeholder="UTR, अमाउंट (5200 / 5,200), remarks, मोड, कस्टमर" maxlength="100"></div>
        <div><label for="h_c">कस्टमर</label>
            <select id="h_c" name="customer_id"><option value="">सभी</option>
                <?php foreach ($customers as $c): ?><option value="<?= (int) $c['id'] ?>"<?= $fc === (int) $c['id'] ? ' selected' : '' ?>><?= e(customer_option_label($c)) ?></option><?php endforeach; ?>
            </select></div>
        <div><label for="h_from">तारीख से</label><input type="date" id="h_from" name="from" value="<?= e($from) ?>"></div>
        <div><label for="h_to">तारीख तक</label><input type="date" id="h_to" name="to" value="<?= e($to) ?>"></div>
        <div><label for="h_dir">टाइप</label><select id="h_dir" name="direction"><?= options_html(['' => 'सभी', 'paid' => 'कस्टमर को दिया', 'received' => 'कस्टमर से मिला'], $dir, true) ?></select></div>
    </div>
    <div class="filter-actions">
        <button type="submit" class="btn btn-primary">फिल्टर लगाएं</button>
        <a class="btn btn-light" href="<?= e(url('admin/payments.php')) ?>">सब हटाएं</a>
    </div>
</form>

<div class="totals-bar">
    <span>एंट्री: <b><?= num_in($tot['c'], 0) ?></b></span>
    <span>कस्टमर को दिया: <b><?= e(inr($tot['paid'])) ?></b></span>
    <span>कस्टमर से मिला: <b><?= e(inr($tot['received'])) ?></b></span>
    <span>नेट दिया: <b><?= e(inr((float) $tot['paid'] - (float) $tot['received'])) ?></b></span>
</div>

<div class="card">
    <div class="table-wrap">
    <table class="table responsive">
        <thead><tr><th>तारीख</th><th>कस्टमर</th><th>टाइप</th><th class="num">अमाउंट</th><th>मोड</th><th>UTR / Ref</th><th>Remarks</th><th></th></tr></thead>
        <tbody>
        <?php if (!$rows): ?><tr><td colspan="8" class="empty">कोई पेमेंट एंट्री नहीं मिली।</td></tr><?php endif; ?>
        <?php foreach ($rows as $r): ?>
            <tr<?= $hl === (int) $r['id'] ? ' class="row-hl"' : '' ?>>
                <td data-label="तारीख"><?= e(fmt_date($r['payment_date'])) ?></td>
                <td data-label="कस्टमर"><?= e($r['customer_code']) ?> — <?= e($r['customer_name']) ?></td>
                <td data-label="टाइप"><span class="badge <?= $r['direction'] === 'paid' ? 'b-transit' : 'b-delivered' ?>"><?= e(direction_label($r['direction'])) ?></span></td>
                <td data-label="अमाउंट" class="num"><strong><?= e(inr($r['amount'])) ?></strong></td>
                <td data-label="मोड"><?= e($r['mode']) ?></td>
                <td data-label="UTR / Ref"><?= e($r['reference_no']) ?></td>
                <td data-label="Remarks"><?= e($r['remarks']) ?></td>
                <td data-label=""><a class="btn btn-sm" href="<?= e(url('admin/payment_form.php', ['id' => $r['id']])) ?>">एडिट</a></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?= pagination_html($pg) ?>
</div>
<?php require APP_ROOT . '/includes/layout_footer.php';
