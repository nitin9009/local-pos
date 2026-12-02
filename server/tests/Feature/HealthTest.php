<?php

declare(strict_types=1);

it('reports the served release and a healthy database', function () {
    $response = $this->get('/up');

    $response->assertOk()->assertExactJson([
        'status' => 'ok',
        'release' => 'dev',
        'database' => 'ok',
        'pins' => 'ok',
    ]);

    expect((string) $response->headers->get('Cache-Control'))->toContain('no-store');
});

it('does not start a session', function () {
    $this->get('/up')->assertCookieMissing(config()->string('session.cookie'));
});

it('fails while the current PIN pepper is missing or too short, so the deploy rolls back (ADR 0023)', function (?string $pepper) {
    config(['pins.peppers' => $pepper === null ? [] : [1 => $pepper], 'pins.pepper_version' => 1]);

    $this->get('/up')
        ->assertStatus(503)
        ->assertJsonPath('status', 'fail')
        ->assertJsonPath('pins', 'fail');
})->with([
    'missing' => [null],
    'too short' => [base64_encode(str_repeat('x', 16))],
    'not base64' => ['!!not base64!!'],
]);
