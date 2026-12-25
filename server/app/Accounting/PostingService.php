<?php

declare(strict_types=1);

namespace App\Accounting;

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Audit\RequestContext;
use App\Models\Account;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanyDirector;
use App\Models\Counter;
use App\Models\CounterShift;
use App\Models\Device;
use App\Models\DeviceBillFigures;
use App\Models\FinancialYear;
use App\Models\Godown;
use App\Models\Item;
use App\Models\ItemVariant;
use App\Models\Party;
use App\Models\SalesCreditNote;
use App\Models\SalesCreditNoteLine;
use App\Models\SalesCreditNoteRefund;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceLine;
use App\Models\SalesInvoicePayment;
use App\Models\StockMove;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherFlag;
use App\Models\VoucherLine;
use App\Notices\Notices;
use App\Sales\CashReceiptLimit;
use App\Settings\DocumentNumbering;
use App\Shifts\OwnerCash;
use App\Stock\AdjustmentValue;
use App\Stock\Godowns;
use App\Stock\Quantity;
use App\Stock\StockAccess;
use App\Stock\StockLedger;
use App\Support\Decimal;
use App\Support\FieldErrors;
use App\Support\Ratio;
use App\Support\Refusals;
use App\Support\Rupees;
use App\SupportAccess\SupportContext;
use App\Tax\TaxRates;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * The only way into the books (ADR 0031 §5). Each voucher is posted in one
 * transaction, with its number and its audit entry, and checked twice: here,
 * with reasons a person can act on, and by the database, which refuses an
 * unbalanced voucher, a closed day, a party on the wrong line or any change
 * afterwards.
 *
 *  - Support never posts, whatever write access is approved: the books
 *    change only by the business's own people.
 *  - The company row is held FOR SHARE, so an Admin can't lock the books
 *    between the check and the commit.
 *  - The same document (company, source type, source ID, post or reverse)
 *    is posted once. Sent again with the same content, the first voucher
 *    is returned; with different content it is refused, logged and audited.
 *  - document_date is the document's own date; posting_date the day it
 *    entered the books. They differ only when the document's day was
 *    locked and the caller asked for the first open day (reported late).
 *  - A voucher is reversed at most once, by a mirror image dated on or
 *    after it; a reversal is never reversed.
 *  - Stock moves (ADR 0032) are written with the voucher that values them,
 *    and are worth exactly what it moves the Stock account by; the
 *    database checks that too, at commit. Nothing else touches Stock.
 */
