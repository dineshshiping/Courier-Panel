<?php
/**
 * REST API: POST /api/sync_parcel.php
 *
 * Header: X-API-KEY: cpk_<48 hex>   (URL में key स्वीकार नहीं)
 * Body  : एक object, सीधा array, या {"parcels": [...]} — अधिकतम 500 records, 2 MB, JSON depth 32
 * हर record में "action": upsert (डिफ़ॉल्ट) / create / update ; ?mode= से पूरे batch का डिफ़ॉल्ट
 *
 * HTTP: 200 सब सफल, 207 कुछ सफल-कुछ फेल, 422 कोई सेव नहीं, 400 गलत JSON, 401 key नहीं/गलत,
 *       403 key बंद / कस्टमर Inactive, 405 POST नहीं, 413 बहुत बड़ा, 415 Content-Type गलत
 */
declare(strict_types=1);
define('CP_API', true);
require dirname(__DIR__) . '/includes/bootstrap.php';
require APP_ROOT . '/includes/parcel_service.php';

function api_response(int $code, string $status, string $message, array $data = [], array $headers = []): void
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    foreach ($headers as $h) {
        header($h);
    }
    $body = array_merge([
        'status' => $status,
        'message' => $message,
        'affected' => 0,
        'total' => 0,
        'inserted' => 0,
        'updated' => 0,
        'unchanged' => 0,
        'failed' => 0,
        'partial' => false,
        'results' => [],
    ], $data);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}

function api_fail(int $code, string $message, array $headers = []): void
{
    api_response($code, 'error', $message, [], $headers);
}

