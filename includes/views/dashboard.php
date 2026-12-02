<?php
/**
 * डैशबोर्ड (एडमिन और कस्टमर दोनों)।
 * इससे पहले: $user (लॉगिन यूजर)। कस्टमर के लिए customer_id session से।
 */
declare(strict_types=1);

$isAdmin = $user['role'] === 'admin';
$cid = $isAdmin ? null : (int) $user['id'];
$s = account_summary($cid);
$parcelsPage = $isAdmin ? 'admin/parcels.php' : 'customer/parcels.php';
$ledgerPage = $isAdmin ? 'admin/ledger.php' : 'customer/ledger.php';

$recentSql = parcel_select_sql() . ($cid ? ' WHERE p.customer_id = ?' : '') . ' ORDER BY p.booking_date DESC, p.id DESC LIMIT 10';
$recent = q_all($recentSql, $cid ? [$cid] : []);

$custRows = [];
$totalPayable = 0.0;
$totalDue = 0.0;
if ($isAdmin) {
    $custRows = q_all(customer_balance_sql() . ' ORDER BY net DESC, u.customer_code');
    foreach ($custRows as $cr) {
        $n = (float) $cr['net'];
        if ($n > 0) {
            $totalPayable += $n;
        } elseif ($n < 0) {
            $totalDue += -$n;
        }
    }
}
?>
<section class="cards">
    <div class="stat-card">
        <div class="stat-label">कुल डिलीवर हुआ COD</div>
        <div class="stat-value"><?= e(inr($s['cod_delivered'])) ?></div>
        <div class="stat-note">सिर्फ Delivered पार्सल (<?= num_in($s['counts']['Delivered'], 0) ?>)</div>
    </div>
    <div class="stat-card">
        <div class="stat-label">कुल कोरियर चार्ज</div>
        <div class="stat-value"><?= e(inr($s['charges'])) ?></div>
        <div class="stat-note">डिलीवरी <?= e(inr($s['delivery_charges'])) ?> + अन्य <?= e(inr($s['other_charges'])) ?> + RTO <?= e(inr($s['rto_charges'])) ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">अब तक दिया गया पेमेंट</div>
        <div class="stat-value"><?= e(inr($s['paid_net'])) ?></div>
        <div class="stat-note">दिया <?= e(inr($s['paid'])) ?> − मिला <?= e(inr($s['received'])) ?></div>
    </div>
    <div class="stat-card <?= balance_class($s['net']) ?>">
        <div class="stat-label">नेट बैलेंस</div>
        <div class="stat-value"><?= e(inr(abs($s['net']))) ?></div>
        <div class="stat-note"><strong><?= e(balance_label($s['net'])) ?></strong></div>
    </div>
</section>

<div class="formula card">
    <strong>हिसाब:</strong>
    नेट = COD <?= e(inr($s['cod_delivered'])) ?>
    − कोरियर चार्ज <?= e(inr($s['charges'])) ?>
    − दिया गया पेमेंट <?= e(inr($s['paid_net'])) ?>
    = <strong class="<?= balance_class($s['net']) ?>"><?= e(inr($s['net'])) ?></strong>
    <span class="muted">(+ = <?= $isAdmin ? 'कस्टमर को देना बाकी' : 'आपको मिलना बाकी' ?>, − = <?= $isAdmin ? 'कस्टमर से लेना बाकी' : 'आपसे लेना बाकी' ?>)</span>
    <?php if ($s['cod_pending'] > 0): ?>
        <br><span class="muted">रास्ते में COD (अभी हिसाब में नहीं): <?= e(inr($s['cod_pending'])) ?></span>
    <?php endif; ?>
</div>

<nav class="status-strip" aria-label="स्टेटस गिनती">
    <a href="<?= e(url($parcelsPage)) ?>" class="st-all">कुल <b><?= num_in($s['counts']['total'], 0) ?></b></a>
    <?php foreach (PARCEL_STATUSES as $st): ?>
        <a href="<?= e(url($parcelsPage, ['status' => $st])) ?>" class="st-<?= e(strtolower(str_replace('-', '', $st))) ?>"><?= e(status_label($st)) ?> <b><?= num_in($s['counts'][$st], 0) ?></b></a>
    <?php endforeach; ?>
</nav>

