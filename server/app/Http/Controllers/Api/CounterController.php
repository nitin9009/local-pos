<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Counter\CounterAccess;
use App\Counter\CounterRefused;
use App\Counter\CounterSessions;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateCounterSession;
use App\Http\Middleware\AuthenticateDevice;
use App\Models\Branch;
use App\Models\CounterSession;
use App\Pins\CashierPins;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * The counter API, version 1 (ADR 0023 §7): who may sign in here, PIN
 * sign-in, the session, changing the PIN and signing out. PINs are never
 * logged or echoed.
 */
final class CounterController extends Controller
{
    public function __construct(
        private readonly CounterSessions $sessions,
        private readonly CashierPins $pins,
        private readonly CounterAccess $counterAccess,
    ) {}

    public function cashiers(Request $request): JsonResponse
    {
        return response()->json(['cashiers' => $this->sessions->cashiersFor(AuthenticateDevice::device($request))]);
    }

    public function signIn(Request $request): JsonResponse
    {
        $input = $request->validate([
            'membership_id' => ['required', 'string', 'max:64'],
            'pin' => ['required', 'string', 'max:16'],
        ]);
        $device = AuthenticateDevice::device($request);

        try {
            $opened = $this->sessions->signIn($device, (string) $input['membership_id'], (string) $input['pin'], $request->ip());
        } catch (CounterRefused $refused) {
            return AuthenticateCounterSession::refusal($refused);
        }

        return response()->json([
            'token' => $opened['token'],
            ...$this->describe($opened['session'], $opened['permissions'], $opened['limits']),
        ], 201);
    }

    public function show(Request $request): JsonResponse
    {
        $session = AuthenticateCounterSession::session($request);
        $device = AuthenticateDevice::device($request);

        return response()->json($this->describe($session, $this->sessions->permissions($session, $device), $this->sessions->limits($session, $device)));
    }

    public function changePin(Request $request): JsonResponse
    {
        $input = $request->validate([
            'current_pin' => ['required', 'string', 'max:16'],
            'new_pin' => ['required', 'string', 'max:16'],
        ]);
        $session = AuthenticateCounterSession::session($request);
        $membership = $session->membership;

        try {
            $this->pins->change(
                $membership,
                $session,
                (string) $input['current_pin'],
                (string) $input['new_pin'],
                $this->counterAccess->reservedCodes($membership, Branch::query()->get(['id', 'tenant_id', 'company_id', 'code'])),
            );
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['new_pin' => $e->getMessage()]);
        }

        return response()->json(['must_change' => false]);
    }

    public function signOut(Request $request): JsonResponse
    {
        $this->sessions->end(AuthenticateCounterSession::session($request), CounterSession::END_SIGNED_OUT);

        return response()->json(['signed_out' => true]);
    }

    /**
     * @param  list<string>  $permissions
     * @param  array<string, int|bool>  $limits
     * @return array<string, mixed>
     */
    private function describe(CounterSession $session, array $permissions, array $limits): array
    {
        return [
            'session' => [
                'id' => $session->id,
                'membership_id' => $session->membership_id,
                'name' => $session->membership->user->name ?? '',
                'must_change' => $session->must_change,
                'expires_at' => $session->expires_at->toIso8601String(),
                'idle_seconds' => 60 * (int) config('pins.idle_minutes', 5),
            ],
            'permissions' => $session->must_change ? [] : $permissions,
            'limits' => $limits,
        ];
    }
}
