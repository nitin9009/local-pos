<?php

declare(strict_types=1);

/*
 * Converts the GST portal's HSN/SAC master workbook (HSN_SAC.xlsx) into the
 * two CSVs hsn:import reads: HSN_MSTR.csv and SAC_MSTR.csv, one per sheet,
 * header row kept. Uses only PHP's zip and SimpleXML extensions.
 *
 *   php scripts/hsn-xlsx-to-csv.php <HSN_SAC.xlsx> <output-directory>
 *
 * Cell text is kept as published, except that runs of whitespace (line
 * breaks included) become one space and the ends are trimmed. Codes the
 * spreadsheet stored as numbers lose their leading zero; hsn:import puts it
 * back. It prints what server/database/data/hsn/README.md records: each
 * file's SHA-256 and the codes by length. See docs/runbooks/hsn-import.md.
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

    return trim((string) preg_replace('/\s+/u', ' ', $text));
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

    $out = rtrim($outDir, '/\\')."/{$name}.csv";
    $handle = fopen($out, 'wb');
    if ($handle === false) {
        fail("can't write {$out}");
    }

    $byLength = [];
    $seen = [];
    $first = true;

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

        fputcsv($handle, [$cells['A'], $cells['B']], ',', '"', '', "\n");

        if ($first) {
            $first = false;

            continue;
        }

        if (isset($seen[$cells['A']])) {
            fail("{$name} lists code {$cells['A']} twice");
        }
        $seen[$cells['A']] = true;
        // Odd lengths are codes whose leading zero the spreadsheet dropped.
        $length = strlen($cells['A']) + strlen($cells['A']) % 2;
        $byLength[$length] = ($byLength[$length] ?? 0) + 1;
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
}

$zip->close();
