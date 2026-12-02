<?php
/** लॉगिन (यूजरनेम या ईमेल + पासवर्ड), rate limit के साथ */
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

$u = current_user();
if ($u) {
    redirect(home_url_for($u));
}

$error = '';
$login = '';
if (is_post()) {
    $login = post_str('login');
    $password = isset($_POST['password']) && is_string($_POST['password']) ? $_POST['password'] : '';
    if ($login === '' || $password === '') {
        $error = 'यूजरनेम/ईमेल और पासवर्ड दोनों भरें।';
    } else {
        $res = attempt_login($login, $password);
        if ($res['ok']) {
            $user = $res['user'];
            $GLOBALS['CP_USER'] = null;
            unset($GLOBALS['CP_USER']);
            if ((int) $user['must_change_password']) {
                flash('info', 'सुरक्षा के लिए पहले अपना पासवर्ड बदलें।');
                redirect('change_password.php');
            }
            $after = (string) ($_SESSION['after_login'] ?? '');
            unset($_SESSION['after_login']);
            $okPrefix = base_path() . '/' . ($user['role'] === 'admin' ? 'admin/' : 'customer/');
            if ($after !== '' && strpos($after, $okPrefix) === 0 && strpos($after, '//') === false) {
                header('Location: ' . $after, true, 303);
                exit;
            }
            redirect(home_url_for($user));
        }
        $error = $res['error'];
    }
}

$GLOBALS['page_title'] = '';
require __DIR__ . '/includes/layout_header.php';
?>
<div class="login-wrap">
    <form method="post" action="<?= e(url('login.php')) ?>" class="card login-card" novalidate>
        <h1>लॉगिन करें</h1>
        <p class="muted">पार्सल बुकिंग और COD हिसाब-किताब पैनल</p>
        <?php if ($error !== ''): ?><div class="alert alert-error" role="alert"><?= e($error) ?></div><?php endif; ?>
        <?= csrf_field() ?>
        <label for="login">यूजरनेम या ईमेल</label>
        <input type="text" id="login" name="login" value="<?= e($login) ?>" required autocomplete="username" autofocus maxlength="150">
        <label for="password">पासवर्ड</label>
        <input type="password" id="password" name="password" required autocomplete="current-password" maxlength="200">
        <button type="submit" class="btn btn-primary btn-block">लॉगिन</button>
    </form>
</div>
<?php require __DIR__ . '/includes/layout_footer.php';
