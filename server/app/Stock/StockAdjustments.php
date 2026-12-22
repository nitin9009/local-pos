<?php

declare(strict_types=1);

namespace App\Stock;

use App\Accounting\PostingService;
use App\Accounting\StockDraftLine;
use App\Accounting\VoucherDraft;
use App\Audit\Actor;
use App\Items\ItemAccess;
use App\Models\Branch;
use App\Models\ItemVariant;
use App\Models\StockAdjustment;
use App\Models\User;
use App\Models\Voucher;
use App\Support\Decimal;
use App\Support\FieldErrors;
use App\Support\Ratio;
use App\Support\Refusals;
use App\Support\Rupees;
use App\Tax\TaxRates;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use LogicException;

/**
 * Stock adjustments (ADR 0032): stock written off with a reason (damaged,
 * expired, short in a count, stolen, given away, other) or found extra in
 * a count, at a branch's main godown. Each saving is one voucher, posted
 * through PostingService with its stock moves: Stock written off Dr,
 * Stock Cr, or Stock Dr, Stock found Cr. A row in stock_adjustments keeps
 * the reason, written in the same transaction.
 *
 *  - stock.adjust at the branch (StockAccess); nothing else.
 *  - Lines are read like opening stock's (StockLines).
 *  - Each line is valued when posted, from the branch's stock of the
 *    variant on the posting date (AdjustmentValue): the weighted average,
 *    else the saved cost. Only where neither is there, or where stock found
 *    fills a hole below zero with no saved cost, may a rate be typed, and
 *    only by a role with see_cost_and_margin; otherwise it is refused.
 *  - Stock found that fills a hole below zero corrects the cost of what
 *    went out for it, in Cost of goods sold (ADR 0040 §5).
 *  - Dated today or earlier; on a locked day only on the first open day
 *    after the lock, reported late (PostingService).
 */
