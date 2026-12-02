<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Counter\CounterRefused;
use App\Counter\CounterSessions;
use App\Models\CounterSession;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The cashier's counter session (ADR 0023 §3), after `device:`:
 * `counter.session` on routes that act for the cashier, such as selling;
 * `counter.session:any` on the few a temporary PIN may still use (the
 * session itself, changing the PIN, signing out).
 *
 * The session comes from the X-Counter-Session header, must belong to the
 * authenticated device, and is checked for idle time, its 12-hour limit
 * and the cashier's access at this counter on every request.
 */
final class AuthenticateCounterSession
{
    public const HEADER = 'X-Counter-Session';

    public const ATTRIBUTE = 'counter_session';

    public function __construct(private readonly CounterSessions $sessions) {}

    public function handle(Request $request, Closure $next, string $mode = 'strict'): Response
    {
        $device = AuthenticateDevice::device($request);

        try {
            $session = $this->sessions->authenticate($device, (string) $request->header(self::HEADER, ''));

            if ($mode !== 'any' && $session->must_change) {
                throw CounterRefused::pinChangeRequired();
            }
        } catch (CounterRefused $refused) {
            return self::refusal($refused);
        }

        $request->attributes->set(self::ATTRIBUTE, $session);

        return $next($request);
    }

    public static function session(Request $request): CounterSession
    {
        $session = $request->attributes->get(self::ATTRIBUTE);

        return $session instanceof CounterSession ? $session : throw new LogicException('No counter session on this request: is the route behind `counter.session`?');
    }

    public static function refusal(CounterRefused $refused): JsonResponse
    {
        return response()->json(
            ['message' => $refused->getMessage(), 'status' => $refused->reason],
            $refused->httpStatus,
            $refused->retryAfter === null ? [] : ['Retry-After' => (string) $refused->retryAfter],
        );
    }
}
