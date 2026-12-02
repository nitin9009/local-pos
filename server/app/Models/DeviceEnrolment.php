<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A one-time sign-up code for a counter (ADR 0022), stored as a SHA-256
 * hash. Platform table: the device types the code before its tenant is
 * known. Expired codes are pruned daily (devices:prune).
 *
 * @property string $id
 * @property string $code_hash
 * @property string $enrolment_tenant_id
 * @property string $counter_id
 * @property string $created_by
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $used_at
 * @property string|null $device_id
 */
class DeviceEnrolment extends Model
{
    use HasUuids;

    protected $guarded = ['*'];

    public function isUsable(): bool
    {
        return $this->used_at === null && $this->expires_at->isFuture();
    }

    protected function casts(): array
    {
        return [
            'expires_at' => 'immutable_datetime',
            'used_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
