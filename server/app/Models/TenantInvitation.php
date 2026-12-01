<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\IsInvitation;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * A Super Admin's invitation to own a new business (ADR 0012, ADR 0020).
 * Accepting it creates the tenant. Platform table; change it only through
 * App\Invitations\OwnerInvitations.
 *
 * @property string $id
 * @property string $business_name
 * @property string|null $created_tenant_id
 */
class TenantInvitation extends Model
{
    use HasUuids;
    use IsInvitation;

    protected $fillable = ['business_name', 'email', 'invited_by'];

    protected $attributes = ['send_count' => 0];

    /** @return BelongsTo<User, $this> */
    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    /** @return BelongsTo<Tenant, $this> */
    public function createdTenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'created_tenant_id');
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('Invitations are revoked, never deleted.');
    }

    protected function casts(): array
    {
        return $this->invitationCasts();
    }
}
