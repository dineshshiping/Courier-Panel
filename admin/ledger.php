<?php
/** एडमिन: किसी भी कस्टमर का लेजर */
declare(strict_types=1);
require dirname(__DIR__) . '/includes/bootstrap.php';
require APP_ROOT . '/includes/accounting.php';
require APP_ROOT . '/includes/parcel_service.php';

$user = require_login('admin');
$customers = customer_options();
$cid = get_int('customer_id');
$ledgerCustomer = $cid > 0 ? find_customer_by_id($cid) : null;
$lf = ledger_filters($_GET);

$GLOBALS['page_title'] = 'लेजर' . ($ledgerCustomer ? ': ' . $ledgerCustomer['customer_code'] . ' — ' . $ledgerCustomer['name'] : '');
$GLOBALS['active_nav'] = 'ledger';
require APP_ROOT . '/includes/layout_header.php';
?>
<form method="get" class="card filters">
    <div class="filter-grid">
        <div class="f-search">
            <label for="l_customer">कस्टमर चुनें</label>
            <select id="l_customer" name="customer_id" class="js-autosubmit">
                <option value="">— कस्टमर चुनें —</option>
                <?php foreach ($customers as $c): ?><option value="<?= (int) $c['id'] ?>"<?= $cid === (int) $c['id'] ? ' selected' : '' ?>><?= e(customer_option_label($c)) ?></option><?php endforeach; ?>
            </select>
        </div>
    </div>
    <noscript><button type="submit" class="btn">दिखाएं</button></noscript>
</form>
<?php
if ($ledgerCustomer) {
    $formExtra = '<input type="hidden" name="customer_id" value="' . (int) $ledgerCustomer['id'] . '">';
    require APP_ROOT . '/includes/views/ledger.php';
} else {
    echo '<div class="card"><p class="muted">लेजर देखने के लिए ऊपर से कस्टमर चुनें।</p></div>';
}
require APP_ROOT . '/includes/layout_footer.php';
