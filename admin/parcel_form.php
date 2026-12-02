<?php
/** एडमिन: पार्सल मैन्युअल एंट्री / एडिट / डिलीट + उसका बदलाव इतिहास */
declare(strict_types=1);
require dirname(__DIR__) . '/includes/bootstrap.php';
require APP_ROOT . '/includes/accounting.php';
require APP_ROOT . '/includes/parcel_service.php';

$user = require_login('admin');
$id = get_int('id');
$parcel = $id > 0 ? q_one('SELECT p.*, u.customer_code FROM parcels p JOIN users u ON u.id = p.customer_id WHERE p.id = ?', [$id]) : null;
if ($id > 0 && !$parcel) {
    not_found('यह पार्सल नहीं मिला (शायद हटा दिया गया है)।');
}

$formFields = ['customer_code', 'booking_date', 'order_id', 'awb', 'receiver_name', 'receiver_mobile', 'receiver_city', 'receiver_pincode',
    'courier', 'shipment_type', 'payment_type', 'cod_amount', 'status', 'status_date', 'actual_weight', 'length_cm', 'width_cm', 'height_cm',
    'vol_divisor', 'delivery_charge', 'rto_charge', 'other_charge', 'remarks'];
$errors = [];

if (is_post()) {
    if (post_str('action') === 'delete' && $parcel) {
        parcel_delete((int) $parcel['id'], 'एडमिन पैनल से हटाया');
        flash('success', "पार्सल {$parcel['awb']} हटा दिया गया।");
        redirect('admin/parcels.php');
    }
    $input = [];
    foreach ($formFields as $k) {
        $input[$k] = post_str($k);
    }
    $res = parcel_save($input, [
        'mode' => $parcel ? 'update' : 'create',
        'id' => $parcel ? (int) $parcel['id'] : null,
        'source' => 'manual',
        'allow_customer_change' => true,
        'allow_inactive_customer' => true,
        'form_mode' => true,
        'note' => 'एडमिन फॉर्म',
    ]);
    if ($res['ok']) {
        $msg = [
            'inserted' => "पार्सल {$res['awb']} सेव हो गया।",
            'updated' => "पार्सल {$res['awb']} अपडेट हो गया।",
            'unchanged' => 'कोई बदलाव नहीं था।',
        ][$res['action']];
        flash('success', $msg);
        redirect(post_str('after') === 'new' ? 'admin/parcel_form.php' : url('admin/parcel_form.php', ['id' => $res['id']]));
    }
    $errors = $res['errors'];
    $v = $input;
} elseif ($parcel) {
    $v = $parcel;
    $v['status_date'] = $parcel['status'] === 'Delivered' ? (string) $parcel['delivered_at'] : ($parcel['status'] === 'RTO' ? (string) $parcel['rto_at'] : '');
    foreach (['cod_amount', 'actual_weight', 'length_cm', 'width_cm', 'height_cm', 'delivery_charge', 'rto_charge', 'other_charge'] as $k) {
        $s = rtrim(rtrim((string) $parcel[$k], '0'), '.');
        $v[$k] = ($s === '' || $s === '0') ? '' : $s;
    }
} else {
    $v = array_fill_keys($formFields, '');
    $v['booking_date'] = today();
    $v['shipment_type'] = 'B2C';
    $v['payment_type'] = 'Prepaid';
    $v['status'] = 'Booked';
    $v['customer_code'] = get_str('customer_code');
}

$customers = customer_options();
$couriers = array_unique(array_merge(['Delhivery', 'Blue Dart', 'DTDC', 'Ekart', 'Xpressbees', 'Shadowfax', 'Ecom Express', 'India Post'], courier_list()));
sort($couriers);
$history = $parcel ? audit_history('parcel', (int) $parcel['id']) : [];
$val = static fn(string $k): string => e($v[$k] ?? '');

