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
    public function __construct(
        private readonly SyncPull $pull,
        private readonly TenantContext $tenants,
    ) {}

    public function pull(Request $request): JsonResponse
    {
        $input = $request->validate([
            'cursor' => ['nullable', 'string', 'max:16384'],
        ]);
        $tenant = $this->tenants->current() ?? throw new LogicException('The device guard sets the tenant.');

        return response()->json($this->pull->page(AuthenticateDevice::device($request), $tenant, $input['cursor'] ?? null));
    }
}
