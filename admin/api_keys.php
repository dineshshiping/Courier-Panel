<?php
/** एडमिन: API key बनाना / चालू-बंद / हटाना (DB में सिर्फ sha256 hash) */
declare(strict_types=1);
require dirname(__DIR__) . '/includes/bootstrap.php';
require APP_ROOT . '/includes/accounting.php';
require APP_ROOT . '/includes/parcel_service.php';

$user = require_login('admin');

if (is_post()) {
    $action = post_str('action');
    if ($action === 'create') {
        [$name] = n_text(post_str('name'), 100, 'नाम');
        $cid = post_int('customer_id');
        $cust = $cid > 0 ? find_customer_by_id($cid) : null;
        if ($name === null || mb_strlen($name) < 3) {
            flash('error', 'Key का नाम 3 से 100 अक्षर का लिखें (जैसे: Shiprocket Sync)।');
        } elseif ($cid > 0 && !$cust) {
            flash('error', 'कस्टमर नहीं मिला।');
        } else {
            $key = 'cpk_' . bin2hex(random_bytes(24));
            $prefix = substr($key, 0, 12);
            db_transaction(static function () use ($name, $cust, $key, $prefix): void {
                q('INSERT INTO api_keys (name, key_prefix, key_hash, customer_id) VALUES (?,?,?,?)',
                    [$name, $prefix, hash('sha256', $key), $cust ? (int) $cust['id'] : null]);
                $kid = (int) db()->lastInsertId();
                audit_log('create', 'api_key', $kid, $name, $cust ? (int) $cust['id'] : null,
                    ['name' => [null, $name], 'key_prefix' => [null, $prefix], 'scope' => [null, $cust ? $cust['customer_code'] : 'सभी कस्टमर']]);
            }, 3, false);
            $_SESSION['new_api_key'] = ['key' => $key, 'name' => $name];
            flash('success', "API key \"{$name}\" बन गई। इसे अभी कॉपी कर लें — यह दोबारा नहीं दिखेगी।");
        }
        redirect('admin/api_keys.php');
    }
    $kid = post_int('id');
    $k = $kid > 0 ? q_one('SELECT * FROM api_keys WHERE id = ?', [$kid]) : null;
    if (!$k) {
        flash('error', 'API key नहीं मिली।');
        redirect('admin/api_keys.php');
    }
    if ($action === 'toggle') {
        $new = (int) $k['is_active'] ? 0 : 1;
        db_transaction(static function () use ($k, $new): void {
            q('UPDATE api_keys SET is_active = ? WHERE id = ?', [$new, $k['id']]);
            audit_log($new ? 'enable' : 'disable', 'api_key', (int) $k['id'], $k['name'], $k['customer_id'] !== null ? (int) $k['customer_id'] : null,
                ['is_active' => [(int) $k['is_active'], $new]]);
        }, 3, false);
        flash('success', $new ? "Key \"{$k['name']}\" चालू हो गई।" : "Key \"{$k['name']}\" बंद (Disable) हो गई।");
    } elseif ($action === 'delete') {
        db_transaction(static function () use ($k): void {
            q('DELETE FROM api_keys WHERE id = ?', [$k['id']]);
            audit_log('delete', 'api_key', (int) $k['id'], $k['name'], $k['customer_id'] !== null ? (int) $k['customer_id'] : null,
                audit_deleted($k, ['name', 'key_prefix', 'customer_id', 'is_active', 'last_used_at', 'last_used_ip', 'created_at']));
        }, 3, false);
        flash('success', "Key \"{$k['name']}\" हटा दी गई।");
    }
    redirect('admin/api_keys.php');
}

$newKey = $_SESSION['new_api_key'] ?? null;
unset($_SESSION['new_api_key']);
$keys = q_all('SELECT k.*, u.customer_code, u.name AS customer_name, u.is_active AS customer_active FROM api_keys k LEFT JOIN users u ON u.id = k.customer_id ORDER BY k.id DESC');
$customers = customer_options();
$endpoint = full_base_url() . '/api/sync_parcel.php';

$GLOBALS['page_title'] = 'API Keys';
$GLOBALS['active_nav'] = 'api_keys';
require APP_ROOT . '/includes/layout_header.php';
?>
<?php if ($newKey): ?>
<div class="card new-key">
    <h2>नई API key: <?= e($newKey['name']) ?></h2>
    <p>यह key सिर्फ एक बार दिख रही है। इसे सुरक्षित जगह कॉपी करें। DB में सिर्फ इसका hash सेव है।</p>
    <div class="copy-row">
        <input type="text" id="newKeyValue" readonly value="<?= e($newKey['key']) ?>" class="mono">
        <button type="button" class="btn js-copy" data-target="newKeyValue">कॉपी करें</button>
    </div>
