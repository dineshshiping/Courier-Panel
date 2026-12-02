<?php
/** एडमिन: बदलाव रिकॉर्ड (Audit Log) — सिर्फ देखना; पैनल से edit/delete नहीं */
declare(strict_types=1);
require dirname(__DIR__) . '/includes/bootstrap.php';
require APP_ROOT . '/includes/accounting.php';

$user = require_login('admin');

$entities = ['parcel', 'settlement', 'customer', 'api_key', 'settings', 'user'];
$actions = ['create', 'update', 'delete', 'password_reset', 'password_change', 'activate', 'deactivate', 'enable', 'disable'];
$actorTypes = ['admin', 'customer', 'api', 'system'];
$sources = ['manual', 'import', 'api', 'system'];

$pick = static fn(string $k, array $allowed): string => in_array(get_str($k), $allowed, true) ? get_str($k) : '';
$f = [
    'entity' => $pick('entity', $entities),
    'action' => $pick('action', $actions),
    'actor_type' => $pick('actor_type', $actorTypes),
    'source' => $pick('source', $sources),
    'customer_id' => get_int('customer_id'),
    'entity_id' => get_int('entity_id'),
    'from' => valid_ymd(get_str('from')) ? get_str('from') : '',
    'to' => valid_ymd(get_str('to')) ? get_str('to') : '',
    'q' => mb_substr(get_str('q'), 0, 100),
];
$w = ['1=1'];
$params = [];
foreach (['entity', 'action', 'actor_type', 'source'] as $k) {
    if ($f[$k] !== '') {
        $w[] = "a.{$k} = ?";
        $params[] = $f[$k];
    }
}
if ($f['customer_id'] > 0) {
    $w[] = 'a.customer_id = ?';
    $params[] = $f['customer_id'];
}
if ($f['entity_id'] > 0) {
    $w[] = 'a.entity_id = ?';
    $params[] = $f['entity_id'];
}
if ($f['from'] !== '') {
    $w[] = 'a.created_at >= ?';
    $params[] = $f['from'] . ' 00:00:00';
}
if ($f['to'] !== '') {
    $w[] = 'a.created_at <= ?';
    $params[] = $f['to'] . ' 23:59:59';
}
if ($f['q'] !== '') {
    $like = like_escape($f['q']);
    $w[] = "(a.entity_ref LIKE ? ESCAPE '!' OR a.actor_name LIKE ? ESCAPE '!' OR a.ip LIKE ? ESCAPE '!' OR a.note LIKE ? ESCAPE '!' OR k.name LIKE ? ESCAPE '!')";
    array_push($params, $like, $like, $like, $like, $like);
}
$where = implode(' AND ', $w);
$from = 'FROM audit_log a LEFT JOIN users u ON u.id = a.customer_id LEFT JOIN api_keys k ON k.id = a.api_key_id';
$total = (int) q_val("SELECT COUNT(*) {$from} WHERE {$where}", $params);
$pg = paginate($total, max(1, get_int('page', 1)), 50);
$rows = q_all("SELECT a.*, u.customer_code, k.name AS key_name {$from} WHERE {$where} ORDER BY a.id DESC LIMIT {$pg['per']} OFFSET {$pg['offset']}", $params);
$customers = customer_options();

/** record का लिंक (हटाए गए record का नहीं) */
$recordLink = static function (array $a): string {
    if ($a['action'] === 'delete' || !$a['entity_id']) {
        return e((string) $a['entity_ref']);
    }
    $map = ['parcel' => 'admin/parcel_form.php', 'settlement' => 'admin/payment_form.php', 'customer' => 'admin/customer_form.php'];
    if (isset($map[$a['entity']])) {
        return '<a href="' . e(url($map[$a['entity']], ['id' => $a['entity_id']])) . '">' . e((string) ($a['entity_ref'] ?: '#' . $a['entity_id'])) . '</a>';
    }
    if ($a['entity'] === 'api_key') {
        return '<a href="' . e(url('admin/api_keys.php')) . '">' . e((string) $a['entity_ref']) . '</a>';
    }
    if ($a['entity'] === 'settings') {
        return '<a href="' . e(url('admin/settings.php')) . '">' . e((string) $a['entity_ref']) . '</a>';
    }
    return e((string) $a['entity_ref']);
};

