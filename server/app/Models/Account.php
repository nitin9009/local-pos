<?php

declare(strict_types=1);

namespace App\Models;

use App\Accounting\ChartOfAccounts;
use App\Models\Concerns\ArchivedNeverDeleted;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * A ledger account of one company (ADR 0031). Documents find the accounts
 * they post to by system_key, never by name. Change one only through
 * App\Accounting\AccountService.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $company_id
 * @property string $group_id
 * @property string $name
 * @property string|null $system_key
 * @property CarbonImmutable|null $archived_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read AccountGroup $group
 */
class Account extends Model
{
    use ArchivedNeverDeleted;
    use BelongsToTenant;
    use HasUuids;

    protected $fillable = ['company_id', 'group_id', 'name'];

    /**
     * The name to show: a built-in account in the reader's language until
     * the business renames it (ChartOfAccounts::accountName). Never send it
     * to a form that saves the name.
     */
    public function shownName(): string
    {
        return ChartOfAccounts::accountName($this->system_key, $this->name);
    }

    /** @return BelongsTo<AccountGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(AccountGroup::class, 'group_id');
    }

    protected function casts(): array
    {
        return [
            'archived_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
