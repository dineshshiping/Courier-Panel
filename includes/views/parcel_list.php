<?php
/**
 * पार्सल लिस्ट (एडमिन और कस्टमर): फिल्टर फॉर्म + AJAX टेबल (assets/js/parcels.js)।
 * इससे पहले: $user
 */
declare(strict_types=1);

$isAdmin = $user['role'] === 'admin';
$f = parcel_filters($_GET, $user);
$couriers = courier_list($isAdmin ? null : (int) $user['id']);
if ($f['courier'] !== '' && !in_array($f['courier'], $couriers, true)) {
    $couriers[] = $f['courier'];
}
$customers = $isAdmin ? customer_options() : [];
$perPage = in_array(get_str('per_page'), ['25', '50', '100', '200'], true) ? get_str('per_page') : '50';
?>
<form class="card filters" id="parcelFilters" method="get" action=""
      data-endpoint="<?= e(url('ajax/parcels.php')) ?>"
      data-export="<?= e(url('export/parcels.php')) ?>"
      data-admin="<?= $isAdmin ? '1' : '0' ?>"
      data-edit="<?= e($isAdmin ? url('admin/parcel_form.php') : '') ?>">
    <div class="filter-grid">
        <div class="f-search">
            <label for="f_q">सर्च</label>
            <input type="search" id="f_q" name="q" value="<?= e($f['q']) ?>" maxlength="100" autocomplete="off"
                   placeholder="<?= $isAdmin ? 'AWB, ऑर्डर, नाम, मोबाइल, शहर, पिनकोड, कस्टमर…' : 'AWB, ऑर्डर, नाम, मोबाइल, शहर, पिनकोड…' ?>">
        </div>
        <div>
            <label for="f_from">तारीख से</label>
            <input type="date" id="f_from" name="from" value="<?= e($f['from']) ?>">
        </div>
        <div>
            <label for="f_to">तारीख तक</label>
            <input type="date" id="f_to" name="to" value="<?= e($f['to']) ?>">
        </div>
        <?php if ($isAdmin): ?>
        <div>
            <label for="f_customer">कस्टमर</label>
            <select id="f_customer" name="customer_id">
                <option value="">सभी कस्टमर</option>
                <?php foreach ($customers as $c): ?>
                    <option value="<?= (int) $c['id'] ?>"<?= $f['customer_id'] === (int) $c['id'] ? ' selected' : '' ?>><?= e(customer_option_label($c)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <div>
            <label for="f_courier">कोरियर</label>
            <select id="f_courier" name="courier">
                <option value="">सभी</option>
                <?= options_html($couriers, $f['courier']) ?>
            </select>
        </div>
        <div>
            <label for="f_type">B2B/B2C</label>
            <select id="f_type" name="shipment_type"><option value="">सभी</option><?= options_html(SHIPMENT_TYPES, $f['shipment_type']) ?></select>
        </div>
        <div>
            <label for="f_status">स्टेटस</label>
            <select id="f_status" name="status"><option value="">सभी</option>
                <?= options_html(array_combine(PARCEL_STATUSES, array_map('status_label', PARCEL_STATUSES)), $f['status'], true) ?>
            </select>
        </div>
        <div>
            <label for="f_pay">पेमेंट टाइप</label>
            <select id="f_pay" name="payment_type"><option value="">सभी</option><?= options_html(PAYMENT_TYPES, $f['payment_type']) ?></select>
        </div>
        <div>
            <label for="f_basis">वेट बेसिस</label>
            <select id="f_basis" name="weight_basis"><option value="">सभी</option>
                <?= options_html(['Actual' => 'Actual Weight लगा', 'Volumetric' => 'Volumetric Weight लगा'], $f['weight_basis'], true) ?>
            </select>
        </div>
        <div>
            <label for="f_per">हर पेज पर</label>
            <select id="f_per" name="per_page"><?= options_html(['25', '50', '100', '200'], $perPage) ?></select>
        </div>
    </div>
    <input type="hidden" name="page" id="f_page" value="<?= (int) max(1, get_int('page', 1)) ?>">
    <div class="filter-actions">
        <button type="submit" class="btn btn-primary">फिल्टर लगाएं</button>
        <a class="btn btn-light" href="?" id="f_reset">सब हटाएं</a>
        <span class="spacer"></span>
        <a class="btn" id="exportXlsx" href="<?= e(url('export/parcels.php', array_merge($f, ['format' => 'xlsx', 'customer_id' => $isAdmin ? ($f['customer_id'] ?: null) : null]))) ?>">Excel डाउनलोड</a>
        <a class="btn" id="exportCsv" href="<?= e(url('export/parcels.php', array_merge($f, ['format' => 'csv', 'customer_id' => $isAdmin ? ($f['customer_id'] ?: null) : null]))) ?>">CSV डाउनलोड</a>
    </div>
</form>

<div class="totals-bar" id="parcelTotals" aria-live="polite"></div>

<div class="card">
    <noscript><div class="alert alert-error">पार्सल लिस्ट के लिए ब्राउज़र में JavaScript चालू करें।</div></noscript>
    <div class="table-wrap">
        <table class="table responsive parcels-table" id="parcelTable">
            <thead>
            <tr>
                <th>बुकिंग</th><th>AWB / ऑर्डर</th><?php if ($isAdmin): ?><th>कस्टमर</th><?php endif; ?>
                <th>प्राप्तकर्ता</th><th>कोरियर</th><th>स्टेटस</th><th class="num">COD</th><th class="num">वेट</th><th class="num">चार्ज</th>
                <?php if ($isAdmin): ?><th></th><?php endif; ?>
            </tr>
            </thead>
            <tbody id="parcelRows"><tr><td colspan="10" class="empty">लोड हो रहा है…</td></tr></tbody>
        </table>
    </div>
    <nav class="pagination" id="parcelPager" aria-label="पेज"></nav>
</div>
