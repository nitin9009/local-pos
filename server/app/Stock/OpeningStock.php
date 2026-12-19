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
use App\Models\User;
use App\Models\Voucher;
use App\Support\Decimal;
use App\Support\FieldErrors;
use App\Support\Ratio;
use App\Support\Refusals;
use App\Support\Rupees;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;

/**
 * Opening stock (ADR 0032): what each item had in a branch's main godown
 * on the day the books begin, with its cost. Each saving is one voucher,
 * posted through PostingService: Stock Dr, Difference in opening balances
 * Cr, with a stock move for each line.
 *
 *  - stock.adjust at the branch (StockAccess); nothing else.
 *  - A quantity is typed in the item's base unit or one of its packs, and
 *    stored in the base unit with at most three decimals, and no more than
 *    the unit allows (a piece isn't split).
 *  - The rate is per unit typed. Only a role with see_cost_and_margin may
 *    type one; otherwise the variant's saved cost (per base unit) is used,
 *    and a line without one is refused. The audit entry says which.
 *  - Goods only: a service has no stock.
 */
final readonly class OpeningStock
{
    public function __construct(
        private PostingService $posting,
        private StockAccess $access,
        private ItemAccess $items,
        private Godowns $godowns,
        private StockLines $stockLines,
    ) {}

    /**
     * @param  list<mixed>  $rows  each ['variant_id' => …, 'quantity' => …, 'pack_id' => …, 'rate' => …]
     *
     * @throws AuthorizationException|InvalidArgumentException|FieldErrors with translated reasons
     */
    public function post(User $actor, Branch $branch, string $entryId, array $rows, ?string $narration = null): Voucher
    {
        $this->access->assertCanAdjust($actor, $branch);

        if ($branch->archived_at !== null) {
            throw new InvalidArgumentException((string) __('This branch is archived.'));
        }

        if ($rows === [] || count($rows) > PostingService::MAX_LINES) {
            throw FieldErrors::of('lines', (string) __('Enter at least one item, and at most 500.'));
        }

        $rows = array_map(fn (mixed $row): array => is_array($row) ? $row : [], $rows);
        $seeCost = $this->items->canSeeCost($actor);
        $refusals = new Refusals;
        $lines = [];
        $godown = null;

        foreach ($this->stockLines->read($rows, $refusals) as $i => $line) {
            if ($line === null) {
                continue;
            }

            if ($line['rate'] !== '' && ! $seeCost) {
                $refusals->add("lines.{$i}.rate", (string) __('Your role doesn’t allow “:limit”, so the saved cost is used. Leave the rate empty.', [
                    'limit' => __((string) config('permissions.limits.see_cost_and_margin.label')),
                ]));

                continue;
            }

            $value = $refusals->check("lines.{$i}.rate", fn (): int => $this->value($line['rate'], $line['quantity'], $line['milli'], $line['variant'], $seeCost));

            if (! is_int($value)) {
                continue;
            }

            $godown ??= $this->godowns->main($branch, Actor::user($actor->id));
            $lines[] = new StockDraftLine($godown->id, $line['variant']->id, Quantity::fromMilli($line['milli']), $value, [
                'quantity' => $line['quantity'],
                'pack_id' => $line['pack']?->id,
                'rate' => $line['rate'] === '' ? 'saved' : 'typed',
            ]);
        }

        $refusals->throwIfAny();

        return $this->posting->postOpeningStock($actor, $branch, new VoucherDraft(
            kind: 'opening_stock',
            sourceType: 'opening_stock',
            sourceId: $entryId,
            documentDate: '',
            lines: [],
            narration: $narration,
            stockLines: $lines,
        ));
    }

    /**
     * The line's value in paise: the rate typed per unit typed, or the
     * saved cost per base unit; rounded half up, once.
     *
     * @throws InvalidArgumentException with a translated reason
     */
    private function value(string $typed, string $quantity, int $baseMilli, ItemVariant $variant, bool $seeCost): int
    {
        if ($typed !== '') {
            $rate = Rupees::toPaise($typed) ?? throw new InvalidArgumentException((string) __('Enter a rate in rupees, such as 12.50.'));
            $value = Ratio::halfUp($rate, Decimal::scaled((string) Decimal::parse($quantity, StockLines::QUANTITY_DIGITS, 3), 3), 1000);
        } else {
            $cost = $variant->cost_paise;

            if ($cost === null || $cost === 0) {
                throw new InvalidArgumentException($seeCost
                    ? (string) __('This item has no saved cost. Enter its rate.')
                    : (string) __('This item has no saved cost. Ask someone who can see costs to enter its rate.'));
            }

            $value = Ratio::halfUp($cost, $baseMilli, 1000);
        }

        if ($value <= 0) {
            throw new InvalidArgumentException((string) __('Enter a rate above zero.'));
        }

        if ($value > PostingService::MAX_PAISE) {
            throw new InvalidArgumentException((string) __('That line is worth more than one voucher can hold. Enter it in parts.'));
        }

        return $value;
    }
}
