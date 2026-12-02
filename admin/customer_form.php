<?php
/** एडमिन: कस्टमर बनाना / एडिट / पासवर्ड रीसेट / Active-Inactive */
declare(strict_types=1);
require dirname(__DIR__) . '/includes/bootstrap.php';
require APP_ROOT . '/includes/accounting.php';
require APP_ROOT . '/includes/parcel_service.php';
require APP_ROOT . '/includes/settlement_service.php';

$user = require_login('admin');
$id = get_int('id');
$cust = $id > 0 ? q_one("SELECT * FROM users WHERE id = ? AND role = 'customer'", [$id]) : null;
if ($id > 0 && !$cust) {
    not_found('यह कस्टमर नहीं मिला।');
}

/** रैंडम पासवर्ड (letter + number वाला) */
function random_password(): string
{
    $chars = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ';
    $digits = '23456789';
    $p = '';
    for ($i = 0; $i < 7; $i++) {
        $p .= $chars[random_int(0, strlen($chars) - 1)];
    }
    for ($i = 0; $i < 3; $i++) {
        $p .= $digits[random_int(0, strlen($digits) - 1)];
    }
    return str_shuffle($p);
}

$errors = [];
$v = $cust ?: ['customer_code' => '', 'name' => '', 'company_name' => '', 'username' => '', 'email' => '', 'phone' => '', 'is_active' => 1];

