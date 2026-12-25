<?php

declare(strict_types=1);

namespace App\Stock;

use App\Accounting\PostingService;
use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Audit\RequestContext;
use App\Items\ItemAccess;
use App\Models\Branch;
use App\Models\ItemVariant;
use App\Models\StockWriteDown;
use App\Models\StockWriteDownLine;
use App\Models\User;
use App\Support\FieldErrors;
use App\Support\Refusals;
use App\Support\Rupees;
use App\Tax\TaxRates;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Writes back stock written down to net realisable value, when its NRV has
 * risen (ADR 0032 amendment of 25 Dec 2026, #121 part 2; provisional until
 * the CA confirms).
 *
 *  - Rights as a write-down: stock.adjust at the branch and
 *    see_cost_and_margin; support never writes back.
 *  - offer() lists each variant held on the day with something left of its
 *    write-downs dated on or before it, at the NRV a write-down would offer;
 *    the page may change each NRV.
 *  - Per line, the write-back is the smaller of NRV × quantity held less
 *    the stock's value, and what is left of its write-downs: each less its
 *    write-backs, each less what the moves out since its day took of it
 *    under weighted average (NetRealisableValue::leftToWriteBack). So
 *    stock never goes back above its cost. It draws on the newest write-down first, one
 *    stored line per write-down drawn on, each linked to it.
 *  - Posted through PostingService: the write-back dated the day, and for a
 *    backdated run the departed units' share taken to Cost of goods sold,
 *    dated today. The run, its lines and its audit entry in the same
 *    transaction. A run is never dated before an item's later write-down
 *    or write-back.
 */
