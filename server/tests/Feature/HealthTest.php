<?php

declare(strict_types=1);

it('reports the served release and a healthy database', function () {
    $response = $this->get('/up');

    $response->assertOk()->assertExactJson([
        'status' => 'ok',
        'release' => 'dev',
        'database' => 'ok',
    ]);

    expect((string) $response->headers->get('Cache-Control'))->toContain('no-store');
});

it('does not start a session', function () {
    $this->get('/up')->assertCookieMissing(config()->string('session.cookie'));
});
