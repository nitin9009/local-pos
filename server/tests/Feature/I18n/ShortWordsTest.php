<?php

declare(strict_types=1);

use App\Support\Locales;
use Tests\Support\TranslationKeys;

/*
 * The English text is the translation key (ADR 0019), so a short word used
 * in two meanings shares one Hindi: "From" on a date filter once read
 * "कीमत का आधार" because the price details used "From" for a price's source.
 * A test can't read meaning, so tests/Fixtures/i18n/short-words.json lists
 * the words to watch and, for each one in use, what it means, its Hindi and
 * every file that uses it. A new file using a watched word, or a changed
 * Hindi, fails here until someone checks it.
 */

const SHORT_WORDS = 'tests/Fixtures/i18n/short-words.json';

/** @return array{watch: list<string>, keys: array<string, array{means: string, hi: string, files: list<string>}>} */
function shortWords(): array
{
    /** @var array{watch: list<string>, keys: array<string, array{means: string, hi: string, files: list<string>}>} $fixture */
    $fixture = json_decode((string) file_get_contents(base_path(SHORT_WORDS)), true, 16, JSON_THROW_ON_ERROR);

    return $fixture;
}

it('lists every file that uses a watched word, so a new use is checked before it ships', function () {
    $fixture = shortWords();
    $usages = TranslationKeys::usages();

    $used = [];
    foreach ($fixture['watch'] as $word) {
        if (isset($usages[$word])) {
            $used[$word] = $usages[$word];
        }
    }

    $listed = array_map(fn (array $entry): array => $entry['files'], $fixture['keys']);
    ksort($used);
    ksort($listed);

    foreach ($used as $word => $files) {
        expect($listed)->toHaveKey($word);
        expect($files)->toBe($listed[$word], "\"{$word}\" is used in files the short words list doesn't name: check its Hindi fits each meaning, then list them, or give the new meaning its own key (".SHORT_WORDS.')');
    }

    expect(array_keys($listed))->toBe(array_keys($used), 'A listed word is no longer used, or isn\'t watched: remove it from "keys"');
});

it('pins each watched word\'s Hindi, so changing it means checking every meaning', function () {
    $hindi = Locales::translations('hi');

    foreach (shortWords()['keys'] as $word => $entry) {
        expect($entry['means'])->not->toBe('')
            ->and($hindi[$word] ?? null)->toBe($entry['hi'], "The Hindi for \"{$word}\" changed: check it fits every file listed in ".SHORT_WORDS.', then update "hi"');
    }
});

it('watches each word once', function () {
    $watch = shortWords()['watch'];

    expect($watch)->toBe(array_values(array_unique($watch)));
});
