<?php

declare(strict_types=1);

/*
 * The calculators' cases are one set (tests/Fixtures), read by Pest here
 * and by the counter's TypeScript in Vitest
 * (resources/js/test/calc/calculators.test.ts). A file only one side
 * reads could drift without the other's CI failing, so both must read
 * every one. A new shared fixture goes on this list.
 */

const SHARED_FIXTURES = [
    'invoice-tax.json',
    'credit-note-tax.json',
    'credit-note-cutoff.json',
    'price-rules.json',
    'document-kind.json',
    'tax-rate-versions.json',
    'income-tax-sections.json',
    'bill-builder.json',
    'gst-states.json',
    'unit-symbols.json',
    'return-builder.json',
];

it('has each shared fixture read by a Pest test and by the counter’s calculators in Vitest', function (string $file) {
    $vitest = (string) file_get_contents(base_path('resources/js/test/calc/calculators.test.ts'));
    $pest = '';

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('tests'))) as $path) {
        if ($path->isFile() && $path->getExtension() === 'php' && $path->getFilename() !== 'SharedFixturesTest.php') {
            $pest .= (string) file_get_contents($path->getPathname());
        }
    }

    expect(file_exists(base_path('tests/Fixtures/'.$file)))->toBeTrue()
        ->and($vitest)->toContain("'{$file}'")
        ->and($pest)->toContain($file);
})->with(SHARED_FIXTURES);
