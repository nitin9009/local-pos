<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Devices\DeviceAbility;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The guard of POST /api/v1/sync/push (ADR 0039), as `device.push`.
 *
 * A request with a bearer token goes through the device guard with the
 * sync ability, like any device route. One without is a revoked device's
 * last bills: it has no token, and SyncPush::viaSignature() accepts it
 * only with a batch signature from a once-approved device's registered
 * key, revoked within 90 days. Either way the body is capped first.
 */
final class AuthenticatePush
{
    public const VIA = 'sync_push_via';

    public function __construct(private readonly AuthenticateDevice $devices) {}

    public function handle(Request $request, Closure $next): Response
    {
        $max = (int) config('sync.push_max_bytes', 1048576);

        if ((int) $request->header('Content-Length', '0') > $max || strlen($request->getContent()) > $max) {
            abort(413, __('The batch is too large. Send fewer entries at a time.'));
        }

        if ($request->bearerToken() !== null) {
            $request->attributes->set(self::VIA, 'token');

            return $this->devices->handle($request, $next, DeviceAbility::SYNC);
        }

        $request->attributes->set(self::VIA, 'signature');

        return $next($request);
    }
}
