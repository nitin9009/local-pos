<?php

declare(strict_types=1);

/*
 * Every Inertia page the server renders has its file under
 * resources/js/pages, named as rendered. A name with no file is a blank
 * page or a 500 in production. Page names are always literal strings, so
 * this check can find them all (CI's manifest check then makes sure each
 * page is built).
 */

/**
 * The page names rendered in the PHP files under $dirs, and any render
 * call whose name isn't a literal string.
 *
 * @param  list<string>  $dirs
 * @return array{pages: array<string, list<string>>, unnamed: list<string>}
 */
function inertiaPagesRendered(array $dirs): array
{
    $pages = [];
    $unnamed = [];

    foreach ($dirs as $dir) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }

            $source = (string) file_get_contents($file->getPathname());
            $where = str_replace('\\', '/', substr($file->getPathname(), strlen(dirname(__DIR__, 2)) + 1));

            preg_match_all("/Inertia::render\(\s*'([^']+)'/", $source, $rendered);
            preg_match_all("/Route::inertia\(\s*'[^']*',\s*'([^']+)'/", $source, $routed);

            foreach ([...$rendered[1], ...$routed[1]] as $name) {
                $pages[$name][] = $where;
            }

            $calls = preg_match_all('/Inertia::render\(|Route::inertia\(/', $source);

            if ($calls !== count($rendered[1]) + count($routed[1])) {
                $unnamed[] = $where;
            }
        }
    }

    return ['pages' => $pages, 'unnamed' => $unnamed];
}

it('has a file under resources/js/pages for every page the server renders', function () {
    ['pages' => $pages, 'unnamed' => $unnamed] = inertiaPagesRendered([dirname(__DIR__, 2).'/app', dirname(__DIR__, 2).'/routes']);

    $missing = array_keys(array_filter(
        $pages,
        fn (array $where, string $name): bool => ! is_file(dirname(__DIR__, 2)."/resources/js/pages/{$name}.tsx"),
        ARRAY_FILTER_USE_BOTH,
    ));

    expect(count($pages))->toBeGreaterThan(40)
        ->and($missing)->toBe([])
        ->and($unnamed)->toBe([]);
});

it('keeps tests out of resources/js/pages, where every file is built as a page', function () {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/resources/js/pages', FilesystemIterator::SKIP_DOTS));
    $tests = [];

    foreach ($files as $file) {
        if ($file instanceof SplFileInfo && preg_match('/\.(test|spec)\.[cm]?[jt]sx?$/', $file->getFilename()) === 1) {
            $tests[] = $file->getFilename();
        }
    }

    expect($tests)->toBe([]);
});
