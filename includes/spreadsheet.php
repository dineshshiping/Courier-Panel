<?php
/**
 * छोटी XLSX reader/writer (ZipArchive + SimpleXML, Composer के बिना) और CSV reader/writer.
 *
 * Reader संभालता है: shared strings, inlineStr, rich text, बिना sharedStrings.xml वाली फाइल (openpyxl),
 * x: prefix वाला namespace, Strict OOXML, 1.23E+11 जैसे बड़े नंबर, zip-bomb (XML size limit)।
 */
declare(strict_types=1);

require_once __DIR__ . '/normalize.php';

final class SpreadsheetException extends RuntimeException
{
}

const XLSX_NS_MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
const XLSX_NS_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
const XLSX_NS_REL_STRICT = 'http://purl.oclc.org/ooxml/officeDocument/relationships';

// ======================================================================
// फाइल टाइप जांच (extension + magic bytes)
// ======================================================================

/** @return string 'xlsx' | 'csv' */
function spreadsheet_detect(string $path, string $originalName): string
{
    $ext = strtolower((string) pathinfo($originalName, PATHINFO_EXTENSION));
    if (!in_array($ext, ['xlsx', 'csv'], true)) {
        throw new SpreadsheetException('सिर्फ .xlsx या .csv फाइल अपलोड करें।');
    }
    $fh = @fopen($path, 'rb');
    if (!$fh) {
        throw new SpreadsheetException('फाइल पढ़ी नहीं जा सकी।');
    }
    $head = (string) fread($fh, 4096);
    fclose($fh);
    if ($head === '') {
        throw new SpreadsheetException('फाइल खाली है।');
    }
    $isZip = strncmp($head, "PK\x03\x04", 4) === 0;
    $isOle = strncmp($head, "\xD0\xCF\x11\xE0", 4) === 0;
    if ($ext === 'xlsx') {
        if ($isOle) {
            throw new SpreadsheetException('यह पुरानी .xls (या password वाली) फाइल है। Excel में खोलकर "Excel Workbook (.xlsx)" के रूप में सेव करें।');
        }
        if (!$isZip) {
            throw new SpreadsheetException('यह असली .xlsx फाइल नहीं है (फाइल का अंदरूनी फॉर्मेट मेल नहीं खाता)।');
        }
        return 'xlsx';
    }
    if ($isZip || $isOle) {
        throw new SpreadsheetException('यह फाइल CSV नहीं है (अंदर Excel/zip डेटा है)। सही .csv फाइल चुनें या .xlsx नाम से अपलोड करें।');
    }
    $isUtf16 = strncmp($head, "\xFF\xFE", 2) === 0 || strncmp($head, "\xFE\xFF", 2) === 0;
    if (!$isUtf16 && strpos($head, "\0") !== false) {
        throw new SpreadsheetException('यह टेक्स्ट (CSV) फाइल नहीं लगती।');
    }
    return 'csv';
}

/**
 * फाइल पढ़कर रो लौटाए।
 * @return array{sheet:string, rows: list<array{r:int, cells: array<int,string>}>}
 */
function spreadsheet_read(string $path, string $type, int $maxRows, int $maxXmlBytes): array
{
    return $type === 'xlsx' ? xlsx_read($path, $maxRows, $maxXmlBytes) : csv_read($path, $maxRows);
}

// ======================================================================
// XLSX reader
// ======================================================================

function xlsx_entry(ZipArchive $zip, string $name, int $maxBytes): ?string
{
    $name = ltrim($name, '/');
    $stat = $zip->statName($name);
    if ($stat === false) {
        // कुछ फाइलों में नाम का case अलग होता है
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $n = (string) $zip->getNameIndex($i);
            if (strcasecmp($n, $name) === 0) {
                $stat = $zip->statIndex($i);
                $name = $n;
                break;
            }
        }
        if ($stat === false) {
            return null;
        }
    }
    if ((int) $stat['size'] > $maxBytes) {
        throw new SpreadsheetException('फाइल के अंदर का डेटा बहुत बड़ा है (सीमा ' . round($maxBytes / 1048576) . ' MB)। फाइल को छोटे हिस्सों में बांटें।');
    }
    // header में लिखी साइज से 1 byte ज्यादा तक ही पढ़ें (झूठी साइज वाले zip से बचाव)
    $data = $zip->getFromName($name, (int) $stat['size'] + 1);
    if ($data === false) {
        throw new SpreadsheetException('फाइल खराब है (zip पढ़ा नहीं गया)।');
    }
    if (strlen($data) > $maxBytes || strlen($data) > (int) $stat['size']) {
        throw new SpreadsheetException('फाइल के अंदर का डेटा बहुत बड़ा या खराब है (zip bomb जैसा)।');
    }
    return $data;
}

