<?php

declare(strict_types=1);

/*
 * Every date a user reads is unambiguous: "4 Dec 2026, 7:07 pm", never
 * 4/12/2026. resources/js/lib/dates.ts is the one place that formats dates;
 * this names any other file that does it itself.
 */

it('formats dates only through lib/dates.ts', function () {
    $root = dirname(__DIR__, 2).'/resources/js';
    $allowed = realpath($root.'/lib/dates.ts');
    $patterns = [
        'Intl.DateTimeFormat' => '/\bIntl\.DateTimeFormat\b/',
        'toLocaleString()' => '/\.toLocale(Date|Time)?String\(/',
        'dateStyle / timeStyle' => '/\b(dateStyle|timeStyle)\s*:/',
    ];

    $offenders = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

    foreach ($files as $file) {
        if (! preg_match('/\.(tsx?|jsx?)$/', $file->getFilename()) || $file->getRealPath() === $allowed) {
            continue;
        }

        $source = (string) file_get_contents($file->getPathname());

        foreach ($patterns as $name => $pattern) {
            if (preg_match($pattern, $source) === 1) {
                $offenders[] = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root) + 1)).": {$name}";
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('spells the month out, in day-month-year order', function () {
    $source = (string) file_get_contents(dirname(__DIR__, 2).'/resources/js/lib/dates.ts');

    expect($source)->toContain("month: 'short'")
        ->toContain("day: 'numeric'")
        ->toContain("year: 'numeric'")
        ->toContain('`${locale}-IN`')
        ->not->toContain("month: '2-digit'")
        ->not->toContain("month: 'numeric'");
});
