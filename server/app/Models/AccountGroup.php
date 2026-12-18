<?php

declare(strict_types=1);

namespace App\Models;

use App\Accounting\ChartOfAccounts;
use App\Models\Concerns\ArchivedNeverDeleted;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * A group of accounts (ADR 0031), such as Sundry Debtors. Every company
 * has the built-in groups (system_key); a business adds its own under
 * them. Change one only through App\Accounting\AccountService.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $company_id
 * @property string|null $parent_id
 * @property string $nature asset, liability, income or expense; the same as its parent's
 * @property string $name
 * @property string|null $system_key
 * @property CarbonImmutable|null $archived_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class AccountGroup extends Model
{
    use ArchivedNeverDeleted;
    use BelongsToTenant;
    use HasUuids;

    protected $fillable = ['company_id', 'parent_id', 'nature', 'name'];

    public function isBuiltIn(): bool
    {
        return $this->system_key !== null;
    }

    /** The name to show: a built-in group's in the reader's language. */
    public function shownName(): string
    {
        return ChartOfAccounts::groupName($this->system_key, $this->name);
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
