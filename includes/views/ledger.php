<?php
/**
 * लेजर view (एडमिन और कस्टमर)।
 * इससे पहले: $user, $ledgerCustomer (array), $lf = ledger_filters($_GET), $formExtra (hidden inputs html)
 */
declare(strict_types=1);

$isAdmin = $user['role'] === 'admin';
$L = ledger((int) $ledgerCustomer['id'], $lf['from'], $lf['to'], $lf['category']);
$exportParams = array_filter([
    'customer_id' => $isAdmin ? (int) $ledgerCustomer['id'] : null,
    'from' => $lf['from'], 'to' => $lf['to'], 'category' => $lf['category'],
]);
?>
<form method="get" class="card filters" id="ledgerFilters">
    <?= $formExtra ?>
    <div class="filter-grid">
        <div><label for="l_from">तारीख से</label><input type="date" id="l_from" name="from" value="<?= e($lf['from']) ?>"></div>
        <div><label for="l_to">तारीख तक</label><input type="date" id="l_to" name="to" value="<?= e($lf['to']) ?>"></div>
        <div><label for="l_cat">कैटेगरी</label>
            <select id="l_cat" name="category"><option value="">सभी एंट्री</option><?= options_html(LEDGER_CATEGORIES, $lf['category'], true) ?></select></div>
    </div>
    <div class="filter-actions">
        <button type="submit" class="btn btn-primary">दिखाएं</button>
        <a class="btn btn-light" href="?<?= e(http_build_query($isAdmin ? ['customer_id' => $ledgerCustomer['id']] : [])) ?>">सब हटाएं</a>
        <span class="spacer"></span>
        <a class="btn" href="<?= e(url('export/ledger.php', $exportParams + ['format' => 'xlsx'])) ?>">Excel डाउनलोड</a>
        <a class="btn" href="<?= e(url('export/ledger.php', $exportParams + ['format' => 'csv'])) ?>">CSV डाउनलोड</a>
    </div>
</form>

<section class="cards">
    <div class="stat-card"><div class="stat-label">Opening बैलेंस<?= $lf['from'] ? ' (' . e(fmt_date($lf['from'])) . ' से पहले)' : '' ?></div><div class="stat-value <?= balance_class($L['opening']) ?>"><?= e(inr($L['opening'])) ?></div></div>
    <div class="stat-card"><div class="stat-label">Credit (जमा)</div><div class="stat-value bal-pos"><?= e(inr($L['credit'])) ?></div></div>
    <div class="stat-card"><div class="stat-label">Debit (नामे)</div><div class="stat-value bal-neg"><?= e(inr($L['debit'])) ?></div></div>
    <div class="stat-card <?= balance_class($L['closing']) ?>"><div class="stat-label">Closing बैलेंस</div><div class="stat-value"><?= e(inr($L['closing'])) ?></div>
        <div class="stat-note"><strong><?= e(balance_label($L['closing'])) ?></strong></div></div>
</section>

<div class="card">
    <h2>कैटेगरी-वार कुल <small class="muted">(चुनी गई अवधि)</small></h2>
    <div class="table-wrap">
    <table class="table responsive">
        <thead><tr><th>कैटेगरी</th><th class="num">गिनती</th><th class="num">Credit</th><th class="num">Debit</th><th class="num">नेट</th></tr></thead>
        <tbody>
        <?php foreach ($L['cats'] as $k => $c): ?>
            <tr<?= $lf['category'] === $k ? ' class="row-hl"' : '' ?>>
                <td data-label="कैटेगरी"><a href="?<?= e(http_build_query(array_filter(['customer_id' => $isAdmin ? $ledgerCustomer['id'] : null, 'from' => $lf['from'], 'to' => $lf['to'], 'category' => $k]))) ?>"><?= e($c['label']) ?></a></td>
                <td data-label="गिनती" class="num"><?= num_in($c['count'], 0) ?></td>
                <td data-label="Credit" class="num"><?= e(inr($c['credit'])) ?></td>
                <td data-label="Debit" class="num"><?= e(inr($c['debit'])) ?></td>
                <td data-label="नेट" class="num"><?= e(inr($c['credit'] - $c['debit'])) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr><th>कुल</th><th class="num"><?= num_in($L['count'], 0) ?></th><th class="num"><?= e(inr($L['credit'])) ?></th><th class="num"><?= e(inr($L['debit'])) ?></th><th class="num"><?= e(inr($L['credit'] - $L['debit'])) ?></th></tr></tfoot>
    </table>
    </div>
    <p class="hint">Opening <?= e(inr($L['opening'])) ?> + Credit <?= e(inr($L['credit'])) ?> − Debit <?= e(inr($L['debit'])) ?> = Closing <?= e(inr($L['closing'])) ?></p>
