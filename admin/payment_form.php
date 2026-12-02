<?php
/** एडमिन: पेमेंट एंट्री एडिट ("बदलाव का कारण" जरूरी) / डिलीट + इतिहास */
declare(strict_types=1);
require dirname(__DIR__) . '/includes/bootstrap.php';
require APP_ROOT . '/includes/accounting.php';
require APP_ROOT . '/includes/parcel_service.php';
require APP_ROOT . '/includes/settlement_service.php';

$user = require_login('admin');
$id = get_int('id');
$row = $id > 0 ? q_one('SELECT * FROM settlements WHERE id = ?', [$id]) : null;
if (!$row) {
    not_found('यह पेमेंट एंट्री नहीं मिली (शायद हटा दी गई है)।');
}
$errors = [];
$v = $row;

if (is_post()) {
    $reason = mb_substr(post_str('reason'), 0, 300);
    if (post_str('action') === 'delete') {
        settlement_delete($id, $reason);
        flash('success', 'पेमेंट एंट्री हटा दी गई (पूरा रिकॉर्ड बदलाव रिकॉर्ड में सुरक्षित है)।');
        redirect(url('admin/payments.php', ['customer_id' => $row['customer_id']]));
    }
    [$d, $errors] = settlement_validate($_POST);
    if (mb_strlen($reason) < 3) {
        $errors[] = 'बदलाव का कारण लिखना जरूरी है (कम से कम 3 अक्षर)।';
    }
    if (!$errors) {
        $diff = settlement_update($id, $d, $reason);
        flash($diff ? 'success' : 'info', $diff ? 'पेमेंट एंट्री अपडेट हो गई।' : 'कोई बदलाव नहीं था।');
        redirect(url('admin/payment_form.php', ['id' => $id]));
    }
    foreach (['customer_id', 'direction', 'amount', 'payment_date', 'mode', 'reference_no', 'remarks'] as $k) {
        $v[$k] = post_str($k);
    }
}

$customers = customer_options();
$history = audit_history('settlement', $id);

$GLOBALS['page_title'] = 'पेमेंट एंट्री एडिट #' . $id;
$GLOBALS['active_nav'] = 'payments';
$GLOBALS['page_scripts'] = ['payments.js'];
require APP_ROOT . '/includes/layout_header.php';
?>
<?php if ($errors): ?>
<div class="alert alert-error" role="alert"><strong>बदलाव सेव नहीं हुआ:</strong><ul><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>

<form method="post" class="card" id="paymentForm" data-balance="<?= e(url('ajax/balance.php')) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save">
    <div class="grid-4">
        <div><label for="p_customer">कस्टमर *</label>
            <select id="p_customer" name="customer_id" required class="js-balance-customer">
                <?php foreach ($customers as $c): ?><option value="<?= (int) $c['id'] ?>"<?= (string) $c['id'] === (string) $v['customer_id'] ? ' selected' : '' ?>><?= e(customer_option_label($c)) ?></option><?php endforeach; ?>
            </select></div>
        <div><label for="p_direction">टाइप *</label>
            <select id="p_direction" name="direction"><?= options_html(['paid' => 'कस्टमर को दिया (COD पेमेंट)', 'received' => 'कस्टमर से मिला (Courier Due)'], (string) $v['direction'], true) ?></select></div>
        <div><label for="p_amount">अमाउंट (₹) *</label><input type="text" id="p_amount" name="amount" value="<?= e($v['amount']) ?>" required inputmode="decimal" maxlength="15"></div>
        <div><label for="p_date">तारीख *</label><input type="date" id="p_date" name="payment_date" value="<?= e($v['payment_date']) ?>" max="<?= e(today()) ?>" required></div>
        <div><label for="p_mode">मोड *</label><select id="p_mode" name="mode"><?= options_html(PAYMENT_MODES, (string) $v['mode']) ?></select></div>
        <div><label for="p_ref">UTR / Ref नंबर</label><input type="text" id="p_ref" name="reference_no" value="<?= e($v['reference_no']) ?>" maxlength="64"></div>
        <div class="span-2"><label for="p_remarks">Remarks</label><input type="text" id="p_remarks" name="remarks" value="<?= e($v['remarks']) ?>" maxlength="500"></div>
    </div>
    <label for="p_reason">बदलाव का कारण * <small class="muted">(बदलाव रिकॉर्ड में दर्ज होगा)</small></label>
    <input type="text" id="p_reason" name="reason" required minlength="3" maxlength="300" placeholder="जैसे: UTR गलत लिखा था">
    <div class="live-balance" id="liveBalance" aria-live="polite"></div>
    <div class="form-actions">
        <button type="submit" class="btn btn-primary">बदलाव सेव करें</button>
        <a class="btn btn-light" href="<?= e(url('admin/payments.php')) ?>">वापस</a>
    </div>
</form>

<form method="post" class="card danger-zone" data-confirm="क्या आप यह पेमेंट एंट्री (<?= e(inr($row['amount'])) ?>) सच में हटाना चाहते हैं?">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="delete">
    <label for="d_reason">हटाने का कारण</label>
    <input type="text" id="d_reason" name="reason" maxlength="300" placeholder="जैसे: डुप्लीकेट एंट्री">
    <button type="submit" class="btn btn-danger">एंट्री हटाएं</button>
</form>

<div class="card">
    <h2>इस एंट्री का बदलाव इतिहास</h2>
    <?php require APP_ROOT . '/includes/views/history.php'; ?>
</div>
<?php require APP_ROOT . '/includes/layout_footer.php';
