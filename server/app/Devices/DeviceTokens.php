<?php

declare(strict_types=1);

namespace App\Devices;

use App\Models\Device;
use App\Models\DeviceToken;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;

/**
 * Device tokens by proof of key possession (ADR 0022).
 *
 * The device asks for a nonce, signs it with the private key it can't
 * export, and gets a Sanctum token valid for an hour. A copied token is
 * useful for at most that hour; a new one needs the key.
 */
final readonly class DeviceTokens
{
    public const NONCE_SECONDS = 60;

    public const TOKEN_MINUTES = 60;

    /** The counter stops starting new bills this long after its last contact. */
    public const OFFLINE_DAYS = 7;

    /** last_seen_at is written at most this often: every query crosses to US East. */
    public const LAST_SEEN_SECONDS = 300;

    public function __construct(
        private TenantContext $tenants,
        private DatabaseManager $db,
    ) {}

    /**
     * A fresh nonce for the device. An unknown tenant or device still gets
     * a nonce (one that nothing will accept), so this says nothing about
     * which devices exist.
     *
     * @return array{nonce: string, expires_at: CarbonImmutable}
     */
    public function challenge(string $tenantId, string $deviceId): array
    {
        $nonce = DeviceKey::base64UrlEncode(random_bytes(32));
        $expiresAt = CarbonImmutable::now()->addSeconds(self::NONCE_SECONDS);
        $tenant = $this->tenant($tenantId);

        if ($tenant !== null && Str::isUuid($deviceId)) {
            $this->tenants->run($tenant, fn () => Device::query()->whereKey($deviceId)->toBase()->update([
                'nonce_hash' => hash('sha256', $nonce),
                'nonce_expires_at' => $expiresAt,
            ]));
        }

        return ['nonce' => $nonce, 'expires_at' => $expiresAt];
    }

    /**
     * Uses up the nonce, checks the signature and, for an approved device,
     * issues a token.
     *
     * @return array{token: string, expires_at: CarbonImmutable, offline_until: CarbonImmutable, device: Device}
     *
     * @throws DeviceRefused
     */
    public function issue(string $tenantId, string $deviceId, string $nonce, string $signature, ?string $ip): array
    {
        $tenant = $this->tenant($tenantId);

        if ($tenant === null || ! Str::isUuid($deviceId)) {
            throw DeviceRefused::verification();
        }

        return $this->tenants->run($tenant, function (Tenant $tenant) use ($deviceId, $nonce, $signature, $ip): array {
            // Used up before the signature is checked, and committed on its
            // own: one attempt per challenge, whatever happens next.
            $consumed = Device::query()
                ->whereKey($deviceId)
                ->where('nonce_hash', hash('sha256', $nonce))
                ->where('nonce_expires_at', '>', now())
                ->toBase()
                ->update(['nonce_hash' => null, 'nonce_expires_at' => null]);

            $device = $consumed === 1 ? Device::query()->find($deviceId) : null;

            if ($device === null || ! self::verifies($device, self::message($tenant->id, $device->id, $nonce), $signature)) {
                throw DeviceRefused::verification();
            }

            // Only now, with the key proven, does the device learn its status.
            if ($tenant->status !== Tenant::STATUS_ACTIVE) {
                throw DeviceRefused::status(DeviceRefused::TENANT_INACTIVE);
            }

            if (! $device->isActive()) {
                throw DeviceRefused::status($device->status);
            }

            return $this->db->connection()->transaction(fn (): array => $this->newToken($tenant, $device, $ip));
        });
    }

    /**
     * What the device signs. Versioned and bound to tenant and device, so a
     * signature can't be replayed for another purpose or device.
     */
    public static function message(string $tenantId, string $deviceId, string $nonce): string
    {
        return "local-pos/device-token/v1\n{$tenantId}\n{$deviceId}\n{$nonce}";
    }

    public static function offlineUntil(): CarbonImmutable
    {
        return CarbonImmutable::now()->addDays(self::OFFLINE_DAYS);
    }

    /**
     * Records contact from the device at most every LAST_SEEN_SECONDS.
     * Without touching updated_at: this isn't a change to the device.
     */
    public static function touch(Device $device, ?string $ip): void
    {
        if ($device->last_seen_at !== null && $device->last_seen_at->diffInSeconds(now(), true) < self::LAST_SEEN_SECONDS) {
            return;
        }

        Device::query()->whereKey($device->id)->toBase()->update([
            'last_seen_at' => now(),
            'last_seen_ip' => $ip === null ? null : mb_substr($ip, 0, 45),
        ]);
    }

    /**
     * @return array{token: string, expires_at: CarbonImmutable, offline_until: CarbonImmutable, device: Device}
     */
    private function newToken(Tenant $tenant, Device $device, ?string $ip): array
    {
        $device->tokens()->where('expires_at', '<', now())->delete();

        $secret = $device->generateTokenString();
        $expiresAt = CarbonImmutable::now()->addMinutes(self::TOKEN_MINUTES);

        /** @var DeviceToken $token */
        $token = $device->tokens()->create([
            'name' => $device->kind,
            'token' => hash('sha256', $secret),
            'abilities' => DeviceAbility::forKind($device->kind),
            'expires_at' => $expiresAt,
            'device_tenant_id' => $tenant->id,
        ]);

        self::touch($device, $ip);

        // Loaded while the tenant is set: row-level security hides them after.
        $device->load(['branch:id,name', 'counter:id,name']);

        return [
            'token' => $token->id.'|'.$secret,
            'expires_at' => $expiresAt,
            'offline_until' => self::offlineUntil(),
            'device' => $device,
        ];
    }

    private static function verifies(Device $device, string $message, string $signature): bool
    {
        try {
            return DeviceKey::fromSpki($device->public_key)->verifies($message, $signature);
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    private function tenant(string $tenantId): ?Tenant
    {
        return Str::isUuid($tenantId) ? Tenant::query()->find($tenantId) : null;
    }
}
