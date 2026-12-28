<?php

declare(strict_types=1);

use App\Models\GstState;

/*
 * The counter app has no copy of gst_states: it reads the state codes from
 * tests/Fixtures/gst-states.json, bundled with it, as the bill builder's
 * cases do. This holds the file to the table, which only a migration
 * changes, so a new or renamed state fails here until the file follows.
 */

it('holds gst-states.json to the gst_states table, row for row', function () {
    /** @var array{states: list<array<string, mixed>>} $fixture */
    $fixture = json_decode((string) file_get_contents(base_path('tests/Fixtures/gst-states.json')), true, 8, JSON_THROW_ON_ERROR);

    $table = GstState::query()->orderBy('code')->get()->map(fn (GstState $state): array => [
        'code' => $state->code,
        'name' => $state->name,
        'intra_state_levy' => $state->intra_state_levy,
        'legacy' => (bool) $state->legacy,
        'place_of_supply_only' => (bool) $state->place_of_supply_only,
    ])->all();

    expect($fixture['states'])->toBe($table);
});