if (is_post()) {
    $action = post_str('action', 'save');

    if ($cust && $action === 'reset_password') {
        $pw = isset($_POST['new_password']) && is_string($_POST['new_password']) ? trim($_POST['new_password']) : '';
        $generated = false;
        if ($pw === '') {
            $pw = random_password();
            $generated = true;
        }
        if ($err = password_rule_error($pw)) {
            flash('error', $err);
            redirect(url('admin/customer_form.php', ['id' => $cust['id']]));
        }
        db_transaction(static function () use ($pw, $cust): void {
            q('UPDATE users SET password_hash = ?, must_change_password = 1 WHERE id = ?', [password_hash($pw, PASSWORD_DEFAULT), $cust['id']]);
            audit_log('password_reset', 'customer', (int) $cust['id'], $cust['customer_code'], (int) $cust['id'], null, 'एडमिन ने पासवर्ड रीसेट किया');
        }, 3, false);
        flash('success', 'पासवर्ड रीसेट हो गया' . ($generated ? '। नया पासवर्ड: ' . $pw . ' (अभी नोट करें, दोबारा नहीं दिखेगा)' : '') . '। अगली लॉगिन पर कस्टमर को पासवर्ड बदलना होगा।');
        redirect(url('admin/customer_form.php', ['id' => $cust['id']]));
    }

    if ($cust && $action === 'toggle_active') {
        $newState = (int) $cust['is_active'] ? 0 : 1;
        db_transaction(static function () use ($newState, $cust): void {
            q('UPDATE users SET is_active = ? WHERE id = ?', [$newState, $cust['id']]);
            audit_log($newState ? 'activate' : 'deactivate', 'customer', (int) $cust['id'], $cust['customer_code'], (int) $cust['id'],
                ['is_active' => [(int) $cust['is_active'], $newState]]);
        }, 3, false);
        flash('success', $newState ? 'कस्टमर Active हो गया।' : 'कस्टमर Inactive हो गया। वह अब लॉगिन नहीं कर पाएगा (चालू session भी तुरंत बंद)।');
        redirect(url('admin/customer_form.php', ['id' => $cust['id']]));
    }

    // ---------- सेव ----------
    [$d, $errors] = customer_validate($_POST, $cust);
    if (!$cust) {
        $pw = isset($_POST['password']) && is_string($_POST['password']) ? trim($_POST['password']) : '';
        $generated = false;
        if ($pw === '') {
            $pw = random_password();
            $generated = true;
        } elseif ($err = password_rule_error($pw)) {
            $errors[] = $err;
        }
    }
    if (!$errors) {
        try {
            if ($cust) {
                $diff = audit_diff($cust, $d, CUSTOMER_AUDIT_FIELDS);
                if ($d['customer_code'] === '') {
                    $d['customer_code'] = $cust['customer_code'];
                    unset($diff['customer_code']);
                }
                if ($diff) {
                    db_transaction(static function () use ($d, $cust, $diff): void {
                        q('UPDATE users SET customer_code = ?, name = ?, company_name = ?, username = ?, email = ?, phone = ?, is_active = ? WHERE id = ?',
                            [$d['customer_code'], $d['name'], $d['company_name'], $d['username'], $d['email'], $d['phone'], $d['is_active'], $cust['id']]);
                        audit_log('update', 'customer', (int) $cust['id'], $d['customer_code'], (int) $cust['id'], $diff);
                    }, 3, false);
                    flash('success', 'कस्टमर की जानकारी सेव हो गई।');
                } else {
                    flash('info', 'कोई बदलाव नहीं था।');
                }
                redirect(url('admin/customer_form.php', ['id' => $cust['id']]));
            }
            $autoCode = $d['customer_code'] === '';
            $newId = 0;
            for ($attempt = 1; $attempt <= 5; $attempt++) {
                if ($autoCode) {
                    $d['customer_code'] = next_customer_code();
                }
                try {
                    $newId = db_transaction(static function () use ($d, $pw): int {
                        q("INSERT INTO users (role, customer_code, name, company_name, username, email, phone, password_hash, must_change_password, is_active)
                           VALUES ('customer', ?, ?, ?, ?, ?, ?, ?, 1, ?)",
                            [$d['customer_code'], $d['name'], $d['company_name'], $d['username'], $d['email'], $d['phone'], password_hash($pw, PASSWORD_DEFAULT), $d['is_active']]);
                        $nid = (int) db()->lastInsertId();
                        audit_log('create', 'customer', $nid, $d['customer_code'], $nid, audit_created($d, CUSTOMER_AUDIT_FIELDS));
                        return $nid;
                    }, 1, false);
                    break;
                } catch (PDOException $e) {
                    if (!$autoCode || db_error_code($e) !== 1062 || $attempt === 5) {
                        throw $e;
                    }
                }
            }
            flash('success', "कस्टमर {$d['customer_code']} बन गया।" . ($generated ? " लॉगिन पासवर्ड: {$pw} (अभी नोट करें, दोबारा नहीं दिखेगा)।" : '') . ' पहली लॉगिन पर पासवर्ड बदलना होगा।');
            redirect(url('admin/customer_form.php', ['id' => $newId]));
        } catch (PDOException $e) {
            if (db_error_code($e) !== 1062) {
                throw $e;
            }
            $errors[] = 'यूजरनेम, ईमेल या कस्टमर कोड पहले से इस्तेमाल में है।';
        }
    }
    $v = array_merge($v, $d);
}

$history = $cust ? q_all("SELECT * FROM audit_log WHERE entity = 'customer' AND entity_id = ? ORDER BY id DESC LIMIT 50", [$cust['id']]) : [];
$summary = $cust ? account_summary((int) $cust['id']) : null;

$GLOBALS['page_title'] = $cust ? 'कस्टमर: ' . $cust['customer_code'] . ' — ' . $cust['name'] : 'नया कस्टमर';
$GLOBALS['active_nav'] = 'customers';
require APP_ROOT . '/includes/layout_header.php';
?>
<?php if ($errors): ?>
<div class="alert alert-error" role="alert"><ul><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>

<?php if ($summary): ?>
<div class="formula card">
    नेट बैलेंस: <strong class="<?= balance_class($summary['net']) ?>"><?= e(inr($summary['net'])) ?></strong> — <?= e(balance_label($summary['net'])) ?>
    <span class="muted">(पार्सल <?= num_in($summary['counts']['total'], 0) ?>, आखिरी लॉगिन: <?= e(fmt_dt($cust['last_login_at']) ?: 'कभी नहीं') ?>)</span>
    <a class="btn btn-sm" href="<?= e(url('admin/ledger.php', ['customer_id' => $cust['id']])) ?>">लेजर</a>
    <a class="btn btn-sm" href="<?= e(url('admin/parcels.php', ['customer_id' => $cust['id']])) ?>">पार्सल</a>
