<?php

declare(strict_types=1);

/*
 * An arrow function (`fn`) captures variables by value. A closure inside
 * one that takes `use (&$count)` therefore changes the arrow function's
 * copy, never the caller's variable: books:check counted nothing and
 * reported no problems that way, whatever it found (CHANGELOG, Dec 2026).
 * Return the values instead. This names any file that does it.
 */

/** The arrow functions in $source whose body passes a variable by reference to a closure. */
function arrowFunctionsPassingReferences(string $source): int
{
    $tokens = PhpToken::tokenize($source);
    $count = count($tokens);
    $found = 0;

    for ($i = 0; $i < $count; $i++) {
        if (! $tokens[$i]->is(T_FN)) {
            continue;
        }

        // The arrow function ends at a ; or , at its own depth, or at the
        // bracket that closes around it.
        $depth = 0;
        for ($j = $i + 1; $j < $count; $j++) {
            $text = $tokens[$j]->text;

            if (in_array($text, ['(', '[', '{'], true)) {
                $depth++;
            } elseif (in_array($text, [')', ']', '}'], true)) {
                if ($depth === 0) {
                    break;
                }
                $depth--;
            } elseif (($text === ';' || $text === ',') && $depth === 0) {
                break;
            }

            if ($tokens[$j]->is(T_USE)) {
                for ($k = $j + 1; $k < $count && $tokens[$k]->text !== ')'; $k++) {
                    if ($tokens[$k]->text === '&') {
                        $found++;

                        continue 3;
                    }
                }
            }
        }
    }

    return $found;
}

it('finds a closure taking a reference inside an arrow function', function () {
    $bad = '<?php DB::transaction(fn () => $tenants->run($tenant, function () use ($tenant, &$checked): void { $checked++; }));';
    $multiLine = "<?php\n\$x = fn (): array => \$run(\n    function () use (\n        &\$count,\n    ) { \$count++; },\n);";
    $fine = '<?php $a = fn (): int => $run(fn (): int => 1); $b = function () use (&$c) { $c = fn () => 1; }; $d = array_map(fn ($x) => $x, $y); $e = function () use (&$f) {};';

    expect(arrowFunctionsPassingReferences($bad))->toBe(1)
        ->and(arrowFunctionsPassingReferences($multiLine))->toBe(1)
        ->and(arrowFunctionsPassingReferences($fine))->toBe(0);
});

it('never passes a reference through an arrow function', function () {
    $root = dirname(__DIR__, 2);
    $offenders = [];

    foreach (['app', 'routes', 'database'] as $dir) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$dir, FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            if (arrowFunctionsPassingReferences((string) file_get_contents($file->getPathname())) > 0) {
                $offenders[] = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root) + 1));
            }
        }
    }

    expect($offenders)->toBe([]);
});
