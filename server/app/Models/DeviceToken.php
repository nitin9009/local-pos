<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * A device's Sanctum token (TDR-9, ADR 0022): stored as a SHA-256 hash,
 * valid for an hour. Platform table: device_tenant_id leads the device
 * guard to the tenant before row-level security lets it read the device.
 *
 * @property string $id
 * @property string $tokenable_type
 * @property string $tokenable_id
 * @property string $device_tenant_id
 * @property string $name
 * @property string $token
 * @property list<string> $abilities
 * @property CarbonImmutable|null $last_used_at
 * @property CarbonImmutable $expires_at
 */
class DeviceToken extends PersonalAccessToken
{
    use HasUuids;

    protected $table = 'personal_access_tokens';

    protected $fillable = ['name', 'token', 'abilities', 'expires_at', 'device_tenant_id'];

    /**
     * Finds a token by its `{id}|{secret}` form. A malformed ID is a miss,
     * never a database error.
     */
    public static function findToken($token): ?static
    {
        if (! str_contains($token, '|')) {
            return null;
        }

        [$id, $secret] = explode('|', $token, 2);

        if (! Str::isUuid($id) || $secret === '') {
            return null;
        }

        $instance = static::query()->find($id);

        return $instance !== null && hash_equals($instance->token, hash('sha256', $secret)) ? $instance : null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    protected function casts(): array
    {
        return [
            'abilities' => 'json',
            'last_used_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
        ];
    }
}
