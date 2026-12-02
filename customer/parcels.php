<?php
/** कस्टमर: सिर्फ अपने पार्सल (customer_id session से) */
declare(strict_types=1);
require dirname(__DIR__) . '/includes/bootstrap.php';
require APP_ROOT . '/includes/accounting.php';

$user = require_login('customer');
$GLOBALS['page_title'] = 'मेरे पार्सल';
$GLOBALS['active_nav'] = 'parcels';
$GLOBALS['hide_quick_search'] = true;
$GLOBALS['page_scripts'] = ['parcels.js'];
require APP_ROOT . '/includes/layout_header.php';
require APP_ROOT . '/includes/views/parcel_list.php';
require APP_ROOT . '/includes/layout_footer.php';