final readonly class StockWriteBacks
{
    /** The variants written down at a branch that one offer looks at. */
    public const SCAN_LIMIT = 5000;

    public function __construct(
        private PostingService $posting,
        private StockAccess $access,
        private ItemAccess $items,
        private Godowns $godowns,
        private NrvInputs $inputs,
        private WriteDownHistory $history,
        private AuditLogger $audit,
        private DatabaseManager $db,
    ) {}

    /**
     * Whether $user may write stock back at $branch.
     */
    public function may(User $user, Branch $branch): bool
    {
        return $this->access->canAdjust($user, $branch) && $this->items->canSeeCost($user);
    }

    /**
     * What a run on $asOn could write back, at the selling cost given: at
     * most PostingService::MAX_LINES lines, by item name. A line whose NRV
     * offered isn't above its value is still listed, to type a higher one.
     *
     * @return array{lines: list<array<string, mixed>>, more: bool}
     *
     * @throws AuthorizationException|FieldErrors
     */
    public function offer(User $user, Branch $branch, string $asOn, ?int $costPaise, ?string $costPercent): array
    {
        $this->authorise($user, $branch);
        $day = $this->day($asOn);
        $ids = $this->history->writtenDown($branch, $day, self::SCAN_LIMIT);
        $variants = $this->inputs->variants($ids);
        $terms = $this->inputs->terms($variants, $day);
        $then = $this->inputs->positions($ids, $branch, $day);
        $today = TaxRates::today()->toDateString();
        $now = $this->inputs->positions($ids, $branch, $today);
        $history = $this->history->of($branch, $ids);
        $outflows = $this->outflows($branch, $history);
        $lines = [];

        foreach ($ids as $variantId) {
            $variant = $variants[$variantId] ?? null;
            [$held, $value] = $then[$variantId] ?? [0, 0];
            $latest = $history[$variantId]['latest'] ?? null;

            if (! $variant instanceof ItemVariant || $held <= 0 || $value <= 0 || ($latest !== null && $latest > $day)) {
                continue;
            }

            $left = self::left($history[$variantId]['downs'] ?? [], $day, $outflows[$variantId] ?? []);
            $price = NrvInputs::price($variant, $terms);

            if ($left === [] || $price === null || $variant->sale_price_paise < 1) {
                continue;
            }

            $sellingCost = NetRealisableValue::sellingCost($price, $costPaise, $costPercent);
            $lines[] = [
                ...NrvInputs::describe($variant),
                'held_on_date' => Quantity::fromMilli($held),
                'held_now' => Quantity::fromMilli($now[$variantId][0] ?? 0),
                'value_on_date_paise' => $value,
                'left_paise' => array_sum(array_column($left, 'left')),
                'selling_price_paise' => $price,
                'selling_cost_paise' => $sellingCost,
                'offered_nrv_paise' => NetRealisableValue::offered($price, $sellingCost),
                // So the page works out the departed share as the save will.
                'outflows_since' => NetRealisableValue::between($outflows[$variantId] ?? [], $day, $today),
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
            return $same->created_by === $user->id && $same->branch_id === $branch->id && $same->kind === StockWriteDown::WRITE_BACK
                ? $same
                : throw FieldErrors::of('id', (string) __('This was recorded by someone else. Reload the page.'));
        }

        $refusals = new Refusals;
        $reason = trim($reason);

        if ($reason === '') {
            $refusals->add('reason', (string) __('Say why the stock is being written back.'));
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

        $variants = $this->inputs->variants(array_keys($asked));

        // Already refused (the reason, the day or a line's typing): check the
        // lines on the stock too, so every refusal comes back at once.
        if ($refusals->any() && $day !== null && $asked !== []) {
            $refusals->check('lines', fn (): array => $this->planned($branch, $day, $asked, $variants, $costPaise, $costPercent));
        }

        $refusals->throwIfAny();
        $day = (string) $day;
        $godown = $this->godowns->main($branch, Actor::user($user->id));
        $details = [];

        return $this->db->connection()->transaction(function () use ($user, $branch, $entryId, $day, $reason, $costPaise, $costPercent, $asked, $variants, $godown, &$details): StockWriteDown {
            [$voucher, $correction] = $this->posting->postStockWriteBack($user, $branch, $godown->id, $entryId, $day, $reason, array_keys($asked),
                function () use ($branch, $day, $asked, $variants, $costPaise, $costPercent, &$details): array {
                    $details = $this->planned($branch, $day, $asked, $variants, $costPaise, $costPercent);
                    $byVariant = [];

                    foreach ($details as $line) {
                        $byVariant[$line['variant_id']] ??= ['variant_id' => $line['variant_id'], 'amount' => 0, 'corrected' => 0];
                        $byVariant[$line['variant_id']]['amount'] += $line['amount_paise'];
                        $byVariant[$line['variant_id']]['corrected'] += $line['corrected_paise'];
                    }

                    return array_values($byVariant);
                });

            if ($details === []) {
                // Sent again: the run was written with the vouchers.
                return StockWriteDown::query()->where('voucher_id', $voucher->id)->firstOrFail();
            }

            $run = (new StockWriteDown)->forceFill([
                'id' => $entryId,
                'company_id' => $branch->company_id,
                'branch_id' => $branch->id,
                'kind' => StockWriteDown::WRITE_BACK,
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
                    'writes_back_line_id' => $line['writes_back_line_id'],
                ])->save();
            }

            // Names and counts only; each line's figures are in its row.
            $this->audit->record('stock.written_back', $run, null, [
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
                'writes_back' => array_values(array_unique(array_column($details, 'writes_back_number'))),
            ], RequestContext::fromRequest(request()));

            return $run;
        });
    }

    /**
     * Each line's figures, worked out under the stock's lock: what is left
     * of each write-down, the write-back, and its share of each write-down
     * drawn on, newest first. One stored line per write-down drawn on.
     *
     * @param  array<string, array{0: int, 1: int}>  $asked  variant ID => [row number, NRV in paise]
     * @param  array<string, ItemVariant>  $variants
     * @return list<array{variant_id: string, held_on_date: int, held_now: int, value_on_date_paise: int, selling_price_paise: int|null, selling_cost_paise: int|null, offered_nrv_paise: int|null, nrv_paise: int, amount_paise: int, corrected_paise: int, writes_back_line_id: string, writes_back_number: string}>
     *
     * @throws FieldErrors
     */
    private function planned(Branch $branch, string $day, array $asked, array $variants, ?int $costPaise, ?string $costPercent): array
    {
        $ids = array_keys($asked);
        $then = $this->inputs->positions($ids, $branch, $day);
        $today = TaxRates::today()->toDateString();
        $now = $this->inputs->positions($ids, $branch, $today);
        $terms = $this->inputs->terms($variants, $day);
        $history = $this->history->of($branch, $ids);
        $outflows = $this->outflows($branch, $history);
        $refusals = new Refusals;
        $lines = [];

        foreach ($asked as $variantId => [$i, $nrv]) {
            $variant = $variants[$variantId] ?? null;
            [$held, $value] = $then[$variantId] ?? [0, 0];

            if (! $variant instanceof ItemVariant || $held <= 0 || $value <= 0) {
                $refusals->add("lines.{$i}.variant_id", (string) __('None of this item was held at the branch on that day.'));

                continue;
            }

            $latest = $history[$variantId]['latest'] ?? null;

            if ($latest !== null && $latest > $day) {
                $refusals->add("lines.{$i}.variant_id", StockWriteDowns::laterRun($latest));

                continue;
            }

            $left = self::left($history[$variantId]['downs'] ?? [], $day, $outflows[$variantId] ?? []);

            if ($left === []) {
                $refusals->add("lines.{$i}.variant_id", (string) __('Nothing is left of this item’s write-downs to write back on that day.'));

                continue;
            }

            $amount = NetRealisableValue::writeBack($value, $held, $nrv, array_sum(array_column($left, 'left')));

            if ($amount <= 0) {
                $refusals->add("lines.{$i}.nrv", (string) __('This isn’t above its value of ₹:rate / :per on that day, so there is nothing to write back.', NrvInputs::perUnit($variant, $value, $held)));

                continue;
            }

            $price = NrvInputs::price($variant, $terms);
            $sellingCost = $price === null ? null : NetRealisableValue::sellingCost($price, $costPaise, $costPercent);
            $heldNow = $now[$variantId][0] ?? 0;
            // What has gone out since a backdated run's day took its share of it.
            $since = NetRealisableValue::between($outflows[$variantId] ?? [], $day, $today);
            $rest = $amount;

            // The newest write-down first: what was written down last comes back first.
            foreach (array_reverse($left) as $down) {
                $take = min($rest, $down['left']);

                if ($take <= 0) {
                    continue;
                }

                $rest -= $take;
                $lines[] = [
                    'variant_id' => $variantId,
                    'held_on_date' => $held,
                    'held_now' => $heldNow,
                    'value_on_date_paise' => $value,
                    'selling_price_paise' => $price,
                    'selling_cost_paise' => $sellingCost,
                    'offered_nrv_paise' => $price === null ? null : NetRealisableValue::offered($price, (int) $sellingCost),
                    'nrv_paise' => $nrv,
                    'amount_paise' => $take,
                    'corrected_paise' => NetRealisableValue::departedShare($take, $since),
                    'writes_back_line_id' => $down['line_id'],
                    'writes_back_number' => $down['number'],
                ];
            }
        }

        $refusals->throwIfAny();

        return $lines;
    }

    /**
     * The write-downs dated on or before $day with something left to write
     * back on it, oldest first.
     *
     * @param  list<array{line_id: string, run_id: string, voucher_id: string, number: string, as_on: string, held: int, amount: int, backs: list<array{0: int, 1: string}>}>  $downs
     * @param  list<array{0: string, 1: int, 2: int}>  $outflows  the variant's moves out since its first write-down
     * @return list<array{line_id: string, number: string, left: int}>
     */
    private static function left(array $downs, string $day, array $outflows): array
    {
        $left = [];

        foreach ($downs as $down) {
            if ($down['as_on'] > $day) {
                continue;
            }

            $amount = NetRealisableValue::leftToWriteBack(
                $down['amount'],
                NetRealisableValue::between($outflows, $down['as_on'], $day),
                array_map(fn (array $back): array => [$back[0], NetRealisableValue::between($outflows, $back[1], $day)], $down['backs']),
            );

            if ($amount > 0) {
                $left[] = ['line_id' => $down['line_id'], 'number' => $down['number'], 'left' => $amount];
            }
        }

        return $left;
    }

    /**
     * The moves out of each variant since its first write-down at the
     * branch (two queries), or none without one.
     *
     * @param  array<string, array{latest: string|null, downs: list<array{as_on: string}>}>  $history
     * @return array<string, list<array{0: string, 1: int, 2: int}>>
     */
    private function outflows(Branch $branch, array $history): array
    {
        $since = null;

        foreach ($history as $found) {
            foreach ($found['downs'] as $down) {
                $since = $since === null || $down['as_on'] < $since ? $down['as_on'] : $since;
            }
        }

        return $since === null ? [] : $this->inputs->outflows(array_keys($history), $branch, $since);
    }

    /**
     * @throws AuthorizationException
     */
    private function authorise(User $user, Branch $branch): void
    {
        $this->access->assertCanAdjust($user, $branch);

        if (! $this->items->canSeeCost($user)) {
            throw new AuthorizationException((string) __('Writing stock back needs “:limit”: without the cost there is nothing to compare its value with.', [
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
            throw new InvalidArgumentException((string) __('A write-back can’t be dated after today.'));
        }

        return $day;
    }
}
