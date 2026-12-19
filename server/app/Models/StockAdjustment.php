<?php

declare(strict_types=1);

namespace App\Models;

use App\Stock\AdjustmentReasons;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * Why a branch's stock was adjusted (ADR 0032): one row for each stock
 * adjustment voucher, written by App\Stock\StockAdjustments in the same
 * transaction. Its ID is the entry's, the voucher's source ID. Never
 * changed: a mistake is reversed with its voucher.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $company_id
 * @property string $branch_id
 * @property string $voucher_id
 * @property string $reason one of AdjustmentReasons::REASONS
 * @property string|null $note
 * @property bool $itc_may_need_reversal
 * @property string $created_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Voucher $voucher
 * @property-read Branch $branch
 * @property-read User|null $creator
 */
class StockAdjustment extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $guarded = ['*'];

    /** @return BelongsTo<Voucher, $this> */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class);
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

    /** The reason in the reader's language. */
    public function reasonLabel(): string
    {
        return AdjustmentReasons::label($this->reason);
    }

    protected function performUpdate(Builder $query): never
    {
        throw new LogicException('Stock adjustments never change: reverse the voucher instead.');
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('Stock adjustments are never deleted: reverse the voucher instead.');
    }

    protected function casts(): array
    {
        return [
            'itc_may_need_reversal' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
