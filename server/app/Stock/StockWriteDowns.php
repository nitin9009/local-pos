<?php

declare(strict_types=1);

namespace App\Stock;

use App\Accounting\PostingService;
use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Audit\RequestContext;
use App\Items\ItemAccess;
use App\Masters\DefaultMasters;
use App\Models\Branch;
use App\Models\ItemVariant;
use App\Models\StockWriteDown;
use App\Models\StockWriteDownLine;
use App\Models\User;
use App\Sales\TaxTerms;
use App\Support\FieldErrors;
use App\Support\Ratio;
use App\Support\Refusals;
use App\Support\Rupees;
use App\Tax\TaxRates;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Writes a branch's stock down to net realisable value (ADR 0032
 * amendment of 25 Dec 2026, #121; provisional until the CA confirms).
 *
 *  - stock.adjust at the branch and see_cost_and_margin: without cost,
 *    there is nothing to compare NRV with. Support never writes down.
 *  - offer() lists each variant held on the day whose NRV offered (its
 *    sale price without GST, less the selling cost typed) is below its
 *    value there; the page may change each NRV.
 *  - post() works every figure out again under the stock's lock, refuses
 *    a line whose NRV isn't below cost or would leave the stock worth
 *    nothing (that is a write-off), and posts through PostingService: the
 *    write-down dated the day, and for a backdated run the departed
 *    units' share back from Cost of goods sold dated today. The run, its
 *    lines and its audit entry are written in the same transaction.
 */
