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
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * A posted voucher (ADR 0031 §5): written once, by
 * App\Accounting\PostingService, and never changed or deleted. A mistake
 * is reversed by a voucher of kind "reversal".
 *
 * document_date is the document's own date (GST, tax rates); posting_date
 * is the day it entered the books (ledgers, the lock). reported_late is
 * set when the document's day was locked and it was posted on the first
 * open day instead.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $company_id
 * @property string $financial_year_id
 * @property string $kind
 * @property string $number
 * @property CarbonImmutable $document_date
 * @property CarbonImmutable $posting_date
 * @property bool $reported_late
 * @property string|null $narration
 * @property string $source_type
 * @property string $source_id
 * @property string $action
 * @property string $content_hash
 * @property string|null $reverses_voucher_id
 * @property int $line_count
 * @property int $stock_move_count the moves it carries
 * @property int $total_paise
 * @property string|null $posted_by
 * @property CarbonImmutable $posted_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Company $company
 * @property-read FinancialYear $financialYear
 * @property-read Collection<int, VoucherLine> $lines
 * @property-read Collection<int, StockMove> $stockMoves
 * @property-read Voucher|null $reverses
 * @property-read Voucher|null $reversal
 * @property-read User|null $poster
 */
class Voucher extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const KINDS = ['opening', 'journal', 'reversal', 'opening_stock', 'stock_adjustment', 'sale', 'sale_return', 'shift_difference', 'cash_payment', 'cash_receipt', 'stock_write_down', 'stock_write_back'];

    /**
     * The document number type of each kind (DocumentNumbering). Opening
     * stock shares the opening balances' series (ADR 0032). A sale carries
     * its invoice's number (ADR 0040), and a sale return its credit note's
     * (ADR 0041), so they have none.
     */
    public const NUMBER_TYPES = [
        'opening' => 'opening_voucher',
        'opening_stock' => 'opening_voucher',
        'journal' => 'journal_voucher',
        'reversal' => 'reversal_voucher',
        'stock_adjustment' => 'adjustment_voucher',
        'shift_difference' => 'cash_diff_voucher',
        'cash_payment' => 'cash_pay_voucher',
        'cash_receipt' => 'cash_rcpt_voucher',
        // Stock written down to net realisable value, and back (ADR 0032, #121).
        'stock_write_down' => 'writedown_voucher',
        'stock_write_back' => 'writeback_voucher',
    ];

    protected $guarded = ['*'];

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /** @return BelongsTo<FinancialYear, $this> */
    public function financialYear(): BelongsTo
    {
        return $this->belongsTo(FinancialYear::class);
    }

    /** @return HasMany<VoucherLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(VoucherLine::class)->orderBy('line_no');
    }

    /** @return HasMany<StockMove, $this> */
    public function stockMoves(): HasMany
    {
        return $this->hasMany(StockMove::class)->orderBy('line_no');
    }

    /** @return BelongsTo<Voucher, $this> */
    public function reverses(): BelongsTo
    {
        return $this->belongsTo(Voucher::class, 'reverses_voucher_id');
    }

    /** @return HasOne<Voucher, $this> */
    public function reversal(): HasOne
    {
        return $this->hasOne(Voucher::class, 'reverses_voucher_id');
    }

    /** @return BelongsTo<User, $this> */
    public function poster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    /**
     * The kind a page shows: a write-down's or write-back's correction through
     * Cost of goods sold, posted with its run as the same kind, is named for
     * what it does (#121, from #157's staging test). Needs source_type loaded.
     */
    public function shownKind(): string
    {
        return match (true) {
            $this->kind === 'stock_write_down' && $this->source_type === 'stock_write_down_correction' => 'stock_write_down_correction',
            $this->kind === 'stock_write_back' && $this->source_type === 'stock_write_back_correction' => 'stock_write_back_correction',
            default => $this->kind,
        };
    }

    public function isReversal(): bool
    {
        return $this->kind === 'reversal';
    }

    /** @param Builder<Voucher> $query */
    public function scopeForCompany(Builder $query, string $companyId): void
    {
        $query->where('company_id', $companyId);
    }

    protected function performUpdate(Builder $query): never
    {
        throw new LogicException('Posted vouchers never change: reverse the voucher instead.');
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('Posted vouchers are never deleted: reverse the voucher instead.');
    }

    protected function casts(): array
    {
        return [
            'document_date' => 'immutable_date',
            'posting_date' => 'immutable_date',
            'reported_late' => 'boolean',
            'line_count' => 'integer',
            'stock_move_count' => 'integer',
            'total_paise' => 'integer',
            'posted_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