$GLOBALS['page_title'] = $parcel ? 'पार्सल एडिट: ' . $parcel['awb'] : 'नया पार्सल';
$GLOBALS['active_nav'] = $parcel ? 'parcels' : 'parcel_new';
$GLOBALS['page_scripts'] = ['parcel_form.js'];
require APP_ROOT . '/includes/layout_header.php';
?>
<?php if ($errors): ?>
<div class="alert alert-error" role="alert">
    <strong>पार्सल सेव नहीं हुआ, ये गलतियां ठीक करें:</strong>
    <ul><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul>
</div>
<?php endif; ?>

<form method="post" class="card form-grid" id="parcelForm" autocomplete="off"
      data-div-b2c="<?= vol_divisor_for('B2C') ?>" data-div-b2b="<?= vol_divisor_for('B2B') ?>">
    <?= csrf_field() ?>
    <fieldset>
        <legend>पहचान और बुकिंग</legend>
        <div class="grid-3">
            <div>
                <label for="customer_code">कस्टमर *</label>
                <select id="customer_code" name="customer_code" required>
                    <option value="">— कस्टमर चुनें —</option>
                    <?php foreach ($customers as $c): ?>
                        <option value="<?= e($c['customer_code']) ?>"<?= strcasecmp((string) $v['customer_code'], (string) $c['customer_code']) === 0 ? ' selected' : '' ?>><?= e(customer_option_label($c)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label for="booking_date">बुकिंग तारीख *</label>
                <input type="date" id="booking_date" name="booking_date" value="<?= $val('booking_date') ?>" max="<?= e(today()) ?>" required>
            </div>
            <div>
                <label for="awb">AWB *</label>
                <input type="text" id="awb" name="awb" value="<?= $val('awb') ?>" required maxlength="64" pattern="[A-Za-z0-9][A-Za-z0-9_\-\/]*" title="अंग्रेजी अक्षर, अंक, - _ /">
            </div>
            <div>
                <label for="order_id">ऑर्डर ID</label>
                <input type="text" id="order_id" name="order_id" value="<?= $val('order_id') ?>" maxlength="64">
            </div>
            <div>
                <label for="courier">कोरियर *</label>
                <input type="text" id="courier" name="courier" value="<?= $val('courier') ?>" list="courierList" required maxlength="50">
                <datalist id="courierList"><?php foreach ($couriers as $cn): ?><option value="<?= e($cn) ?>"><?php endforeach; ?></datalist>
            </div>
            <div>
                <label for="shipment_type">शिपमेंट टाइप</label>
                <select id="shipment_type" name="shipment_type"><?= options_html(SHIPMENT_TYPES, (string) $v['shipment_type']) ?></select>
            </div>
        </div>
    </fieldset>

    <fieldset>
        <legend>प्राप्तकर्ता</legend>
        <div class="grid-4">
            <div><label for="receiver_name">नाम</label><input type="text" id="receiver_name" name="receiver_name" value="<?= $val('receiver_name') ?>" maxlength="120"></div>
            <div><label for="receiver_mobile">मोबाइल</label><input type="tel" id="receiver_mobile" name="receiver_mobile" value="<?= $val('receiver_mobile') ?>" maxlength="20" inputmode="tel"></div>
            <div><label for="receiver_city">शहर</label><input type="text" id="receiver_city" name="receiver_city" value="<?= $val('receiver_city') ?>" maxlength="80"></div>
            <div><label for="receiver_pincode">पिनकोड</label><input type="text" id="receiver_pincode" name="receiver_pincode" value="<?= $val('receiver_pincode') ?>" maxlength="6" inputmode="numeric" pattern="[1-9][0-9]{5}"></div>
        </div>
    </fieldset>

    <fieldset>
        <legend>पेमेंट और स्टेटस</legend>
        <div class="grid-4">
            <div><label for="payment_type">पेमेंट टाइप</label><select id="payment_type" name="payment_type"><?= options_html(PAYMENT_TYPES, (string) $v['payment_type']) ?></select></div>
            <div id="codWrap"><label for="cod_amount">COD रकम (₹)</label><input type="text" id="cod_amount" name="cod_amount" value="<?= $val('cod_amount') ?>" inputmode="decimal" maxlength="15"></div>
            <div><label for="status">स्टेटस</label>
                <select id="status" name="status"><?= options_html(array_combine(PARCEL_STATUSES, array_map('status_label', PARCEL_STATUSES)), (string) $v['status'], true) ?></select></div>
            <div id="statusDateWrap"><label for="status_date">Delivered / RTO तारीख</label>
                <input type="date" id="status_date" name="status_date" value="<?= $val('status_date') ?>" max="<?= e(today()) ?>">
                <p class="hint">खाली = स्टेटस अभी बदला है तो आज की तारीख</p></div>
        </div>
    </fieldset>

    <fieldset>
        <legend>वेट</legend>
        <div class="grid-5">
            <div><label for="actual_weight">Actual Weight (kg)</label><input type="text" id="actual_weight" name="actual_weight" value="<?= $val('actual_weight') ?>" placeholder="1.2 या 500g" maxlength="15"></div>
            <div><label for="length_cm">लंबाई (cm)</label><input type="text" id="length_cm" name="length_cm" value="<?= $val('length_cm') ?>" inputmode="decimal" maxlength="8"></div>
            <div><label for="width_cm">चौड़ाई (cm)</label><input type="text" id="width_cm" name="width_cm" value="<?= $val('width_cm') ?>" inputmode="decimal" maxlength="8"></div>
            <div><label for="height_cm">ऊंचाई (cm)</label><input type="text" id="height_cm" name="height_cm" value="<?= $val('height_cm') ?>" inputmode="decimal" maxlength="8"></div>
            <div><label for="vol_divisor">डिवाइजर</label><input type="text" id="vol_divisor" name="vol_divisor" value="<?= $val('vol_divisor') ?>" inputmode="numeric" maxlength="6" placeholder="<?= vol_divisor_for((string) $v['shipment_type']) ?>"></div>
        </div>
        <div class="weight-calc" id="weightCalc" aria-live="polite"></div>
    </fieldset>

    <fieldset>
        <legend>चार्ज</legend>
        <div class="grid-3">
            <div><label for="delivery_charge">डिलीवरी चार्ज (₹)</label><input type="text" id="delivery_charge" name="delivery_charge" value="<?= $val('delivery_charge') ?>" inputmode="decimal" maxlength="15"></div>
            <div><label for="rto_charge">RTO चार्ज (₹)</label><input type="text" id="rto_charge" name="rto_charge" value="<?= $val('rto_charge') ?>" inputmode="decimal" maxlength="15">
                <p class="hint">सिर्फ स्टेटस RTO होने पर हिसाब में जुड़ता है</p></div>
            <div><label for="other_charge">अन्य चार्ज (₹)</label><input type="text" id="other_charge" name="other_charge" value="<?= $val('other_charge') ?>" inputmode="decimal" maxlength="15"></div>
        </div>
        <label for="remarks">Remarks</label>
        <textarea id="remarks" name="remarks" maxlength="500" rows="2"><?= $val('remarks') ?></textarea>
    </fieldset>

    <div class="form-actions">
        <button type="submit" class="btn btn-primary" name="after" value="view">सेव करें</button>
        <?php if (!$parcel): ?><button type="submit" class="btn" name="after" value="new">सेव करें और नया</button><?php endif; ?>
        <a class="btn btn-light" href="<?= e(url('admin/parcels.php')) ?>">वापस</a>
    </div>
</form>

<?php if ($parcel): ?>
<form method="post" class="card danger-zone" data-confirm="क्या आप पार्सल <?= e($parcel['awb']) ?> को सच में हटाना चाहते हैं? इसका पूरा रिकॉर्ड बदलाव रिकॉर्ड में रहेगा।">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="delete">
    <p><strong>पार्सल हटाएं</strong> — source: <?= e($parcel['source']) ?>, बना: <?= e(fmt_dt($parcel['created_at'])) ?></p>
    <button type="submit" class="btn btn-danger">पार्सल हटाएं</button>
</form>

<div class="card">
    <h2>इस पार्सल का बदलाव इतिहास</h2>
    <?php require APP_ROOT . '/includes/views/history.php'; ?>
</div>
<?php endif; ?>
<?php require APP_ROOT . '/includes/layout_footer.php';