final readonly class StockAdjustments
{
    public function __construct(
        private PostingService $posting,
        private StockAccess $access,
        private ItemAccess $items,
        private Godowns $godowns,
        private StockLines $stockLines,
        private StockLedger $ledger,
        private DatabaseManager $db,
    ) {}

    /**
     * @param  list<mixed>  $rows  each ['variant_id' => …, 'quantity' => …, 'pack_id' => …, 'rate' => …]
     *
     * @throws AuthorizationException|InvalidArgumentException|FieldErrors with translated reasons
     */
    public function post(User $actor, Branch $branch, string $entryId, string $reason, ?string $note, string $documentDate, bool $firstOpenDay, array $rows, bool $belowZero = false): Voucher
    {
        $this->access->assertCanAdjust($actor, $branch);

        if ($branch->archived_at !== null) {
            throw new InvalidArgumentException((string) __('This branch is archived.'));
        }

        $refusals = new Refusals;
        $note = trim((string) $note);

        if (! AdjustmentReasons::exists($reason)) {
            $refusals->add('reason', (string) __('Choose a reason.'));
        }

        if ($reason === AdjustmentReasons::NEEDS_NOTE && $note === '') {
            $refusals->add('note', (string) __('Say why the stock is being adjusted.'));
        } elseif (mb_strlen($note) > PostingService::NARRATION_MAX) {
            $refusals->add('note', (string) __('Keep the note to 500 characters.'));
        }

        $refusals->check('document_date', fn (): string => $this->day($documentDate));

        $seeCost = $this->items->canSeeCost($actor);
        $asked = [];
        $variants = [];
        $read = [];

        // Every problem at once: the lines are read even when the reason is missing.
        if ($rows === [] || count($rows) > PostingService::MAX_LINES) {
            $refusals->add('lines', (string) __('Enter at least one item, and at most 500.'));
        } else {
            $read = $this->stockLines->read(array_map(fn (mixed $row): array => is_array($row) ? $row : [], $rows), $refusals);
        }

        foreach ($read as $i => $line) {
            if ($line === null) {
                continue;
            }

            $typed = 0;

            if ($line['rate'] !== '') {
                if (! $seeCost) {
                    $refusals->add("lines.{$i}.rate", (string) __('Your role doesn’t allow “:limit”, so the stock’s own cost is used. Leave the rate empty.', [
                        'limit' => __((string) config('permissions.limits.see_cost_and_margin.label')),
                    ]));

                    continue;
                }

                $typed = $refusals->check("lines.{$i}.rate", fn (): int => self::typedValue($line['rate'], $line['quantity']));

                if (! is_int($typed)) {
                    continue;
                }
            }

            $asked[$i] = [$line, $typed];
            $variants[$line['variant']->id] = $line['variant'];
        }

        $refusals->throwIfAny();

        $out = AdjustmentReasons::isOut($reason);
        $godown = $this->godowns->main($branch, Actor::user($actor->id));
        $sign = $out ? -1 : 1;
        $lines = [];
        $at = [];

        foreach ($asked as $i => [$line, $typed]) {
            $lines[] = new StockDraftLine($godown->id, $line['variant']->id, Quantity::fromMilli($sign * $line['milli']), $sign * $typed, [
                'quantity' => $line['quantity'],
                'pack_id' => $line['pack']?->id,
                'rate' => $typed === 0 ? 'stock' : 'typed',
            ]);
            $at[] = $i;
        }

        $draft = new VoucherDraft(
            kind: 'stock_adjustment',
            sourceType: 'stock_adjustment',
            sourceId: $entryId,
            documentDate: $documentDate,
            lines: [],
            narration: $note === '' ? null : $note,
            postOnFirstOpenDay: $firstOpenDay,
            stockLines: $lines,
            meta: ['reason' => $reason],
        );

        // Only someone who can see the stock is told it would go below zero,
        // and asked to confirm it: anyone else would learn what is on hand.
        $confirm = $out && ! $belowZero && $this->access->canView($actor, $branch);

        return $this->db->connection()->transaction(function () use ($actor, $branch, $entryId, $reason, $note, $draft, $out, $variants, $at, $seeCost, $confirm): Voucher {
            $voucher = $this->posting->postStockAdjustment($actor, $branch, $draft, $out,
                fn (string $postingDate): array => $this->valued($branch, $draft->stockLines, $at, $variants, $postingDate, $out, $seeCost, $confirm));

            if (! StockAdjustment::query()->where('voucher_id', $voucher->id)->exists()) {
                $adjustment = new StockAdjustment;
                $adjustment->forceFill([
                    'id' => $entryId,
                    'tenant_id' => $branch->tenant_id,
                    'company_id' => $branch->company_id,
                    'branch_id' => $branch->id,
                    'voucher_id' => $voucher->id,
                    'reason' => $reason,
                    'note' => $note === '' ? null : $note,
                    'itc_may_need_reversal' => AdjustmentReasons::itc($reason),
                    'created_by' => $actor->id,
                ])->save();
            }

            return $voucher;
        });
    }

    /**
     * The lines asked for, valued from the branch's stock on the posting
     * date: one query for every variant. Two lines of one variant value
     * the second from what the first leaves. With $confirm, a write-off
     * that would take a variant below zero is refused, saying how far.
     *
     * @param  list<StockDraftLine>  $lines
     * @param  list<int>  $at  each line's row number, for a refusal
     * @param  array<string, ItemVariant>  $variants
     * @return list<StockDraftLine>
     *
     * @throws FieldErrors
     */
    private function valued(Branch $branch, array $lines, array $at, array $variants, string $postingDate, bool $out, bool $seeCost, bool $confirm): array
    {
        $positions = [];

        foreach ($this->ledger->onHandAt(array_keys($variants), [$branch], $postingDate) as $row) {
            $positions[$row['variant_id']] = [$row['quantity'], $row['value_paise']];
        }

        $refusals = new Refusals;
        $valued = [];
        $below = false;

        foreach ($lines as $n => $line) {
            [$quantity, $value] = $positions[$line->variantId] ?? [0, 0];
            $milli = Decimal::scaled(ltrim($line->quantity, '-'), 3);
            $variant = $variants[$line->variantId] ?? null;
            $cost = $variant?->cost_paise;
            $needsRate = AdjustmentValue::needsRate($out, $quantity, $value, $milli, $cost);
            $i = $at[$n] ?? $n;

            if ($confirm && $milli > $quantity && $variant instanceof ItemVariant) {
                $unit = $variant->item->baseUnit;
                $amounts = [
                    'quantity' => Quantity::shown($quantity, $unit->system_key, $unit->symbol),
                    'below' => Quantity::shown($milli - $quantity, $unit->system_key, $unit->symbol),
                ];
                $refusals->add("lines.{$i}.quantity", $quantity > 0
                    ? (string) __('Only :quantity on hand: stock will go :below below zero.', $amounts)
                    : (string) __('None on hand: stock will go :below below zero.', $amounts));
                $below = true;
            }

            // A rate may also correct the cost of what was sold below zero (ADR 0040 §5).
            if ($line->valuePaise !== 0 && ! AdjustmentValue::acceptsRate($out, $quantity, $value, $milli, $cost)) {
                $refusals->add("lines.{$i}.rate", (string) __('This item is valued from its stock on hand or its saved cost. Leave the rate empty.'));

                continue;
            }

            if ($needsRate && $line->valuePaise === 0) {
                $refusals->add("lines.{$i}.rate", $seeCost
                    ? (string) __('There is none of this item on hand to value it by, and it has no saved cost. Enter its rate.')
                    : (string) __('There is none of this item on hand to value it by, and it has no saved cost. Ask someone who can see costs to enter its rate.'));

                continue;
            }

            $typed = $line->valuePaise === 0 ? null : abs($line->valuePaise);
            $found = AdjustmentValue::of($out, $quantity, $value, $milli, $cost, $typed)
                ?? throw new LogicException('A line with a rate where one is needed is valued.');
            $paise = $found[0];
            $correction = AdjustmentValue::correction($out, $quantity, $value, $milli, $cost, $typed);

            if ($paise > PostingService::MAX_PAISE || abs($correction) > PostingService::MAX_PAISE) {
                $refusals->add("lines.{$i}.quantity", (string) __('That line is worth more than one voucher can hold. Enter it in parts.'));

                continue;
            }

            $signed = $out ? -$paise : $paise;
            $positions[$line->variantId] = [$quantity + ($out ? -$milli : $milli), $value + $signed];
            $valued[] = new StockDraftLine($line->godownId, $line->variantId, $line->quantity, $signed, [
                'quantity' => $line->entered['quantity'] ?? $line->quantity,
                'pack_id' => $line->entered['pack_id'] ?? null,
                'rate' => $found[1],
            ], $correction);
        }

        if ($below) {
            // Usually a typo: the box is ticked only once the quantities are checked.
            $refusals->add('below_zero', (string) __('If these quantities are right, tick “I know, write it off anyway”.'));
        }

        $refusals->throwIfAny();

        return $valued;
    }

    /**
     * The value of a rate typed per unit typed, rounded half up, once.
     *
     * @throws InvalidArgumentException with a translated reason
     */
    private static function typedValue(string $rate, string $quantity): int
    {
        $paise = Rupees::toPaise($rate) ?? throw new InvalidArgumentException((string) __('Enter a rate in rupees, such as 12.50.'));
        $value = Ratio::halfUp($paise, Decimal::scaled($quantity, 3), 1000);

        if ($value <= 0) {
            throw new InvalidArgumentException((string) __('Enter a rate above zero.'));
        }

        if ($value > PostingService::MAX_PAISE) {
            throw new InvalidArgumentException((string) __('That line is worth more than one voucher can hold. Enter it in parts.'));
        }

        return $value;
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
            throw new InvalidArgumentException((string) __('A stock adjustment can’t be dated after today.'));
        }

        return $day;
    }
}
