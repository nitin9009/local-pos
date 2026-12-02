<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Devices\DeviceTokens;
use App\Models\Device;
use App\Models\DeviceToken;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The device guard (ADR 0022), used as `device:<ability>` on API routes.
 *
 * Finds the bearer token by its hash, sets the tenant from the token, then
 * reads the device under row-level security and requires it to be active
 * and the token to carry the route's abilities. Not Sanctum's own guard:
 * that reads the device before any tenant is set and writes last_used_at
 * on every request. EndTenancy ends the tenant after the response.
 */
final class AuthenticateDevice
{
    public const ATTRIBUTE = 'device';

    public function __construct(private readonly TenantContext $tenants) {}

    public function handle(Request $request, Closure $next, string ...$abilities): Response
    {
        if ($abilities === []) {
            throw new LogicException('Device routes must name an ability: device:<ability>.');
        }

        $token = DeviceToken::findToken((string) $request->bearerToken());

        if ($token === null || $token->isExpired() || $token->tokenable_type !== 'device') {
            $this->refuse();
        }

        $tenant = Tenant::query()->find($token->device_tenant_id);

        if (! $tenant instanceof Tenant || $tenant->status !== Tenant::STATUS_ACTIVE) {
            $this->refuse();
        }

        $this->tenants->initialize($tenant);

        $device = Device::query()->find($token->tokenable_id);

        if ($device === null || ! $device->isActive()) {
            $this->tenants->end();
            $this->refuse();
        }

        foreach ($abilities as $ability) {
            if (! $token->can($ability)) {
                abort(403, __('This device may not do that.'));
            }
        }

        DeviceTokens::touch($device, $request->ip());
        $request->attributes->set(self::ATTRIBUTE, $device);

        return $next($request);
    }

    /**
     * The device this request was authenticated as.
     */
    public static function device(Request $request): Device
    {
        $device = $request->attributes->get(self::ATTRIBUTE);

        return $device instanceof Device ? $device : throw new LogicException('No device on this request: is the route behind `device:`?');
    }

    private function refuse(): never
    {
        abort(401, __('The device token is missing, expired or revoked. Get a new one.'), ['WWW-Authenticate' => 'Bearer']);
    }
}
