<?php

declare(strict_types=1);

/*
 * Converts the GST portal's HSN/SAC master workbook (HSN_SAC.xlsx) into the
 * two CSVs hsn:import reads: HSN_MSTR.csv and SAC_MSTR.csv, one per sheet,
 * header row kept. Uses only PHP's zip and SimpleXML extensions.
 *
 *   php scripts/hsn-xlsx-to-csv.php <HSN_SAC.xlsx> <output-directory>
 *
 * Descriptions are kept as published, except that Excel's escapes such as
 * _x000D_ (a carriage return) are decoded, runs of whitespace become one
 * space and the ends are trimmed.
 *
 * Codes are written as hsn:import stores them: spaces removed ("2307 00"),
 * and the leading zero a spreadsheet drops from a number put back ("30559"
 * is 030559). The portal's file lists a few codes twice: once written
 * properly, and once malformed like that with a chapter-level description.
 * The properly written row is kept and the other is reported as dropped.
 * Any other repeat, or a code that isn't 2, 4, 6 or 8 digits, stops the
 * conversion. It prints what server/database/data/hsn/README.md records:
 * each file's SHA-256, the codes by length and the rows dropped. See
 * docs/runbooks/hsn-import.md.
 */

const SHEETS = ['HSN_MSTR', 'SAC_MSTR'];
const MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
const RELS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

if ($argc !== 3) {
    fwrite(STDERR, "Usage: php scripts/hsn-xlsx-to-csv.php <HSN_SAC.xlsx> <output-directory>\n");
    exit(2);
}

[, $workbookPath, $outDir] = $argv;

function fail(string $message): never
{
    fwrite(STDERR, "hsn-xlsx-to-csv: {$message}\n");
    exit(1);
}

function part(ZipArchive $zip, string $name): SimpleXMLElement
{
    $xml = $zip->getFromName($name);
    if ($xml === false) {
        fail("the workbook has no {$name}");
    }

    $element = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET);
    if ($element === false) {
        fail("{$name} isn't readable XML");
    }

    return $element;
}

/** The text of a shared string or inline string: plain or in rich-text runs, without phonetic hints. */
function text(SimpleXMLElement $item): string
{
    $node = $item->children(MAIN);
    $text = isset($node->t) ? (string) $node->t : '';
    foreach ($node->r as $run) {
        $text .= (string) $run->children(MAIN)->t;
    }

    // OOXML escapes characters XML can't hold as _xHHHH_ (_x000D_ is CR).
    $text = (string) preg_replace_callback('/_x([0-9A-Fa-f]{4})_/', fn (array $m): string => mb_chr((int) hexdec($m[1])), $text);

    return trim((string) preg_replace('/\s+/u', ' ', $text));
}

/** A code as stored: no spaces, the dropped leading zero restored; null if it isn't 2, 4, 6 or 8 digits. */
function code(string $raw): ?string
{
    $code = (string) preg_replace('/\s+/', '', $raw);
    if (preg_match('/^[0-9]{1,8}$/', $code) !== 1) {
        return null;
    }
    if (strlen($code) % 2 === 1) {
        $code = '0'.$code;
    }

    return in_array(strlen($code), [2, 4, 6, 8], true) ? $code : null;
}

if (! is_file($workbookPath) || ! is_dir($outDir)) {
    fail('give the workbook file and an existing output directory');
}

$zip = new ZipArchive;
if ($zip->open($workbookPath, ZipArchive::RDONLY) !== true) {
    fail("can't open {$workbookPath} as a workbook");
}

$strings = [];
if ($zip->locateName('xl/sharedStrings.xml') !== false) {
    foreach (part($zip, 'xl/sharedStrings.xml')->children(MAIN)->si as $item) {
        $strings[] = text($item);
    }
}

// Sheet name → its XML part, through the workbook's relationships.
$targets = [];
foreach (part($zip, 'xl/_rels/workbook.xml.rels')->children() as $rel) {
    $targets[(string) $rel->attributes()['Id']] = 'xl/'.ltrim((string) $rel->attributes()['Target'], '/');
}
$parts = [];
foreach (part($zip, 'xl/workbook.xml')->children(MAIN)->sheets->sheet as $sheet) {
    $id = (string) $sheet->attributes(RELS)['id'];
    $parts[(string) $sheet->attributes()['name']] = str_replace('xl/xl/', 'xl/', $targets[$id] ?? '');
}

printf("Workbook %s\n  SHA-256 %s\n", basename($workbookPath), hash_file('sha256', $workbookPath));

foreach (SHEETS as $name) {
    if (! isset($parts[$name])) {
        fail("the workbook has no sheet {$name}");
    }

    $header = null;
    /** @var array<string, list<array{line: int, raw: string, description: string}>> $rows */
    $rows = [];

    foreach (part($zip, $parts[$name])->children(MAIN)->sheetData->row as $row) {
        $cells = ['A' => '', 'B' => ''];
        foreach ($row->children(MAIN)->c as $cell) {
            $column = preg_replace('/[0-9]+/', '', (string) $cell->attributes()['r']);
            if (! isset($cells[$column])) {
                continue;
            }

            $children = $cell->children(MAIN);
            $cells[$column] = match ((string) $cell->attributes()['t']) {
                's' => $strings[(int) $children->v] ?? fail('row '.$cell->attributes()['r'].' names a missing shared string'),
                'inlineStr' => text($children->is),
                default => trim((string) $children->v),
            };
        }

        if ($cells['A'] === '' && $cells['B'] === '') {
            continue;
        }

        $line = (int) $row->attributes()['r'];
        if ($header === null) {
            $header = [$cells['A'], $cells['B']];

            continue;
        }

        $code = code($cells['A']) ?? fail("{$name} line {$line}: \"{$cells['A']}\" isn't a code of 2, 4, 6 or 8 digits");
        $rows[$code][] = ['line' => $line, 'raw' => $cells['A'], 'description' => $cells['B']];
    }

    if ($header === null) {
        fail("{$name} is empty");
    }

    $out = rtrim($outDir, '/\\')."/{$name}.csv";
    $handle = fopen($out, 'wb');
    if ($handle === false) {
        fail("can't write {$out}");
    }
    fputcsv($handle, $header, ',', '"', '', "\n");

    $byLength = [];
    $dropped = [];

    foreach ($rows as $code => $listed) {
        $code = (string) $code;
        $kept = $listed[0];

        if (count($listed) > 1) {
            // Only a malformed repeat of a properly written code is dropped.
            $proper = array_values(array_filter($listed, fn (array $one): bool => $one['raw'] === $code));
            if (count($proper) !== 1) {
                fail("{$name} lists code {$code} more than once (lines ".implode(', ', array_column($listed, 'line')).')');
            }
            $kept = $proper[0];
            foreach ($listed as $one) {
                if ($one !== $kept) {
                    $dropped[] = "line {$one['line']} \"{$one['raw']}\" (repeats {$code}, line {$kept['line']})";
                }
            }
        }

        fputcsv($handle, [$code, $kept['description']], ',', '"', '', "\n");
        $byLength[strlen($code)] = ($byLength[strlen($code)] ?? 0) + 1;
    }

    fclose($handle);
    ksort($byLength);

    printf(
        "%s.csv\n  SHA-256 %s\n  %d codes: %s\n",
        $name,
        hash_file('sha256', $out),
        array_sum($byLength),
        implode(', ', array_map(fn (int $length, int $count): string => "{$count} of {$length} digits", array_keys($byLength), $byLength)),
    );
    foreach ($dropped as $one) {
        printf("  dropped %s\n", $one);
    }
}

$zip->close();