</div>
<?php endif; ?>

<form method="post" class="card" autocomplete="off">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save">
    <div class="grid-3">
        <div>
            <label for="customer_code">कस्टमर कोड</label>
            <input type="text" id="customer_code" name="customer_code" value="<?= e($v['customer_code']) ?>" maxlength="20" placeholder="खाली = अपने-आप (<?= e($cust ? $cust['customer_code'] : next_customer_code()) ?>)">
        </div>
        <div>
            <label for="name">नाम *</label>
            <input type="text" id="name" name="name" value="<?= e($v['name']) ?>" required maxlength="100">
        </div>
        <div>
            <label for="company_name">कंपनी</label>
            <input type="text" id="company_name" name="company_name" value="<?= e($v['company_name']) ?>" maxlength="150">
        </div>
        <div>
            <label for="username">यूजरनेम *</label>
            <input type="text" id="username" name="username" value="<?= e($v['username']) ?>" required maxlength="50" pattern="[A-Za-z0-9._\-]{3,50}">
        </div>
        <div>
            <label for="email">ईमेल</label>
            <input type="email" id="email" name="email" value="<?= e($v['email']) ?>" maxlength="150">
        </div>
        <div>
            <label for="phone">मोबाइल</label>
            <input type="tel" id="phone" name="phone" value="<?= e($v['phone']) ?>" maxlength="20">
        </div>
        <?php if (!$cust): ?>
        <div>
            <label for="password">पासवर्ड</label>
            <input type="text" id="password" name="password" maxlength="72" placeholder="खाली = अपने-आप बनेगा" autocomplete="new-password">
            <p class="hint">कम से कम 8 अक्षर, letter + number। पहली लॉगिन पर कस्टमर को बदलना होगा।</p>
        </div>
        <?php endif; ?>
        <div>
            <label for="is_active">स्थिति</label>
            <select id="is_active" name="is_active"><?= options_html(['1' => 'Active', '0' => 'Inactive'], (string) (int) $v['is_active'], true) ?></select>
        </div>
    </div>
    <div class="form-actions">
        <button type="submit" class="btn btn-primary">सेव करें</button>
        <a class="btn btn-light" href="<?= e(url('admin/customers.php')) ?>">वापस</a>
    </div>
</form>

<?php if ($cust): ?>
<div class="grid-2">
    <form method="post" class="card" data-confirm="इस कस्टमर का पासवर्ड रीसेट करें?">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="reset_password">
        <h2>पासवर्ड रीसेट</h2>
        <label for="new_password">नया पासवर्ड</label>
        <input type="text" id="new_password" name="new_password" maxlength="72" placeholder="खाली = अपने-आप बनेगा" autocomplete="new-password">
        <button type="submit" class="btn">पासवर्ड रीसेट करें</button>
    </form>
    <form method="post" class="card" data-confirm="<?= (int) $cust['is_active'] ? 'कस्टमर को Inactive करें? वह तुरंत लॉगआउट हो जाएगा।' : 'कस्टमर को Active करें?' ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="toggle_active">
        <h2>Active / Inactive</h2>
        <p>अभी: <?= (int) $cust['is_active'] ? '<span class="badge b-delivered">Active</span>' : '<span class="badge b-inactive">Inactive</span>' ?></p>
        <button type="submit" class="btn <?= (int) $cust['is_active'] ? 'btn-danger' : 'btn-primary' ?>"><?= (int) $cust['is_active'] ? 'Inactive करें' : 'Active करें' ?></button>
    </form>
</div>
<div class="card">
    <h2>बदलाव इतिहास</h2>
    <?php require APP_ROOT . '/includes/views/history.php'; ?>
</div>
<?php endif; ?>
<?php require APP_ROOT . '/includes/layout_footer.php';
