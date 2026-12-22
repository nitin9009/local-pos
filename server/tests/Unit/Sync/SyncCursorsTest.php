<?php

declare(strict_types=1);

use App\Sync\SyncCursors;
use App\Sync\SyncPosition;
use App\Sync\SyncTables;
use Illuminate\Config\Repository;
use Illuminate\Encryption\Encrypter;

/*
 * Sync cursors (ADR 0038 §5): sealed under a key derived from APP_KEY for
 * this one purpose, URL-safe, and opened only when intact and well formed.
 */

function cursors(string $key): SyncCursors
{
    return new SyncCursors(new Repository(['app' => ['key' => $key]]));
}

function appKey(): string
{
    return 'base64:'.base64_encode(str_repeat('k', 32));
}

function samplePosition(): SyncPosition
{
    return (new SyncPosition('0190a1b2-0000-7000-8000-000000000001', '0190a1b2-0000-7000-8000-000000000002', 'epoch-1', 41, '100:105:101,103'))
        ->begin('104:110:107')
        ->at(3, 77, 90);
}

it('opens what it sealed, URL-safe', function () {
    $sealed = cursors(appKey())->seal(samplePosition());
    $opened = cursors(appKey())->open($sealed);

    expect($sealed)->toMatch('/^[A-Za-z0-9_-]+$/')
        ->and($opened)->toEqual(samplePosition())
        ->and($opened?->isFull())->toBeFalse()
        ->and($opened?->isBetweenPulls())->toBeFalse();
});

it('opens nothing tampered with, sealed under another key, or sealed with the app key itself', function () {
    $sealed = cursors(appKey())->seal(samplePosition());
    $flipped = $sealed;
    $flipped[20] = $flipped[20] === 'A' ? 'B' : 'A';
    $plain = rtrim(strtr((new Encrypter(str_repeat('k', 32), 'aes-256-cbc'))->encryptString(json_encode(samplePosition()->toArray(), JSON_THROW_ON_ERROR)), '+/', '-_'), '=');

    expect(cursors(appKey())->open($flipped))->toBeNull()
        ->and(cursors('base64:'.base64_encode(str_repeat('o', 32)))->open($sealed))->toBeNull()
        ->and(cursors(appKey())->open($plain))->toBeNull()
        ->and(cursors(appKey())->open('not a cursor'))->toBeNull()
        ->and(cursors(appKey())->open(''))->toBeNull();
});

it('refuses a position with a field missing, of the wrong kind, or another version', function () {
    $good = samplePosition()->toArray();

    expect(SyncPosition::fromArray($good))->toEqual(samplePosition());

    foreach ([
        ['v' => 2],
        ['d' => null],
        ['bs' => -1],
        ['bs' => null],
        ['bx' => '1:2:x'],
        ['px' => '1:2:3;DROP'],
        ['i' => count(SyncTables::PAYLOAD) + 1],
        ['a' => '5'],
    ] as $change) {
        expect(SyncPosition::fromArray([...$good, ...$change]))->toBeNull(json_encode($change, JSON_THROW_ON_ERROR));
    }

    unset($good['m']);
    expect(SyncPosition::fromArray($good))->toBeNull();
});

it('finishes a pull at the highest row it sent and the snapshot it began with', function () {
    $finished = samplePosition()->finish();

    expect($finished->baseSeq)->toBe(90)
        ->and($finished->baseSnapshot)->toBe('104:110:107')
        ->and($finished->isBetweenPulls())->toBeTrue()
        ->and(SyncPosition::xmin('104:110:107'))->toBe(104)
        // A full pull that sent nothing keeps its place at zero.
        ->and(SyncPosition::start('d', 't', '')->begin('5:5:')->finish()->baseSeq)->toBe(0);
});
