<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\ArchivedNeverDeleted;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * A company's director, with their own loan account in the group
 * Directors' loan accounts (ADR 0044 amendment D2). Change it only through
 * App\Business\CompanyDirectors. Synced to counters without the DIN.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $company_id
 * @property string $name
 * @property string|null $din
 * @property string $account_id
 * @property CarbonImmutable|null $archived_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Account $account
 */
class CompanyDirector extends Model
{
    use ArchivedNeverDeleted;
    use BelongsToTenant;
    use HasUuids;

    public const NAME_MAX = 100;

    protected $guarded = ['*'];

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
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