final readonly class PostingService
{
    public const MAX_LINES = 500;

    public const NARRATION_MAX = 500;

    /** ₹99,999,999,999.99: what Rupees::toPaise accepts. */
    public const MAX_PAISE = 9_999_999_999_999;

    /** Advisory locks on a godown's stock of a variant (holdStock). */
    private const STOCK_LOCK_CLASS = 7215;

    /** The account each payment mode debits (ADR 0040 §2). */
    private const PAYMENT_ACCOUNTS = ['cash' => 'cash', 'upi' => 'upi_clearing', 'card' => 'card_clearing', 'credit' => 'customers', 'exchange' => 'exchange_clearing'];

    /** The account each refund mode credits (ADR 0041 §6): the same as a payment's. */
    private const REFUND_ACCOUNTS = self::PAYMENT_ACCOUNTS;

    /** Every move posted so far: opening stock meets them all (ADR 0040 §5). */
    private const EVERY_MOVE = '9999-12-31';

    /** The deferred checks, run early so a refusal comes back here. */
    private const BALANCE_CHECKS = 'public.vouchers_balanced, public.voucher_lines_balanced, public.vouchers_stock_value, public.stock_moves_stock_value';

    public function __construct(
        private AccountingAccess $access,
        private FinancialYears $years,
        private DocumentNumbering $numbers,
        private SupportContext $support,
        private AuditLogger $audit,
        private DatabaseManager $db,
        private StockAccess $stock,
        private StockLedger $ledger,
        private Godowns $godowns,
        private Notices $notices,
        private OwnerCash $ownerCash,
    ) {}

    /**
     * Posts a journal, or opening balances (kind "opening"): those are
     * dated the day the books begin, and any difference between their
     * debits and credits goes to the opening difference account.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function post(User $actor, Company $company, VoucherDraft $draft): Voucher
    {
        $this->refuseSupport();
        $this->access->assertCan($actor, 'vouchers.post', $company);

        if (! in_array($draft->kind, ['journal', 'opening'], true)) {
            throw new LogicException("Vouchers of kind [{$draft->kind}] are not posted this way.");
        }

        $this->checkShape($draft);
        $hash = $draft->hash();

        $result = $this->db->connection()->transaction(function () use ($actor, $company, $draft, $hash): Voucher|PostingConflict {
            $locked = $this->shareLock($company);
            $existing = $this->existing($locked, $draft->sourceType, $draft->sourceId, 'post');

            if ($existing !== null) {
                return $this->sentAgain($existing, $hash, Actor::user($actor->id));
            }

            $years = $this->years->years($locked);
            $refusals = new Refusals;
            $lines = $draft->lines;
            $documentDate = $draft->kind === 'opening' ? '' : TaxRates::day(trim($draft->documentDate));

            if ($draft->kind === 'opening') {
                $begin = $this->years->beginOf($years) ?? throw new InvalidArgumentException((string) __('Open a financial year first.'));
                $documentDate = $begin;
                $lines = $this->withOpeningDifference($locked, $lines, $refusals);
            }

            $accounts = $this->accounts($locked, $lines);
            $this->checkLines($lines, $accounts, $this->parties($lines), $draft->kind === 'opening', $refusals);
            $day = $refusals->check('document_date', fn (): array => $this->postingDay($locked, $years, $documentDate, $draft->kind !== 'opening' && $draft->postOnFirstOpenDay));
            $refusals->throwIfAny();
            [$postingDate, $year] = $day ?? throw new LogicException('No posting day.');

            return $this->write($locked, $year, $actor, Actor::user($actor->id), $hash, [
                'kind' => $draft->kind,
                'document_date' => $documentDate,
                'posting_date' => $postingDate,
                'narration' => $draft->narration,
                'source_type' => $draft->sourceType,
                'source_id' => $draft->sourceId,
                'action' => 'post',
                'reverses_voucher_id' => null,
            ], $lines);
        });

        return $result instanceof PostingConflict ? throw $result : $result;
    }

    /**
     * Posts opening stock into $branch's godown (ADR 0032): dated the day
     * the books begin, Stock Dr and Difference in opening balances Cr for
     * the value of the moves. Refused, never posted late, when that day is
     * locked. The draft carries only stock lines; the voucher's own lines
     * are made here.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function postOpeningStock(User $actor, Branch $branch, VoucherDraft $draft): Voucher
    {
        $this->refuseSupport();
        $this->stock->assertCanAdjust($actor, $branch);

        if ($draft->kind !== 'opening_stock' || $draft->lines !== [] || $draft->postOnFirstOpenDay) {
            throw new LogicException('Opening stock is a draft of kind [opening_stock] with stock lines only.');
        }

        $this->checkStockShape($draft);
        $hash = $draft->hash();
        $company = Company::query()->findOrFail($branch->company_id);

        $result = $this->db->connection()->transaction(function () use ($actor, $branch, $company, $draft, $hash): Voucher|PostingConflict {
            $locked = $this->shareLock($company);
            $existing = $this->existing($locked, $draft->sourceType, $draft->sourceId, 'post');

            if ($existing !== null) {
                return $this->sentAgain($existing, $hash, Actor::user($actor->id));
            }

            $years = $this->years->years($locked);
            $begin = $this->years->beginOf($years) ?? throw new InvalidArgumentException((string) __('Open a financial year first.'));
            $lockedThrough = $locked->books_locked_through?->toDateString();

            if ($lockedThrough !== null && $begin <= $lockedThrough) {
                throw new InvalidArgumentException((string) __('The books are locked on the day they begin. Ask an Admin to unlock them to enter opening stock.'));
            }

            $godownIds = array_values(array_unique(array_map(fn (StockDraftLine $line): string => $line->godownId, $draft->stockLines)));
            $godowns = Godown::query()->where('branch_id', $branch->id)->whereNull('archived_at')->whereIn('id', $godownIds)->count();

            if ($godowns !== count($godownIds)) {
                throw new LogicException('Opening stock goes into godowns of its own branch.');
            }

            $total = array_sum(array_map(fn (StockDraftLine $line): int => $line->valuePaise, $draft->stockLines));

            if ($total > self::MAX_PAISE) {
                throw FieldErrors::of('lines', (string) __('The stock is worth more than one voucher can hold. Enter it in parts.'));
            }

            $moves = $this->fillingHoles($locked, $branch, $draft->stockLines);
            $stocked = array_sum(array_map(fn (StockDraftLine $line): int => $line->valuePaise, $moves));
            $corrected = $total - $stocked;
            $keys = $this->systemAccounts($locked, ['stock', 'opening_difference', 'cost_of_goods_sold']);
            $lines = self::nonZero([
                new DraftLine($keys['stock'], $stocked, 0),
                new DraftLine($keys['cost_of_goods_sold'], max($corrected, 0), max(-$corrected, 0)),
                new DraftLine($keys['opening_difference'], 0, $total),
            ]);
            [$postingDate, $year] = $this->postingDay($locked, $years, $begin, false);

            $voucher = $this->write($locked, $year, $actor, Actor::user($actor->id), $hash, [
                'kind' => 'opening_stock',
                'document_date' => $begin,
                'posting_date' => $postingDate,
                'narration' => $draft->narration,
                'source_type' => $draft->sourceType,
                'source_id' => $draft->sourceId,
                'action' => 'post',
                'reverses_voucher_id' => null,
            ], $lines, null, $moves);

            if ($voucher instanceof Voucher) {
                $this->flagCorrections($voucher, $branch, $moves);
            }

            return $voucher;
        });

        return $result instanceof PostingConflict ? throw $result : $result;
    }

    /**
     * Posts a stock adjustment at $branch (ADR 0032): stock written off with
     * a reason ($out: moves out, Dr Stock written off, Cr Stock) or found
     * (moves in, Dr Stock, Cr Stock found). Dated the draft's document date,
     * or the first open day after the lock when the draft asks.
     *
     * The draft's stock lines are what was asked for: each quantity, signed,
     * and the value of a typed rate, or 0 to value it from the stock. They
     * are valued here, inside the transaction, once the posting date is
     * known and each variant's stock at the godown is held: $value gets the
     * posting date and returns the same moves with their values.
     *
     * @param  Closure(string): list<StockDraftLine>  $value
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function postStockAdjustment(User $actor, Branch $branch, VoucherDraft $draft, bool $out, Closure $value): Voucher
    {
        $this->refuseSupport();
        $this->stock->assertCanAdjust($actor, $branch);

        if ($draft->kind !== 'stock_adjustment' || $draft->lines !== []) {
            throw new LogicException('A stock adjustment is a draft of kind [stock_adjustment] with stock lines only.');
        }

        $this->checkAdjustmentShape($draft, $out);
        $hash = $draft->hash();
        $company = Company::query()->findOrFail($branch->company_id);

        $result = $this->db->connection()->transaction(function () use ($actor, $branch, $company, $draft, $out, $value, $hash): Voucher|PostingConflict {
            $locked = $this->shareLock($company);
            $existing = $this->existing($locked, $draft->sourceType, $draft->sourceId, 'post');

            if ($existing !== null) {
                return $this->sentAgain($existing, $hash, Actor::user($actor->id));
            }

            $documentDate = TaxRates::day(trim($draft->documentDate));
            $refusals = new Refusals;
            $day = $refusals->check('document_date', fn (): array => $this->postingDay($locked, $this->years->years($locked), $documentDate, $draft->postOnFirstOpenDay));
            $refusals->throwIfAny();
            [$postingDate, $year] = $day ?? throw new LogicException('No posting day.');

            $godownIds = array_values(array_unique(array_map(fn (StockDraftLine $line): string => $line->godownId, $draft->stockLines)));

            if (Godown::query()->where('branch_id', $branch->id)->whereNull('archived_at')->whereIn('id', $godownIds)->count() !== count($godownIds)) {
                throw new LogicException('A stock adjustment moves stock in godowns of its own branch.');
            }

            $this->holdStock($locked, $draft->stockLines);
            $moves = $value($postingDate);
            $total = 0;
            $corrected = 0;

            foreach ($draft->stockLines as $i => $asked) {
                $move = $moves[$i] ?? throw new LogicException('Each line asked for is valued.');

                if ($move->godownId !== $asked->godownId || $move->variantId !== $asked->variantId || $move->quantity !== $asked->quantity
                    || ($out ? $move->valuePaise > 0 : $move->valuePaise < 0)
                    || ($out && $move->costOfSalesPaise !== 0)) {
                    throw new LogicException('A valued move is the move asked for, worth something of the same sign; only a move in corrects the cost of sales.');
                }

                $total += abs($move->valuePaise);
                $corrected += $move->costOfSalesPaise;
            }

            if (count($moves) !== count($draft->stockLines)) {
                throw new LogicException('Each line asked for is valued, once.');
            }

            // Found stock is credited at its whole incoming value: what went
            // into Stock, and what corrected the cost of sales (ADR 0040 §5).
            $against = $total + $corrected;

            if ($against === 0 && $total === 0) {
                throw FieldErrors::of('lines', (string) __('At cost, these items are worth nothing, so there is nothing to post. Check their saved costs.'));
            }

            if ($total > self::MAX_PAISE || $against > self::MAX_PAISE) {
                throw FieldErrors::of('lines', (string) __('The stock is worth more than one voucher can hold. Enter it in parts.'));
            }

            $other = $out ? 'stock_written_off' : 'stock_found';
            $keys = $this->systemAccounts($locked, ['stock', $other, 'cost_of_goods_sold']);
            $lines = $out
                ? [new DraftLine($keys[$other], $total, 0), new DraftLine($keys['stock'], 0, $total)]
                : self::nonZero([
                    new DraftLine($keys['stock'], $total, 0),
                    new DraftLine($keys['cost_of_goods_sold'], max($corrected, 0), max(-$corrected, 0)),
                    new DraftLine($keys[$other], 0, $against),
                ]);

            $voucher = $this->write($locked, $year, $actor, Actor::user($actor->id), $hash, [
                'kind' => 'stock_adjustment',
                'document_date' => $documentDate,
                'posting_date' => $postingDate,
                'narration' => $draft->narration,
                'source_type' => $draft->sourceType,
                'source_id' => $draft->sourceId,
                'action' => 'post',
                'reverses_voucher_id' => null,
            ], $lines, null, $moves, $draft->meta);

            if ($voucher instanceof Voucher) {
                $this->flagCorrections($voucher, $branch, $moves);
            }

            return $voucher;
        });

        return $result instanceof PostingConflict ? throw $result : $result;
    }

    /**
     * Posts a write-down of a branch's stock to net realisable value (ADR
     * 0032 amendment of 25 Dec 2026, #121): a voucher of kind
     * stock_write_down dated $asOn, never on a locked day, with a stock
     * move of no quantity per variant at $godownId (Stock written down to
     * net realisable value Dr, Stock Cr); and, where units held on the day
     * have left since, a second voucher dated today giving their share
     * back to Stock against Cost of goods sold, which already took them out
     * at the old cost. Both in one transaction, keyed by $entryId.
     *
     * $plan runs inside the transaction once each variant's stock at the
     * godown is held, and gives each line's write-down and departed share
     * (both from NetRealisableValue); it may throw FieldErrors. Sent again,
     * the vouchers already posted are returned and $plan isn't run.
     *
     * @param  list<string>  $variantIds
     * @param  Closure(): list<array{variant_id: string, amount: int, corrected: int}>  $plan
     * @return array{0: Voucher, 1: Voucher|null} the write-down, and the correction if any
     *
     * @throws AuthorizationException|InvalidArgumentException|FieldErrors with a translated reason
     */
    public function postStockWriteDown(User $actor, Branch $branch, string $godownId, string $entryId, string $asOn, string $narration, array $variantIds, Closure $plan): array
    {
        return $this->postNrvRun(false, $actor, $branch, $godownId, $entryId, $asOn, $narration, $variantIds, $plan);
    }

    /**
     * Posts a write-back of stock written down (ADR 0032 amendment of 25 Dec
     * 2026, #121 part 2): a voucher of kind stock_write_back dated $asOn,
     * never on a locked day, with a stock move of no quantity per variant
     * (Stock Dr, Stock written down to net realisable value Cr); and, where
     * units held on the day have left since, a second voucher dated today
     * taking their share out of Stock to Cost of goods sold, since they went
     * out at the written-down value. As postStockWriteDown otherwise.
     *
     * @param  list<string>  $variantIds
     * @param  Closure(): list<array{variant_id: string, amount: int, corrected: int}>  $plan
     * @return array{0: Voucher, 1: Voucher|null} the write-back, and the correction if any
     *
     * @throws AuthorizationException|InvalidArgumentException|FieldErrors with a translated reason
     */
    public function postStockWriteBack(User $actor, Branch $branch, string $godownId, string $entryId, string $asOn, string $narration, array $variantIds, Closure $plan): array
    {
        return $this->postNrvRun(true, $actor, $branch, $godownId, $entryId, $asOn, $narration, $variantIds, $plan);
    }

    /**
     * A write-down ($back false) or a write-back ($back true), and its
     * correction through Cost of goods sold.
     *
     * @param  list<string>  $variantIds
     * @param  Closure(): list<array{variant_id: string, amount: int, corrected: int}>  $plan
     * @return array{0: Voucher, 1: Voucher|null}
     *
     * @throws AuthorizationException|InvalidArgumentException|FieldErrors
     */
    private function postNrvRun(bool $back, User $actor, Branch $branch, string $godownId, string $entryId, string $asOn, string $narration, array $variantIds, Closure $plan): array
    {
        $this->refuseSupport();
        $this->stock->assertCanAdjust($actor, $branch);
        $company = Company::query()->findOrFail($branch->company_id);
        $kind = $back ? 'stock_write_back' : 'stock_write_down';
        $correctionSource = $kind.'_correction';

        return $this->db->connection()->transaction(function () use ($back, $kind, $correctionSource, $actor, $branch, $company, $godownId, $entryId, $asOn, $narration, $variantIds, $plan): array {
            $locked = $this->shareLock($company);
            $existing = $this->existing($locked, $kind, $entryId, 'post');

            if ($existing !== null) {
                return [$existing, $this->existing($locked, $correctionSource, $entryId, 'post')];
            }

            if (! Godown::query()->where('branch_id', $branch->id)->whereNull('archived_at')->whereKey($godownId)->exists()) {
                throw new LogicException('A write-down or write-back values stock in a godown of its own branch.');
            }

            $day = TaxRates::day(trim($asOn));
            $today = TaxRates::today()->toDateString();
            $years = $this->years->years($locked);
            $refusals = new Refusals;
            $posting = $refusals->check('as_on', fn (): array => $this->postingDay($locked, $years, $day, false));
            // A backdated run's correction is dated today: its day must be open too.
            $correctionDay = $day === $today ? $posting : $refusals->check('as_on', fn (): array => $this->postingDay($locked, $years, $today, false));
            $this->holdStock($locked, array_map(fn (string $variantId): StockDraftLine => new StockDraftLine($godownId, $variantId, '0', 0), $variantIds));
            // The lines' refusals come back with the day's, all at once.
            $planned = $refusals->check('lines', $plan);
            $refusals->throwIfAny();
            [$postingDate, $year] = $posting ?? throw new LogicException('No posting day.');
            $planned ??= throw new LogicException('No lines planned.');
            $keys = $this->systemAccounts($locked, ['stock', 'stock_nrv_written_down', 'cost_of_goods_sold']);
            $amount = array_sum(array_column($planned, 'amount'));
            $corrected = array_sum(array_column($planned, 'corrected'));

            if ($planned === [] || $amount > self::MAX_PAISE) {
                throw new LogicException('A write-down or write-back has lines, each worth something, within one voucher.');
            }

            // A write-down takes value out of Stock; a write-back puts it back.
            $sign = $back ? 1 : -1;
            $moves = array_map(fn (array $line): StockDraftLine => new StockDraftLine($godownId, $line['variant_id'], '0', $sign * $line['amount']), $planned);
            $lines = $back
                ? [new DraftLine($keys['stock'], $amount, 0), new DraftLine($keys['stock_nrv_written_down'], 0, $amount)]
                : [new DraftLine($keys['stock_nrv_written_down'], $amount, 0), new DraftLine($keys['stock'], 0, $amount)];
            $draft = new VoucherDraft($kind, $kind, $entryId, $day, $lines, $narration, false, $moves);
            $voucher = $this->write($locked, $year, $actor, Actor::user($actor->id), $draft->hash(), [
                'kind' => $kind,
                'document_date' => $day,
                'posting_date' => $postingDate,
                'narration' => $narration,
                'source_type' => $kind,
                'source_id' => $entryId,
                'action' => 'post',
                'reverses_voucher_id' => null,
            ], $lines, null, $moves);
            $voucher = $voucher instanceof Voucher ? $voucher : throw $voucher;

            if ($corrected === 0) {
                return [$voucher, null];
            }

            [$correctionDate, $correctionYear] = $correctionDay ?? throw new LogicException('No posting day for the correction.');
            // Units that left since went out at the old value: a write-down gives
            // their share back to Stock, a write-back takes it out again.
            $correction = array_values(array_map(
                fn (array $line): StockDraftLine => new StockDraftLine($godownId, $line['variant_id'], '0', -$sign * $line['corrected']),
                array_filter($planned, fn (array $line): bool => $line['corrected'] > 0),
            ));
            $lines = $back
                ? [new DraftLine($keys['cost_of_goods_sold'], $corrected, 0), new DraftLine($keys['stock'], 0, $corrected)]
                : [new DraftLine($keys['stock'], $corrected, 0), new DraftLine($keys['cost_of_goods_sold'], 0, $corrected)];
            $words = [
                'number' => $voucher->number,
                'date' => CarbonImmutable::parse($day, TaxRates::TIMEZONE)->format('j M Y'),
            ];
            $narration = $back
                ? (string) __('Write-back :number: the share of units that left after :date, taken to cost of goods sold', $words)
                : (string) __('Write-down :number: the share of units that left after :date, back from cost of goods sold', $words);
            $draft = new VoucherDraft($kind, $correctionSource, $entryId, $today, $lines, $narration, false, $correction);
            $written = $this->write($locked, $correctionYear, $actor, Actor::user($actor->id), $draft->hash(), [
                'kind' => $kind,
                'document_date' => $today,
                'posting_date' => $correctionDate,
                'narration' => $narration,
                'source_type' => $correctionSource,
                'source_id' => $entryId,
                'action' => 'post',
                'reverses_voucher_id' => null,
            ], $lines, null, $correction);

            return [$voucher, $written instanceof Voucher ? $written : throw $written];
        });
    }

    /**
     * Reverses a posted voucher with its mirror image, dated $date.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function reverse(User $actor, Voucher $original, string $date, string $reason, bool $postOnFirstOpenDay = false): Voucher
    {
        $this->refuseSupport();
        $company = Company::query()->findOrFail($original->company_id);
        $this->access->assertCan($actor, 'vouchers.reverse', $company);

        if ($original->isReversal()) {
            throw new InvalidArgumentException((string) __('A reversal can’t be reversed. Post a new journal instead.'));
        }

        // An issued invoice is credited, never undone (ADR 0036, S4).
        if ($original->kind === 'sale') {
            throw new InvalidArgumentException((string) __('A sale isn’t reversed: issue a credit note against its bill instead.'));
        }

        // A shift's close is final (ADR 0042 §7): its difference stays with it.
        if ($original->kind === 'shift_difference') {
            throw new InvalidArgumentException((string) __('A shift’s cash difference isn’t reversed: it stays with the shift’s close. Post a journal to move it to another account.'));
        }

        // A write-down is never undone: a later run writes it back (ADR 0032, #121).
        if ($original->kind === 'stock_write_down') {
            throw new InvalidArgumentException((string) __('A write-down to net realisable value isn’t reversed. If the value has risen, a later run writes it back.'));
        }

        // Nor is a write-back: if the value falls again, a new write-down follows.
        if ($original->kind === 'stock_write_back') {
            throw new InvalidArgumentException((string) __('A write-back isn’t reversed. If the value has fallen again, write the stock down to net realisable value.'));
        }

        // A pay-out or pay-in is undone at its shift while it is open, so the
        // drawer's expected cash follows (ADR 0042, S5-2); after, a journal.
        if (in_array($original->kind, ['cash_payment', 'cash_receipt'], true)) {
            throw new InvalidArgumentException((string) __('A pay-out or pay-in from a drawer is undone at its shift while the shift is open. After that, post a journal.'));
        }

        $refusals = new Refusals;
        $day = $refusals->check('date', fn (): string => $this->validDay($date, 'date'));
        $reason = trim($reason);

        if ($reason === '' || mb_strlen($reason) > self::NARRATION_MAX) {
            $refusals->add('reason', (string) __('Say why, in up to 500 characters.'));
        }

        $refusals->throwIfAny();
        $day = (string) $day;
        $hash = hash('sha256', (string) json_encode(['reverses' => $original->id, 'date' => $day, 'reason' => $reason, 'first_open_day' => $postOnFirstOpenDay], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        return $this->db->connection()->transaction(fn (): Voucher => $this->writeReversal($actor, $company, $original, $day, $reason, $postOnFirstOpenDay, $hash));
    }

    /**
     * The mirror image of $original, inside the caller's transaction. The
     * same reversal again returns the first.
     *
     * @throws InvalidArgumentException|FieldErrors with a translated reason
     */
    /**
     * @param  array<string, int>  $flags  flag => paise, written with a new reversal only
     */
    private function writeReversal(User|Device $actor, Company $company, Voucher $original, string $day, string $reason, bool $postOnFirstOpenDay, string $hash, array $flags = []): Voucher
    {
        $locked = $this->shareLock($company);
        $existing = $this->existing($locked, $original->source_type, $original->source_id, 'reverse');

        if ($existing !== null) {
            if (hash_equals($existing->content_hash, $hash)) {
                return $existing;
            }

            throw new InvalidArgumentException((string) __('This voucher was reversed already, by :number.', ['number' => $existing->number]));
        }

        if ($day < $original->posting_date->toDateString()) {
            throw FieldErrors::of('date', (string) __('Choose a day on or after the day the voucher was posted.'));
        }

        $refusals = new Refusals;
        $posting = $refusals->check('date', fn (): array => $this->postingDay($locked, $this->years->years($locked), $day, $postOnFirstOpenDay));
        $refusals->throwIfAny();
        [$postingDate, $year] = $posting ?? throw new LogicException('No posting day.');

        $lines = array_values(array_map(fn (VoucherLine $line): DraftLine => (new DraftLine(
            $line->account_id,
            $line->debit_paise,
            $line->credit_paise,
            $line->party_id,
            $line->tax_rate,
            $line->supply_type,
            $line->supply_to,
            $line->place_of_supply,
        ))->reversed(), $original->lines()->get()->all()));

        $reversal = $this->write($locked, $year, $actor instanceof User ? $actor : null, $actor instanceof User ? Actor::user($actor->id) : Actor::device($actor->id), $hash, [
            'kind' => 'reversal',
            'document_date' => $day,
            'posting_date' => $postingDate,
            'narration' => $reason,
            'source_type' => $original->source_type,
            'source_id' => $original->source_id,
            'action' => 'reverse',
            'reverses_voucher_id' => $original->id,
        ], $lines, $original, $this->reversedMoves($original));

        if ($reversal instanceof Voucher) {
            $this->writeFlags($reversal, array_map(fn (string $flag, int $paise): array => ['flag' => $flag, 'variant_id' => null, 'branch_id' => null, 'amount_paise' => $paise], array_keys($flags), array_values($flags)));
        }

        return $reversal instanceof Voucher ? $reversal : throw $reversal;
    }

    /**
     * Posts a saved sales invoice (ADR 0040): its payments, sales by rate,
     * output tax, round-off, and its cost moved from Stock to Cost of goods
     * sold at weighted average, with one move out per variant. Called inside
     * the transaction that saved and numbered the invoice, by the user or
     * device that issued it; the caller has already decided who may bill.
     *
     * A bill dated in a locked period is never refused: it posts on the
     * first open day, reported late, and the owner and Accountants are told.
     * Nothing the caller sends changes the voucher: it is built from the
     * stored invoice, its lines and its payments. Posting it again returns
     * the first voucher.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function postSale(SalesInvoice $invoice, ?User $user, ?Device $device): Voucher
    {
        if ($this->db->connection()->transactionLevel() === 0) {
            throw new LogicException('A sale is posted inside the transaction that saves its invoice.');
        }

        $this->refuseSupport();

        $actor = match (true) {
            $user !== null && $device === null && $invoice->created_by === $user->id => Actor::user($user->id),
            $device !== null && $user === null && $invoice->device_id === $device->id => Actor::device($device->id),
            default => throw new LogicException('A sale is posted by the user or the device that issued its invoice.'),
        };

        $company = Company::query()->findOrFail($invoice->company_id);
        $branch = Branch::query()->findOrFail($invoice->branch_id);

        $result = $this->db->connection()->transaction(function () use ($invoice, $user, $actor, $company, $branch): Voucher|PostingConflict {
            $locked = $this->shareLock($company);
            $existing = $this->existing($locked, 'sales_invoice', $invoice->id, 'post');

            // An invoice never changes, so the same one again is the first posting.
            if ($existing !== null) {
                return $existing;
            }

            $documentDate = $invoice->document_date->toDateString();
            $refusals = new Refusals;
            $day = $refusals->check('document_date', fn (): array => $this->postingDay($locked, $this->years->years($locked), $documentDate, true));
            $refusals->throwIfAny();
            [$postingDate, $year] = $day ?? throw new LogicException('No posting day.');

            $stored = SalesInvoice::query()->with(['lines', 'payments'])->findOrFail($invoice->id);
            $names = ['cash', 'upi_clearing', 'card_clearing', 'customers', 'sales', 'output_cgst', 'output_sgst', 'output_igst', 'output_cess', 'round_off', 'cost_of_goods_sold', 'stock'];

            // An exchange's new bill, part paid by its credit note (ADR 0041 §7).
            if ($stored->payments->contains('mode', SalesInvoicePayment::EXCHANGE)) {
                $names[] = 'exchange_clearing';
            }

            $keys = $this->systemAccounts($locked, $names);
            [$moves, $cost, $uncosted] = $this->saleCost($locked, $branch, $stored, $postingDate, $actor);
            $lines = self::nonZero($this->saleLines($stored, $keys, $cost));
            $narration = self::saleNarration($stored);
            $draft = new VoucherDraft('sale', 'sales_invoice', $stored->id, $documentDate, $lines, $narration, true, $moves);

            $voucher = $this->write($locked, $year, $user, $actor, $draft->hash(), [
                'kind' => 'sale',
                'document_date' => $documentDate,
                'posting_date' => $postingDate,
                'narration' => $narration,
                'source_type' => 'sales_invoice',
                'source_id' => $stored->id,
                'action' => 'post',
                'reverses_voucher_id' => null,
            ], $lines, null, $moves, [], $stored->number);

            if (! $voucher instanceof Voucher || ! $voucher->wasRecentlyCreated) {
                return $voucher;
            }

            $flags = array_map(fn (string $variantId): array => [
                'flag' => VoucherFlag::SOLD_WITHOUT_COST,
                'variant_id' => $variantId,
                'branch_id' => $branch->id,
                'amount_paise' => null,
            ], $uncosted);
            $over = $this->overCreditLimit($locked, $stored, $keys['customers']);

            if ($over !== null) {
                $flags[] = ['flag' => VoucherFlag::OVER_CREDIT_LIMIT, 'variant_id' => null, 'branch_id' => null, 'amount_paise' => $over];
            }

            array_push($flags, ...self::deviceBillFlags($stored));
            $this->writeFlags($voucher, $flags);

            if ($over !== null) {
                // Those who approve sales beyond a cashier's limits at the
                // branch hear of it; the customer goes by ID, never by name.
                $this->notices->toHoldersAt(Notices::SALES_OVER_CREDIT_LIMIT, 'sales.approve', $branch, [
                    // Links to the bill's view for those who may see bills (S8).
                    'invoice_id' => $stored->id,
                    'number' => $stored->number,
                    'company' => $locked->name,
                    'party_id' => $stored->party_id,
                    'over_paise' => $over,
                ]);
            }

            if ($voucher->reported_late) {
                $this->notices->toOwnerAndAccountants(Notices::SALES_REPORTED_LATE, [
                    'invoice_id' => $stored->id,
                    'number' => $stored->number,
                    'company' => $locked->name,
                    'document_date' => $documentDate,
                    // The tax period the bill belongs to: the month of its own date.
                    'period' => substr($documentDate, 0, 7),
                    'posting_date' => $postingDate,
                ]);
            }

            return $voucher;
        });

        return $result instanceof PostingConflict ? throw $result : $result;
    }

    /**
     * A counter app's bill (ADR 0044), from what was stored: figures_differ
     * when its device_bill_figures row exists, with the difference; and
     * cash_receipt_limit when it took ₹2,00,000 or more in cash (IncomeTaxSections::CASH_RECEIVED),
     * which the web counter refuses but a printed bill never is.
     *
     * @return list<array{flag: string, variant_id: null, branch_id: null, amount_paise: int}>
     */
    private static function deviceBillFlags(SalesInvoice $stored): array
    {
        if ($stored->device_id === null) {
            return [];
        }

        $flags = [];
        $difference = DeviceBillFigures::query()->where('invoice_id', $stored->id)->value('difference_paise');

        if (is_numeric($difference) && (int) $difference > 0) {
            $flags[] = ['flag' => VoucherFlag::FIGURES_DIFFER, 'variant_id' => null, 'branch_id' => null, 'amount_paise' => (int) $difference];
        }

        $cash = (int) $stored->payments->where('mode', 'cash')->sum('amount_paise');

        if ($cash >= CashReceiptLimit::LIMIT_PAISE) {
            $flags[] = ['flag' => VoucherFlag::CASH_RECEIPT_LIMIT, 'variant_id' => null, 'branch_id' => null, 'amount_paise' => $cash];
        }

        return $flags;
    }

    /**
     * Posts a saved credit note (ADR 0041): Sales returns split as the sale
     * was (by kind and rate, B2B or B2C, the invoice's place of supply),
     * output tax back by rate on a note that reduces GST, round-off, the
     * refunds by mode, and the stock back at the sale's own cost: Dr Stock,
     * Cr Cost of goods sold, into the returning branch's main godown. Called
     * inside the transaction that saved and numbered the note, by the user
     * or device that issued it.
     *
     * A financial credit note (after the s.34(2) cutoff) posts its whole
     * refund to Sales returns and no tax; it and a note against a bill of
     * supply are flagged gst_not_reduced, a GST note to a registered buyer
     * itc_reversal_pending. Never refused for a locked period: it posts on
     * the first open day, reported late, as a sale does. Posting it again
     * returns the first voucher.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function postReturn(SalesCreditNote $note, ?User $user, ?Device $device): Voucher
    {
        if ($this->db->connection()->transactionLevel() === 0) {
            throw new LogicException('A credit note is posted inside the transaction that saves it.');
        }

        $this->refuseSupport();

        $actor = match (true) {
            $user !== null && $device === null && $note->created_by === $user->id => Actor::user($user->id),
            $device !== null && $user === null && $note->device_id === $device->id => Actor::device($device->id),
            default => throw new LogicException('A credit note is posted by the user or the device that issued it.'),
        };

        $company = Company::query()->findOrFail($note->company_id);
        $branch = Branch::query()->findOrFail($note->branch_id);

        $result = $this->db->connection()->transaction(function () use ($note, $user, $actor, $company, $branch): Voucher|PostingConflict {
            $locked = $this->shareLock($company);
            $existing = $this->existing($locked, 'sales_credit_note', $note->id, 'post');

            // A credit note never changes, so the same one again is the first posting.
            if ($existing !== null) {
                return $existing;
            }

            $documentDate = $note->document_date->toDateString();
            $refusals = new Refusals;
            $day = $refusals->check('document_date', fn (): array => $this->postingDay($locked, $this->years->years($locked), $documentDate, true));
            $refusals->throwIfAny();
            [$postingDate, $year] = $day ?? throw new LogicException('No posting day.');

            $stored = SalesCreditNote::query()->with(['lines', 'refunds', 'invoice:id,number'])->findOrFail($note->id);
            $names = ['cash', 'upi_clearing', 'card_clearing', 'customers', 'sales_returns', 'output_cgst', 'output_sgst', 'output_igst', 'output_cess', 'round_off', 'cost_of_goods_sold', 'stock'];

            if ($stored->refunds->contains('mode', SalesInvoicePayment::EXCHANGE)) {
                $names[] = 'exchange_clearing';
            }

            $keys = $this->systemAccounts($locked, $names);
            $moves = $this->returnedMoves($locked, $branch, $stored, $actor);
            $stocked = array_sum(array_map(fn (StockDraftLine $move): int => $move->valuePaise, $moves));
            $lines = self::nonZero($this->returnLines($stored, $keys, $stocked));
            $narration = self::returnNarration($stored);
            $draft = new VoucherDraft('sale_return', 'sales_credit_note', $stored->id, $documentDate, $lines, $narration, true, $moves);

            $voucher = $this->write($locked, $year, $user, $actor, $draft->hash(), [
                'kind' => 'sale_return',
                'document_date' => $documentDate,
                'posting_date' => $postingDate,
                'narration' => $narration,
                'source_type' => 'sales_credit_note',
                'source_id' => $stored->id,
                'action' => 'post',
                'reverses_voucher_id' => null,
            ], $lines, null, $moves, [], $stored->number);

            if (! $voucher instanceof Voucher || ! $voucher->wasRecentlyCreated) {
                return $voucher;
            }

            $flags = [];

            if (! $stored->gst_reduced) {
                $flags[] = ['flag' => VoucherFlag::GST_NOT_REDUCED, 'variant_id' => null, 'branch_id' => null, 'amount_paise' => null];
            }

            if ($stored->awaits_recipient_reversal) {
                $flags[] = ['flag' => VoucherFlag::ITC_REVERSAL_PENDING, 'variant_id' => null, 'branch_id' => null, 'amount_paise' => null];
            }

            // A counter's note whose figures the server works out otherwise (ADR 0044 amendment).
            $difference = $stored->device_id === null ? null : DeviceBillFigures::query()->where('credit_note_id', $stored->id)->value('difference_paise');

            if (is_numeric($difference) && (int) $difference > 0) {
                $flags[] = ['flag' => VoucherFlag::FIGURES_DIFFER, 'variant_id' => null, 'branch_id' => null, 'amount_paise' => (int) $difference];
            }

            $this->writeFlags($voucher, $flags);
            $this->flagCorrections($voucher, $branch, $moves);

            if ($voucher->reported_late) {
                $this->notices->toOwnerAndAccountants(Notices::SALES_RETURN_REPORTED_LATE, [
                    'credit_note_id' => $stored->id,
                    'number' => $stored->number,
                    'company' => $locked->name,
                    'document_date' => $documentDate,
                    'period' => substr($documentDate, 0, 7),
                    'posting_date' => $postingDate,
                ]);
            }

            return $voucher;
        });

        return $result instanceof PostingConflict ? throw $result : $result;
    }

    /**
     * Posts a shift's cash counted short or over (ADR 0042 §4): Cash short
     * or over against Cash, dated the day the shift closed, numbered in
     * the company's CD series. Called in the transaction that makes the
     * close final (at the close within the tolerance, else at approval),
     * by the user who did. A locked day posts on the first open day,
     * reported late. The same shift again returns its first voucher.
     *
     * Float, safe drops and change from the safe stay in the one Cash
     * account and are never posted (option A).
     *
     * A device shift's difference (S7b-3a) posts with its device as actor,
     * once the shift's bills and notes have posted or been decided.
     *
     * @param  int  $differencePaise  counted less expected: below nil is short
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function postShiftDifference(CounterShift $shift, int $differencePaise, string $closedOn, User|Device $by): Voucher
    {
        if ($this->db->connection()->transactionLevel() === 0) {
            throw new LogicException('A shift\'s difference is posted inside the transaction that closes or approves it.');
        }

        if ($differencePaise === 0 || abs($differencePaise) > self::MAX_PAISE) {
            throw new LogicException('A shift\'s difference is posted only when there is one.');
        }

        $this->refuseSupport();
        $company = Company::query()->findOrFail($shift->company_id);

        if ($by instanceof Device && $shift->device_id !== $by->id) {
            throw new LogicException('A device shift\'s difference is posted by its own device.');
        }

        $user = $by instanceof User ? $by : null;
        $actor = $by instanceof User ? Actor::user($by->id) : Actor::device($by->id);

        $result = $this->db->connection()->transaction(function () use ($shift, $differencePaise, $closedOn, $user, $actor, $company): Voucher|PostingConflict {
            $locked = $this->shareLock($company);
            $existing = $this->existing($locked, 'counter_shift', $shift->id, 'post');

            // A shift's difference is decided once, so the same one again is the first posting.
            if ($existing !== null) {
                return $existing;
            }

            $documentDate = TaxRates::day($closedOn);
            $refusals = new Refusals;
            $day = $refusals->check('document_date', fn (): array => $this->postingDay($locked, $this->years->years($locked), $documentDate, true));
            $refusals->throwIfAny();
            [$postingDate, $year] = $day ?? throw new LogicException('No posting day.');

            $keys = $this->systemAccounts($locked, ['cash', 'cash_short_over']);
            $amount = abs($differencePaise);
            $lines = $differencePaise < 0
                ? [new DraftLine($keys['cash_short_over'], $amount, 0), new DraftLine($keys['cash'], 0, $amount)]
                : [new DraftLine($keys['cash'], $amount, 0), new DraftLine($keys['cash_short_over'], 0, $amount)];
            $counter = (string) Counter::query()->whereKey($shift->counter_id)->value('name');
            $narration = mb_substr($differencePaise < 0
                ? (string) __('Cash short at :counter, counted at the shift’s close', ['counter' => $counter])
                : (string) __('Cash over at :counter, counted at the shift’s close', ['counter' => $counter]), 0, self::NARRATION_MAX);
            $draft = new VoucherDraft('shift_difference', 'counter_shift', $shift->id, $documentDate, $lines, $narration, true);

            $voucher = $this->write($locked, $year, $user, $actor, $draft->hash(), [
                'kind' => 'shift_difference',
                'document_date' => $documentDate,
                'posting_date' => $postingDate,
                'narration' => $narration,
                'source_type' => 'counter_shift',
                'source_id' => $shift->id,
                'action' => 'post',
                'reverses_voucher_id' => null,
            ], $lines);

            if ($voucher instanceof Voucher && $voucher->wasRecentlyCreated && $voucher->reported_late) {
                $this->notices->toOwnerAndAccountants(Notices::SHIFT_DIFFERENCE_REPORTED_LATE, [
                    'number' => $voucher->number,
                    'company' => $locked->name,
                    'counter' => $counter,
                    'document_date' => $documentDate,
                    'posting_date' => $postingDate,
                ]);
            }

            return $voucher;
        });

        return $result instanceof PostingConflict ? throw $result : $result;
    }

    /**
     * Posts a pay-out or pay-in from a shift's drawer (ADR 0042 amendment,
     * S5-2), keyed by the move's UUID: the owner's drawings (Dr Owner's
     * drawings, Cr Cash), the owner's cash in (Dr Cash, Cr Owner's
     * capital), or a petty expense (Dr $accountId, Cr Cash, at the
     * amount paid: no input tax is claimed). For a company whose owners are
     * directors, the owner's moves post to the director's own loan account,
     * $accountId (OwnerCash; ADR 0044 D2), which must be a director's. Numbered in the company's CP (out) or CR (in)
     * series, dated $documentDate (today unless a counter app recorded the
     * move on another day); a locked day posts on the first open day,
     * reported late. Called in the transaction that records the move, by
     * its recorder (a user, or the shift's own device), or by the Admin who
     * decides a held one; the caller decides who may. $flags (flag =>
     * amount) are written with the voucher.
     *
     * @param  'owner_drawings'|'owner_capital'|'petty_expense'  $reason
     * @param  array<string, int>  $flags
     *
     * @throws AuthorizationException|FieldErrors with a translated reason
     */
    public function postShiftCashMove(CounterShift $shift, string $moveId, string $reason, int $amountPaise, ?string $accountId, string $narration, User|Device $by, ?string $documentDate = null, array $flags = []): Voucher
    {
        if ($this->db->connection()->transactionLevel() === 0) {
            throw new LogicException('A pay-out is posted inside the transaction that records it.');
        }

        if ($amountPaise < 1 || $amountPaise > self::MAX_PAISE) {
            throw new LogicException('A pay-out is posted only for an amount.');
        }

        $this->refuseSupport();
        $company = Company::query()->findOrFail($shift->company_id);

        if ($by instanceof Device && $shift->device_id !== $by->id) {
            throw new LogicException('A device shift\'s pay-out is posted by its own device.');
        }

        $user = $by instanceof User ? $by : null;
        $actor = $by instanceof User ? Actor::user($by->id) : Actor::device($by->id);

        $result = $this->db->connection()->transaction(function () use ($shift, $moveId, $reason, $amountPaise, $accountId, $narration, $user, $actor, $company, $documentDate, $flags): Voucher|PostingConflict {
            $locked = $this->shareLock($company);
            $existing = $this->existing($locked, 'shift_cash_move', $moveId, 'post');

            if ($existing !== null) {
                return $existing;
            }

            $owner = in_array($reason, ['owner_drawings', 'owner_capital'], true);

            if ($owner && $this->ownerCash->byDirectors($locked)
                && ($accountId === null || ! CompanyDirector::query()->where('company_id', $locked->id)->where('account_id', $accountId)->exists())) {
                throw FieldErrors::of('director_id', (string) __('Choose the director whose loan this is.'));
            }

            $other = $owner && ! $this->ownerCash->byDirectors($locked)
                ? Account::query()->where('company_id', $locked->id)->where('system_key', $this->ownerCash->accountKey($reason))->first()
                : Account::query()->where('company_id', $locked->id)->find($accountId);

            if (! $other instanceof Account || $other->archived_at !== null) {
                throw FieldErrors::of('reason', $other instanceof Account
                    ? (string) __('The account “:name” is archived. Restore it, or choose another.', ['name' => $other->shownName()])
                    : (string) __('This account isn’t in the company’s chart of accounts.'));
            }

            $documentDate = $documentDate === null ? TaxRates::today()->toDateString() : TaxRates::day($documentDate);
            $refusals = new Refusals;
            $day = $refusals->check('reason', fn (): array => $this->postingDay($locked, $this->years->years($locked), $documentDate, true));
            $refusals->throwIfAny();
            [$postingDate, $year] = $day ?? throw new LogicException('No posting day.');

            $cash = $this->systemAccounts($locked, ['cash'])['cash'];
            $in = $reason === 'owner_capital';
            $lines = $in
                ? [new DraftLine($cash, $amountPaise, 0), new DraftLine($other->id, 0, $amountPaise)]
                : [new DraftLine($other->id, $amountPaise, 0), new DraftLine($cash, 0, $amountPaise)];
            $kind = $in ? 'cash_receipt' : 'cash_payment';
            $narration = mb_substr($narration, 0, self::NARRATION_MAX);
            $draft = new VoucherDraft($kind, 'shift_cash_move', $moveId, $documentDate, $lines, $narration, true);

            $voucher = $this->write($locked, $year, $user, $actor, $draft->hash(), [
                'kind' => $kind,
                'document_date' => $documentDate,
                'posting_date' => $postingDate,
                'narration' => $narration,
                'source_type' => 'shift_cash_move',
                'source_id' => $moveId,
                'action' => 'post',
                'reverses_voucher_id' => null,
            ], $lines);

            if ($voucher instanceof Voucher) {
                $this->writeFlags($voucher, array_map(fn (string $flag, int $paise): array => ['flag' => $flag, 'variant_id' => null, 'branch_id' => null, 'amount_paise' => $paise], array_keys($flags), array_values($flags)));
            }

            if ($voucher instanceof Voucher && $voucher->wasRecentlyCreated && $voucher->reported_late) {
                $this->notices->toOwnerAndAccountants(Notices::SHIFT_PAY_REPORTED_LATE, [
                    'number' => $voucher->number,
                    'company' => $locked->name,
                    'counter' => (string) Counter::query()->whereKey($shift->counter_id)->value('name'),
                    'document_date' => $documentDate,
                    'posting_date' => $postingDate,
                ]);
            }

            return $voucher;
        });

        return $result instanceof PostingConflict ? throw $result : $result;
    }

    /**
     * Undoes a pay-out or pay-in while its shift is open (S5-2): the mirror
     * image of its voucher, dated today. The caller decides who may: the
     * same right that recorded it, at the counter. $flags (flag => paise)
     * go on the reversal, such as a director's account it leaves in debit.
     *
     * @param  array<string, int>  $flags
     *
     * @throws AuthorizationException|FieldErrors|InvalidArgumentException with a translated reason
     */
    public function reverseShiftCashMove(Voucher $original, string $reason, User|Device $by, array $flags = []): Voucher
    {
        if ($this->db->connection()->transactionLevel() === 0) {
            throw new LogicException('A pay-out is undone inside the transaction that records its correction.');
        }

        if (! in_array($original->kind, ['cash_payment', 'cash_receipt'], true)) {
            throw new LogicException('Only a pay-out or pay-in is undone at its shift.');
        }

        $this->refuseSupport();
        $company = Company::query()->findOrFail($original->company_id);
        $day = self::shiftUndoDay($original);
        $reason = mb_substr(trim($reason), 0, self::NARRATION_MAX);
        $hash = hash('sha256', (string) json_encode(['reverses' => $original->id, 'date' => $day, 'reason' => $reason, 'first_open_day' => true], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        return $this->writeReversal($by, $company, $original, $day, $reason, true, $hash, $flags);
    }

    /** The day a pay-out's undo is dated: today, never before the pay-out itself, which may have posted on a later open day. */
    public static function shiftUndoDay(Voucher $original): string
    {
        return max(TaxRates::today()->toDateString(), $original->posting_date->toDateString());
    }

    /**
     * Whether the company has posted anything yet: the day its books begin
     * is fixed from the first posting.
     */
    public static function hasPostings(Company $company): bool
    {
        return Voucher::query()->where('company_id', $company->id)->exists();
    }

    /**
     * An account's balance, debits less credits, in paise.
     */
    public static function balanceOf(Account $account): int
    {
        $row = VoucherLine::query()
            ->where('company_id', $account->company_id)
            ->where('account_id', $account->id)
            ->selectRaw('coalesce(sum(debit_paise), 0) - coalesce(sum(credit_paise), 0) AS balance')
            ->toBase()
            ->first();

        return is_object($row) ? (int) ((array) $row)['balance'] : 0;
    }

    /**
     * @throws AuthorizationException
     */
    private function refuseSupport(): void
    {
        if ($this->support->active()) {
            throw new AuthorizationException((string) __('Support access never posts to the books, whatever write access is approved.'));
        }
    }

    /**
     * Checks that need no database: amounts, sizes and formats.
     *
     * @throws FieldErrors
     */
    private function checkShape(VoucherDraft $draft): void
    {
        $refusals = new Refusals;

        if (preg_match('/^[a-z_]{1,30}$/', $draft->sourceType) !== 1 || ! Str::isUuid($draft->sourceId)) {
            throw new LogicException('A voucher needs a source type and a UUID source ID.');
        }

        if ($draft->kind === 'journal') {
            $refusals->check('document_date', fn (): string => $this->validDay($draft->documentDate, 'document_date'));
        }

        if ($draft->narration !== null && mb_strlen($draft->narration) > self::NARRATION_MAX) {
            $refusals->add('narration', (string) __('Keep the narration to 500 characters.'));
        }

        $least = $draft->kind === 'opening' ? 1 : 2;

        if (count($draft->lines) < $least || count($draft->lines) > self::MAX_LINES) {
            $refusals->add('lines', $draft->kind === 'opening'
                ? (string) __('Enter at least one opening balance, and at most 500.')
                : (string) __('Enter at least two lines, and at most 500.'));
        }

        $debits = 0;
        $credits = 0;
        $badLine = false;

        foreach ($draft->lines as $i => $line) {
            $one = ($line->debitPaise > 0) !== ($line->creditPaise > 0);

            if (! $one || $line->debitPaise < 0 || $line->creditPaise < 0 || max($line->debitPaise, $line->creditPaise) > self::MAX_PAISE) {
                $refusals->add("lines.{$i}.debit", (string) __('Enter a debit or a credit, not both.'));
                $badLine = true;

                continue;
            }

            $debits += $line->debitPaise;
            $credits += $line->creditPaise;

            if ($line->taxRate !== null && (preg_match('/^\d{1,3}(\.\d{1,2})?$/', $line->taxRate) !== 1 || (float) $line->taxRate > 100)) {
                throw new LogicException('A tax rate is a percentage from 0 to 100.');
            }

            if ($line->supplyType !== null && ! in_array($line->supplyType, VoucherLine::SUPPLY_TYPES, true)) {
                throw new LogicException("Unknown supply type [{$line->supplyType}].");
            }

            if ($line->supplyTo !== null && ! in_array($line->supplyTo, VoucherLine::SUPPLY_TO, true)) {
                throw new LogicException("Unknown supply [{$line->supplyTo}].");
            }

            if ($line->placeOfSupply !== null && preg_match('/^\d{2}$/', $line->placeOfSupply) !== 1) {
                throw new LogicException('A place of supply is a two-digit state code.');
            }
        }

        if ($draft->kind === 'journal' && $debits !== $credits && ! $badLine && ! $refusals->has('lines')) {
            $refusals->add('lines', (string) __('Debits and credits must be equal. They differ by ₹:amount.', [
                'amount' => Rupees::fromPaise(abs($debits - $credits)),
            ]));
        }

        $refusals->throwIfAny();
    }

    /**
     * Opening stock's moves: in, with a value, into a godown; at most as
     * many as a voucher's lines.
     *
     * @throws FieldErrors
     */
    private function checkStockShape(VoucherDraft $draft): void
    {
        if (preg_match('/^[a-z_]{1,30}$/', $draft->sourceType) !== 1 || ! Str::isUuid($draft->sourceId)) {
            throw new LogicException('A voucher needs a source type and a UUID source ID.');
        }

        if ($draft->stockLines === [] || count($draft->stockLines) > self::MAX_LINES) {
            throw FieldErrors::of('lines', (string) __('Enter at least one item, and at most 500.'));
        }

        if ($draft->narration !== null && mb_strlen($draft->narration) > self::NARRATION_MAX) {
            throw FieldErrors::of('narration', (string) __('Keep the narration to 500 characters.'));
        }

        foreach ($draft->stockLines as $line) {
            if (! Str::isUuid($line->godownId) || ! Str::isUuid($line->variantId)
                || Decimal::parse($line->quantity, 12, 3) === null || Decimal::isZero($line->quantity)
                || $line->valuePaise <= 0 || $line->valuePaise > self::MAX_PAISE) {
                throw new LogicException('An opening stock move is a quantity above zero, with a value, into a godown.');
            }
        }
    }

    /**
     * A stock adjustment's lines as asked for: each a quantity out (below
     * zero) or in, with the value of a typed rate of the same sign, or 0.
     *
     * @throws FieldErrors
     */
    private function checkAdjustmentShape(VoucherDraft $draft, bool $out): void
    {
        if (preg_match('/^[a-z_]{1,30}$/', $draft->sourceType) !== 1 || ! Str::isUuid($draft->sourceId)) {
            throw new LogicException('A voucher needs a source type and a UUID source ID.');
        }

        $refusals = new Refusals;
        $refusals->check('document_date', fn (): string => $this->validDay($draft->documentDate, 'document_date'));

        if ($draft->stockLines === [] || count($draft->stockLines) > self::MAX_LINES) {
            $refusals->add('lines', (string) __('Enter at least one item, and at most 500.'));
        }

        if ($draft->narration !== null && mb_strlen($draft->narration) > self::NARRATION_MAX) {
            $refusals->add('narration', (string) __('Keep the note to 500 characters.'));
        }

        $refusals->throwIfAny();

        foreach ($draft->stockLines as $line) {
            $size = $out ? (str_starts_with($line->quantity, '-') ? substr($line->quantity, 1) : '') : $line->quantity;

            if (! Str::isUuid($line->godownId) || ! Str::isUuid($line->variantId)
                || Decimal::parse($size, 12, 3) === null || Decimal::isZero($size)
                || ($out ? $line->valuePaise > 0 : $line->valuePaise < 0) || abs($line->valuePaise) > self::MAX_PAISE) {
                throw new LogicException('A stock adjustment line is a quantity out (or in), with a typed value of the same sign or none.');
            }
        }
    }

    /**
     * Holds each godown's stock of each variant the lines move until the
     * commit, so a stock adjustment values from stock nothing else is
     * changing: advisory locks, in a fixed order so two vouchers never wait
     * on each other.
     *
     * @param  list<StockDraftLine>  $lines
     */
    private function holdStock(Company $company, array $lines): void
    {
        $keys = array_values(array_unique(array_map(fn (StockDraftLine $line): string => "{$company->tenant_id}:{$line->godownId}:{$line->variantId}", $lines)));

        if ($keys === []) {
            return;
        }

        sort($keys);
        // Since PostgreSQL 9.6 a volatile function in the select list runs
        // after the ORDER BY, so the locks are taken in this order.
        $this->db->connection()->select(
            'SELECT pg_catalog.pg_advisory_xact_lock(?, pg_catalog.hashtext(k)) FROM pg_catalog.unnest(?::text[]) AS k ORDER BY k',
            [self::STOCK_LOCK_CLASS, '{'.implode(',', $keys).'}'],
        );
    }

    /**
     * A sale's lines, debits first (ADR 0040 §2): a line per payment mode,
     * round-off when the bill rounds down, the cost; then sales per kind
     * and rate, output tax per rate, round-off when it rounds up, and Stock.
     * Lines worth nothing are left for nonZero() to drop.
     *
     * @param  array<string, string>  $keys  system key => account ID
     * @return list<DraftLine>
     */
    private function saleLines(SalesInvoice $invoice, array $keys, int $cost): array
    {
        $supplyTo = $invoice->buyer_gstin !== null ? 'b2b' : 'b2c';
        $place = $invoice->place_of_supply;
        $paid = array_fill_keys(array_keys(self::PAYMENT_ACCOUNTS), 0);

        foreach ($invoice->payments as $payment) {
            /** @var SalesInvoicePayment $payment */
            $paid[$payment->mode] = ($paid[$payment->mode] ?? 0) + $payment->amount_paise;
        }

        $sales = [];
        $taxes = [];

        foreach ($invoice->lines as $line) {
            /** @var SalesInvoiceLine $line */
            $rate = $line->tax_kind === 'taxable' ? Decimal::trim($line->tax_rate) : null;
            $key = $line->tax_kind.'|'.($rate ?? '');
            $sales[$key] = [$line->tax_kind, $rate, ($sales[$key][2] ?? 0) + $line->taxable_paise];

            if ($rate !== null) {
                $taxes[$rate] = [
                    'output_cgst' => ($taxes[$rate]['output_cgst'] ?? 0) + $line->cgst_paise,
                    'output_sgst' => ($taxes[$rate]['output_sgst'] ?? 0) + $line->sgst_paise,
                    'output_igst' => ($taxes[$rate]['output_igst'] ?? 0) + $line->igst_paise,
                    'output_cess' => ($taxes[$rate]['output_cess'] ?? 0) + $line->cess_paise,
                ];
            }
        }

        ksort($sales, SORT_STRING);
        ksort($taxes, SORT_STRING);
        $sold = array_sum(array_column($sales, 2));
        $taxed = array_sum(array_map(fn (array $amounts): int => array_sum($amounts), $taxes));

        // The invoice's own totals, which its database checks hold.
        if ($sold !== $invoice->taxable_paise + $invoice->exempt_paise + $invoice->nil_rated_paise + $invoice->non_gst_paise
            || $taxed !== $invoice->cgst_paise + $invoice->sgst_paise + $invoice->igst_paise + $invoice->cess_paise) {
            throw new LogicException('An invoice’s lines add up to its totals.');
        }

        $lines = [];

        foreach (self::PAYMENT_ACCOUNTS as $mode => $key) {
            if ($paid[$mode] > 0) {
                $lines[] = new DraftLine($keys[$key], $paid[$mode], 0, $mode === 'credit' ? $invoice->party_id : null);
            }
        }

        $lines[] = new DraftLine($keys['round_off'], max(-$invoice->round_off_paise, 0), 0);
        $lines[] = new DraftLine($keys['cost_of_goods_sold'], $cost, 0);

        foreach ($sales as [$kind, $rate, $amount]) {
            $lines[] = new DraftLine($keys['sales'], 0, $amount, null, $rate, $kind, $supplyTo, $place);
        }

        foreach ($taxes as $rate => $amounts) {
            foreach ($amounts as $key => $amount) {
                $lines[] = new DraftLine($keys[$key], 0, $amount, null, (string) $rate, 'taxable', $supplyTo, $place);
            }
        }

        $lines[] = new DraftLine($keys['round_off'], 0, max($invoice->round_off_paise, 0));
        $lines[] = new DraftLine($keys['stock'], 0, $cost);

        return $lines;
    }

    /**
     * A credit note's lines, debits first (ADR 0041 §3): Sales returns per
     * kind and rate, as the sale's (B2B or B2C, its place of supply);
     * output tax back per rate; round-off when the refund rounds up; the
     * stock back. Then the refunds by mode, round-off when it rounds down,
     * and Cost of goods sold. Lines worth nothing are left for nonZero().
     *
     * @param  array<string, string>  $keys  system key => account ID
     * @return list<DraftLine>
     */
    private function returnLines(SalesCreditNote $note, array $keys, int $stocked): array
    {
        $supplyTo = $note->buyer_gstin !== null ? 'b2b' : 'b2c';
        $place = $note->place_of_supply;
        $returns = [];
        $taxes = [];

        foreach ($note->lines as $line) {
            /** @var SalesCreditNoteLine $line */
            $rate = $line->tax_kind === 'taxable' ? Decimal::trim($line->tax_rate) : null;
            $key = $line->tax_kind.'|'.($rate ?? '');
            $returns[$key] = [$line->tax_kind, $rate, ($returns[$key][2] ?? 0) + $line->taxable_paise];

            if ($rate !== null && $note->gst_reduced) {
                $taxes[$rate] = [
                    'output_cgst' => ($taxes[$rate]['output_cgst'] ?? 0) + $line->cgst_paise,
                    'output_sgst' => ($taxes[$rate]['output_sgst'] ?? 0) + $line->sgst_paise,
                    'output_igst' => ($taxes[$rate]['output_igst'] ?? 0) + $line->igst_paise,
                    'output_cess' => ($taxes[$rate]['output_cess'] ?? 0) + $line->cess_paise,
                ];
            }
        }

        ksort($returns, SORT_STRING);
        ksort($taxes, SORT_STRING);
        $credited = array_sum(array_column($returns, 2));
        $taxed = array_sum(array_map(fn (array $amounts): int => array_sum($amounts), $taxes));

        // The note's own totals, which its database checks hold.
        if ($credited !== $note->taxable_paise + $note->exempt_paise + $note->nil_rated_paise + $note->non_gst_paise
            || $taxed !== $note->cgst_paise + $note->sgst_paise + $note->igst_paise + $note->cess_paise) {
            throw new LogicException('A credit note’s lines add up to its totals.');
        }

        $refunded = array_fill_keys(array_keys(self::REFUND_ACCOUNTS), 0);

        foreach ($note->refunds as $refund) {
            /** @var SalesCreditNoteRefund $refund */
            $refunded[$refund->mode] += $refund->amount_paise;
        }

        $lines = [];

        foreach ($returns as [$kind, $rate, $amount]) {
            $lines[] = new DraftLine($keys['sales_returns'], $amount, 0, null, $rate, $kind, $supplyTo, $place);
        }

        foreach ($taxes as $rate => $amounts) {
            foreach ($amounts as $key => $amount) {
                $lines[] = new DraftLine($keys[$key], $amount, 0, null, (string) $rate, 'taxable', $supplyTo, $place);
            }
        }

        $lines[] = new DraftLine($keys['round_off'], max($note->round_off_paise, 0), 0);
        $lines[] = new DraftLine($keys['stock'], $stocked, 0);

        foreach (self::REFUND_ACCOUNTS as $mode => $key) {
            if ($refunded[$mode] > 0) {
                $lines[] = new DraftLine($keys[$key], 0, $refunded[$mode], $mode === 'credit' ? $note->party_id : null);
            }
        }

        $lines[] = new DraftLine($keys['round_off'], 0, max(-$note->round_off_paise, 0));
        // What the stock came back at, less any hole it filled below zero
        // (ADR 0040 §5): the correction stays in Cost of goods sold.
        $lines[] = new DraftLine($keys['cost_of_goods_sold'], 0, $stocked);

        return $lines;
    }

    /**
     * A credit note's narration: its counter, the bill it credits and how
     * it was refunded, "Web counter 1 · Return of WEB1/2627/00005 · Cash
     * ₹759", in the language of whoever posts it.
     */
    private static function returnNarration(SalesCreditNote $note): string
    {
        $counter = (string) Counter::query()->whereKey($note->counter_id)->value('name');
        $refunds = $note->refunds->map(fn (SalesCreditNoteRefund $refund): string => (string) __(':mode ₹:amount', [
            'mode' => match ($refund->mode) {
                'cash' => (string) __('Cash'),
                'upi' => (string) __('UPI'),
                'card' => (string) __('Card'),
                'credit' => (string) __('Credit'),
                'exchange' => (string) __('Exchange'),
                default => $refund->mode,
            },
            'amount' => Rupees::shown($refund->amount_paise),
        ]))->implode(', ');
        $invoice = $note->invoice->number;

        return mb_substr($refunds === ''
            ? (string) __(':counter · Return of :invoice', ['counter' => $counter, 'invoice' => $invoice])
            : (string) __(':counter · Return of :invoice · :refunds', ['counter' => $counter, 'invoice' => $invoice, 'refunds' => $refunds]), 0, self::NARRATION_MAX);
    }

    /**
     * A credit note's stock moves (ADR 0041 §5): one into the returning
     * branch's main godown per variant of goods that came back, at the
     * cost the note saved (the sale's own), meeting any hole below zero as
     * every move in does (ADR 0040 §5).
     *
     * @return list<StockDraftLine>
     */
    private function returnedMoves(Company $company, Branch $branch, SalesCreditNote $note, Actor $actor): array
    {
        $kinds = Item::query()->whereIn('id', $note->lines->pluck('item_id')->unique()->values()->all())->pluck('kind', 'id');
        $back = [];

        foreach ($note->lines as $line) {
            /** @var SalesCreditNoteLine $line */
            $milli = Quantity::toMilli($line->base_quantity);

            if ($milli === 0 || $kinds[$line->item_id] !== 'goods') {
                continue;
            }

            $back[$line->variant_id] = [($back[$line->variant_id][0] ?? 0) + $milli, ($back[$line->variant_id][1] ?? 0) + $line->cost_paise];
        }

        if ($back === []) {
            return [];
        }

        $godown = $this->godowns->main($branch, $actor);
        $lines = [];

        foreach ($back as $variantId => [$milli, $cost]) {
            $lines[] = new StockDraftLine($godown->id, (string) $variantId, Quantity::fromMilli($milli), $cost, [
                'quantity' => Quantity::fromMilli($milli),
                'pack_id' => null,
                'rate' => 'sale',
            ]);
        }

        return $this->fillingHoles($company, $branch, $lines);
    }

    /**
     * A sale's narration: its counter and how it was paid, "Web counter 1 ·
     * Cash ₹439, UPI ₹500", in the language of whoever posts it (like an
     * import's). One query, for the counter's name.
     */
    private static function saleNarration(SalesInvoice $invoice): string
    {
        $counter = (string) Counter::query()->whereKey($invoice->counter_id)->value('name');
        $modes = [
            'cash' => (string) __('Cash'),
            'upi' => (string) __('UPI'),
            'card' => (string) __('Card'),
            'credit' => (string) __('Credit'),
        ];
        $paid = $invoice->payments->map(fn (SalesInvoicePayment $payment): string => (string) __(':mode ₹:amount', [
            'mode' => $modes[$payment->mode] ?? $payment->mode,
            'amount' => Rupees::shown($payment->amount_paise),
        ]))->implode(', ');

        return mb_substr((string) __(':counter · :payments', ['counter' => $counter, 'payments' => $paid]), 0, self::NARRATION_MAX);
    }

    /**
     * A sale's stock moves (ADR 0040 §4): one out of the branch's main
     * godown per variant of goods, in the base unit, valued at the weighted
     * average on the posting date, else the saved cost, else nil (sold
     * without a cost). The stock is held first, as for adjustments.
     *
     * @return array{0: list<StockDraftLine>, 1: int, 2: list<string>} the moves, their cost, and the variants sold without one
     */
    private function saleCost(Company $company, Branch $branch, SalesInvoice $invoice, string $postingDate, Actor $actor): array
    {
        $kinds = Item::query()->whereIn('id', $invoice->lines->pluck('item_id')->unique()->values()->all())->pluck('kind', 'id');
        $milli = [];

        foreach ($invoice->lines as $line) {
            /** @var SalesInvoiceLine $line */
            if ($kinds[$line->item_id] !== 'goods') {
                continue;
            }

            $milli[$line->variant_id] = ($milli[$line->variant_id] ?? 0)
                + Ratio::halfUp(Decimal::scaled($line->quantity, 3), Decimal::scaled($line->factor, 3), 1000);
        }

        if ($milli === []) {
            return [[], 0, []];
        }

        $godown = $this->godowns->main($branch, $actor);
        $asked = array_map(fn (string $variantId): StockDraftLine => new StockDraftLine($godown->id, $variantId, Quantity::fromMilli(-$milli[$variantId]), 0), array_keys($milli));
        $this->holdStock($company, $asked);

        $costs = ItemVariant::query()->whereIn('id', array_keys($milli))->pluck('cost_paise', 'id');
        $positions = [];

        foreach ($this->ledger->onHandAt(array_keys($milli), [$branch], $postingDate) as $row) {
            $positions[$row['variant_id']] = [$row['quantity'], $row['value_paise']];
        }

        $moves = [];
        $cost = 0;
        $uncosted = [];

        foreach ($milli as $variantId => $quantity) {
            [$onHand, $value] = $positions[$variantId] ?? [0, 0];
            $saved = $costs[$variantId] ?? null;
            $found = AdjustmentValue::of(true, $onHand, $value, $quantity, $saved === null ? null : (int) $saved);

            if ($found === null) {
                $uncosted[] = $variantId;
            }

            $paise = $found[0] ?? 0;
            $cost += $paise;
            $moves[] = new StockDraftLine($godown->id, $variantId, Quantity::fromMilli(-$quantity), -$paise, [
                'quantity' => Quantity::fromMilli($quantity),
                'pack_id' => null,
                'rate' => $found[1] ?? 'none',
            ]);
        }

        if ($cost > self::MAX_PAISE) {
            throw new LogicException('A sale’s cost fits in one voucher.');
        }

        return [$moves, $cost, $uncosted];
    }

    /**
     * How far a credit sale took its customer over their credit limit, once
     * posted, or null: never refused, only flagged (the counter enforces the
     * limit, ADR 0040 §3). One query on the party's lines.
     */
    private function overCreditLimit(Company $company, SalesInvoice $invoice, string $customersId): ?int
    {
        $credit = (int) $invoice->payments->where('mode', 'credit')->sum('amount_paise');

        if ($credit === 0 || $invoice->party_id === null) {
            return null;
        }

        $limit = Party::query()->whereKey($invoice->party_id)->value('credit_limit_paise');

        if ($limit === null) {
            return null;
        }

        $row = VoucherLine::query()
            ->where('company_id', $company->id)
            ->where('party_id', $invoice->party_id)
            ->where('account_id', $customersId)
            ->selectRaw('coalesce(sum(debit_paise), 0) - coalesce(sum(credit_paise), 0) AS balance')
            ->toBase()
            ->first();
        $balance = is_object($row) ? (int) ((array) $row)['balance'] : 0;

        return $balance > (int) $limit ? $balance - (int) $limit : null;
    }

    /**
     * Opening stock's moves, meeting every move posted so far at the branch
     * (ADR 0040 §5): a line that fills a hole below zero is worth its value
     * less the correction, which goes to Cost of goods sold. Two lines of
     * one variant: the second meets what the first leaves. The stock is
     * held first.
     *
     * @param  list<StockDraftLine>  $lines
     * @return list<StockDraftLine>
     */
    private function fillingHoles(Company $company, Branch $branch, array $lines): array
    {
        $this->holdStock($company, $lines);
        $variantIds = array_values(array_unique(array_map(fn (StockDraftLine $line): string => $line->variantId, $lines)));
        $positions = [];

        foreach ($this->ledger->onHandAt($variantIds, [$branch], self::EVERY_MOVE) as $row) {
            $positions[$row['variant_id']] = [$row['quantity'], $row['value_paise']];
        }

        $moves = [];

        foreach ($lines as $line) {
            [$quantity, $value] = $positions[$line->variantId] ?? [0, 0];
            $milli = Decimal::scaled(ltrim($line->quantity, '-'), 3);
            $correction = AdjustmentValue::holeCorrection($quantity, $value, $milli, $line->valuePaise);
            $moves[] = new StockDraftLine($line->godownId, $line->variantId, $line->quantity, $line->valuePaise - $correction, $line->entered, $correction);
            $positions[$line->variantId] = [$quantity + $milli, $value + $line->valuePaise - $correction];
        }

        return $moves;
    }

    /**
     * Flags each variant whose move in corrected the cost of sales, with
     * the amount (ADR 0040 §6).
     *
     * @param  list<StockDraftLine>  $moves
     */
    private function flagCorrections(Voucher $voucher, Branch $branch, array $moves): void
    {
        $corrected = [];

        foreach ($moves as $move) {
            $corrected[$move->variantId] = ($corrected[$move->variantId] ?? 0) + $move->costOfSalesPaise;
        }

        $flags = [];

        foreach ($corrected as $variantId => $amount) {
            if ($amount !== 0) {
                $flags[] = ['flag' => VoucherFlag::COST_CORRECTED, 'variant_id' => (string) $variantId, 'branch_id' => $branch->id, 'amount_paise' => $amount];
            }
        }

        $this->writeFlags($voucher, $flags);
    }

    /**
     * Writes a new voucher's flags, never a voucher found already posted.
     *
     * @param  list<array{flag: string, variant_id: string|null, branch_id: string|null, amount_paise: int|null}>  $flags
     */
    private function writeFlags(Voucher $voucher, array $flags): void
    {
        if ($flags === [] || ! $voucher->wasRecentlyCreated) {
            return;
        }

        $now = CarbonImmutable::now();

        VoucherFlag::query()->insert(array_map(fn (array $flag): array => [
            'id' => (string) Str::uuid7(),
            'tenant_id' => $voucher->tenant_id,
            'voucher_id' => $voucher->id,
            ...$flag,
            'created_at' => $now,
            'updated_at' => $now,
        ], $flags));
    }

    /**
     * The company's built-in accounts by key: one query.
     *
     * @param  list<string>  $keys
     * @return array<string, string> system key => account ID
     */
    private function systemAccounts(Company $company, array $keys): array
    {
        $found = Account::query()->where('company_id', $company->id)->whereIn('system_key', $keys)->pluck('id', 'system_key');
        $accounts = [];

        foreach ($keys as $key) {
            $accounts[$key] = (string) ($found[$key] ?? throw new LogicException("The {$key} account is missing."));
        }

        return $accounts;
    }

    /**
     * Lines worth something: a voucher has no line of nil.
     *
     * @param  list<DraftLine>  $lines
     * @return list<DraftLine>
     */
    private static function nonZero(array $lines): array
    {
        return array_values(array_filter($lines, fn (DraftLine $line): bool => $line->debitPaise > 0 || $line->creditPaise > 0));
    }

    /**
     * The original's stock moves, the other way.
     *
     * @return list<StockDraftLine>
     */
    private function reversedMoves(Voucher $original): array
    {
        return array_values(array_map(
            fn (StockMove $move): StockDraftLine => (new StockDraftLine($move->godown_id, $move->variant_id, self::signed($move->quantity), $move->value_paise))->reversed(),
            $original->stockMoves()->get()->all(),
        ));
    }

    /** "12.500" or "-3.000" from the database, canonical with its sign. */
    private static function signed(string $stored): string
    {
        return str_starts_with($stored, '-') ? '-'.Decimal::trim(substr($stored, 1)) : Decimal::trim($stored);
    }

    /**
     * Opening balances: assets and liabilities only, and never the opening
     * difference account itself, which takes whatever doesn't balance.
     *
     * @param  list<DraftLine>  $lines
     * @return list<DraftLine>
     */
    private function withOpeningDifference(Company $company, array $lines, Refusals $refusals): array
    {
        $difference = Account::query()->where('company_id', $company->id)->where('system_key', 'opening_difference')->first()
            ?? throw new LogicException('The opening difference account is missing.');

        $net = 0;

        foreach ($lines as $i => $line) {
            if ($line->accountId === $difference->id) {
                $refusals->add("lines.{$i}.account_id", (string) __('The opening difference is worked out for you. Choose another account.'));
            }

            $net += $line->debitPaise - $line->creditPaise;
        }

        if ($net === 0) {
            return $lines;
        }

        return [...$lines, new DraftLine($difference->id, $net < 0 ? -$net : 0, $net > 0 ? $net : 0)];
    }

    /**
     * The company's accounts the lines name, with their groups: one query.
     *
     * @param  list<DraftLine>  $lines
     * @return Collection<string, Account>
     */
    private function accounts(Company $company, array $lines): Collection
    {
        $ids = array_values(array_unique(array_filter(
            array_map(fn (DraftLine $line): string => $line->accountId, $lines),
            fn (string $id): bool => Str::isUuid($id),
        )));

        // FOR SHARE: AccountService::archive waits, then sees these lines in the balance.
        return Account::query()->with('group')->where('company_id', $company->id)->whereIn('id', $ids)->sharedLock()->get()->keyBy('id');
    }

    /**
     * @param  list<DraftLine>  $lines
     * @return Collection<string, Party>
     */
    private function parties(array $lines): Collection
    {
        $ids = array_values(array_unique(array_filter(
            array_map(fn (DraftLine $line): string => (string) $line->partyId, $lines),
            fn (string $id): bool => Str::isUuid($id),
        )));

        if ($ids === []) {
            return new Collection;
        }

        // FOR SHARE: PartyService::anonymise waits, then sees these lines in the balance.
        return Party::query()->whereIn('id', $ids)->sharedLock()->get(['id', 'tenant_id', 'is_customer', 'is_supplier', 'archived_at'])->keyBy('id');
    }

    /**
     * @param  list<DraftLine>  $lines
     * @param  Collection<string, Account>  $accounts
     * @param  Collection<string, Party>  $parties
     */
    private function checkLines(array $lines, Collection $accounts, Collection $parties, bool $opening, Refusals $refusals): void
    {
        foreach ($lines as $i => $line) {
            $account = $accounts->get($line->accountId);

            if (! $account instanceof Account) {
                $refusals->add("lines.{$i}.account_id", (string) __('Choose an account.'));

                continue;
            }

            if ($account->isArchived()) {
                $refusals->add("lines.{$i}.account_id", (string) __('The account “:name” is archived. Restore it, or choose another.', ['name' => $account->shownName()]));
            }

            if ($opening && ! in_array($account->group->nature, ['asset', 'liability'], true)) {
                $refusals->add("lines.{$i}.account_id", (string) __('Opening balances are for assets and liabilities only: income and expenses start each year at zero.'));
            }

            // Stock changes only with the stock ledger, so the two can't disagree (ADR 0032).
            if ($account->system_key === 'stock') {
                $refusals->add("lines.{$i}.account_id", $opening
                    ? (string) __('Opening stock is entered item by item with the stock, not here.')
                    : (string) __('Stock changes only with stock entries, such as opening stock, so the books and the stock agree. Choose another account.'));
            }

            // It takes only what the opening entries leave over; a difference
            // is cleared by correcting them, never by a journal (ADR 0032 §1).
            // Opening balances add it themselves (withOpeningDifference), and
            // reversals mirror an opening entry without these checks.
            // It nets to nil per exchange: a credit note's part set against
            // the new bill, and that bill's part paid by it (ADR 0041 §7).
            if ($account->system_key === 'exchange_clearing') {
                $refusals->add("lines.{$i}.account_id", (string) __('Exchange adjustments changes only with exchanges at the counter. Choose another account.'));
            }

            if (! $opening && $account->system_key === 'opening_difference') {
                $refusals->add("lines.{$i}.account_id", (string) __('Difference in opening balances changes only with opening balances and opening stock. Correct those instead.'));
            }

            $wants = match ($account->system_key) {
                'customers' => 'customer',
                'suppliers' => 'supplier',
                default => null,
            };

            if ($wants === null) {
                if ($line->partyId !== null) {
                    $refusals->add("lines.{$i}.party_id", (string) __('Only lines on Customers or Suppliers name a party.'));
                }

                continue;
            }

            $party = $line->partyId === null ? null : $parties->get($line->partyId);

            if (! $party instanceof Party || $party->isArchived()) {
                $refusals->add("lines.{$i}.party_id", $wants === 'customer' ? (string) __('Choose the customer.') : (string) __('Choose the supplier.'));
            } elseif ($wants === 'customer' && ! $party->is_customer) {
                $refusals->add("lines.{$i}.party_id", (string) __('This party is not a customer. Choose a customer, or mark the party as one.'));
            } elseif ($wants === 'supplier' && ! $party->is_supplier) {
                $refusals->add("lines.{$i}.party_id", (string) __('This party is not a supplier. Choose a supplier, or mark the party as one.'));
            }
        }
    }

    /**
     * The day a document dated $documentDate enters the books, and its
     * year: its own day when that is open; the first open day after the
     * lock when the caller asks for it; otherwise refused.
     *
     * @param  Collection<int, FinancialYear>  $years
     * @return array{0: string, 1: FinancialYear}
     *
     * @throws InvalidArgumentException with a translated reason
     */
    private function postingDay(Company $company, Collection $years, string $documentDate, bool $firstOpenDay): array
    {
        $begin = $this->years->beginOf($years);
        $locked = $company->books_locked_through?->toDateString();

        if ($begin === null || $documentDate < $begin) {
            throw new InvalidArgumentException((string) __('The books begin after this day. Choose the day they begin, or a later one.'));
        }

        $day = $documentDate;

        if ($locked !== null && $day <= $locked) {
            if (! $firstOpenDay) {
                throw new InvalidArgumentException((string) __('The books are locked on this day. Ask an Admin to unlock them, or post it on the first open day.'));
            }

            $day = CarbonImmutable::parse($locked, TaxRates::TIMEZONE)->addDay()->toDateString();
        }

        $on = CarbonImmutable::parse($day, TaxRates::TIMEZONE);

        foreach ($years as $year) {
            if ($year->acceptsPostingsOn($on)) {
                return [$day, $year];
            }
        }

        throw new InvalidArgumentException((string) __('No financial year is open on that day. Open the next year first.'));
    }

    /**
     * Saves the voucher, its lines, its number and its audit entry, inside
     * a savepoint: if the same document was posted meanwhile, the unique
     * key refuses this one and the first is compared instead.
     *
     * @param  array{kind: string, document_date: string, posting_date: string, narration: string|null, source_type: string, source_id: string, action: string, reverses_voucher_id: string|null}  $values
     * @param  list<DraftLine>  $lines
     * @param  list<StockDraftLine>  $stockLines
     * @param  array<string, string|null>  $meta
     * @param  string|null  $number  the document's own number (a sale's is its invoice's); otherwise the next in the kind's company series
     */
    private function write(Company $company, FinancialYear $year, ?User $user, Actor $actor, string $hash, array $values, array $lines, ?Voucher $reverses = null, array $stockLines = [], array $meta = [], ?string $number = null): Voucher|PostingConflict
    {
        $connection = $this->db->connection();

        try {
            return $connection->transaction(function () use ($connection, $company, $year, $user, $actor, $hash, $values, $lines, $reverses, $stockLines, $meta, $number): Voucher {
                // Whatever moves stock waits for a stock adjustment valuing it.
                $this->holdStock($company, $stockLines);
                $now = CarbonImmutable::now();
                $total = array_sum(array_map(fn (DraftLine $line): int => $line->debitPaise, $lines));

                $voucher = (new Voucher)->forceFill([
                    ...$values,
                    'company_id' => $company->id,
                    'financial_year_id' => $year->id,
                    'number' => $number ?? $this->numbers->issueForCompany($company, Voucher::NUMBER_TYPES[$values['kind']], CarbonImmutable::parse($values['posting_date'], TaxRates::TIMEZONE)),
                    'reported_late' => $values['posting_date'] > $values['document_date'],
                    'content_hash' => $hash,
                    'line_count' => count($lines),
                    // Moves added to the voucher later are refused (ADR 0032 §1).
                    'stock_move_count' => count($stockLines),
                    'total_paise' => $total,
                    'posted_by' => $user?->id,
                    'posted_at' => $now,
                ]);
                $voucher->save();

                $rows = [];

                foreach ($lines as $i => $line) {
                    $rows[] = [
                        'id' => (string) Str::uuid7(),
                        'tenant_id' => $company->tenant_id,
                        'company_id' => $company->id,
                        'voucher_id' => $voucher->id,
                        'line_no' => $i + 1,
                        'posting_date' => $values['posting_date'],
                        'account_id' => $line->accountId,
                        'party_id' => $line->partyId,
                        'debit_paise' => $line->debitPaise,
                        'credit_paise' => $line->creditPaise,
                        'tax_rate' => $line->taxRate,
                        'supply_type' => $line->supplyType,
                        'supply_to' => $line->supplyTo,
                        'place_of_supply' => $line->placeOfSupply,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                VoucherLine::query()->insert($rows);

                $moves = [];

                foreach ($stockLines as $i => $line) {
                    $moves[] = [
                        'id' => (string) Str::uuid7(),
                        'tenant_id' => $company->tenant_id,
                        'company_id' => $company->id,
                        'voucher_id' => $voucher->id,
                        'line_no' => $i + 1,
                        'posting_date' => $values['posting_date'],
                        'godown_id' => $line->godownId,
                        'variant_id' => $line->variantId,
                        'quantity' => $line->quantity,
                        'value_paise' => $line->valuePaise,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                if ($moves !== []) {
                    StockMove::query()->insert($moves);
                }

                // The database's own check, now rather than at commit.
                $connection->statement('SET CONSTRAINTS '.self::BALANCE_CHECKS.' IMMEDIATE');
                $connection->statement('SET CONSTRAINTS '.self::BALANCE_CHECKS.' DEFERRED');

                $this->audit->record(
                    $reverses === null ? 'voucher.posted' : 'voucher.reversed',
                    $voucher,
                    null,
                    [
                        'company_id' => $company->id,
                        'number' => $voucher->number,
                        'kind' => $voucher->kind,
                        'document_date' => $values['document_date'],
                        'posting_date' => $values['posting_date'],
                        'reported_late' => $voucher->reported_late,
                        'narration' => $voucher->narration,
                        'total_paise' => $total,
                        'source_type' => $values['source_type'],
                        'source_id' => $values['source_id'],
                        ...($reverses === null ? [] : ['reverses' => $reverses->number]),
                        // Parties by ID only: never a name (ADR 0029).
                        'lines' => array_map(fn (array $row): array => [
                            'account_id' => $row['account_id'],
                            'party_id' => $row['party_id'],
                            'debit_paise' => $row['debit_paise'],
                            'credit_paise' => $row['credit_paise'],
                        ], $rows),
                        // What was typed, and whether the rate was typed or the saved cost.
                        ...($stockLines === [] ? [] : ['stock' => array_map(fn (StockDraftLine $line): array => [
                            'godown_id' => $line->godownId,
                            'variant_id' => $line->variantId,
                            'quantity' => $line->quantity,
                            'value_paise' => $line->valuePaise,
                            ...($line->entered === null ? [] : ['entered' => $line->entered]),
                            ...($line->costOfSalesPaise === 0 ? [] : ['cost_of_sales_paise' => $line->costOfSalesPaise]),
                        ], $stockLines)]),
                        ...($meta === [] ? [] : ['meta' => $meta]),
                    ],
                    RequestContext::fromRequest(request()),
                    $actor,
                );

                return $voucher;
            });
        } catch (UniqueConstraintViolationException $e) {
            $existing = str_contains($e->getMessage(), 'vouchers_source_unique')
                ? $this->existing($company, $values['source_type'], $values['source_id'], $values['action'])
                : null;

            if ($existing === null) {
                throw $e;
            }

            if ($reverses !== null) {
                return hash_equals($existing->content_hash, $hash)
                    ? $existing
                    : throw new InvalidArgumentException((string) __('This voucher was reversed already, by :number.', ['number' => $existing->number]));
            }

            return $this->sentAgain($existing, $hash, $actor);
        }
    }

    /**
     * The same document again: the first posting when the content matches;
     * otherwise a conflict, logged and audited (no party data in either).
     */
    private function sentAgain(Voucher $existing, string $hash, Actor $actor): Voucher|PostingConflict
    {
        if (hash_equals($existing->content_hash, $hash)) {
            return $existing;
        }

        Log::warning('Posting refused: the same document was sent again with different content.', [
            'voucher_id' => $existing->id,
            'source_type' => $existing->source_type,
            'source_id' => $existing->source_id,
        ]);
        $this->audit->record('voucher.repost_refused', $existing, null, [
            'source_type' => $existing->source_type,
            'source_id' => $existing->source_id,
            'content_hash' => $hash,
        ], RequestContext::fromRequest(request()), $actor);

        return new PostingConflict($existing);
    }

    private function existing(Company $company, string $sourceType, string $sourceId, string $action): ?Voucher
    {
        return Voucher::query()
            ->where('company_id', $company->id)
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->where('action', $action)
            ->first();
    }

    /** Held to the commit: the lock (FOR UPDATE in FinancialYears) waits. */
    private function shareLock(Company $company): Company
    {
        return Company::query()->whereKey($company->id)->sharedLock()->firstOrFail();
    }

    private function validDay(string $date, string $field): string
    {
        try {
            return TaxRates::day(trim($date));
        } catch (InvalidArgumentException) {
            throw FieldErrors::of($field, (string) __('Choose a date.'));
        }
    }
}
