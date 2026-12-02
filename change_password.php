<?php
/** पासवर्ड बदलना (पहली लॉगिन पर जरूरी) */
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

$user = require_login();
$errors = [];

if (is_post()) {
    $cur = is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : '';
    $new = is_string($_POST['new_password'] ?? null) ? $_POST['new_password'] : '';
    $confirm = is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '';
    if (!password_verify($cur, (string) $user['password_hash'])) {
        $errors[] = 'मौजूदा पासवर्ड गलत है।';
    }
    if ($err = password_rule_error($new)) {
        $errors[] = $err;
    }
    if ($new !== $confirm) {
        $errors[] = 'नया पासवर्ड और पुष्टि वाला पासवर्ड मेल नहीं खाते।';
    }
    if (!$errors && hash_equals($cur, $new)) {
        $errors[] = 'नया पासवर्ड पुराने से अलग होना चाहिए।';
    }
    if (!$errors && in_array(strtolower($new), ['admin@123', 'demo@1234', 'password1', 'password@123'], true)) {
        $errors[] = 'यह पासवर्ड बहुत आम है, कोई दूसरा चुनें।';
    }
    if (!$errors) {
        $hash = password_hash($new, PASSWORD_DEFAULT);
        db_transaction(static function () use ($hash, $user): void {
            q('UPDATE users SET password_hash = ?, must_change_password = 0 WHERE id = ?', [$hash, $user['id']]);
            audit_log('password_change', $user['role'] === 'admin' ? 'user' : 'customer', (int) $user['id'],
                $user['role'] === 'admin' ? $user['username'] : $user['customer_code'],
                $user['role'] === 'customer' ? (int) $user['id'] : null, null, 'खुद पासवर्ड बदला');
        }, 3, false);
        session_regenerate_id(true);
        $_SESSION['pwfp'] = pw_fingerprint($hash);
        flash('success', 'पासवर्ड बदल गया।');
        redirect(home_url_for($user));
    }
}

$GLOBALS['page_title'] = 'पासवर्ड बदलें';
$GLOBALS['active_nav'] = 'password';
require __DIR__ . '/includes/layout_header.php';
?>
<div class="card narrow">
    <?php if ((int) $user['must_change_password']): ?>
        <div class="alert alert-info">आगे बढ़ने से पहले नया पासवर्ड सेट करें।</div>
    <?php endif; ?>
    <?php foreach ($errors as $er): ?><div class="alert alert-error"><?= e($er) ?></div><?php endforeach; ?>
    <form method="post" action="<?= e(url('change_password.php')) ?>">
        <?= csrf_field() ?>
        <label for="current_password">मौजूदा पासवर्ड</label>
        <input type="password" id="current_password" name="current_password" required autocomplete="current-password">
        <label for="new_password">नया पासवर्ड</label>
        <input type="password" id="new_password" name="new_password" required minlength="8" autocomplete="new-password">
        <p class="hint">कम से कम 8 अक्षर, जिसमें कम से कम एक अक्षर (letter) और एक अंक (number) हो।</p>
        <label for="confirm_password">नया पासवर्ड दोबारा</label>
        <input type="password" id="confirm_password" name="confirm_password" required minlength="8" autocomplete="new-password">
        <button type="submit" class="btn btn-primary">पासवर्ड बदलें</button>
    </form>
</div>
<?php require __DIR__ . '/includes/layout_footer.php';
