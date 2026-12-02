<?php
/** एडमिन: कस्टमर लिस्ट (सर्च, Active/Inactive, देना बाकी / लेना बाकी फिल्टर) */
declare(strict_types=1);
require dirname(__DIR__) . '/includes/bootstrap.php';
require APP_ROOT . '/includes/accounting.php';

$user = require_login('admin');

$q = mb_substr(get_str('q'), 0, 100);
$active = in_array(get_str('active'), ['1', '0'], true) ? get_str('active') : '';
$bal = in_array(get_str('balance'), ['payable', 'due', 'zero'], true) ? get_str('balance') : '';

$where = [];
$params = [];
if ($q !== '') {
    $like = like_escape($q);
    $or = [];
    foreach (['customer_code', 'name', 'company_name', 'username', 'email', 'phone'] as $col) {
        $or[] = "t.{$col} LIKE ? ESCAPE '!'";
        $params[] = $like;
    }
    $digits = search_digits($q);
    if (strlen($digits) >= 4 && $digits !== $q) {
        $or[] = "t.phone LIKE ? ESCAPE '!'";
        $params[] = like_escape($digits);
    }
    $where[] = '(' . implode(' OR ', $or) . ')';
}
if ($active !== '') {
    $where[] = 't.is_active = ?';
    $params[] = (int) $active;
}
if ($bal === 'payable') {
    $where[] = 't.net > 0';
} elseif ($bal === 'due') {
    $where[] = 't.net < 0';
} elseif ($bal === 'zero') {
    $where[] = 't.net = 0';
}
$sqlBase = 'SELECT * FROM (' . customer_balance_sql() . ') t' . ($where ? ' WHERE ' . implode(' AND ', $where) : '');
$total = (int) q_val('SELECT COUNT(*) FROM (' . $sqlBase . ') c', $params);
$pg = paginate($total, max(1, get_int('page', 1)), 50);
$rows = q_all($sqlBase . " ORDER BY t.customer_code LIMIT {$pg['per']} OFFSET {$pg['offset']}", $params);

$GLOBALS['page_title'] = 'कस्टमर';
$GLOBALS['active_nav'] = 'customers';
require APP_ROOT . '/includes/layout_header.php';
?>
<div class="page-actions">
    <a class="btn btn-primary" href="<?= e(url('admin/customer_form.php')) ?>">+ नया कस्टमर</a>
</div>
<form method="get" class="card filters">
    <div class="filter-grid">
        <div class="f-search">
            <label for="cq">सर्च</label>
            <input type="search" id="cq" name="q" value="<?= e($q) ?>" placeholder="कोड, नाम, कंपनी, यूजरनेम, ईमेल, मोबाइल" maxlength="100">
        </div>
        <div>
            <label for="cactive">स्थिति</label>
            <select id="cactive" name="active">
                <?= options_html(['' => 'सभी', '1' => 'Active', '0' => 'Inactive'], $active, true) ?>
            </select>
        </div>
        <div>
            <label for="cbal">बैलेंस</label>
            <select id="cbal" name="balance">
                <?= options_html(['' => 'सभी', 'payable' => 'देना बाकी (COD Payable)', 'due' => 'लेना बाकी (Courier Due)', 'zero' => 'हिसाब बराबर'], $bal, true) ?>
            </select>
        </div>
    </div>
    <div class="filter-actions">
        <button type="submit" class="btn btn-primary">फिल्टर लगाएं</button>
        <a class="btn btn-light" href="<?= e(url('admin/customers.php')) ?>">सब हटाएं</a>
    </div>
</form>

<div class="card">
    <div class="table-wrap">
    <table class="table responsive">
        <thead><tr><th>कोड</th><th>नाम / कंपनी</th><th>यूजरनेम / ईमेल</th><th>मोबाइल</th><th class="num">पार्सल</th><th class="num">नेट बैलेंस</th><th>स्थिति</th><th></th></tr></thead>
        <tbody>
        <?php if (!$rows): ?><tr><td colspan="8" class="empty">कोई कस्टमर नहीं मिला।</td></tr><?php endif; ?>
        <?php foreach ($rows as $r): $n = (float) $r['net']; ?>
            <tr>
                <td data-label="कोड"><strong><?= e($r['customer_code']) ?></strong></td>
                <td data-label="नाम / कंपनी"><?= e($r['name']) ?><?php if ($r['company_name']): ?><br><small class="muted"><?= e($r['company_name']) ?></small><?php endif; ?></td>
                <td data-label="यूजरनेम / ईमेल"><?= e($r['username']) ?><?php if ($r['email']): ?><br><small class="muted"><?= e($r['email']) ?></small><?php endif; ?></td>
                <td data-label="मोबाइल"><?= e($r['phone']) ?></td>
                <td data-label="पार्सल" class="num"><?= num_in($r['parcels'], 0) ?></td>
                <td data-label="नेट बैलेंस" class="num"><strong class="<?= balance_class($n) ?>"><?= e(inr($n)) ?></strong><br><small class="<?= balance_class($n) ?>"><?= e(balance_label($n)) ?></small></td>
                <td data-label="स्थिति"><?= (int) $r['is_active'] ? '<span class="badge b-delivered">Active</span>' : '<span class="badge b-inactive">Inactive</span>' ?></td>
                <td data-label="" class="actions">
                    <a class="btn btn-sm" href="<?= e(url('admin/customer_form.php', ['id' => $r['id']])) ?>">एडिट</a>
                    <a class="btn btn-sm" href="<?= e(url('admin/ledger.php', ['customer_id' => $r['id']])) ?>">लेजर</a>
                    <a class="btn btn-sm" href="<?= e(url('admin/parcels.php', ['customer_id' => $r['id']])) ?>">पार्सल</a>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?= pagination_html($pg) ?>
</div>
<?php require APP_ROOT . '/includes/layout_footer.php';