try {
    // ---------- 1. Method ----------
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        api_fail(405, 'सिर्फ POST request स्वीकार है।', ['Allow: POST']);
    }

    // ---------- 2. API key (सिर्फ header से) ----------
    foreach (array_keys($_GET) as $gk) {
        if (in_array(strtolower(str_replace('-', '_', (string) $gk)), ['api_key', 'apikey', 'key', 'x_api_key', 'token', 'access_token'], true)) {
            api_fail(401, 'API key URL में न भेजें (यह लॉग में दिख जाती है)। key को X-API-KEY header में भेजें।');
        }
    }
    $key = isset($_SERVER['HTTP_X_API_KEY']) && is_string($_SERVER['HTTP_X_API_KEY']) ? trim($_SERVER['HTTP_X_API_KEY']) : '';
    if ($key === '') {
        api_fail(401, 'X-API-KEY header नहीं मिला।');
    }
    if (!preg_match('/^cpk_[0-9a-f]{48}$/', $key)) {
        api_fail(401, 'API key गलत है।');
    }
    $apiKey = q_one(
        'SELECT k.*, u.customer_code AS c_code, u.is_active AS c_active, u.role AS c_role
         FROM api_keys k LEFT JOIN users u ON u.id = k.customer_id WHERE k.key_hash = ?',
        [hash('sha256', $key)]
    );
    if (!$apiKey) {
        api_fail(401, 'API key गलत है।');
    }
    if (!(int) $apiKey['is_active']) {
        api_fail(403, 'यह API key बंद (Disabled) है।');
    }
    $restrictId = $apiKey['customer_id'] !== null ? (int) $apiKey['customer_id'] : 0;
    if ($restrictId > 0 && (!(int) $apiKey['c_active'] || $apiKey['c_role'] !== 'customer')) {
        api_fail(403, 'इस API key का कस्टमर Inactive है।');
    }
    q('UPDATE api_keys SET last_used_at = NOW(), last_used_ip = ? WHERE id = ?', [client_ip(), $apiKey['id']]);
    set_actor('api', null, (string) $apiKey['name'], (int) $apiKey['id']);

    // ---------- 3. साइज और Content-Type ----------
    $maxBytes = (int) config('api.max_body_mb', 2) * 1048576;
    $maxRecords = (int) config('api.max_records', 500);
    $maxDepth = (int) config('api.max_depth', 32);
    if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $maxBytes) {
        api_fail(413, 'Request बहुत बड़ी है (अधिकतम ' . ($maxBytes / 1048576) . ' MB)।');
    }
    $ctype = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? ''))[0]));
    if ($ctype !== 'application/json') {
        api_fail(415, 'Content-Type: application/json होना चाहिए।');
    }

    // ---------- 4. JSON ----------
    $raw = (string) file_get_contents('php://input', false, null, 0, $maxBytes + 1);
    if (strlen($raw) > $maxBytes) {
        api_fail(413, 'Request बहुत बड़ी है (अधिकतम ' . ($maxBytes / 1048576) . ' MB)।');
    }
    if (strncmp($raw, "\xEF\xBB\xBF", 3) === 0) {
        $raw = substr($raw, 3);
    }
    if (trim($raw) === '') {
        api_fail(400, 'Request body खाली है। JSON भेजें।');
    }
    $data = json_decode($raw, false, $maxDepth, JSON_BIGINT_AS_STRING);
    if (json_last_error() !== JSON_ERROR_NONE) {
        if (json_last_error() === JSON_ERROR_DEPTH) {
            api_fail(400, "JSON बहुत गहरा है (अधिकतम {$maxDepth} लेवल)।");
        }
        if (json_last_error() === JSON_ERROR_UTF8) {
            api_fail(400, 'JSON में गलत UTF-8 अक्षर हैं।');
        }
        api_fail(400, 'JSON सही नहीं है: ' . json_last_error_msg());
    }

    if (is_array($data)) {
        $records = $data;
    } elseif (is_object($data)) {
        if (property_exists($data, 'parcels')) {
            if (!is_array($data->parcels)) {
                api_fail(400, '"parcels" एक array (list) होना चाहिए।');
            }
            $records = $data->parcels;
        } elseif (count(get_object_vars($data)) === 0) {
            api_fail(400, 'खाली JSON object मिला, कोई record नहीं।');
        } else {
            $records = [$data];
        }
    } else {
        api_fail(400, 'Body में JSON object, array या {"parcels": [...]} होना चाहिए।');
    }
    if (count($records) === 0) {
        api_fail(400, 'कोई record नहीं मिला (खाली list)।');
    }
    if (count($records) > $maxRecords) {
        api_fail(413, "एक request में अधिकतम {$maxRecords} records भेजें (मिले: " . count($records) . ')।');
    }

    $mode = 'upsert';
    if (isset($_GET['mode'])) {
        $mode = is_string($_GET['mode']) ? strtolower(trim($_GET['mode'])) : '';
        if (!in_array($mode, ['upsert', 'create', 'update'], true)) {
            api_fail(400, '?mode= में upsert, create या update दें।');
        }
    }

    // ---------- 5. हर record ----------
    $results = [];
    $counts = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0, 'failed' => 0];
    foreach (array_values($records) as $i => $rec) {
        if (!is_object($rec)) {
            $counts['failed']++;
            $results[] = ['index' => $i, 'awb' => null, 'status' => 'error', 'action' => 'failed',
                'message' => 'हर record एक JSON object ({...}) होना चाहिए।', 'errors' => ['हर record एक JSON object ({...}) होना चाहिए।']];
            continue;
        }
        $arr = get_object_vars($rec);
        $action = $mode;
        $actionErr = null;
        foreach ($arr as $k => $val) {
            if (strtolower((string) $k) === 'action') {
                if (is_string($val) && trim($val) !== '') {
                    $action = strtolower(trim($val));
                    if (!in_array($action, ['upsert', 'create', 'update'], true)) {
                        $actionErr = "action '" . mb_substr($val, 0, 20) . "' मान्य नहीं (upsert, create या update)।";
                    }
                }
            }
        }
        $unknown = [];
        $input = map_record_keys($arr, $unknown);
        if ($actionErr !== null) {
            $awbRaw = isset($input['awb']) && is_scalar($input['awb']) ? (string) $input['awb'] : null;
            $counts['failed']++;
            $results[] = ['index' => $i, 'awb' => $awbRaw, 'status' => 'error', 'action' => 'failed', 'message' => $actionErr, 'errors' => [$actionErr]];
            continue;
        }
        try {
            $res = parcel_save($input, [
                'mode' => $action,
                'source' => 'api',
                'restrict_customer_id' => $restrictId ?: null,
                'allow_inactive_customer' => false,
                'note' => 'API key: ' . $apiKey['name'],
            ]);
        } catch (Throwable $e) {
            error_log('[courier-panel] API record ' . $i . ': ' . get_class($e) . ' ' . $e->getMessage());
            $res = ['ok' => false, 'action' => 'failed', 'errors' => ['सर्वर एरर: यह record सेव नहीं हुआ, दोबारा भेजें।'], 'awb' => $input['awb'] ?? null];
        }
        $item = ['index' => $i, 'awb' => isset($res['awb']) && is_scalar($res['awb']) ? (string) $res['awb'] : null];
        if ($res['ok']) {
            $counts[$res['action']]++;
            $item += ['status' => 'ok', 'action' => $res['action'], 'id' => $res['id'],
                'message' => ['inserted' => 'नया पार्सल बना।', 'updated' => 'पार्सल अपडेट हुआ।', 'unchanged' => 'कोई बदलाव नहीं।'][$res['action']]];
        } else {
            $counts['failed']++;
            $item += ['status' => 'error', 'action' => 'failed', 'message' => implode(' ', $res['errors']), 'errors' => $res['errors']];
        }
        if ($unknown) {
            $item['ignored_fields'] = array_values(array_slice($unknown, 0, 50));
        }
        $results[] = $item;
    }

    $total = count($results);
    $ok = $total - $counts['failed'];
    if ($counts['failed'] === 0) {
        $code = 200;
        $status = 'success';
        $msg = "सभी {$total} record सफल।";
    } elseif ($ok === 0) {
        $code = 422;
        $status = 'error';
        $msg = $total === 1 ? 'Record सेव नहीं हुआ: ' . ($results[0]['message'] ?? '') : "कोई भी record सेव नहीं हुआ ({$total} फेल)।";
    } else {
        $code = 207;
        $status = 'partial';
        $msg = "{$ok} record सफल, {$counts['failed']} फेल।";
    }
    api_response($code, $status, $msg, [
        'affected' => $counts['inserted'] + $counts['updated'],
        'total' => $total,
        'inserted' => $counts['inserted'],
        'updated' => $counts['updated'],
        'unchanged' => $counts['unchanged'],
        'failed' => $counts['failed'],
        'partial' => $code === 207,
        'results' => $results,
    ]);
} catch (Throwable $e) {
    error_log('[courier-panel] API: ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    api_fail(500, 'सर्वर पर एरर हुआ। कृपया थोड़ी देर बाद दोबारा कोशिश करें।');
}
