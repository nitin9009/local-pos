<?php

// Writes one test ID a line (class::name, with the data set in the name)
// from a Pest JUnit log, and prints how many it wrote. CI's Pest shards
// hand these to "CI passed", which checks that no test ran in both shards
// and that together they ran every test the suite lists (ADR 0034
// amendment of 28 Dec 2026).
//
//   php .github/ci/pest-ids.php <junit.xml> <ids.txt>

declare(strict_types=1);

[, $junit, $out] = $argv + [null, null, null];
if (! is_string($junit) || ! is_string($out)) {
    fwrite(STDERR, "Usage: php pest-ids.php <junit.xml> <ids.txt>\n");
    exit(2);
}

$xml = simplexml_load_file($junit);
if ($xml === false) {
    fwrite(STDERR, "Can't read {$junit}\n");
    exit(1);
}

$ids = [];
foreach ($xml->xpath('//testcase') ?: [] as $case) {
    $class = (string) $case['class'];
    if ($class === '') {
        $class = str_replace('.', '\\', (string) $case['classname']);
    }
    // One line per test, whatever the name holds.
    $ids[] = str_replace(["\r", "\n"], ' ', $class.'::'.(string) $case['name']);
}

file_put_contents($out, $ids === [] ? '' : implode("\n", $ids)."\n");
echo count($ids), "\n";
