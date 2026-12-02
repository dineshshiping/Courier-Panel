<?php
/**
 * पेज का ऊपरी हिस्सा: टॉप बार (hamburger, quick search, यूजर मेनू), साइडबार, flash messages.
 * पेज से पहले set करें: $GLOBALS['page_title'], $GLOBALS['active_nav'], $GLOBALS['hide_quick_search']
 */
declare(strict_types=1);

$__u = current_user();
$__title = (string) ($GLOBALS['page_title'] ?? '');
$__active = (string) ($GLOBALS['active_nav'] ?? '');
$__isAdmin = $__u && $__u['role'] === 'admin';
$__parcelsUrl = $__isAdmin ? url('admin/parcels.php') : url('customer/parcels.php');
$__nav = [];
if ($__u && !(int) $__u['must_change_password']) {
    $__nav = $__isAdmin ? [
        'dashboard' => ['admin/index.php', 'डैशबोर्ड'],
        'customers' => ['admin/customers.php', 'कस्टमर'],
        'parcels' => ['admin/parcels.php', 'पार्सल'],
        'parcel_new' => ['admin/parcel_form.php', '+ नया पार्सल'],
        'import' => ['admin/import.php', 'Excel इम्पोर्ट'],
        'payments' => ['admin/payments.php', 'पेमेंट (सेटलमेंट)'],
        'ledger' => ['admin/ledger.php', 'लेजर'],
        'api_keys' => ['admin/api_keys.php', 'API Keys'],
        'settings' => ['admin/settings.php', 'सेटिंग्स'],
        'audit' => ['admin/audit.php', 'बदलाव रिकॉर्ड'],
    ] : [
        'dashboard' => ['customer/index.php', 'डैशबोर्ड'],
        'parcels' => ['customer/parcels.php', 'मेरे पार्सल'],
        'ledger' => ['customer/ledger.php', 'मेरा लेजर'],
    ];
    $__nav['password'] = ['change_password.php', 'पासवर्ड बदलें'];
}
?><!doctype html>
<html lang="hi">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= e($__title !== '' ? $__title . ' | ' : '') ?><?= e(config('app.name')) ?></title>
<link rel="stylesheet" href="<?= e(asset('assets/css/style.css')) ?>">
</head>
<body data-base="<?= e(base_path()) ?>" data-csrf="<?= e(csrf_token()) ?>" data-role="<?= e($__u['role'] ?? '') ?>">
<header class="topbar">
    <?php if ($__nav): ?>
    <button type="button" class="hamburger" id="navToggle" aria-label="मेनू खोलें" aria-controls="sidebar" aria-expanded="false"><span></span><span></span><span></span></button>
    <?php endif; ?>
    <a class="brand" href="<?= e($__u ? url(home_url_for($__u)) : url('login.php')) ?>"><?= e(config('app.name')) ?></a>
    <?php if ($__nav && empty($GLOBALS['hide_quick_search'])): ?>
    <form class="quick-search" action="<?= e($__parcelsUrl) ?>" method="get" role="search">
        <input type="search" name="q" id="quickSearch" placeholder="AWB, नाम, मोबाइल, शहर खोजें… ( / दबाएं )" aria-label="पार्सल खोजें" maxlength="100" autocomplete="off">
    </form>
    <?php endif; ?>
    <?php if ($__u): ?>
    <div class="user-menu">
        <span class="user-name" title="<?= e($__u['username']) ?>"><?= e($__u['name']) ?><small><?= $__isAdmin ? 'एडमिन' : e($__u['customer_code']) ?></small></span>
        <form method="post" action="<?= e(url('logout.php')) ?>" class="inline">
            <?= csrf_field() ?>
            <button type="submit" class="btn btn-sm btn-light">लॉगआउट</button>
        </form>
    </div>
    <?php endif; ?>
</header>
<div class="layout<?= $__nav ? '' : ' no-nav' ?>">
    <?php if ($__nav): ?>
    <nav class="sidebar" id="sidebar" aria-label="मुख्य मेनू">
        <ul>
        <?php foreach ($__nav as $__k => [$__href, $__label]): ?>
            <li><a href="<?= e(url($__href)) ?>"<?= $__k === $__active ? ' class="active" aria-current="page"' : '' ?>><?= e($__label) ?></a></li>
        <?php endforeach; ?>
        </ul>
    </nav>
    <div class="nav-overlay" id="navOverlay" hidden></div>
    <?php endif; ?>
    <main class="content" id="main">
        <?php if ($__title !== ''): ?><h1 class="page-title"><?= e($__title) ?></h1><?php endif; ?>
        <?php foreach (flashes() as $__f): ?>
            <div class="alert alert-<?= e($__f['type']) ?>" role="<?= $__f['type'] === 'error' ? 'alert' : 'status' ?>"><?= e($__f['msg']) ?></div>
        <?php endforeach; ?>