<?php if ($isAdmin): ?>
<section class="cards cards-2">
    <div class="stat-card bal-pos">
        <div class="stat-label">कुल COD Payable (कस्टमर को देना बाकी)</div>
        <div class="stat-value"><?= e(inr($totalPayable)) ?></div>
    </div>
    <div class="stat-card bal-neg">
        <div class="stat-label">कुल Courier Due (कस्टमर से लेना बाकी)</div>
        <div class="stat-value"><?= e(inr($totalDue)) ?></div>
    </div>
</section>

<div class="card">
    <h2>कस्टमर-वार हिसाब</h2>
    <div class="table-wrap">
    <table class="table responsive">
        <thead><tr><th>कोड</th><th>कस्टमर</th><th class="num">पार्सल</th><th class="num">डिलीवर COD</th><th class="num">कोरियर चार्ज</th><th class="num">दिया पेमेंट</th><th class="num">नेट</th><th>स्थिति</th><th></th></tr></thead>
        <tbody>
        <?php if (!$custRows): ?><tr><td colspan="9" class="empty">अभी कोई कस्टमर नहीं है।</td></tr><?php endif; ?>
        <?php foreach ($custRows as $cr): $n = (float) $cr['net']; ?>
            <tr>
                <td data-label="कोड"><?= e($cr['customer_code']) ?></td>
                <td data-label="कस्टमर"><?= e($cr['name']) ?><?php if ($cr['company_name']): ?><br><small class="muted"><?= e($cr['company_name']) ?></small><?php endif; ?><?php if (!(int) $cr['is_active']): ?> <span class="badge b-inactive">Inactive</span><?php endif; ?></td>
                <td data-label="पार्सल" class="num"><?= num_in($cr['parcels'], 0) ?></td>
                <td data-label="डिलीवर COD" class="num"><?= e(inr($cr['cod_delivered'])) ?></td>
                <td data-label="कोरियर चार्ज" class="num"><?= e(inr($cr['charges'])) ?></td>
                <td data-label="दिया पेमेंट" class="num"><?= e(inr($cr['paid_net'])) ?></td>
                <td data-label="नेट" class="num <?= balance_class($n) ?>"><strong><?= e(inr($n)) ?></strong></td>
                <td data-label="स्थिति"><span class="<?= balance_class($n) ?>"><?= e(balance_label($n)) ?></span></td>
                <td data-label=""><a class="btn btn-sm" href="<?= e(url('admin/ledger.php', ['customer_id' => $cr['id']])) ?>">लेजर</a></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>
<?php endif; ?>

<div class="card">
    <div class="card-head">
        <h2>हाल के पार्सल</h2>
        <a class="btn btn-sm" href="<?= e(url($parcelsPage)) ?>">सभी पार्सल</a>
    </div>
    <div class="table-wrap">
    <table class="table responsive">
        <thead><tr><th>बुकिंग</th><th>AWB</th><?php if ($isAdmin): ?><th>कस्टमर</th><?php endif; ?><th>प्राप्तकर्ता</th><th>कोरियर</th><th>स्टेटस</th><th class="num">COD</th><th class="num">चार्ज</th></tr></thead>
        <tbody>
        <?php if (!$recent): ?><tr><td colspan="8" class="empty">अभी कोई पार्सल नहीं है।</td></tr><?php endif; ?>
        <?php foreach ($recent as $p): ?>
            <tr>
                <td data-label="बुकिंग"><?= e(fmt_date($p['booking_date'])) ?></td>
                <td data-label="AWB"><?php if ($isAdmin): ?><a href="<?= e(url('admin/parcel_form.php', ['id' => $p['id']])) ?>"><?= e($p['awb']) ?></a><?php else: ?><?= e($p['awb']) ?><?php endif; ?></td>
                <?php if ($isAdmin): ?><td data-label="कस्टमर"><?= e($p['customer_code']) ?></td><?php endif; ?>
                <td data-label="प्राप्तकर्ता"><?= e($p['receiver_name']) ?><?php if ($p['receiver_city']): ?>, <?= e($p['receiver_city']) ?><?php endif; ?></td>
                <td data-label="कोरियर"><?= e($p['courier']) ?> <small class="muted"><?= e($p['shipment_type']) ?></small></td>
                <td data-label="स्टेटस"><?= status_badge($p['status']) ?></td>
                <td data-label="COD" class="num"><?= $p['payment_type'] === 'COD' ? e(inr($p['cod_amount'])) : '<span class="muted">Prepaid</span>' ?></td>
                <td data-label="चार्ज" class="num"><?= e(inr($p['total_charge'])) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>
