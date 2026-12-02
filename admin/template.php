<?php
/** एडमिन: सैंपल इम्पोर्ट टेम्पलेट डाउनलोड (.xlsx में Instructions शीट के साथ, .csv सिर्फ डेटा) */
declare(strict_types=1);
require dirname(__DIR__) . '/includes/bootstrap.php';
require APP_ROOT . '/includes/import_service.php';

require_login('admin');
$header = array_keys(IMPORT_TEMPLATE_COLUMNS);
$rows = import_sample_rows();

if (get_str('format') === 'csv') {
    csv_send('parcel_import_template.csv', $header, $rows);
}

$types = array_fill(0, count($header), 'text');
$instr = [];
foreach (IMPORT_TEMPLATE_COLUMNS as $col => $desc) {
    $instr[] = [$col, $desc];
}
$instr[] = ['', ''];
$instr[] = ['नियम', 'पहली रो में कॉलम के नाम रहें। नया AWB = नया पार्सल, मौजूदा AWB = अपडेट (खाली सेल = पुरानी वैल्यू)।'];
$instr[] = ['नियम', 'AWB/मोबाइल/ऑर्डर कॉलम को Excel में Text रखें, ताकि बड़े नंबर 1.23E+11 न बनें।'];
$instr[] = ['नियम', 'उदाहरण वाली 3 रो (SAMPLE...) हटाकर अपना डेटा भरें।'];
$instr[] = ['नियम', 'Volumetric = L × B × H / डिवाइजर ; Charged = Actual और Volumetric में से बड़ा।'];

xlsx_send('parcel_import_template.xlsx', [
    ['name' => 'Parcels', 'header' => $header, 'rows' => $rows, 'types' => $types, 'widths' => array_fill(0, count($header), 16)],
    ['name' => 'Instructions', 'header' => ['कॉलम', 'विवरण'], 'rows' => $instr, 'types' => ['text', 'text'], 'widths' => [22, 110]],
]);
