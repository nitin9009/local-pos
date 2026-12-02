<?php

declare(strict_types=1);

use App\Pins\PinPolicy;

/*
 * What a cashier PIN may be (ADR 0023 §2).
 */

it('refuses PINs that are easy to guess', function (string $pin, string $reason) {
    expect(PinPolicy::refusal($pin, ['482913']))->toBe($reason);
})->with([
    'too short' => ['12345', 'A PIN is 6 to 8 digits.'],
    'too long' => ['123456789', 'A PIN is 6 to 8 digits.'],
    'not digits' => ['12a456', 'A PIN is 6 to 8 digits.'],
    'one digit repeated' => ['777777', 'A PIN can’t be one digit repeated.'],
    'all zeros' => ['000000', 'A PIN can’t be one digit repeated.'],
    'run up' => ['123456', 'A PIN can’t be a run of digits, like 123456 or 987654.'],
    'run down' => ['987654', 'A PIN can’t be a run of digits, like 123456 or 987654.'],
    'eight-digit run' => ['01234567', 'A PIN can’t be a run of digits, like 123456 or 987654.'],
    'repeated pair' => ['121212', 'A PIN can’t repeat a short pattern, like 121212 or 123123.'],
    'repeated triple' => ['123123', 'A PIN can’t repeat a short pattern, like 121212 or 123123.'],
    'repeated four' => ['48264826', 'A PIN can’t repeat a short pattern, like 121212 or 123123.'],
    'common' => ['112233', 'This PIN is too common. Choose another.'],
    'DDMMYY' => ['150885', 'A PIN can’t be a date, such as a birthday.'],
    'MMDDYY' => ['081585', 'A PIN can’t be a date, such as a birthday.'],
    '29 February' => ['290296', 'A PIN can’t be a date, such as a birthday.'],
    'DDMMYYYY' => ['15081985', 'A PIN can’t be a date, such as a birthday.'],
    'MMDDYYYY' => ['08151985', 'A PIN can’t be a date, such as a birthday.'],
    'YYYYMMDD' => ['19850815', 'A PIN can’t be a date, such as a birthday.'],
    'branch code' => ['482913', 'A PIN can’t be the code of your branch or counter.'],
]);

it('accepts PINs that pass every rule', function (string $pin) {
    expect(PinPolicy::refusal($pin, ['482913']))->toBeNull();
})->with(['284917', '739204', '5820147', '90817263', '993406']);

it('makes temporary PINs that pass every rule', function () {
    foreach (range(1, 300) as $i) {
        $pin = PinPolicy::generate(['482913']);

        expect($pin)->toMatch('/^\d{6}$/')
            ->and(PinPolicy::refusal($pin, ['482913']))->toBeNull();
    }
});

it('gives the refusal in Hindi', function () {
    app()->setLocale('hi');

    expect(PinPolicy::refusal('123456'))->toMatch('/\p{Devanagari}/u');
});
