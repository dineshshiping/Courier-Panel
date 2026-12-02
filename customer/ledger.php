<?php
/** कस्टमर: अपना लेजर (customer_id session से) */
declare(strict_types=1);
require dirname(__DIR__) . '/includes/bootstrap.php';
require APP_ROOT . '/includes/accounting.php';

$user = require_login('customer');
$ledgerCustomer = $user;
$lf = ledger_filters($_GET);
$formExtra = '';

$GLOBALS['page_title'] = 'मेरा लेजर';
$GLOBALS['active_nav'] = 'ledger';
require APP_ROOT . '/includes/layout_header.php';
require APP_ROOT . '/includes/views/ledger.php';
require APP_ROOT . '/includes/layout_footer.php';
