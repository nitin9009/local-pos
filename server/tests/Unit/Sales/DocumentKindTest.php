<?php

declare(strict_types=1);

use App\Sales\DocumentKind;

/*
 * Tax invoice, bill of supply, or invoice-cum-bill of supply (CGST Rules 46,
 * 46A and 49), from the shared fixture the counter app reads too.
 */

dataset('document kinds', function (): array {
    $file = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/document-kind.json'), true, flags: JSON_THROW_ON_ERROR);
    $cases = [];

    foreach ($file['cases'] as $case) {
        $cases[$case['name']] = [$case['kinds'], $case['kind']];
    }

    return $cases;
});

it('names the document by its lines\' tax kinds', function (array $kinds, string $expected) {
    expect(DocumentKind::of($kinds))->toBe($expected);
})->with('document kinds');

it('refuses an empty bill and an unknown kind', function () {
    expect(fn () => DocumentKind::of([]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => DocumentKind::of(['zero_rated']))->toThrow(InvalidArgumentException::class);
});
