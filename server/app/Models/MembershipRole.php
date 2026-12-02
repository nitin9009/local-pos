<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * A role assigned to a member, for the whole tenant or for one company or
 * branch, as the role's scope type requires.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $membership_id
 * @property string $role_id
 * @property string|null $company_id
 * @property string|null $branch_id
 * @property string|null $counter_id
 * @property-read Role $role
 * @property-read Company|null $company
 * @property-read Branch|null $branch
 * @property-read Counter|null $counter
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class MembershipRole extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $fillable = ['membership_id', 'role_id', 'company_id', 'branch_id', 'counter_id'];

    /** @return BelongsTo<Membership, $this> */
    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }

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

    /** @return BelongsTo<Counter, $this> */
    public function counter(): BelongsTo
    {
        return $this->belongsTo(Counter::class);
    }

    /**
     * The Company, Branch or Counter this assignment is limited to, or null
     * for the whole business. Uses loaded relations where there are any.
     */
    public function scope(): Company|Branch|Counter|null
    {
        return $this->counter ?? $this->branch ?? $this->company;
    }

    public function isTenantWide(): bool
    {
        return $this->company_id === null && $this->branch_id === null;
    }

    /**
     * The company this assignment is limited to, directly or through its branch.
     */
    public function companyScopeId(): ?string
    {
        return $this->company_id ?? $this->branch?->company_id;
    }

    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
