<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laravel\Sanctum\HasApiTokens;
use LogicException;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * A registered counter PC (ADR 0022). It holds only the device's public key;
 * the private key never leaves the device. Change it only through
 * App\Devices\DeviceEnrolments and App\Devices\DeviceService. Revoked,
 * never deleted.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $branch_id
 * @property string|null $counter_id
 * @property string $kind
 * @property string $name
 * @property string|null $app_version
 * @property string|null $key_protection 'tpm' or 'software', as the device reports it
 * @property string $public_key
 * @property string $key_fingerprint
 * @property string $status
 * @property CarbonImmutable|null $approved_at
 * @property string|null $approved_by
 * @property CarbonImmutable|null $rejected_at
 * @property string|null $rejected_by
 * @property string|null $rejection_reason
 * @property CarbonImmutable|null $revoked_at
 * @property string|null $revoked_by
 * @property string|null $revocation_reason
 * @property string|null $nonce_hash
 * @property CarbonImmutable|null $nonce_expires_at
 * @property CarbonImmutable|null $last_seen_at
 * @property string|null $last_seen_ip
 * @property int|null $sync_last_seq the highest entry received in its sequence (ADR 0039)
 * @property int|null $sync_accepted_through every entry up to this one received or held (ADR 0039 §11)
 * @property CarbonImmutable|null $sync_last_push_at
 * @property CarbonImmutable|null $sync_last_pull_at
 * @property int|null $outbox_count bills and events waiting on the counter, as it reports
 * @property CarbonImmutable|null $outbox_oldest_at its oldest unsent bill, by its own clock
 * @property CarbonImmutable|null $outbox_reported_at
 * @property string|null $attention_reason ATTENTION_SEQUENCE_CONFLICT
 * @property CarbonImmutable|null $attention_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Branch $branch
 * @property-read Counter|null $counter
 * @property-read User|null $approver
 */
class Device extends Model
{
    use BelongsToTenant;

    /** @use HasApiTokens<DeviceToken> */
    use HasApiTokens;

    use HasUuids;

    public const KIND_COUNTER = 'counter';

    public const STATUS_PENDING = 'pending';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_REVOKED = 'revoked';

    /**
     * A batch reused sequence numbers with other content: forged, or the PC
     * was restored from a backup (ADR 0039). Revoke it and hand over.
     */
    public const ATTENTION_SEQUENCE_CONFLICT = 'sequence_conflict';

    /** Nothing is mass-assignable: DeviceEnrolments sets each field. */
    protected $guarded = ['*'];

    protected $hidden = ['public_key', 'nonce_hash'];

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<Counter, $this> */
    public function counter(): BelongsTo
    {
        return $this->belongsTo(Counter::class);
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    /** 16 base32 characters as four groups: ABCD-EFGH-JKLM-NPQR. */
    public function formattedFingerprint(): string
    {
        return implode('-', str_split($this->key_fingerprint, 4));
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('Devices are revoked, never deleted.');
    }

    protected function casts(): array
    {
        return [
            'approved_at' => 'immutable_datetime',
            'rejected_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
            'nonce_expires_at' => 'immutable_datetime',
            'last_seen_at' => 'immutable_datetime',
            'sync_last_seq' => 'integer',
            'sync_accepted_through' => 'integer',
            'sync_last_push_at' => 'immutable_datetime',
            'sync_last_pull_at' => 'immutable_datetime',
            'outbox_count' => 'integer',
            'outbox_oldest_at' => 'immutable_datetime',
            'outbox_reported_at' => 'immutable_datetime',
            'attention_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
