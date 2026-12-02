<?php
/** एडमिन डैशबोर्ड: सभी कस्टमर की समरी + कस्टमर-वार टेबल */
declare(strict_types=1);
require dirname(__DIR__) . '/includes/bootstrap.php';
require APP_ROOT . '/includes/accounting.php';

$user = require_login('admin');
$GLOBALS['page_title'] = 'डैशबोर्ड';
$GLOBALS['active_nav'] = 'dashboard';
require APP_ROOT . '/includes/layout_header.php';
require APP_ROOT . '/includes/views/dashboard.php';
require APP_ROOT . '/includes/layout_footer.php';
