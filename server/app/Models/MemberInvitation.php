<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\IsInvitation;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * An invitation to join a business with one role (ADR 0020). Tenant table;
 * change it only through App\Invitations\MemberInvitations.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $role_id
 * @property string|null $company_id
 * @property string|null $branch_id
 * @property-read Role $role
 * @property-read Company|null $company
 * @property-read Branch|null $branch
 */
class MemberInvitation extends Model
{
    use BelongsToTenant;
    use HasUuids;
    use IsInvitation;

    protected $fillable = ['email', 'role_id', 'company_id', 'branch_id', 'invited_by'];

    protected $attributes = ['send_count' => 0];

    /** @return BelongsTo<Role, $this> */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<User, $this> */
    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    public function scope(): Company|Branch|null
    {
        return $this->branch ?? $this->company;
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
