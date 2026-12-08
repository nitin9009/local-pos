<?php

declare(strict_types=1);

/*
 * Security headers (ADR 0017, ASVS V14.4).
 */

it('sends the security headers on every response', function (string $uri) {
    $response = $this->get($uri);

    expect($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('X-Frame-Options'))->toBe('DENY')
        ->and($response->headers->get('Referrer-Policy'))->toBe('strict-origin-when-cross-origin')
        ->and($response->headers->get('Cross-Origin-Opener-Policy'))->toBe('same-origin')
        ->and((string) $response->headers->get('Permissions-Policy'))->toContain('camera=()')->toContain('geolocation=()')
        ->and((string) $response->headers->get('Content-Security-Policy'))
        ->toContain("default-src 'self'")
        ->toContain("object-src 'none'")
        ->toContain("frame-ancestors 'none'")
        ->toContain("base-uri 'self'")
        ->toContain("form-action 'self'");
})->with([
    'health check' => '/up',
    'login page' => '/login',
    'not found' => '/no-such-page',
]);

it('allows scripts only from this origin or with this response\'s nonce', function () {
    $response = $this->get('/login');

    preg_match("/script-src 'self' 'nonce-([A-Za-z0-9]+)'/", (string) $response->headers->get('Content-Security-Policy'), $match);

    expect($match)->toHaveKey(1);
    expect((string) $response->getContent())->toContain('nonce="'.$match[1].'"');
    expect((string) $response->headers->get('Content-Security-Policy'))->not->toContain("script-src 'self' 'unsafe-inline'");
});

it('loads fonts only from this origin', function () {
    $policy = (string) $this->get('/login')->headers->get('Content-Security-Policy');

    preg_match('/font-src ([^;]+)/', $policy, $match);

    expect(trim($match[1] ?? ''))->toBe("'self'");
});

it('uses a new nonce for every response', function () {
    $first = (string) $this->get('/login')->headers->get('Content-Security-Policy');
    $second = (string) $this->get('/login')->headers->get('Content-Security-Policy');

    expect($first)->not->toBe($second);
});

it('sends HSTS over HTTPS only', function () {
    expect($this->get('http://localhost/up')->headers->has('Strict-Transport-Security'))->toBeFalse();

    $secure = $this->get('https://localhost/up');
    expect($secure->headers->get('Strict-Transport-Security'))->toBe('max-age=31536000; includeSubDomains')
        ->and((string) $secure->headers->get('Content-Security-Policy'))->toContain('upgrade-insecure-requests');
});

it('can switch the policy to report-only in an emergency', function () {
    config(['security.csp_report_only' => true]);

    $response = $this->get('/up');

    expect($response->headers->has('Content-Security-Policy'))->toBeFalse()
        ->and($response->headers->has('Content-Security-Policy-Report-Only'))->toBeTrue();
});
