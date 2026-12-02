<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Devices\DeviceEnrolments;
use App\Devices\DeviceKey;
use App\Devices\DeviceRefused;
use App\Devices\DeviceTokens;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateDevice;
use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * The device API, version 1 (ADR 0022 §8): sign up, challenge, token, and
 * the device's own registration. Codes, nonces, signatures and tokens are
 * never logged.
 */
final class DeviceAuthController extends Controller
{
    public function __construct(
        private readonly DeviceEnrolments $enrolments,
        private readonly DeviceTokens $tokens,
    ) {}

    public function enrol(Request $request): JsonResponse
    {
        $input = $request->validate([
            'code' => ['required', 'string', 'max:20'],
            'public_key' => ['required', 'string', 'max:600'],
            'device_id' => ['required', 'uuid:7'],
            'name' => ['required', 'string', 'max:100'],
            'app_version' => ['nullable', 'string', 'max:50'],
            // Where the device keeps its keys, as it reports it (ADR 0023 §6).
            'key_protection' => ['nullable', 'string', 'in:tpm,software'],
        ]);

        try {
            $key = DeviceKey::fromSpki((string) $input['public_key']);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['public_key' => __('The public key must be an ECDSA P-256 key in SubjectPublicKeyInfo form.')]);
        }

        try {
            $device = $this->enrolments->enrol(
                (string) $input['code'],
                $key,
                (string) $input['device_id'],
                trim((string) $input['name']),
                isset($input['app_version']) ? (string) $input['app_version'] : null,
                isset($input['key_protection']) ? (string) $input['key_protection'] : null,
            );
        } catch (DeviceRefused $refused) {
            return $this->refused($request, $refused, 'enrol');
        }

        return response()->json([
            'tenant_id' => $device->tenant_id,
            'device_id' => $device->id,
            'fingerprint' => $device->formattedFingerprint(),
            'status' => $device->status,
        ], 201);
    }

    public function challenge(Request $request): JsonResponse
    {
        $input = $request->validate([
            'tenant_id' => ['required', 'uuid'],
            'device_id' => ['required', 'uuid'],
        ]);

        $challenge = $this->tokens->challenge((string) $input['tenant_id'], (string) $input['device_id']);

        return response()->json([
            'nonce' => $challenge['nonce'],
            'expires_at' => $challenge['expires_at']->toIso8601String(),
        ]);
    }

    public function token(Request $request): JsonResponse
    {
        $input = $request->validate([
            'tenant_id' => ['required', 'uuid'],
            'device_id' => ['required', 'uuid'],
            'nonce' => ['required', 'string', 'max:100'],
            'signature' => ['required', 'string', 'max:200'],
        ]);

        try {
            $issued = $this->tokens->issue(
                (string) $input['tenant_id'],
                (string) $input['device_id'],
                (string) $input['nonce'],
                (string) $input['signature'],
                $request->ip(),
            );
        } catch (DeviceRefused $refused) {
            return $this->refused($request, $refused, 'token');
        }

        return response()->json([
            'token' => $issued['token'],
            'expires_at' => $issued['expires_at']->toIso8601String(),
            'offline_until' => $issued['offline_until']->toIso8601String(),
            'device' => self::describe($issued['device']),
        ]);
    }

    /**
     * The device's own registration. Also the heartbeat: each contact moves
     * the offline lease ahead.
     */
    public function show(Request $request): JsonResponse
    {
        $device = AuthenticateDevice::device($request)->load(['branch:id,name', 'counter:id,name']);

        return response()->json([
            'device' => self::describe($device),
            'offline_until' => DeviceTokens::offlineUntil()->toIso8601String(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function describe(Device $device): array
    {
        $device->loadMissing(['branch:id,name', 'counter:id,name']);

        return [
            'id' => $device->id,
            'tenant_id' => $device->tenant_id,
            'kind' => $device->kind,
            'name' => $device->name,
            'status' => $device->status,
            'fingerprint' => $device->formattedFingerprint(),
            'branch' => ['id' => $device->branch->id, 'name' => $device->branch->name],
            'counter' => $device->counter === null ? null : ['id' => $device->counter->id, 'name' => $device->counter->name],
        ];
    }

    private function refused(Request $request, DeviceRefused $refused, string $step): JsonResponse
    {
        Log::info('Device request refused', ['step' => $step, 'reason' => $refused->reason, 'ip' => $request->ip()]);

        return response()->json(['message' => $refused->getMessage(), 'status' => $refused->reason], $refused->httpStatus);
    }
}
