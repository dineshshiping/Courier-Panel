<?php
/** एडमिन: Excel/CSV से पार्सल बल्क इम्पोर्ट/अपडेट + रिपोर्ट */
declare(strict_types=1);
require dirname(__DIR__) . '/includes/bootstrap.php';
require APP_ROOT . '/includes/accounting.php';
require APP_ROOT . '/includes/import_service.php';

$user = require_login('admin');

if (is_post()) {
    $file = $_FILES['file'] ?? null;
    $maxMb = (int) config('import.max_file_mb', 10);
    $mode = in_array(post_str('mode'), ['upsert', 'create', 'update'], true) ? post_str('mode') : 'upsert';
    $defCust = post_int('default_customer_id');
    $err = null;
    if (!is_array($file) || !isset($file['error']) || is_array($file['error'])) {
        $err = 'फाइल चुनें।';
    } elseif ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE) {
        $err = 'फाइल बहुत बड़ी है (सर्वर की सीमा: ' . ini_get('upload_max_filesize') . ')।';
    } elseif ($file['error'] === UPLOAD_ERR_NO_FILE) {
        $err = 'फाइल चुनें।';
    } elseif ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        $err = 'फाइल अपलोड नहीं हुई (एरर कोड ' . (int) $file['error'] . ')।';
    } elseif ((int) $file['size'] > $maxMb * 1048576) {
        $err = "फाइल {$maxMb} MB से बड़ी है।";
    } elseif ($defCust > 0 && !find_customer_by_id($defCust)) {
        $err = 'डिफ़ॉल्ट कस्टमर नहीं मिला।';
    }
    if ($err === null) {
        $name = mb_substr(basename((string) $file['name']), 0, 150);
        try {
            $type = spreadsheet_detect($file['tmp_name'], $name);
            $report = import_run($file['tmp_name'], $type, $name, ['mode' => $mode, 'default_customer_id' => $defCust ?: null]);
            // session में सीमित रिपोर्ट (बहुत सारे एरर हों तो पहले 1000)
            $report['errors_total'] = count($report['errors']);
            $report['errors'] = array_slice($report['errors'], 0, 1000);
            $_SESSION['import_report'] = $report;
        } catch (SpreadsheetException $e) {
            $err = $e->getMessage();
        }
    }
    if ($err !== null) {
        flash('error', $err);
    }
    redirect('admin/import.php' . ($err === null ? '?done=1' : ''));
}

$report = get_str('done') === '1' ? ($_SESSION['import_report'] ?? null) : null;
$customers = customer_options();
$maxMb = (int) config('import.max_file_mb', 10);

