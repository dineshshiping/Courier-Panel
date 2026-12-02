<?php
/**
 * बदलाव रिकॉर्ड (Audit Log)।
 * actor (कौन कर रहा है) एक बार set होता है: वेब में लॉगिन यूजर, API में key, CLI में system.
 */
declare(strict_types=1);

$GLOBALS['CP_ACTOR'] = ['type' => 'system', 'id' => null, 'name' => 'system', 'api_key_id' => null];

function set_actor(string $type, ?int $id, ?string $name, ?int $apiKeyId = null): void
{
    $GLOBALS['CP_ACTOR'] = ['type' => $type, 'id' => $id, 'name' => $name, 'api_key_id' => $apiKeyId];
}

function actor(): array
{
    return $GLOBALS['CP_ACTOR'];
}

/** दो snapshot की तुलना: सिर्फ बदली हुई फील्ड {"field": [old, new]} */
function audit_diff(array $old, array $new, array $fields): array
{
    $d = [];
    foreach ($fields as $f) {
        $o = array_key_exists($f, $old) ? $old[$f] : null;
        $n = array_key_exists($f, $new) ? $new[$f] : null;
        if (audit_norm($o) !== audit_norm($n)) {
            $d[$f] = [audit_val($o), audit_val($n)];
        }
    }
    return $d;
}

/** तुलना के लिए normalize: "12.50" और 12.5 बराबर */
function audit_norm($v): string
{
    if ($v === null || $v === '') {
        return '';
    }
    if (is_bool($v)) {
        return $v ? '1' : '0';
    }
    if (is_int($v) || is_float($v) || (is_string($v) && is_numeric($v) && preg_match('/^-?\d+(\.\d+)?$/', $v))) {
        $s = rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.');
        return $s === '-0' ? '0' : $s;
    }
    return (string) $v;
}

function audit_val($v)
{
    if (is_string($v) && is_numeric($v) && preg_match('/^-?\d+\.\d+$/', $v)) {
        return audit_norm($v);
    }
    return $v;
}

/** create: सभी भरी फील्ड [null, new] */
function audit_created(array $new, array $fields): array
{
    $d = [];
    foreach ($fields as $f) {
        if (isset($new[$f]) && audit_norm($new[$f]) !== '') {
            $d[$f] = [null, audit_val($new[$f])];
        }
    }
    return $d;
}

/** delete: पूरा snapshot [old, null] */
function audit_deleted(array $old, array $fields): array
{
    $d = [];
    foreach ($fields as $f) {
        if (array_key_exists($f, $old)) {
            $d[$f] = [audit_val($old[$f]), null];
        }
    }
    return $d;
}

/**
 * Audit entry लिखें। चालू transaction के अंदर बुलाएं ताकि बदलाव और entry साथ commit हों।
 */
function audit_log(
    string $action,
    string $entity,
    ?int $entityId,
    ?string $entityRef,
    ?int $customerId,
    ?array $changes = null,
    ?string $note = null,
    ?string $source = null
): void {
    $a = actor();
    if ($source === null) {
        $source = $a['type'] === 'api' ? 'api' : ($a['type'] === 'system' ? 'system' : 'manual');
    }
    q(
        'INSERT INTO audit_log (actor_type, actor_id, actor_name, api_key_id, source, action, entity, entity_id, entity_ref, customer_id, changes, note, ip)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',
        [
            $a['type'],
            $a['id'],
            $a['name'] !== null ? mb_substr((string) $a['name'], 0, 100) : null,
            $a['api_key_id'],
            $source,
            $action,
            $entity,
            $entityId,
            $entityRef !== null ? mb_substr($entityRef, 0, 100) : null,
            $customerId,
            $changes ? json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) : null,
            $note !== null ? mb_substr($note, 0, 500) : null,
            CP_IS_CLI ? 'cli' : client_ip(),
        ]
    );
}

/** किसी record का इतिहास */
function audit_history(string $entity, int $entityId, int $limit = 100): array
{
    return q_all(
        'SELECT * FROM audit_log WHERE entity = ? AND entity_id = ? ORDER BY id DESC LIMIT ' . (int) $limit,
        [$entity, $entityId]
    );
}

function audit_action_label(string $a): string
{
    return [
        'create' => 'नया बनाया',
        'update' => 'बदला',
        'delete' => 'हटाया',
        'password_reset' => 'पासवर्ड रीसेट',
        'password_change' => 'पासवर्ड बदला',
        'activate' => 'Active किया',
        'deactivate' => 'Inactive किया',
        'enable' => 'चालू किया',
        'disable' => 'बंद किया',
        'login' => 'लॉगिन',
    ][$a] ?? $a;
}

function audit_entity_label(string $en): string
{
    return [
        'parcel' => 'पार्सल',
        'settlement' => 'पेमेंट',
        'customer' => 'कस्टमर',
        'api_key' => 'API Key',
        'settings' => 'सेटिंग्स',
        'user' => 'यूजर',
    ][$en] ?? $en;
}

/** changes JSON को पढ़ने लायक HTML में (पुराना लाल कटा, नया हरा) */
function audit_changes_html(?string $json, string $action = 'update'): string
{
    if ($json === null || $json === '') {
        return '';
    }
    $d = json_decode($json, true);
    if (!is_array($d)) {
        return '<span class="muted">' . e($json) . '</span>';
    }
    $h = '<ul class="changes">';
    foreach ($d as $field => $pair) {
        if (!is_array($pair) || count($pair) !== 2) {
            $h .= '<li><b>' . e($field) . '</b>: ' . e(is_scalar($pair) ? (string) $pair : json_encode($pair, JSON_UNESCAPED_UNICODE)) . '</li>';
            continue;
        }
        [$o, $n] = $pair;
        $fmt = static fn($v) => is_scalar($v) ? (string) (is_bool($v) ? ($v ? 'true' : 'false') : $v) : json_encode($v, JSON_UNESCAPED_UNICODE);
        $h .= '<li><b>' . e((string) $field) . '</b>: ';
        if ($o !== null && $o !== '') {
            $h .= '<del class="old">' . e($fmt($o)) . '</del> ';
        }
        if ($n !== null && $n !== '') {
            $h .= ($o !== null && $o !== '' ? '→ ' : '') . '<ins class="new">' . e($fmt($n)) . '</ins>';
        } elseif ($o !== null && $o !== '' && $action !== 'delete') {
            $h .= '<span class="muted">(खाली)</span>';
        }
        $h .= '</li>';
    }
    return $h . '</ul>';
}
