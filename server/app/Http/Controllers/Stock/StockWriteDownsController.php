<?php

declare(strict_types=1);

namespace App\Http\Controllers\Stock;

use App\Http\Controllers\Controller;
use App\Items\ItemAccess;
use App\Masters\DefaultMasters;
use App\Models\Branch;
use App\Models\Company;
use App\Models\StockWriteDown;
use App\Models\StockWriteDownLine;
use App\Models\User;
use App\Stock\NetRealisableValue;
use App\Stock\Quantity;
use App\Stock\StockAccess;
use App\Stock\StockWriteBacks;
use App\Stock\StockWriteDowns;
use App\Support\Decimal;
use App\Support\FieldErrors;
use App\Support\Rupees;
use App\Tax\TaxRates;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Stock → Write down to net realisable value (ADR 0032 amendment of
 * 25 Dec 2026, #121; provisional until the CA confirms).
 *
 *  - The form needs stock.adjust at the branch and see_cost_and_margin
 *    (StockWriteDowns::may): the branches offered are those, and the
 *    service checks again.
 *  - A run's page needs stock.view at its branch; its values only where
 *    see_cost_and_margin allows.
 */
final class StockWriteDownsController extends Controller
{
    /** Earlier runs listed under the form. */
    public const RECENT = 20;

    public function __construct(
        private readonly StockAccess $stock,
        private readonly ItemAccess $items,
        private readonly StockWriteDowns $writeDowns,
        private readonly StockWriteBacks $writeBacks,
    ) {}

    public function create(Request $request, #[CurrentUser] User $user): Response
    {
        return $this->form($request, $user, false);
    }

    /** Stock → Write back a write-down (#121 part 2). */
    public function createBack(Request $request, #[CurrentUser] User $user): Response
    {
        return $this->form($request, $user, true);
    }

    public function store(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        return $this->save($request, $user, false);
    }

    public function storeBack(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        return $this->save($request, $user, true);
    }

    private function form(Request $request, User $user, bool $back): Response
    {
        $input = $request->validate([
            'branch' => ['nullable', 'uuid'],
            'as_on' => ['nullable', 'date_format:Y-m-d'],
            'cost_basis' => ['nullable', 'in:amount,percent'],
            'cost' => ['nullable', 'string', 'max:20'],
        ]);
        $branches = array_values(array_filter($this->stock->adjustableBranches($user), fn (Branch $branch): bool => $back ? $this->writeBacks->may($user, $branch) : $this->writeDowns->may($user, $branch)));
        $branch = BranchOptions::pick($branches, isset($input['branch']) ? (string) $input['branch'] : null);
        $today = TaxRates::today()->toDateString();
        $offer = fn (): array => $branch === null ? ['lines' => [], 'more' => false, 'refused' => null] : $this->offer($user, $branch, $input, $today, $back);

        $props = [
            'branches' => BranchOptions::of($branches),
            'branchId' => $branch?->id,
            'today' => $today,
            'canSeeCost' => $this->items->canSeeCost($user),
            // A new ID for each visit: sending the same run twice posts it once.
            'entryId' => (string) Str::uuid7(),
            'recent' => fn (): array => $branch === null ? [] : $this->recent($branch, $back ? StockWriteDown::WRITE_BACK : StockWriteDown::WRITE_DOWN),
            // Asked for with "Show items", which puts the day in the URL: the
            // lines a run on that day would write down. Sent again with the
            // page while the URL has the day, so a refused save, redirected
            // back, keeps its lines and shows each refusal by its field.
            'offer' => isset($input['as_on']) ? $offer : Inertia::optional($offer),
        ];

        // Page names stay literal, so InertiaPagesTest finds each one.
        return $back ? Inertia::render('stock/write-back-form', $props) : Inertia::render('stock/write-down-form', $props);
    }

    private function save(Request $request, User $user, bool $back): RedirectResponse
    {
        $input = $request->validate([
            'branch_id' => ['required', 'uuid'],
            'entry_id' => ['required', 'uuid'],
            'as_on' => ['nullable', 'string', 'max:10'],
            'reason' => ['nullable', 'string', 'max:500'],
            'cost_basis' => ['nullable', 'in:amount,percent'],
            'cost' => ['nullable', 'string', 'max:20'],
            'lines' => ['required', 'array', 'min:1', 'max:500'],
            'lines.*.variant_id' => ['nullable', 'string', 'max:36'],
            'lines.*.nrv' => ['nullable', 'string', 'max:20'],
        ]);
        $branch = Branch::query()->findOrFail((string) $input['branch_id']);

        try {
            [$costPaise, $costPercent] = self::sellingCost($input);
            $arguments = [
                $user,
                $branch,
                strtolower((string) $input['entry_id']),
                (string) ($input['as_on'] ?? ''),
                (string) ($input['reason'] ?? ''),
                $costPaise,
                $costPercent,
                is_array($input['lines']) ? array_values($input['lines']) : [],
            ];
            $run = $back ? $this->writeBacks->post(...$arguments) : $this->writeDowns->post(...$arguments);
        } catch (FieldErrors $e) {
            return back()->withErrors($e->errors);
        } catch (AuthorizationException|InvalidArgumentException $e) {
            return back()->withErrors([$back ? 'write_back' : 'write_down' => $e->getMessage()]);
        }

        $run->load('voucher:id,number', 'correctionVoucher:id,number');
        $words = ['number' => $run->voucher->number, 'correction' => $run->correctionVoucher?->number];
        Inertia::flash('toast', ['type' => 'success', 'message' => match (true) {
            $back && $run->correctionVoucher === null => __('Stock written back as :number.', $words),
            $back => __('Stock written back as :number, with :correction for the units that left since.', $words),
            $run->correctionVoucher === null => __('Stock written down as :number.', $words),
            default => __('Stock written down as :number, with :correction for the units that left since.', $words),
        }]);

        return to_route('stock-write-downs.show', $run->id);
    }

    public function show(string $writeDown, #[CurrentUser] User $user): Response
    {
        // Found once the tenant is set, not by route binding (row-level security).
        $run = StockWriteDown::query()->with([
            'branch:id,name,company_id', 'creator:id,name', 'voucher:id,number,posting_date', 'correctionVoucher:id,number,posting_date',
            'lines.variant:id,item_id,options', 'lines.variant.item:id,name,base_unit_id', 'lines.variant.item.baseUnit:id,symbol,system_key',
            'lines.writesBack:id,write_down_id', 'lines.writesBack.writeDown:id,as_on,voucher_id', 'lines.writesBack.writeDown.voucher:id,number',
        ])->findOrFail($writeDown);
        abort_unless($this->stock->canView($user, $run->branch), 403);
        $seeCost = $this->items->canSeeCost($user);
        $cost = fn (?int $paise): ?int => $seeCost ? $paise : null;

        return Inertia::render('stock/write-down', [
            'run' => [
                'id' => $run->id,
                'kind' => $run->kind,
                'branch' => $run->branch->name,
                'company' => (string) Company::query()->whereKey($run->branch->company_id)->value('name'),
                'as_on' => $run->as_on->toDateString(),
                'reason' => $run->reason,
                'selling_cost_paise' => $cost($run->selling_cost_paise),
                'selling_cost_percent' => $run->selling_cost_percent === null ? null : Decimal::trim($run->selling_cost_percent),
                'posted_by' => $run->creator->name,
                'posted_at' => $run->created_at?->toIso8601String(),
                'voucher' => ['id' => $run->voucher->id, 'number' => $run->voucher->number, 'posting_date' => $run->voucher->posting_date->toDateString()],
                'correction' => $run->correctionVoucher === null ? null : ['id' => $run->correctionVoucher->id, 'number' => $run->correctionVoucher->number, 'posting_date' => $run->correctionVoucher->posting_date->toDateString()],
                // Linked both ways (#121 part 2): a write-down's write-backs, or the write-downs a write-back draws on.
                'linked' => $run->linkedRuns()->map(fn (StockWriteDown $linked): array => [
                    'id' => $linked->id,
                    'number' => $linked->voucher->number,
                    'as_on' => $linked->as_on->toDateString(),
                ])->values()->all(),
                'lines' => $run->lines->map(function (StockWriteDownLine $line) use ($cost): array {
                    $unit = $line->variant->item->baseUnit;
                    $held = Quantity::toMilli($line->held_on_date);

                    return [
                        'line_no' => $line->line_no,
                        'item' => $line->variant->item->name,
                        'variant' => $line->variant->options === [] ? null : implode(', ', array_values($line->variant->options)),
                        'unit' => DefaultMasters::shownSymbol($unit->system_key, $unit->symbol),
                        'per_unit' => DefaultMasters::shownPerSymbol($unit->system_key, $unit->symbol),
                        'held_on_date' => Quantity::fromMilli($held),
                        'held_now' => Quantity::fromMilli(Quantity::toMilli($line->held_now)),
                        'value_on_date_paise' => $cost($line->value_on_date_paise),
                        'selling_price_paise' => $cost($line->selling_price_paise),
                        'selling_cost_paise' => $cost($line->selling_cost_paise),
                        'offered_nrv_paise' => $cost($line->offered_nrv_paise),
                        'nrv_paise' => $cost($line->nrv_paise),
                        'value_at_nrv_paise' => $cost(NetRealisableValue::worth($line->nrv_paise, $held)),
                        'amount_paise' => $cost($line->amount_paise),
                        'corrected_paise' => $cost($line->corrected_paise),
                        // A write-back's line: the write-down it writes back.
                        'writes_back' => $line->writesBack === null ? null : [
                            'id' => $line->writesBack->writeDown->id,
                            'number' => $line->writesBack->writeDown->voucher->number,
                        ],
                    ];
                })->values()->all(),
            ],
            'canSeeCost' => $seeCost,
        ]);
    }

    /**
     * The lines a run would write down, or the refusal of the day or the
     * selling cost asked for (shown under its field).
     *
     * @param  array<string, mixed>  $input
     * @return array{lines: list<array<string, mixed>>, more: bool, refused: array<string, string>|null}
     */
    private function offer(User $user, Branch $branch, array $input, string $today, bool $back): array
    {
        try {
            [$costPaise, $costPercent] = self::sellingCost($input);
            $asOn = (string) ($input['as_on'] ?? $today);
            $offer = $back
                ? $this->writeBacks->offer($user, $branch, $asOn, $costPaise, $costPercent)
                : $this->writeDowns->offer($user, $branch, $asOn, $costPaise, $costPercent);
        } catch (FieldErrors $e) {
            return ['lines' => [], 'more' => false, 'refused' => $e->errors];
        } catch (InvalidArgumentException $e) {
            return ['lines' => [], 'more' => false, 'refused' => ['as_on' => $e->getMessage()]];
        }

        return [...$offer, 'refused' => null];
    }

    /**
     * The selling cost typed: an amount per unit in rupees, or a share of
     * the price, as [paise, percent]; none typed is nil.
     *
     * @param  array<string, mixed>  $input
     * @return array{0: int|null, 1: string|null}
     *
     * @throws FieldErrors
     */
    private static function sellingCost(array $input): array
    {
        $typed = trim((string) ($input['cost'] ?? ''));

        if ($typed === '') {
            return [null, null];
        }

        if (($input['cost_basis'] ?? 'amount') === 'percent') {
            $percent = Decimal::parse($typed, 2, 2);

            if ($percent === null || Decimal::compare($percent, NetRealisableValue::MAX_PERCENT) > 0) {
                throw FieldErrors::of('cost', (string) __('Enter a share below 100, such as 5 or 2.5.'));
            }

            return [null, Decimal::trim($percent)];
        }

        $paise = Rupees::toPaise($typed) ?? throw FieldErrors::of('cost', (string) __('Enter the selling cost in rupees, such as 12.50.'));

        return [$paise, null];
    }

    /**
     * The branch's latest runs, newest first: one query.
     *
     * @return list<array<string, mixed>>
     */
    private function recent(Branch $branch, string $kind): array
    {
        return array_values(StockWriteDown::query()
            ->where('branch_id', $branch->id)
            ->where('kind', $kind)
            ->orderByDesc('id')
            ->limit(self::RECENT)
            ->with(['voucher:id,number', 'correctionVoucher:id,number'])
            ->get()
            ->map(fn (StockWriteDown $run): array => [
                'id' => $run->id,
                'kind' => $run->kind,
                'as_on' => $run->as_on->toDateString(),
                'reason' => $run->reason,
                'voucher' => $run->voucher->number,
                'correction' => $run->correctionVoucher?->number,
            ])->all());
    }
}