</div>
<?php endif; ?>

<form method="post" class="card">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="create">
    <h2>नई API key बनाएं</h2>
    <div class="grid-3">
        <div><label for="k_name">नाम *</label><input type="text" id="k_name" name="name" required minlength="3" maxlength="100" placeholder="जैसे: Shiprocket Sync"></div>
        <div><label for="k_cust">किसके लिए</label>
            <select id="k_cust" name="customer_id">
                <option value="">सभी कस्टमर (नए पार्सल में customer_code जरूरी)</option>
                <?php foreach ($customers as $c): ?><option value="<?= (int) $c['id'] ?>">सिर्फ <?= e(customer_option_label($c)) ?></option><?php endforeach; ?>
            </select></div>
        <div class="form-actions align-end"><button type="submit" class="btn btn-primary">Key बनाएं</button></div>
    </div>
</form>

<div class="card">
    <h2>मौजूदा keys</h2>
    <div class="table-wrap">
    <table class="table responsive">
        <thead><tr><th>नाम</th><th>Key</th><th>किसके लिए</th><th>स्थिति</th><th>आखिरी इस्तेमाल</th><th>बनी</th><th></th></tr></thead>
        <tbody>
        <?php if (!$keys): ?><tr><td colspan="7" class="empty">अभी कोई API key नहीं है।</td></tr><?php endif; ?>
        <?php foreach ($keys as $k): ?>
            <tr>
                <td data-label="नाम"><?= e($k['name']) ?></td>
                <td data-label="Key"><code><?= e($k['key_prefix']) ?>…</code></td>
                <td data-label="किसके लिए"><?= $k['customer_id'] ? e($k['customer_code'] . ' - ' . $k['customer_name']) . ((int) $k['customer_active'] ? '' : ' <span class="badge b-inactive">कस्टमर Inactive</span>') : 'सभी कस्टमर' ?></td>
                <td data-label="स्थिति"><?= (int) $k['is_active'] ? '<span class="badge b-delivered">चालू</span>' : '<span class="badge b-inactive">बंद</span>' ?></td>
                <td data-label="आखिरी इस्तेमाल"><?= $k['last_used_at'] ? e(fmt_dt($k['last_used_at'])) . '<br><small class="muted">' . e($k['last_used_ip']) . '</small>' : '<span class="muted">कभी नहीं</span>' ?></td>
                <td data-label="बनी"><?= e(fmt_dt($k['created_at'])) ?></td>
                <td data-label="" class="actions">
                    <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int) $k['id'] ?>">
                        <button type="submit" class="btn btn-sm"><?= (int) $k['is_active'] ? 'Disable' : 'Enable' ?></button></form>
                    <form method="post" class="inline" data-confirm="Key &quot;<?= e($k['name']) ?>&quot; हमेशा के लिए हटाएं? इसे इस्तेमाल करने वाला सिस्टम तुरंत रुक जाएगा।"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $k['id'] ?>">
                        <button type="submit" class="btn btn-sm btn-danger">Delete</button></form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>

<div class="card">
    <h2>API कैसे इस्तेमाल करें</h2>
    <p>Endpoint: <code><?= e($endpoint) ?></code> — सिर्फ <b>POST</b>, <code>Content-Type: application/json</code>, key हमेशा <code>X-API-KEY</code> header में (URL में नहीं)।</p>
<pre class="code">curl -X POST '<?= e($endpoint) ?>' \
  -H 'Content-Type: application/json' \
  -H 'X-API-KEY: cpk_आपकी_key' \
  -d '{"awb":"1490012345678","customer_code":"C0001","courier":"Delhivery","payment_type":"COD","cod_amount":1299,
       "receiver_name":"Amit Kumar","receiver_mobile":"9876543210","receiver_pincode":"302001","actual_weight":"1.2kg"}'

# स्टेटस अपडेट
curl -X POST '<?= e($endpoint) ?>' -H 'Content-Type: application/json' -H 'X-API-KEY: cpk_आपकी_key' \
  -d '{"awb":"1490012345678","status":"Delivered","status_date":"<?= e(today()) ?>"}'

# बल्क (अधिकतम 500)
curl -X POST '<?= e($endpoint) ?>?mode=update' -H 'Content-Type: application/json' -H 'X-API-KEY: cpk_आपकी_key' \
  -d '{"parcels":[{"awb":"A1","status":"In-Transit"},{"awb":"A2","status":"RTO"}]}'</pre>
    <p class="hint">पूरी जानकारी README.md में है। Response: 200 सब सफल, 207 कुछ सफल, 422 कोई सेव नहीं, 401 key गलत, 403 key बंद।</p>
</div>
<?php require APP_ROOT . '/includes/layout_footer.php';
