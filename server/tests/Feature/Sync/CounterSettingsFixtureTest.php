<?php

declare(strict_types=1);

use App\Settings\SettingsCatalogue;

/*
 * The counter app reads its settings by type, with the catalogue's
 * defaults until a pull brings them (counter/src-tauri/src/store/settings.rs).
 * Its tests read tests/Fixtures/counter-settings.json; this keeps that file
 * equal to the settings marked for counters, so a counter setting added or
 * changed here fails until the file, and the counter, follow it.
 */

it('lists every setting a counter pulls, with its type, default and options', function () {
    $expected = [];

    foreach (app(SettingsCatalogue::class)->all() as $key => $definition) {
        if (! ($definition['counter'] ?? false) || ($definition['retired'] ?? false)) {
            continue;
        }

        $entry = ['type' => $definition['type'], 'default' => $definition['default']];

        if (isset($definition['options'])) {
            $entry['options'] = array_map('strval', array_keys($definition['options']));
        }

        $expected[$key] = $entry;
    }

    /** @var array{settings: array<string, mixed>} $fixture */
    $fixture = json_decode((string) file_get_contents(base_path('tests/Fixtures/counter-settings.json')), true, 16, JSON_THROW_ON_ERROR);

    expect($fixture['settings'])->toBe($expected);
});