$GLOBALS['page_title'] = 'Excel / CSV इम्पोर्ट';
$GLOBALS['active_nav'] = 'import';
require APP_ROOT . '/includes/layout_header.php';
?>
<?php if ($report): ?>
<div class="card import-report" id="importReport">
    <h2>इम्पोर्ट रिपोर्ट: <?= e($report['file']) ?> <small class="muted">(शीट: <?= e($report['sheet']) ?>)</small></h2>
    <?php if ($report['fatal']): ?>
        <div class="alert alert-error"><?= e($report['fatal']) ?></div>
    <?php else: ?>
    <div class="report-counts">
        <div class="rc rc-total"><b><?= num_in($report['total'], 0) ?></b>कुल रो</div>
        <div class="rc rc-new"><b><?= num_in($report['inserted'], 0) ?></b>नए पार्सल</div>
        <div class="rc rc-upd"><b><?= num_in($report['updated'], 0) ?></b>अपडेट हुए</div>
        <div class="rc rc-same"><b><?= num_in($report['unchanged'], 0) ?></b>बिना बदलाव</div>
        <div class="rc rc-err"><b><?= num_in($report['failed'], 0) ?></b>एरर</div>
    </div>
    <?php endif; ?>
    <?php if ($report['mapped_columns']): ?>
        <details><summary>पहचाने गए कॉलम (<?= count($report['mapped_columns']) ?>)</summary>
            <p class="small"><?php foreach ($report['mapped_columns'] as $h => $c): ?><span class="chip"><?= e($h) ?> → <?= e($c) ?></span> <?php endforeach; ?></p>
        </details>
    <?php endif; ?>
    <?php if ($report['unknown_columns']): ?>
        <div class="alert alert-warning">ये कॉलम पहचाने नहीं गए (इनका डेटा नहीं लिया गया): <strong><?= e(implode(', ', $report['unknown_columns'])) ?></strong></div>
    <?php endif; ?>
    <?php if ($report['duplicate_columns']): ?>
        <div class="alert alert-warning">दोहराए गए कॉलम (छोड़ दिए गए): <?= e(implode(', ', $report['duplicate_columns'])) ?></div>
    <?php endif; ?>
    <?php if ($report['errors']): ?>
        <h3>एरर वाली रो<?= $report['errors_total'] > count($report['errors']) ? ' (पहली ' . count($report['errors']) . ', कुल ' . $report['errors_total'] . ')' : '' ?></h3>
        <div class="table-wrap">
        <table class="table responsive">
            <thead><tr><th>रो नंबर</th><th>AWB</th><th>कारण</th></tr></thead>
            <tbody>
            <?php foreach ($report['errors'] as $er): ?>
                <tr>
                    <td data-label="रो नंबर"><?= (int) $er['row'] ?></td>
                    <td data-label="AWB"><?= e($er['awb']) ?></td>
                    <td data-label="कारण"><ul class="err-list"><?php foreach ($er['messages'] as $m): ?><li><?= e($m) ?></li><?php endforeach; ?></ul></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<form method="post" enctype="multipart/form-data" class="card" id="importForm">
    <?= csrf_field() ?>
    <h2>फाइल अपलोड करें</h2>
    <div class="grid-3">
        <div>
            <label for="file">Excel (.xlsx) या CSV फाइल *</label>
            <input type="file" id="file" name="file" accept=".xlsx,.csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv" required>
            <p class="hint">अधिकतम <?= $maxMb ?> MB, <?= num_in((int) config('import.max_rows', 5000), 0) ?> रो</p>
        </div>
        <div>
            <label for="default_customer_id">डिफ़ॉल्ट कस्टमर</label>
            <select id="default_customer_id" name="default_customer_id">
                <option value="">— कोई नहीं —</option>
                <?php foreach ($customers as $c): ?><option value="<?= (int) $c['id'] ?>"><?= e(customer_option_label($c)) ?></option><?php endforeach; ?>
            </select>
            <p class="hint">जिन नए पार्सल की रो में customer_code खाली हो, वे इस कस्टमर में जाएंगे</p>
        </div>
        <div>
            <label for="mode">तरीका</label>
            <select id="mode" name="mode">
                <option value="upsert">नए जोड़ें + मौजूदा अपडेट करें</option>
                <option value="create">सिर्फ नए जोड़ें (मौजूदा AWB = एरर)</option>
                <option value="update">सिर्फ मौजूदा अपडेट करें (नया AWB = एरर)</option>
            </select>
        </div>
    </div>
    <div class="form-actions">
        <button type="submit" class="btn btn-primary" id="importSubmit">इम्पोर्ट करें</button>
        <a class="btn" href="<?= e(url('admin/template.php', ['format' => 'xlsx'])) ?>">सैंपल टेम्पलेट (.xlsx)</a>
        <a class="btn" href="<?= e(url('admin/template.php', ['format' => 'csv'])) ?>">सैंपल टेम्पलेट (.csv)</a>
    </div>
</form>

<div class="card">
    <h2>इम्पोर्ट के नियम</h2>
    <ul class="rules">
        <li><b>नया AWB</b> = नया पार्सल। <b>मौजूदा AWB</b> = डुप्लीकेट नहीं बनेगा, भरी हुई वैल्यू अपडेट होंगी।</li>
        <li>अपडेट में <b>खाली सेल = पुरानी वैल्यू वैसी ही</b>। अपडेट में कस्टमर नहीं बदलता।</li>
        <li>सिर्फ <code>awb</code> + <code>status</code> (और चाहें तो <code>status_date</code>) वाली शीट से भी स्टेटस अपडेट हो जाता है।</li>
        <li>कोरियर के अपने हेडर भी चलते हैं: Tracking Number, AWB No, Consignee Name, Weight (g), Pin Code, Freight, COD Fee…</li>
        <li>तारीख: Excel date, YYYY-MM-DD, DD-MM-YYYY, DD/MM/YYYY। रकम में ₹/Rs/कॉमा चलेंगे। मोबाइल से +91/0 हट जाएगा।</li>
        <li><code>customer_code</code> सिर्फ कस्टमर कोड (जैसे C0001) से मिलाया जाता है, अंदरूनी ID नंबर से नहीं।</li>
        <li>Delivered/RTO की तारीख <code>status_date</code> (या delivered_date / rto_date) में दें; खाली हो तो स्टेटस अभी बदला है तो आज की तारीख।</li>
    </ul>
</div>
<?php require APP_ROOT . '/includes/layout_footer.php';