</div>

<div class="card">
    <h2>एंट्री <?= $lf['category'] ? '— ' . e(LEDGER_CATEGORIES[$lf['category']]) : '' ?> <small class="muted">(<?= num_in(count($L['rows']), 0) ?>)</small></h2>
    <?php if ($lf['category']): ?><p class="hint">कैटेगरी फिल्टर सिर्फ दिखने वाली एंट्री पर है; बैलेंस कॉलम सभी एंट्री मिलाकर चलता है।</p><?php endif; ?>
    <div class="table-wrap">
    <table class="table responsive ledger-table">
        <thead><tr><th>तारीख</th><th>कैटेगरी</th><th>AWB / Ref</th><th>विवरण</th><th class="num">Credit</th><th class="num">Debit</th><th class="num">बैलेंस</th></tr></thead>
        <tbody>
        <tr class="opening"><td data-label="तारीख"><?= e(fmt_date($lf['from'])) ?></td><td data-label="कैटेगरी" colspan="3"><strong>Opening बैलेंस</strong></td><td class="num"></td><td class="num"></td><td data-label="बैलेंस" class="num"><strong><?= e(inr($L['opening'])) ?></strong></td></tr>
        <?php if (!$L['rows']): ?><tr><td colspan="7" class="empty">इस अवधि में कोई एंट्री नहीं।</td></tr><?php endif; ?>
        <?php foreach ($L['rows'] as $r): ?>
            <tr class="cat-<?= e($r['cat']) ?>">
                <td data-label="तारीख"><?= e(fmt_date($r['d'])) ?></td>
                <td data-label="कैटेगरी"><span class="badge c-<?= e($r['cat']) ?>"><?= e($r['cat_label']) ?></span></td>
                <td data-label="AWB / Ref"><?php if ($isAdmin && $r['cat'] !== 'payment'): ?><a href="<?= e(url('admin/parcel_form.php', ['id' => $r['ref_id']])) ?>"><?= e($r['ref']) ?></a><?php elseif ($isAdmin): ?><a href="<?= e(url('admin/payment_form.php', ['id' => $r['ref_id']])) ?>"><?= e($r['ref'] ?: '#' . $r['ref_id']) ?></a><?php else: ?><?= e($r['ref']) ?><?php endif; ?></td>
                <td data-label="विवरण"><?= e($r['descr']) ?></td>
                <td data-label="Credit" class="num"><?= $r['credit'] > 0 ? e(inr($r['credit'])) : '' ?></td>
                <td data-label="Debit" class="num"><?= $r['debit'] > 0 ? e(inr($r['debit'])) : '' ?></td>
                <td data-label="बैलेंस" class="num <?= balance_class($r['balance']) ?>"><?= e(inr($r['balance'])) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr><th colspan="4">कुल (दिखाई गई एंट्री) / Closing</th><th class="num"><?= e(inr($L['filtered_credit'])) ?></th><th class="num"><?= e(inr($L['filtered_debit'])) ?></th><th class="num"><?= e(inr($L['closing'])) ?></th></tr></tfoot>
    </table>
    </div>
</div>
