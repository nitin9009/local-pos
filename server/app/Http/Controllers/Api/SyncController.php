<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Devices\DeviceRefused;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateDevice;
use App\Http\Middleware\AuthenticatePush;
use App\Sync\Push\AcceptedThrough;
use App\Sync\Push\OutboxReports;
use App\Sync\Push\PushBatch;
use App\Sync\Push\PushRefused;
use App\Sync\Push\SyncPush;
use App\Sync\SyncPull;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use LogicException;

/**
 * The sync API, version 1: what a counter pulls (ADR 0038) and pushes
 * (ADR 0039).
 */
final class SyncController extends Controller
{
    /** The header that carries a pushed batch's signature (raw r‖s, base64url). */
    public const SIGNATURE_HEADER = 'X-Batch-Signature';

    /**
     * Resolved per request, not in the constructor: a route keeps its
     * controller, and SyncPull carries request-scoped Settings. The counter
     * reports its outbox with each pull too, and every answer says where
     * the device's entries are complete (ADR 0039 §11).
     */
    public function pull(Request $request, SyncPull $pull, TenantContext $tenants, AcceptedThrough $accepted): JsonResponse
    {
        $input = $request->validate([
            'cursor' => ['nullable', 'string', 'max:16384'],
            'outbox_count' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'outbox_oldest_at' => ['nullable', 'string', 'max:40'],
        ]);
        $tenant = $tenants->current() ?? throw new LogicException('The device guard sets the tenant.');
        $device = AuthenticateDevice::device($request);

        OutboxReports::record(
            $device,
            OutboxReports::PULL,
            isset($input['outbox_count']) ? (int) $input['outbox_count'] : null,
            PushBatch::time($input['outbox_oldest_at'] ?? null),
        );

        return response()->json([
            ...$pull->page($device, $tenant, $input['cursor'] ?? null),
            'accepted_through' => $accepted->settle($device),
        ]);
    }

    /**
     * A signed batch, from an approved device (its token) or a revoked one
     * (its signature only). Each entry gets an answer: stored or held.
     */
    public function push(Request $request, SyncPush $push): JsonResponse
    {
        $body = $request->getContent();
        $signature = (string) $request->header(self::SIGNATURE_HEADER, '');

        try {
            $answer = $request->attributes->get(AuthenticatePush::VIA) === 'token'
                ? $push->viaToken(AuthenticateDevice::device($request), $body, $signature)
                : $push->viaSignature($body, $signature);
        } catch (DeviceRefused $refused) {
            // Never the body, the signature or anything from them.
            Log::info('Device request refused', ['step' => 'push', 'reason' => $refused->reason, 'ip' => $request->ip()]);

            return response()->json(['message' => $refused->getMessage(), 'status' => $refused->reason], $refused->httpStatus);
        } catch (PushRefused $refused) {
            return response()->json(array_filter([
                'message' => $refused->getMessage(),
                'status' => $refused->reason,
                'seq' => $refused->seq,
                'accepted_through' => $refused->acceptedThrough,
            ], fn (mixed $value): bool => $value !== null), $refused->httpStatus);
        }

        return response()->json($answer);
    }
}