function xlsx_xml(string $data): SimpleXMLElement
{
    if (preg_match('/<!DOCTYPE|<!ENTITY/i', substr($data, 0, 4096)) || stripos($data, '<!ENTITY') !== false) {
        throw new SpreadsheetException('फाइल में असुरक्षित XML (DOCTYPE/ENTITY) है।');
    }
    $prev = libxml_use_internal_errors(true);
    $xml = simplexml_load_string($data, SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    if ($xml === false) {
        throw new SpreadsheetException('फाइल खराब है (XML पढ़ा नहीं गया)।');
    }
    return $xml;
}

/** root element का namespace */
function xlsx_root_ns(SimpleXMLElement $xml): string
{
    $dom = dom_import_simplexml($xml);
    return (string) ($dom->namespaceURI ?? '');
}

/** namespace वाले children; namespace न हो तो बिना namespace */
function xlsx_kids(SimpleXMLElement $el, string $name, string $ns): array
{
    $out = [];
    foreach ($ns !== '' ? $el->children($ns) : $el->children() as $child) {
        if ($child->getName() === $name) {
            $out[] = $child;
        }
    }
    return $out;
}

function xlsx_kid(SimpleXMLElement $el, string $name, string $ns): ?SimpleXMLElement
{
    $k = xlsx_kids($el, $name, $ns);
    return $k[0] ?? null;
}

/** attribute बिना namespace के (attributes() से) */
function xlsx_attr(SimpleXMLElement $el, string $name): ?string
{
    $a = $el->attributes();
    return isset($a[$name]) ? (string) $a[$name] : null;
}

/** <si> / <is> का टेक्स्ट: सीधा <t> या rich text के कई <r><t> */
function xlsx_text(SimpleXMLElement $el, string $ns): string
{
    $s = '';
    foreach ($ns !== '' ? $el->children($ns) : $el->children() as $child) {
        $n = $child->getName();
        if ($n === 't') {
            $s .= (string) $child;
        } elseif ($n === 'r') {
            foreach (xlsx_kids($child, 't', $ns) as $t) {
                $s .= (string) $t;
            }
        }
    }
    return $s;
}

/** "AB12" -> 27 (0-based column) */
function xlsx_col_index(string $ref): int
{
    if (!preg_match('/^([A-Z]+)/i', $ref, $m)) {
        return -1;
    }
    $n = 0;
    foreach (str_split(strtoupper($m[1])) as $ch) {
        $n = $n * 26 + (ord($ch) - 64);
    }
    return $n - 1;
}

function xlsx_resolve_target(string $target, string $baseDir = 'xl/'): string
{
    if ($target !== '' && $target[0] === '/') {
        return ltrim($target, '/');
    }
    $parts = [];
    foreach (explode('/', $baseDir . $target) as $seg) {
        if ($seg === '' || $seg === '.') {
            continue;
        }
        if ($seg === '..') {
            array_pop($parts);
            continue;
        }
        $parts[] = $seg;
    }
    return implode('/', $parts);
}

function xlsx_read(string $path, int $maxRows, int $maxXmlBytes): array
{
    if (!class_exists(ZipArchive::class)) {
        throw new SpreadsheetException('सर्वर पर PHP zip extension चालू नहीं है। cPanel > Select PHP Version में "zip" चालू करें या CSV फाइल अपलोड करें।');
    }
    $zip = new ZipArchive();
    $flags = defined('ZipArchive::RDONLY') ? ZipArchive::RDONLY : 0;
    if ($zip->open($path, $flags) !== true) {
        throw new SpreadsheetException('XLSX फाइल खोली नहीं जा सकी (फाइल खराब हो सकती है)।');
    }
    try {
        if ($zip->numFiles > 5000) {
            throw new SpreadsheetException('फाइल में बहुत ज्यादा अंदरूनी फाइलें हैं।');
        }
        // workbook का path (_rels/.rels से)
        $wbPath = 'xl/workbook.xml';
        $rootRels = xlsx_entry($zip, '_rels/.rels', $maxXmlBytes);
        if ($rootRels !== null) {
            $rx = xlsx_xml($rootRels);
            foreach ($rx->children() as $rel) {
                if (substr((string) xlsx_attr($rel, 'Type'), -15) === '/officeDocument') {
                    $wbPath = xlsx_resolve_target((string) xlsx_attr($rel, 'Target'), '');
                }
            }
        }
        $wbDir = (strpos($wbPath, '/') !== false) ? substr($wbPath, 0, strrpos($wbPath, '/') + 1) : '';
        $wbData = xlsx_entry($zip, $wbPath, $maxXmlBytes);
        if ($wbData === null) {
            throw new SpreadsheetException('XLSX में workbook नहीं मिला।');
        }
        $wb = xlsx_xml($wbData);
        $ns = xlsx_root_ns($wb);

        // relationships
        $rels = [];
        $sharedPath = null;
        $relFile = $wbDir . '_rels/' . basename($wbPath) . '.rels';
        $relData = xlsx_entry($zip, $relFile, $maxXmlBytes);
        if ($relData !== null) {
            foreach (xlsx_xml($relData)->children() as $rel) {
                $id = (string) xlsx_attr($rel, 'Id');
                $target = xlsx_resolve_target((string) xlsx_attr($rel, 'Target'), $wbDir);
                $rels[$id] = $target;
                if (substr((string) xlsx_attr($rel, 'Type'), -14) === '/sharedStrings') {
                    $sharedPath = $target;
                }
            }
        }

        // शीट चुनें: पहली ऐसी शीट जो Instructions न हो
        $sheets = [];
        $sheetsEl = xlsx_kid($wb, 'sheets', $ns);
        if ($sheetsEl) {
            foreach (xlsx_kids($sheetsEl, 'sheet', $ns) as $sh) {
                $rid = null;
                foreach ([XLSX_NS_REL, XLSX_NS_REL_STRICT] as $rns) {
                    $ra = $sh->attributes($rns);
                    if (isset($ra['id'])) {
                        $rid = (string) $ra['id'];
                        break;
                    }
                }
                $sheets[] = ['name' => (string) xlsx_attr($sh, 'name'), 'rid' => $rid];
            }
        }
        if (!$sheets) {
            throw new SpreadsheetException('XLSX में कोई शीट नहीं मिली।');
        }
        $chosen = $sheets[0];
        foreach ($sheets as $sh) {
            if (!in_array(mb_strtolower(trim($sh['name'])), ['instructions', 'instruction', 'निर्देश', 'help', 'readme', 'notes'], true)) {
                $chosen = $sh;
                break;
            }
        }
        $sheetPath = ($chosen['rid'] !== null && isset($rels[$chosen['rid']])) ? $rels[$chosen['rid']] : $wbDir . 'worksheets/sheet1.xml';

        // shared strings (न हो तो भी चले — openpyxl/कुछ टूल inlineStr लिखते हैं)
        $shared = [];
        $ssData = xlsx_entry($zip, $sharedPath ?? ($wbDir . 'sharedStrings.xml'), $maxXmlBytes);
        if ($ssData !== null) {
            $ss = xlsx_xml($ssData);
            $sns = xlsx_root_ns($ss);
            foreach (xlsx_kids($ss, 'si', $sns) as $si) {
                $shared[] = xlsx_text($si, $sns);
            }
        }

        $sheetData = xlsx_entry($zip, $sheetPath, $maxXmlBytes);
        if ($sheetData === null) {
            throw new SpreadsheetException('XLSX में शीट का डेटा नहीं मिला।');
        }
    } finally {
        $zip->close();
    }

    $sx = xlsx_xml($sheetData);
    unset($sheetData);
    $wns = xlsx_root_ns($sx);
    $sd = xlsx_kid($sx, 'sheetData', $wns);
    $rows = [];
    if ($sd) {
        $rowNum = 0;
        foreach (xlsx_kids($sd, 'row', $wns) as $rowEl) {
            $r = xlsx_attr($rowEl, 'r');
            $rowNum = ($r !== null && ctype_digit($r)) ? (int) $r : $rowNum + 1;
            $cells = [];
            $col = -1;
            foreach (xlsx_kids($rowEl, 'c', $wns) as $c) {
                $ref = xlsx_attr($c, 'r');
                $idx = $ref !== null ? xlsx_col_index($ref) : -1;
                $col = $idx >= 0 ? $idx : $col + 1;
                $t = (string) (xlsx_attr($c, 't') ?? 'n');
                $vEl = xlsx_kid($c, 'v', $wns);
                $v = $vEl !== null ? (string) $vEl : '';
                switch ($t) {
                    case 's':
                        $val = ($v !== '' && ctype_digit($v)) ? ($shared[(int) $v] ?? '') : '';
                        break;
                    case 'inlineStr':
                        $is = xlsx_kid($c, 'is', $wns);
                        $val = $is !== null ? xlsx_text($is, $wns) : $v;
                        break;
                    case 'str':
                    case 'd':
                        $val = $v;
                        break;
                    case 'b':
                        $val = $v === '1' ? 'TRUE' : 'FALSE';
                        break;
                    case 'e':
                        $val = '';
                        break;
                    default: // number
                        $val = is_sci($v) ? sci_to_plain($v) : $v;
                }
                if ($val !== '') {
                    $cells[$col] = $val;
                }
            }
            if ($cells) {
                $rows[] = ['r' => $rowNum, 'cells' => $cells];
                if (count($rows) > $maxRows + 1) {
                    throw new SpreadsheetException("फाइल में {$maxRows} से ज्यादा रो हैं। फाइल को छोटे हिस्सों में बांटें।");
                }
            }
        }
    }
    return ['sheet' => $chosen['name'], 'rows' => $rows];
}

// ======================================================================
// CSV reader
// ======================================================================

function csv_read(string $path, int $maxRows): array
{
    $data = (string) file_get_contents($path);
    if (strncmp($data, "\xEF\xBB\xBF", 3) === 0) {
        $data = substr($data, 3);
    } elseif (strncmp($data, "\xFF\xFE", 2) === 0) {
        $data = mb_convert_encoding(substr($data, 2), 'UTF-8', 'UTF-16LE');
    } elseif (strncmp($data, "\xFE\xFF", 2) === 0) {
        $data = mb_convert_encoding(substr($data, 2), 'UTF-8', 'UTF-16BE');
    }
    if (!mb_check_encoding($data, 'UTF-8')) {
        $data = mb_convert_encoding($data, 'UTF-8', 'Windows-1252');
    }
    // delimiter पहली लाइन से
    $firstLine = strtok($data, "\r\n") ?: '';
    $delims = [',' => 0, ';' => 0, "\t" => 0, '|' => 0];
    foreach ($delims as $d => $_) {
        $delims[$d] = substr_count($firstLine, $d);
    }
    arsort($delims);
    $delim = (string) array_key_first($delims);
    if ($delims[$delim] === 0) {
        $delim = ',';
    }

    $fh = fopen('php://temp', 'r+b');
    fwrite($fh, $data);
    unset($data);
    rewind($fh);
    $rows = [];
    $line = 0;
    while (($rec = fgetcsv($fh, 0, $delim, '"', '')) !== false) {
        $line++;
        if ($rec === [null]) {
            continue;
        }
        $cells = [];
        foreach ($rec as $i => $v) {
            $v = (string) $v;
            if (trim($v) !== '') {
                $cells[$i] = $v;
            }
        }
        if ($cells) {
            $rows[] = ['r' => $line, 'cells' => $cells];
            if (count($rows) > $maxRows + 1) {
                fclose($fh);
                throw new SpreadsheetException("फाइल में {$maxRows} से ज्यादा रो हैं। फाइल को छोटे हिस्सों में बांटें।");
            }
        }
    }
    fclose($fh);
    return ['sheet' => 'CSV', 'rows' => $rows];
}

// ======================================================================
// XLSX writer
// ======================================================================

function xml_esc(string $s): string
{
    $s = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $s) ?? '';
    return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function xlsx_col_letter(int $i): string
{
    $s = '';
    $i++;
    while ($i > 0) {
        $m = ($i - 1) % 26;
        $s = chr(65 + $m) . $s;
        $i = intdiv($i - $m - 1, 26);
    }
    return $s;
}

/**
 * XLSX फाइल बनाएं।
 * $sheets: [['name' => 'Parcels', 'header' => [...], 'rows' => [[...]], 'types' => ['text','money','weight','int'],
 *            'widths' => [..], 'bold_rows' => [rowIndex...]]]
 * हेडर न हो (null) तो सिर्फ rows. string = टेक्स्ट, int/float = नंबर।
 */
function xlsx_write(array $sheets, string $outPath): void
{
    if (!class_exists(ZipArchive::class)) {
        throw new SpreadsheetException('सर्वर पर PHP zip extension चालू नहीं है, Excel नहीं बन सकता। CSV डाउनलोड करें।');
    }
    $zip = new ZipArchive();
    if ($zip->open($outPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new SpreadsheetException('Excel फाइल बन नहीं सकी।');
    }
    $tmpFiles = [];
    $sheetXmlNames = [];
    foreach (array_values($sheets) as $si => $sheet) {
        $tmp = tempnam(app_temp_dir(), 'xls');
        $tmpFiles[] = $tmp;
        $fh = fopen($tmp, 'wb');
        $types = $sheet['types'] ?? [];
        $header = $sheet['header'] ?? null;
        $colCount = $header ? count($header) : 0;
        foreach ($sheet['rows'] as $r) {
            $colCount = max($colCount, count($r));
        }
        fwrite($fh, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<worksheet xmlns="' . XLSX_NS_MAIN . '" xmlns:r="' . XLSX_NS_REL . '">');
        if ($header) {
            fwrite($fh, '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>');
        }
        $widths = $sheet['widths'] ?? [];
        if ($colCount > 0) {
            fwrite($fh, '<cols>');
            for ($c = 0; $c < $colCount; $c++) {
                $wdt = $widths[$c] ?? (($types[$c] ?? 'text') === 'text' ? 18 : 13);
                fwrite($fh, '<col min="' . ($c + 1) . '" max="' . ($c + 1) . '" width="' . $wdt . '" customWidth="1"/>');
            }
            fwrite($fh, '</cols>');
        }
        fwrite($fh, '<sheetData>');
        $rowNum = 0;
        $boldRows = array_flip($sheet['bold_rows'] ?? []);
        $allRows = $header ? array_merge([$header], $sheet['rows']) : $sheet['rows'];
        foreach ($allRows as $ri => $row) {
            $rowNum++;
            $isHeader = $header && $ri === 0;
            $isBold = isset($boldRows[$header ? $ri - 1 : $ri]);
            $xml = '<row r="' . $rowNum . '">';
            foreach (array_values($row) as $ci => $val) {
                if ($val === null || $val === '') {
                    continue;
                }
                $ref = xlsx_col_letter($ci) . $rowNum;
                $type = $types[$ci] ?? 'text';
                if ($isHeader) {
                    $style = 1;
                } elseif ((is_int($val) || is_float($val)) && is_finite((float) $val)) {
                    if ($type === 'money' && is_float($val)) {
                        $style = $isBold ? 5 : 2;
                    } elseif ($type === 'weight' && is_float($val)) {
                        $style = 3;
                    } else {
                        $style = $isBold ? 4 : 0;
                    }
                    $xml .= '<c r="' . $ref . '"' . ($style ? ' s="' . $style . '"' : '') . '><v>' . (is_int($val) ? $val : float_to_plain_xlsx((float) $val)) . '</v></c>';
                    continue;
                } else {
                    $style = $isBold ? 4 : 0;
                }
                $xml .= '<c r="' . $ref . '" t="inlineStr"' . ($style ? ' s="' . $style . '"' : '') . '><is><t xml:space="preserve">' . xml_esc((string) $val) . '</t></is></c>';
            }
            fwrite($fh, $xml . '</row>');
        }
        fwrite($fh, '</sheetData>');
        if ($header && $rowNum > 1) {
            fwrite($fh, '<autoFilter ref="A1:' . xlsx_col_letter(max(0, $colCount - 1)) . $rowNum . '"/>');
        }
        fwrite($fh, '<pageMargins left="0.5" right="0.5" top="0.75" bottom="0.75" header="0.3" footer="0.3"/></worksheet>');
        fclose($fh);
        $name = 'xl/worksheets/sheet' . ($si + 1) . '.xml';
        $zip->addFile($tmp, $name);
        $sheetXmlNames[] = $sheet['name'];
    }

    $ct = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
        . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
        . '<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>';
    $wbSheets = '';
    $wbRels = '';
    foreach ($sheetXmlNames as $i => $nm) {
        $n = $i + 1;
        $ct .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        $safe = mb_substr(preg_replace('/[\[\]:*?\/\\\\]/u', ' ', $nm) ?? 'Sheet', 0, 31);
        $wbSheets .= '<sheet name="' . xml_esc($safe) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
        $wbRels .= '<Relationship Id="rId' . $n . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
    }
    $ct .= '</Types>';
    $styleId = count($sheetXmlNames) + 1;
    $wbRels .= '<Relationship Id="rId' . $styleId . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';

    $zip->addFromString('[Content_Types].xml', $ct);
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
        . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>'
        . '</Relationships>');
    $zip->addFromString('docProps/core.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
        . '<dc:creator>Courier Panel</dc:creator><dcterms:created xsi:type="dcterms:W3CDTF">' . gmdate('Y-m-d\TH:i:s\Z') . '</dcterms:created></cp:coreProperties>');
    $zip->addFromString('docProps/app.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties"><Application>Courier Panel</Application></Properties>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="' . XLSX_NS_MAIN . '" xmlns:r="' . XLSX_NS_REL . '"><bookViews><workbookView/></bookViews><sheets>' . $wbSheets . '</sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $wbRels . '</Relationships>');
    // styles: 0 सामान्य, 1 हेडर, 2 रकम (भारतीय), 3 वेट 0.000, 4 bold, 5 bold रकम
    $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<styleSheet xmlns="' . XLSX_NS_MAIN . '">'
        . '<numFmts count="2"><numFmt numFmtId="164" formatCode="[&gt;=10000000]##\,##\,##\,##0.00;[&gt;=100000]##\,##\,##0.00;##,##0.00"/>'
        . '<numFmt numFmtId="165" formatCode="0.000"/></numFmts>'
        . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
        . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FFDCE6F1"/><bgColor indexed="64"/></patternFill></fill></fills>'
        . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="6">'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
        . '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'
        . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
        . '<xf numFmtId="165" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
        . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
        . '<xf numFmtId="164" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1" applyNumberFormat="1"/>'
        . '</cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>');
    $zip->close();
    foreach ($tmpFiles as $t) {
        @unlink($t);
    }
}

function float_to_plain_xlsx(float $f): string
{
    $s = rtrim(rtrim(sprintf('%.6F', $f), '0'), '.');
    return ($s === '' || $s === '-0') ? '0' : $s;
}

// ======================================================================
// डाउनलोड
// ======================================================================

function download_headers(string $filename, string $contentType, ?int $length = null): void
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    $ascii = preg_replace('/[^A-Za-z0-9._-]+/', '_', $filename) ?: 'download';
    header('Content-Type: ' . $contentType);
    header('Content-Disposition: attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
    header('X-Content-Type-Options: nosniff');
    if ($length !== null) {
        header('Content-Length: ' . $length);
    }
}

/** XLSX डाउनलोड भेजें */
function xlsx_send(string $filename, array $sheets): void
{
    if (!class_exists(ZipArchive::class)) {
        // zip extension न हो तो 500 की जगह साफ मैसेज
        flash('error', 'सर्वर पर PHP zip extension चालू नहीं है, इसलिए Excel (.xlsx) नहीं बन सकता। CSV डाउनलोड करें, या cPanel > Select PHP Version में "zip" चालू करें।');
        redirect_back();
    }
    $tmp = tempnam(app_temp_dir(), 'xlo');
    try {
        xlsx_write($sheets, $tmp);
        download_headers($filename, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', (int) filesize($tmp));
        readfile($tmp);
    } finally {
        @unlink($tmp);
    }
    exit;
}

/** CSV सेल: formula injection से बचाव (=, +, -, @, tab, CR से शुरू वाले टेक्स्ट के आगे ') */
function csv_safe($v): string
{
    if ($v === null) {
        return '';
    }
    if (is_int($v) || is_float($v)) {
        return is_float($v) ? float_to_plain_xlsx($v) : (string) $v;
    }
    $s = (string) $v;
    if ($s !== '' && strpos("=+-@\t\r", $s[0]) !== false) {
        $s = "'" . $s;
    }
    return $s;
}

/** CSV डाउनलोड (UTF-8 BOM के साथ ताकि Excel में हिंदी सही दिखे) */
function csv_send(string $filename, array $header, iterable $rows): void
{
    download_headers($filename, 'text/csv; charset=utf-8');
    $out = fopen('php://output', 'wb');
    fwrite($out, "\xEF\xBB\xBF");
    if ($header) {
        fputcsv($out, array_map('csv_safe', $header), ',', '"', '');
    }
    foreach ($rows as $r) {
        fputcsv($out, array_map('csv_safe', array_values($r)), ',', '"', '');
    }
    fclose($out);
    exit;
}