final readonly class StockWriteDowns
{
    /** The variants held at a branch that one offer looks at. */
    public const SCAN_LIMIT = 5000;

    public function __construct(
        private PostingService $posting,
        private StockAccess $access,
        private ItemAccess $items,
        private Godowns $godowns,
        private StockLedger $ledger,
        private TaxRates $taxRates,
        private AuditLogger $audit,
        private DatabaseManager $db,
    ) {}

    /**
     * Whether $user may write stock down at $branch.
     */
    public function may(User $user, Branch $branch): bool
    {
        return $this->access->canAdjust($user, $branch) && $this->items->canSeeCost($user);
    }

    /**
     * What a run on $asOn would write down, at the selling cost given: at
     * most PostingService::MAX_LINES lines, by item name.
     *
     * @return array{lines: list<array<string, mixed>>, more: bool}
     *
     * @throws AuthorizationException|FieldErrors
     */
    public function offer(User $user, Branch $branch, string $asOn, ?int $costPaise, ?string $costPercent): array
    {
        $this->authorise($user, $branch);
        $day = $this->day($asOn);
        $held = $this->ledger->held($branch, $day, self::SCAN_LIMIT);
        $ids = array_column($held, 'variant_id');
        $variants = $this->variants($ids);
        $terms = $this->terms($variants, $day);
        $now = $this->positions($ids, $branch, TaxRates::today()->toDateString());
        $lines = [];

        foreach ($held as $position) {
            $variant = $variants[$position['variant_id']] ?? null;

            if (! $variant instanceof ItemVariant || $variant->sale_price_paise < 1) {
                continue;
            }

            $price = self::price($variant, $terms);

            if ($price === null) {
                continue;
            }

            $sellingCost = NetRealisableValue::sellingCost($price, $costPaise, $costPercent);
            $nrv = NetRealisableValue::offered($price, $sellingCost);
            $amount = NetRealisableValue::writeDown($position['value_paise'], $position['quantity'], $nrv);

            if ($amount <= 0) {
                continue;
            }

            $heldNow = $now[$variant->id][0] ?? 0;
            $lines[] = [
                ...self::describe($variant),
                'held_on_date' => Quantity::fromMilli($position['quantity']),
                'held_now' => Quantity::fromMilli($heldNow),
                'value_on_date_paise' => $position['value_paise'],
                'selling_price_paise' => $price,
                'selling_cost_paise' => $sellingCost,
                'offered_nrv_paise' => $nrv,
            ];
        }

        usort($lines, fn (array $a, array $b): int => [mb_strtolower((string) $a['item']), (string) $a['variant']] <=> [mb_strtolower((string) $b['item']), (string) $b['variant']]);

        return ['lines' => array_slice($lines, 0, PostingService::MAX_LINES), 'more' => count($lines) > PostingService::MAX_LINES];
    }

    /**
     * Posts a run: $rows each ['variant_id' => …, 'nrv' => rupees per base unit].
     *
     * @param  list<mixed>  $rows
     *
     * @throws AuthorizationException|InvalidArgumentException|FieldErrors with translated reasons
     */
    public function post(User $user, Branch $branch, string $entryId, string $asOn, string $reason, ?int $costPaise, ?string $costPercent, array $rows): StockWriteDown
    {
        $this->authorise($user, $branch);

        $same = StockWriteDown::query()->find($entryId);

        if ($same !== null) {
            return $same->created_by === $user->id && $same->branch_id === $branch->id
                ? $same
                : throw FieldErrors::of('id', (string) __('This was recorded by someone else. Reload the page.'));
        }

        $refusals = new Refusals;
        $reason = trim($reason);

        if ($reason === '') {
            $refusals->add('reason', (string) __('Say why the stock is being written down.'));
        } elseif (mb_strlen($reason) > PostingService::NARRATION_MAX) {
            $refusals->add('reason', (string) __('Keep the reason to 500 characters.'));
        }

        $day = $refusals->check('as_on', fn (): string => $this->day($asOn));
        $asked = [];

        if ($rows === [] || count($rows) > PostingService::MAX_LINES) {
            $refusals->add('lines', (string) __('Enter at least one item, and at most 500.'));
        }

        foreach ($rows as $i => $row) {
            $row = is_array($row) ? $row : [];
            $variantId = is_string($row['variant_id'] ?? null) && Str::isUuid($row['variant_id']) ? strtolower($row['variant_id']) : null;
            $nrv = is_string($row['nrv'] ?? null) ? Rupees::toPaise($row['nrv']) : null;

            if ($variantId === null || isset($asked[$variantId])) {
                $refusals->add("lines.{$i}.variant_id", (string) __('Choose each item once.'));

                continue;
            }

            if ($nrv === null) {
                $refusals->add("lines.{$i}.nrv", (string) __('Enter the net realisable value in rupees, such as 12.50.'));

                continue;
            }

            $asked[$variantId] = [$i, $nrv];
        }

        $refusals->throwIfAny();
        $day = (string) $day;
        $variants = $this->variants(array_keys($asked));
        $godown = $this->godowns->main($branch, Actor::user($user->id));
        $details = [];

        return $this->db->connection()->transaction(function () use ($user, $branch, $entryId, $day, $reason, $costPaise, $costPercent, $asked, $variants, $godown, &$details): StockWriteDown {
            [$voucher, $correction] = $this->posting->postStockWriteDown($user, $branch, $godown->id, $entryId, $day, $reason, array_keys($asked),
                function () use ($branch, $day, $asked, $variants, $costPaise, $costPercent, &$details): array {
                    $details = $this->planned($branch, $day, $asked, $variants, $costPaise, $costPercent);

                    return array_map(fn (array $line): array => ['variant_id' => $line['variant_id'], 'amount' => $line['amount_paise'], 'corrected' => $line['corrected_paise']], $details);
                });

            if ($details === []) {
                // Sent again: the run was written with the vouchers.
                return StockWriteDown::query()->where('voucher_id', $voucher->id)->firstOrFail();
            }

            $run = (new StockWriteDown)->forceFill([
                'id' => $entryId,
                'company_id' => $branch->company_id,
                'branch_id' => $branch->id,
                'kind' => StockWriteDown::WRITE_DOWN,
                'as_on' => $day,
                'reason' => $reason,
                'selling_cost_paise' => $costPaise,
                'selling_cost_percent' => $costPercent,
                'voucher_id' => $voucher->id,
                'correction_voucher_id' => $correction?->id,
                'created_by' => $user->id,
            ]);
            $run->save();

            foreach ($details as $n => $line) {
                (new StockWriteDownLine)->forceFill([
                    'write_down_id' => $run->id,
                    'line_no' => $n + 1,
                    'variant_id' => $line['variant_id'],
                    'held_on_date' => Quantity::fromMilli($line['held_on_date']),
                    'held_now' => Quantity::fromMilli($line['held_now']),
                    'value_on_date_paise' => $line['value_on_date_paise'],
                    'selling_price_paise' => $line['selling_price_paise'],
                    'selling_cost_paise' => $line['selling_cost_paise'],
                    'offered_nrv_paise' => $line['offered_nrv_paise'],
                    'nrv_paise' => $line['nrv_paise'],
                    'amount_paise' => $line['amount_paise'],
                    'corrected_paise' => $line['corrected_paise'],
                ])->save();
            }

            // Names and counts only; each line's figures are in its row.
            $this->audit->record('stock.written_down', $run, null, [
                'branch' => $branch->name,
                'as_on' => $day,
                'reason' => $reason,
                'selling_cost_paise' => $costPaise,
                'selling_cost_percent' => $costPercent,
                'lines' => count($details),
                'amount_paise' => $voucher->total_paise,
                'corrected_paise' => $correction->total_paise ?? 0,
                'voucher' => $voucher->number,
                'correction_voucher' => $correction?->number,
            ], RequestContext::fromRequest(request()));

            return $run;
        });
    }

    /**
     * Each line's figures, worked out under the stock's lock: one query for
     * the day, one for today, one for the tax rates.
     *
     * @param  array<string, array{0: int, 1: int}>  $asked  variant ID => [row number, NRV in paise]
     * @param  array<string, ItemVariant>  $variants
     * @return list<array{variant_id: string, held_on_date: int, held_now: int, value_on_date_paise: int, selling_price_paise: int|null, selling_cost_paise: int|null, offered_nrv_paise: int|null, nrv_paise: int, amount_paise: int, corrected_paise: int}>
     *
     * @throws FieldErrors
     */
    private function planned(Branch $branch, string $day, array $asked, array $variants, ?int $costPaise, ?string $costPercent): array
    {
        $ids = array_keys($asked);
        $then = $this->positions($ids, $branch, $day);
        $now = $this->positions($ids, $branch, TaxRates::today()->toDateString());
        $terms = $this->terms($variants, $day);
        $refusals = new Refusals;
        $lines = [];

        foreach ($asked as $variantId => [$i, $nrv]) {
            $variant = $variants[$variantId] ?? null;
            [$held, $value] = $then[$variantId] ?? [0, 0];

            if (! $variant instanceof ItemVariant || $held <= 0 || $value <= 0) {
                $refusals->add("lines.{$i}.variant_id", (string) __('None of this item was held at the branch on that day.'));

                continue;
            }

            $amount = NetRealisableValue::writeDown($value, $held, $nrv);

            if ($amount <= 0) {
                $refusals->add("lines.{$i}.nrv", (string) __('This isn’t below its cost of ₹:rate / :per on that day, so there is nothing to write down.', [
                    'rate' => Rupees::shown(Ratio::halfUp($value, 1000, $held)),
                    'per' => DefaultMasters::shownPerSymbol($variant->item->baseUnit->system_key, $variant->item->baseUnit->symbol),
                ]));

                continue;
            }

            if (NetRealisableValue::worth($nrv, $held) <= 0) {
                $refusals->add("lines.{$i}.nrv", (string) __('At this value the stock would be worth nothing. Write it off with a stock adjustment instead.'));

                continue;
            }

            $price = self::price($variant, $terms);
            $sellingCost = $price === null ? null : NetRealisableValue::sellingCost($price, $costPaise, $costPercent);
            $offered = $price === null ? null : NetRealisableValue::offered($price, NetRealisableValue::sellingCost($price, $costPaise, $costPercent));
            $heldNow = $now[$variantId][0] ?? 0;
            $lines[] = [
                'variant_id' => $variantId,
                'held_on_date' => $held,
                'held_now' => $heldNow,
                'value_on_date_paise' => $value,
                'selling_price_paise' => $price,
                'selling_cost_paise' => $sellingCost,
                'offered_nrv_paise' => $offered,
                'nrv_paise' => $nrv,
                'amount_paise' => $amount,
                'corrected_paise' => NetRealisableValue::departedShare($amount, $held, $heldNow),
            ];
        }

        $refusals->throwIfAny();

        return $lines;
    }

    /**
     * @throws AuthorizationException
     */
    private function authorise(User $user, Branch $branch): void
    {
        $this->access->assertCanAdjust($user, $branch);

        if (! $this->items->canSeeCost($user)) {
            throw new AuthorizationException((string) __('Writing stock down needs “:limit”: without the cost there is nothing to compare its value with.', [
                'limit' => __((string) config('permissions.limits.see_cost_and_margin.label')),
            ]));
        }

        if ($branch->archived_at !== null) {
            throw new InvalidArgumentException((string) __('This branch is archived.'));
        }
    }

    /**
     * A day no later than today, in India.
     *
     * @throws InvalidArgumentException with a translated reason
     */
    private function day(string $date): string
    {
        try {
            $day = TaxRates::day(trim($date));
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException((string) __('Choose a date.'));
        }

        if ($day > TaxRates::today()->toDateString()) {
            throw new InvalidArgumentException((string) __('A write-down can’t be dated after today.'));
        }

        return $day;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, ItemVariant>
     */
    private function variants(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return ItemVariant::query()
            ->whereIn('id', $ids)
            ->with(['item:id,tenant_id,name,kind,tax_rate_id,prices_include_tax,base_unit_id', 'item.baseUnit:id,symbol,system_key', 'item.taxRate:id,kind'])
            ->get()
            ->keyBy('id')
            ->all();
    }

    /**
     * Each variant's tax terms on $day, by tax rate ID; a rate without GST
     * has none. One query.
     *
     * @param  array<string, ItemVariant>  $variants
     * @return array<string, TaxTerms|null>
     */
    private function terms(array $variants, string $day): array
    {
        $rateIds = [];

        foreach ($variants as $variant) {
            $rateIds[$variant->item->tax_rate_id] = true;
        }

        $versions = $this->taxRates->onMany(array_keys($rateIds), $day);
        $terms = [];

        foreach (array_keys($rateIds) as $rateId) {
            $version = $versions[$rateId] ?? null;
            $terms[$rateId] = $version === null ? null : TaxTerms::of($version);
        }

        return $terms;
    }

    /**
     * A variant's sale price per base unit without GST; null when its rate
     * charges GST but has no version in force on the day.
     *
     * @param  array<string, TaxTerms|null>  $terms
     */
    private static function price(ItemVariant $variant, array $terms): ?int
    {
        $taxable = $variant->item->taxRate->kind === 'taxable';
        $found = $terms[$variant->item->tax_rate_id] ?? null;

        if ($taxable && $found === null && $variant->item->prices_include_tax) {
            return null;
        }

        return NetRealisableValue::priceWithoutTax($variant->sale_price_paise, $variant->item->prices_include_tax, $taxable ? $found : null);
    }

    /**
     * Quantity and value of each variant at the branch on $day.
     *
     * @param  list<string>  $ids
     * @return array<string, array{0: int, 1: int}>
     */
    private function positions(array $ids, Branch $branch, string $day): array
    {
        $found = [];

        foreach ($this->ledger->onHandAt($ids, [$branch], $day) as $row) {
            $found[$row['variant_id']] = [$row['quantity'], $row['value_paise']];
        }

        return $found;
    }

    /**
     * A variant as a page shows it.
     *
     * @return array{variant_id: string, item: string, variant: string|null, unit: string, per_unit: string}
     */
    private static function describe(ItemVariant $variant): array
    {
        $unit = $variant->item->baseUnit;

        return [
            'variant_id' => $variant->id,
            'item' => $variant->item->name,
            'variant' => $variant->options === [] ? null : implode(', ', array_values($variant->options)),
            'unit' => DefaultMasters::shownSymbol($unit->system_key, $unit->symbol),
            'per_unit' => DefaultMasters::shownPerSymbol($unit->system_key, $unit->symbol),
        ];
    }
}
