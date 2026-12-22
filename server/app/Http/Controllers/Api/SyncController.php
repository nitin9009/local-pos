<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateDevice;
use App\Sync\SyncPull;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use LogicException;

/**
 * The sync API, version 1 (ADR 0038): what a counter pulls. Pushing its
 * bills comes with S7.
 */
final class SyncController extends Controller
{
    /**
     * Resolved per request, not in the constructor: a route keeps its
     * controller, and SyncPull carries request-scoped Settings.
     */
    public function pull(Request $request, SyncPull $pull, TenantContext $tenants): JsonResponse
    {
        $input = $request->validate([
            'cursor' => ['nullable', 'string', 'max:16384'],
        ]);
        $tenant = $tenants->current() ?? throw new LogicException('The device guard sets the tenant.');

        return response()->json($pull->page(AuthenticateDevice::device($request), $tenant, $input['cursor'] ?? null));
    }
}
