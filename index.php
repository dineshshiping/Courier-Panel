<?php
/** मुख्य पेज: लॉगिन है तो रोल के डैशबोर्ड पर, वरना लॉगिन पेज पर */
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

$u = current_user();
redirect($u ? home_url_for($u) : 'login.php');
