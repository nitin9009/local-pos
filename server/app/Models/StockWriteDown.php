<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * A run that writes a branch's stock down to net realisable value, or
 * (PR 2) back up (ADR 0032 amendment of 25 Dec 2026, #121): written by
 * App\Stock\StockWriteDowns (or StockWriteBacks) with its vouchers, in one transaction. Its ID
 * is the entry's, the vouchers' source ID. Never changed or deleted.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $company_id
 * @property string $branch_id
 * @property string $kind write_down or write_back
 * @property CarbonImmutable $as_on
 * @property string $reason
 * @property int|null $selling_cost_paise
 * @property string|null $selling_cost_percent
 * @property string $voucher_id
 * @property string|null $correction_voucher_id
 * @property string $created_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Voucher $voucher
 * @property-read Voucher|null $correctionVoucher
 * @property-read Branch $branch
 * @property-read User $creator
 * @property-read Collection<int, StockWriteDownLine> $lines
 */
class StockWriteDown extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const WRITE_DOWN = 'write_down';

    public const WRITE_BACK = 'write_back';

    protected $guarded = ['*'];

    /** @return BelongsTo<Voucher, $this> */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class);
    }

    /** @return BelongsTo<Voucher, $this> */
    public function correctionVoucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class, 'correction_voucher_id');
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<StockWriteDownLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(StockWriteDownLine::class, 'write_down_id')->orderBy('line_no');
    }

    /**
     * The runs this one is linked to, oldest first, with their vouchers: a
     * write-down's write-backs, or the write-downs a write-back draws on.
     * One query.
     *
     * @return Collection<int, StockWriteDown>
     */
    public function linkedRuns(): Collection
    {
        $lines = StockWriteDownLine::query()->where('write_down_id', $this->id);
        $linked = $this->kind === self::WRITE_BACK
            ? StockWriteDownLine::query()->whereIn('id', $lines->whereNotNull('writes_back_line_id')->select('writes_back_line_id'))->select('write_down_id')
            : StockWriteDownLine::query()->whereIn('writes_back_line_id', $lines->select('id'))->select('write_down_id');

        return self::query()->whereIn('id', $linked)->with('voucher:id,number')->orderBy('as_on')->orderBy('id')->get();
    }

    protected function performUpdate(Builder $query): never
    {
        throw new LogicException('A write-down never changes: a later run writes it back.');
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('A write-down is never deleted.');
    }

    protected function casts(): array
    {
        return [
            'as_on' => 'immutable_date',
            'selling_cost_paise' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
