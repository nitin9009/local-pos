<?php

declare(strict_types=1);

use App\Pins\PinPeppers;
use Illuminate\Support\Facades\DB;

/*
 * pins:pepper-check, run by every deploy before activation, and
 * pins:pepper-status (ADR 0023 §2).
 */

it('records each pepper version the first time, then checks it', function () {
    $this->artisan('pins:pepper-check')->expectsOutputToContain('Recorded PIN pepper version 1.')->assertSuccessful();
    $this->artisan('pins:pepper-check')->expectsOutputToContain('PIN peppers match. Current version: 1.')->assertSuccessful();

    $recorded = DB::table('pin_peppers')->where('version', 1)->sole();
    expect($recorded->check_hash)->toBe(PinPeppers::checkValue((string) app(PinPeppers::class)->pepper(1)))
        ->and(DB::table('platform_audit_log')->where('action', 'pins.pepper_recorded')->count())->toBe(1);
});

it('fails when a recorded pepper was retyped or regenerated', function () {
    $this->artisan('pins:pepper-check')->assertSuccessful();

    config(['pins.peppers.1' => base64_encode(random_bytes(32))]);

    $this->artisan('pins:pepper-check')
        ->expectsOutputToContain("PIN_PEPPER_V1 doesn't match the pepper first recorded")
        ->assertFailed();
});

it('fails without a valid current pepper', function (?string $pepper) {
    config(['pins.peppers' => $pepper === null ? [] : [1 => $pepper]]);

    $this->artisan('pins:pepper-check')->expectsOutputToContain('PIN_PEPPER_V1 is missing or shorter than 32 bytes')->assertFailed();
})->with([
    'missing' => [null],
    'too short' => [base64_encode(str_repeat('x', 16))],
]);

it('warns, without failing, about a retired version no longer in .env', function () {
    config(['pins.peppers.2' => base64_encode(random_bytes(32))]);
    $this->artisan('pins:pepper-check')->assertSuccessful();

    config(['pins.peppers' => [1 => config('pins.peppers.1')]]);

    $this->artisan('pins:pepper-check')
        ->expectsOutputToContain('PIN pepper version 2 is recorded but no longer in .env')
        ->assertSuccessful();
});

it('counts PINs per pepper version across businesses', function () {
    $this->artisan('pins:pepper-status')->assertSuccessful();
});
