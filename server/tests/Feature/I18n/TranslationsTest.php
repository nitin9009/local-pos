<?php

declare(strict_types=1);

use App\Support\Locales;
use Illuminate\Support\Arr;
use Tests\Support\TranslationKeys;

/*
 * Every piece of interface text has its Hindi (ADR 0019). Keys come from
 * t()/tk() in the front end, __() on the server, the permission catalogue
 * and the navigation (Tests\Support\TranslationKeys). A new string without
 * a lang/hi.json entry fails here, by name.
 */

/** @return array<string, string> */
function hindi(): array
{
    return Locales::translations('hi');
}

/** @return list<string> */
function placeholders(string $text): array
{
    preg_match_all('/:([a-z_]+)/i', $text, $matches);
    $names = $matches[1];
    sort($names);

    return $names;
}

it('has Hindi for every key the application uses', function () {
    $missing = array_values(array_diff(TranslationKeys::all(), array_keys(hindi())));

    expect($missing)->toBe([]);
});

it('translates labels and screen-reader text too', function () {
    // aria-label, title, placeholder, alt, sr-only text, dialog titles:
    // a screen reader reads them, so they need t() like visible text.
    expect(TranslationKeys::literalLabels())->toBe([]);
});

it('has no Hindi left over for text that is gone', function () {
    $unused = array_values(array_diff(array_keys(hindi()), TranslationKeys::all()));

    expect($unused)->toBe([]);
});

it('keeps every placeholder, and never leaves a value empty', function () {
    $problems = [];
    foreach (hindi() as $key => $value) {
        if (trim($value) === '') {
            $problems[] = "empty: {$key}";
        } elseif (placeholders($key) !== placeholders($value)) {
            $problems[] = "placeholders differ: {$key}";
        }
    }

    expect($problems)->toBe([]);
});

it('keeps the placeholders of the framework messages it translates', function () {
    $problems = [];

    foreach (['auth', 'passwords', 'validation', 'pagination'] as $file) {
        /** @var array<string, mixed> $messages */
        $messages = require lang_path("hi/{$file}.php");

        foreach (Arr::dot($messages) as $key => $value) {
            if (str_starts_with((string) $key, 'attributes.')) {
                continue;
            }

            $english = trans("{$file}.{$key}", [], 'en');
            if (! is_string($value) || ! is_string($english) || $english === "{$file}.{$key}") {
                $problems[] = "{$file}.{$key} has no English original";
            } elseif (placeholders($english) !== placeholders($value)) {
                $problems[] = "{$file}.{$key}: placeholders differ";
            }
        }
    }

    expect($problems)->toBe([]);
});
