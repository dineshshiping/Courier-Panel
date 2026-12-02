<?php
/** कस्टमर डैशबोर्ड: सिर्फ अपना हिसाब (customer_id session से) */
declare(strict_types=1);
require dirname(__DIR__) . '/includes/bootstrap.php';
require APP_ROOT . '/includes/accounting.php';

$user = require_login('customer');
$GLOBALS['page_title'] = 'डैशबोर्ड — ' . ($user['company_name'] ?: $user['name']);
$GLOBALS['active_nav'] = 'dashboard';
require APP_ROOT . '/includes/layout_header.php';
require APP_ROOT . '/includes/views/dashboard.php';
require APP_ROOT . '/includes/layout_footer.php';
