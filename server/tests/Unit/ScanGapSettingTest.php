<?php

declare(strict_types=1);

/*
 * The scan gap (ADR 0046 §10, ADR 0047): the counter setting's default and
 * bounds in config/settings.php must equal SCAN_GAP_MS in packages/ui, which
 * the counter's ScanDetector uses to keep a stored value within them.
 */

it('keeps the scan gap setting and packages/ui’s SCAN_GAP_MS equal', function (): void {
    /** @var array{definitions: array<string, array{default: mixed, rules: list<string>, type: string, counter?: bool, scopes: list<string>}>} $catalogue */
    $catalogue = require dirname(__DIR__, 2).'/config/settings.php';
    $setting = $catalogue['definitions']['counter.scan_max_gap_ms'];
    $source = (string) file_get_contents(dirname(__DIR__, 3).'/packages/ui/src/counter/scan-detector.ts');

    preg_match('/export const SCAN_GAP_MS = \{ default: (\d+), min: (\d+), max: (\d+) \}/', $source, $shared);

    expect($shared)->toHaveCount(4)
        ->and($setting['type'])->toBe('int')
        ->and($setting['default'])->toBe((int) $shared[1])
        ->and($setting['rules'])->toBe(['min:'.$shared[2], 'max:'.$shared[3]])
        ->and($setting['counter'] ?? false)->toBeTrue()
        ->and($setting['scopes'])->toContain('counter');
});
