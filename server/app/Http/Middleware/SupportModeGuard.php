<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\SupportSession;
use App\Models\User;
use App\SupportAccess\SupportAccess;
use App\SupportAccess\SupportContext;
use Closure;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every request of a Super Admin in support mode (ADR 0024 §3, §5):
 *
 *  1. recorded in the business's audit chain, before it is handled;
 *  2. without a current write elevation, run with the database session
 *     READ ONLY, and READ WRITE again in `finally`, before the session is
 *     saved. The Gate is the boundary; this is the backstop.
 *  3. with one, the first write request marks the elevation used;
 *  4. if refused (403), recorded again as support.denied with its route,
 *     method and the first permission the Gate refused, never its body.
 *     Written after READ WRITE is restored.
 *
 * Exempt: platform pages, including the support controls (SupportAccess
 * audits those), and the Super Admin's own account pages, which write only
 * to their account.
 */
final class SupportModeGuard
{
    public const READ_ONLY = 'SET SESSION CHARACTERISTICS AS TRANSACTION READ ONLY';

    public const READ_WRITE = 'SET SESSION CHARACTERISTICS AS TRANSACTION READ WRITE';

    /** Route names this guard leaves alone, besides every platform.* route. */
    public const EXEMPT = [
        'logout',
        'locale.update',
        'tenant.select',
        'tenant.switch',
        'profile.edit',
        'profile.update',
        'user-password.update',
        'appearance.edit',
        'security.edit',
        'two-factor-prompt.dismiss',
        'password.confirm',
        'password.confirm.store',
        'password.confirmation',
    ];

    public function __construct(
        private readonly SupportContext $context,
        private readonly SupportAccess $support,
        private readonly DatabaseManager $db,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $session = $this->context->session();

        $route = (string) $request->route()?->getName();

        $user = $request->user();

        if ($session === null || ! $user instanceof User || ! $this->context->isFor($user) || str_starts_with($route, 'platform.') || in_array($route, self::EXEMPT, true)) {
            return $next($request);
        }

        $this->support->recordAccess($session, $request);

        if (! $this->context->isReadOnly()) {
            if (! in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
                $this->support->markFirstUse($session, $this->context->elevations());
            }

            return $this->recordIfDenied($session, $request, $next($request));
        }

        $connection = $this->db->connection();
        $connection->statement(self::READ_ONLY);

        try {
            $response = $next($request);
        } finally {
            // Before StartSession saves the session, and before the next
            // request on this connection (persistent connections, Octane).
            $connection->statement(self::READ_WRITE);
        }

        return $this->recordIfDenied($session, $request, $response);
    }

    private function recordIfDenied(SupportSession $session, Request $request, Response $response): Response
    {
        if ($response->getStatusCode() === Response::HTTP_FORBIDDEN) {
            $this->support->recordDenied($session, $request, $this->context->refused()[0] ?? null);
        }

        return $response;
    }
}