$GLOBALS['page_title'] = 'बदलाव रिकॉर्ड (Audit Log)';
$GLOBALS['active_nav'] = 'audit';
require APP_ROOT . '/includes/layout_header.php';
?>
<form method="get" class="card filters">
    <div class="filter-grid">
        <div class="f-search"><label for="a_q">सर्च</label><input type="search" id="a_q" name="q" value="<?= e($f['q']) ?>" placeholder="AWB, UTR, कस्टमर कोड, key नाम, IP, नोट" maxlength="100"></div>
        <div><label for="a_entity">किस पर</label><select id="a_entity" name="entity"><option value="">सभी</option>
            <?php foreach ($entities as $en): ?><option value="<?= e($en) ?>"<?= $f['entity'] === $en ? ' selected' : '' ?>><?= e(audit_entity_label($en)) ?></option><?php endforeach; ?></select></div>
        <div><label for="a_action">क्या हुआ</label><select id="a_action" name="action"><option value="">सभी</option>
            <?php foreach ($actions as $ac): ?><option value="<?= e($ac) ?>"<?= $f['action'] === $ac ? ' selected' : '' ?>><?= e(audit_action_label($ac)) ?></option><?php endforeach; ?></select></div>
        <div><label for="a_actor">किसने</label><select id="a_actor" name="actor_type"><option value="">सभी</option><?= options_html(['admin' => 'एडमिन', 'customer' => 'कस्टमर', 'api' => 'API', 'system' => 'System'], $f['actor_type'], true) ?></select></div>
        <div><label for="a_source">स्रोत</label><select id="a_source" name="source"><option value="">सभी</option><?= options_html(['manual' => 'Manual (पैनल)', 'import' => 'Import (Excel)', 'api' => 'API', 'system' => 'System'], $f['source'], true) ?></select></div>
        <div><label for="a_cust">कस्टमर</label><select id="a_cust" name="customer_id"><option value="">सभी</option>
            <?php foreach ($customers as $c): ?><option value="<?= (int) $c['id'] ?>"<?= $f['customer_id'] === (int) $c['id'] ? ' selected' : '' ?>><?= e(customer_option_label($c)) ?></option><?php endforeach; ?></select></div>
        <div><label for="a_from">तारीख से</label><input type="date" id="a_from" name="from" value="<?= e($f['from']) ?>"></div>
        <div><label for="a_to">तारीख तक</label><input type="date" id="a_to" name="to" value="<?= e($f['to']) ?>"></div>
    </div>
    <?php if ($f['entity_id']): ?><input type="hidden" name="entity_id" value="<?= (int) $f['entity_id'] ?>"><?php endif; ?>
    <div class="filter-actions">
        <button type="submit" class="btn btn-primary">फिल्टर लगाएं</button>
        <a class="btn btn-light" href="<?= e(url('admin/audit.php')) ?>">सब हटाएं</a>
        <span class="muted">कुल <?= num_in($total, 0) ?> entry</span>
    </div>
</form>

<div class="card">
    <div class="table-wrap">
    <table class="table responsive audit-table">
        <thead><tr><th>समय</th><th>किसने</th><th>स्रोत</th><th>क्या</th><th>Record</th><th>कस्टमर</th><th>बदलाव</th><th>IP</th></tr></thead>
        <tbody>
        <?php if (!$rows): ?><tr><td colspan="8" class="empty">कोई entry नहीं मिली।</td></tr><?php endif; ?>
        <?php foreach ($rows as $a): ?>
            <tr>
                <td data-label="समय"><?= e(fmt_dt($a['created_at'])) ?></td>
                <td data-label="किसने"><?= e($a['actor_name']) ?> <small class="muted">(<?= e($a['actor_type']) ?>)</small><?php if ($a['api_key_id']): ?><br><small class="muted">Key: <?= e($a['key_name'] ?? ('#' . $a['api_key_id'] . ' (हटाई गई)')) ?></small><?php endif; ?></td>
                <td data-label="स्रोत"><?= e($a['source']) ?></td>
                <td data-label="क्या"><span class="badge a-<?= e($a['action']) ?>"><?= e(audit_action_label($a['action'])) ?></span> <small><?= e(audit_entity_label($a['entity'])) ?></small></td>
                <td data-label="Record"><?= $recordLink($a) ?></td>
                <td data-label="कस्टमर"><?= e($a['customer_code']) ?></td>
                <td data-label="बदलाव"><?= audit_changes_html($a['changes'], $a['action']) ?><?php if ($a['note']): ?><small class="muted note"><?= e($a['note']) ?></small><?php endif; ?></td>
                <td data-label="IP"><small><?= e($a['ip']) ?></small></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?= pagination_html($pg) ?>
</div>
<?php require APP_ROOT . '/includes/layout_footer.php';
