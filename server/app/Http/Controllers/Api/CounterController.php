<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Authorization\PermissionCatalogue;
use App\Counter\CounterAccess;
use App\Counter\CounterRefused;
use App\Counter\CounterSessions;
use App\Counter\DeviceReturnBills;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateCounterSession;
use App\Http\Middleware\AuthenticateDevice;
use App\Models\Branch;
use App\Models\CounterSession;
use App\Pins\CashierPins;
use App\Support\FieldErrors;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;

/**
 * The counter API, version 1 (ADR 0023 §7): who may sign in here, PIN
 * sign-in, the session, changing the PIN and signing out. PINs are never
 * logged or echoed. And the bill a return is against (A7-0), for a cashier
 * with sales.return here.
 */
final class CounterController extends Controller
{
    public function __construct(
        private readonly CounterSessions $sessions,
        private readonly CashierPins $pins,
        private readonly CounterAccess $counterAccess,
        private readonly DeviceReturnBills $returnBills,
        private readonly PermissionCatalogue $catalogue,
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

    /**
     * The bill with that number, within the counter's company, for a return
     * at the counter app (A7-0): another counter's bill, or this one's from
     * before the PC kept it, found online.
     */
    public function returnBill(Request $request): JsonResponse
    {
        $session = AuthenticateCounterSession::session($request);
        $device = AuthenticateDevice::device($request);

        if (! in_array('sales.return', $this->sessions->permissions($session, $device), true)) {
            return AuthenticateCounterSession::refusal(CounterRefused::notAllowed((string) __($this->catalogue->tenantPermissions()['sales.return'] ?? 'sales.return')));
        }

        $input = $request->validate(['number' => ['required', 'string', 'max:64']]);

        $device->loadMissing('counter.branch.company');
        $counter = $device->counter ?? throw new LogicException('Only a counter device takes returns.');

        try {
            return response()->json(['bill' => $this->returnBills->find($counter, (string) $input['number'])]);
        } catch (FieldErrors $refused) {
            return response()->json(['message' => $refused->getMessage(), 'errors' => array_map(fn (string $reason): array => [$reason], $refused->errors)], 422);
        }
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
