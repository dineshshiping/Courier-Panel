<?php
/** एडमिन: सभी पार्सल (AJAX लिस्ट, फिल्टर, सर्च, export) */
declare(strict_types=1);
require dirname(__DIR__) . '/includes/bootstrap.php';
require APP_ROOT . '/includes/accounting.php';

$user = require_login('admin');
$GLOBALS['page_title'] = 'पार्सल';
$GLOBALS['active_nav'] = 'parcels';
$GLOBALS['hide_quick_search'] = true;
$GLOBALS['page_scripts'] = ['parcels.js'];
require APP_ROOT . '/includes/layout_header.php';
?>
<div class="page-actions">
    <a class="btn btn-primary" href="<?= e(url('admin/parcel_form.php')) ?>">+ नया पार्सल</a>
    <a class="btn" href="<?= e(url('admin/import.php')) ?>">Excel इम्पोर्ट</a>
</div>
<?php
require APP_ROOT . '/includes/views/parcel_list.php';
require APP_ROOT . '/includes/layout_footer.php';
