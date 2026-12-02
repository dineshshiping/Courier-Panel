<?php
/** एडमिन: सेटिंग्स (वॉल्यूमैट्रिक डिवाइजर B2C / B2B) */
declare(strict_types=1);
require dirname(__DIR__) . '/includes/bootstrap.php';
require APP_ROOT . '/includes/normalize.php';

$user = require_login('admin');
$errors = [];

if (is_post()) {
    $new = [];
    foreach (['vol_divisor_b2c' => 'B2C डिवाइजर', 'vol_divisor_b2b' => 'B2B डिवाइजर'] as $k => $label) {
        [$val, $err] = n_divisor(post_str($k));
        if ($err !== null) {
            $errors[] = "{$label}: 100 से 100000 के बीच पूरा अंक लिखें।";
        } else {
            $new[$k] = (string) $val;
        }
    }
    if (!$errors) {
        $old = ['vol_divisor_b2c' => setting('vol_divisor_b2c', '5000'), 'vol_divisor_b2b' => setting('vol_divisor_b2b', '5000')];
        $diff = audit_diff($old, $new, array_keys($new));
        if ($diff) {
            db_transaction(static function () use ($new, $diff): void {
                foreach ($new as $k => $val) {
                    q('INSERT INTO settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)', [$k, $val]);
                }
                audit_log('update', 'settings', null, 'vol_divisor', null, $diff);
            }, 3, false);
            flash('success', 'सेटिंग्स सेव हो गईं। नया डिवाइजर सिर्फ नए पार्सल (या डिवाइजर बदलने पर) लगेगा; पुराने पार्सल का हिसाब नहीं बदलेगा।');
        } else {
            flash('info', 'कोई बदलाव नहीं था।');
        }
        redirect('admin/settings.php');
    }
}

$b2c = is_post() ? post_str('vol_divisor_b2c') : setting('vol_divisor_b2c', '5000');
$b2b = is_post() ? post_str('vol_divisor_b2b') : setting('vol_divisor_b2b', '5000');
$history = q_all("SELECT * FROM audit_log WHERE entity = 'settings' ORDER BY id DESC LIMIT 20");

$GLOBALS['page_title'] = 'सेटिंग्स';
$GLOBALS['active_nav'] = 'settings';
require APP_ROOT . '/includes/layout_header.php';
?>
<?php foreach ($errors as $er): ?><div class="alert alert-error"><?= e($er) ?></div><?php endforeach; ?>
<form method="post" class="card narrow">
    <?= csrf_field() ?>
    <h2>वॉल्यूमैट्रिक वेट डिवाइजर</h2>
    <p class="hint">Volumetric Weight (kg) = लंबाई × चौड़ाई × ऊंचाई (cm) ÷ डिवाइजर। Charged Weight = Actual और Volumetric में से जो बड़ा हो।</p>
    <label for="vol_divisor_b2c">B2C डिवाइजर</label>
    <input type="text" id="vol_divisor_b2c" name="vol_divisor_b2c" value="<?= e($b2c) ?>" inputmode="numeric" required maxlength="6">
    <label for="vol_divisor_b2b">B2B डिवाइजर</label>
    <input type="text" id="vol_divisor_b2b" name="vol_divisor_b2b" value="<?= e($b2b) ?>" inputmode="numeric" required maxlength="6">
    <p class="hint">आम तौर पर 5000 (कुछ कोरियर B2B/Surface में 4500 या 4000)। हर पार्सल में अलग डिवाइजर भी दिया जा सकता है, और इस्तेमाल हुआ डिवाइजर पार्सल में सेव रहता है।</p>
    <button type="submit" class="btn btn-primary">सेव करें</button>
</form>
<div class="card">
    <h2>सेटिंग्स का इतिहास</h2>
    <?php require APP_ROOT . '/includes/views/history.php'; ?>
</div>
<?php require APP_ROOT . '/includes/layout_footer.php';
