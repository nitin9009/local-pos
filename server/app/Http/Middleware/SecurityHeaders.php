<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Security headers on every response (ADR 0017, ASVS V14.4).
 *
 * - Scripts run only from this origin, or inline with this response's nonce:
 *   Vite adds the nonce to its tags, and inline scripts in Blade use
 *   Vite::cspNonce().
 * - Styles also allow 'unsafe-inline', because a UI library (sonner) injects
 *   a <style> element at runtime without a nonce. Style injection is far less
 *   dangerous than script injection; scripts stay strict.
 * - While the Vite dev server runs (local development only), its origin is
 *   allowed too.
 */
final class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $nonce = Vite::useCspNonce();

        $response = $next($request);

        $header = config()->boolean('security.csp_report_only')
            ? 'Content-Security-Policy-Report-Only'
            : 'Content-Security-Policy';

        $response->headers->set($header, $this->policy($nonce, $request));
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Cross-Origin-Opener-Policy', 'same-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=(), serial=(), bluetooth=()');

        if ($request->isSecure()) {
            $response->headers->set(
                'Strict-Transport-Security',
                'max-age='.config()->integer('security.hsts_max_age').'; includeSubDomains',
            );
        }

        return $response;
    }

    private function policy(string $nonce, Request $request): string
    {
        $dev = $this->viteDevServer();

        $script = ["'self'", "'nonce-{$nonce}'", ...$dev];
        $style = ["'self'", "'unsafe-inline'", ...$dev];
        $connect = ["'self'", ...$dev, ...array_map(fn (string $origin): string => preg_replace('/^http/', 'ws', $origin) ?? $origin, $dev)];

        $directives = [
            "default-src 'self'",
            'script-src '.implode(' ', $script),
            'style-src '.implode(' ', $style),
            "img-src 'self' data:",
            // Fonts are self-hosted and bundled by Vite; none is inlined (ADR 0019 amendment).
            'font-src '.implode(' ', ["'self'", ...$dev]),
            'connect-src '.implode(' ', array_unique($connect)),
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'none'",
        ];

        if ($request->isSecure()) {
            $directives[] = 'upgrade-insecure-requests';
        }

        return implode('; ', $directives);
    }

    /**
     * The Vite dev server's origin while it runs, from public/hot.
     *
     * @return list<string>
     */
    private function viteDevServer(): array
    {
        if (app()->isProduction() || ! Vite::isRunningHot()) {
            return [];
        }

        $url = trim((string) file_get_contents(Vite::hotFile()));
        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return [];
        }

        $origin = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');

        return [$origin];
    }
}
