<?php

declare(strict_types=1);

/*
 * A role limit at its catalogue maximum means no limit (W2b-2): the roles
 * pages and the counter show "No limit" for it, from NO_LIMIT in
 * packages/ui/src/limits.ts. Those values must be the catalogue's maxima,
 * or a role without a limit would show a figure again.
 */

it('keeps the screens’ "No limit" values equal to the catalogue’s maxima', function (): void {
    /** @var array{limits: array<string, array{type: string, max?: int}>} $catalogue */
    $catalogue = require dirname(__DIR__, 2).'/config/permissions.php';
    $source = (string) file_get_contents(dirname(__DIR__, 3).'/packages/ui/src/limits.ts');

    preg_match('/export const NO_LIMIT = \{([^}]*)\}/', $source, $block);
    preg_match_all('/(\w+):\s*([\d_]+),/', $block[1] ?? '', $matches, PREG_SET_ORDER);
    $shown = [];

    foreach ($matches as $match) {
        $shown[$match[1]] = (int) str_replace('_', '', $match[2]);
    }

    $maxima = array_map(
        fn (array $limit): int => (int) ($limit['max'] ?? 0),
        array_filter($catalogue['limits'], fn (array $limit): bool => $limit['type'] === 'integer'),
    );

    ksort($shown);
    ksort($maxima);
    expect($shown)->toBe($maxima)->not->toBeEmpty();
});
