<?php

declare(strict_types=1);

namespace App\Http\Controllers\Counter;

use App\Counter\WebCounters;
use App\Http\Controllers\Controller;
use App\Items\ItemList;
use App\Masters\DefaultMasters;
use App\Models\Counter;
use App\Models\GstState;
use App\Models\Item;
use App\Models\ItemPack;
use App\Models\ItemVariant;
use App\Models\User;
use App\Sales\Discount;
use App\Sales\DocumentKind;
use App\Sales\DraftLine;
use App\Sales\InvoiceBuilder;
use App\Sales\InvoiceDraft;
use App\Sales\InvoiceRequest;
use App\Sales\InvoiceRequestLine;
use App\Settings\Settings;
use App\Support\Decimal;
use App\Support\FieldErrors;
use App\Tax\TaxRates;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The web counter at /counter (ADR 0035, W1): a full-screen billing page in
 * the back office, online only.
 *
 *  - show(): the counter picker, or the billing screen for one web counter
 *    the user may bill at, with what its receipt prints (Rule 46).
 *  - items(): finds what to sell, by barcode or SKU exactly, else by name.
 *  - preview(): the bill as InvoiceBuilder works it out, with the user's
 *    discount limit there, dated today in India. Nothing is saved: W2 adds
 *    saving, numbering and printing after S3. Each answer echoes the
 *    request's sequence, so the screen ignores one that arrives late.
 *
 * Behind `can:sales.bill` (held somewhere); each action checks the counter.
 */
final class WebCounterController extends Controller
{
    /** Matches a name search shows. */
    public const FOUND = 20;

    public function __construct(private readonly WebCounters $webCounters) {}

    public function show(Request $request, #[CurrentUser] User $user, Settings $settings): Response
    {
        $input = $request->validate(['counter' => ['nullable', 'uuid']]);
        $counters = $this->webCounters->counters($user);
        $chosen = null;

        foreach ($counters as $counter) {
            if (($input['counter'] ?? null) === $counter->id) {
                $chosen = $counter;
            }
        }

        if ($chosen === null && count($counters) === 1 && ! isset($input['counter'])) {
            $chosen = $counters[0];
        }

        return Inertia::render('counter/index', [
            'counters' => array_map(fn (Counter $counter): array => [
                'id' => $counter->id,
                'name' => $counter->name,
                'branch' => $counter->branch->name,
                'company' => $counter->branch->company->name ?? '',
            ], $counters),
            'till' => $chosen === null ? null : $this->till($user, $chosen, $settings),
            // "Back to back office" only for those with rights beyond billing.
            'backOffice' => ! $this->webCounters->onlyBills($user),
            // Where the GSTIN is added, for those who may: the company's
            // business profile, on the Settings page.
            'profileLink' => $chosen !== null && $chosen->branch->company !== null && Gate::forUser($user)->allows('settings.manage', [$chosen->branch->company])
                ? route('business-settings.index', ['level' => 'company:'.$chosen->branch->company_id], false).'#business-profile'
                : null,
        ]);
    }

    public function items(Request $request, #[CurrentUser] User $user, ItemList $list): JsonResponse
    {
        $input = $request->validate([
            'counter' => ['required', 'uuid'],
            'q' => ['required', 'string', 'max:100'],
        ]);
        $this->counterFor($user, (string) $input['counter']);
        $search = trim((string) $input['q']);

        $barcode = $list->byBarcode($search);

        if ($barcode !== null && $barcode->variant->archived_at === null && $barcode->variant->item->archived_at === null) {
            return response()->json(['exact' => true, 'matches' => $this->matches([[$barcode->variant, $barcode->pack]])]);
        }

        $sku = $list->bySku($search);

        if ($sku !== null && $sku->item->archived_at === null) {
            return response()->json(['exact' => true, 'matches' => $this->matches([[$sku, null]])]);
        }

        $items = $list->page($search, null, null, false, null, self::FOUND)['items'];
        $variants = ItemVariant::query()->whereIn('item_id', $items->pluck('id')->all())->whereNull('archived_at')
            ->orderByDesc('is_default')->orderBy('id')->limit(self::FOUND)->get();

        return response()->json(['exact' => false, 'matches' => $this->matches(array_values(array_map(fn (ItemVariant $variant): array => [$variant, null], $variants->all())))]);
    }

    public function preview(Request $request, #[CurrentUser] User $user, InvoiceBuilder $builder): JsonResponse
    {
        $input = $request->validate([
            'counter_id' => ['required', 'uuid'],
            'seq' => ['required', 'integer', 'min:0'],
            'lines' => ['present', 'array', 'max:'.InvoiceBuilder::MAX_LINES],
            'lines.*.variant_id' => ['required', 'uuid'],
            'lines.*.quantity' => ['required', 'string', 'max:20'],
            'lines.*.pack_id' => ['nullable', 'uuid'],
            'lines.*.discount_basis_points' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'lines.*.discount_paise' => ['nullable', 'integer', 'min:0', 'max:100000000000'],
            'bill_discount_basis_points' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'bill_discount_paise' => ['nullable', 'integer', 'min:0', 'max:100000000000'],
        ]);
        $counter = $this->counterFor($user, (string) $input['counter_id']);
        $seq = (int) $input['seq'];

        // A business without a GSTIN can't charge GST or issue a tax
        // invoice (ADR 0035 §9): the counter doesn't bill for it yet.
        if (! self::registered($counter)) {
            return response()->json(['seq' => $seq, 'errors' => ['counter_id' => self::unregisteredReason()]], 422);
        }

        /** @var list<array<string, mixed>> $asked */
        $asked = array_values($input['lines']);

        if ($asked === []) {
            return response()->json(['seq' => $seq, 'bill' => null]);
        }

        $request = new InvoiceRequest(
            // Never saved: W2's save brings the browser's own UUID.
            id: (string) Str::uuid7(),
            counter: $counter,
            documentDate: TaxRates::today()->toDateString(),
            lines: array_map(fn (array $line): InvoiceRequestLine => new InvoiceRequestLine(
                variantId: strtolower((string) $line['variant_id']),
                quantity: (string) $line['quantity'],
                packId: isset($line['pack_id']) ? strtolower((string) $line['pack_id']) : null,
                discount: self::discount($line['discount_basis_points'] ?? null, $line['discount_paise'] ?? null),
            ), $asked),
            maxDiscountBasisPoints: $this->webCounters->maxDiscount($user, $counter),
            billDiscount: self::discount($input['bill_discount_basis_points'] ?? null, $input['bill_discount_paise'] ?? null),
        );

        try {
            $draft = $builder->build($request);
        } catch (FieldErrors $refused) {
            return response()->json(['seq' => $seq, 'errors' => $refused->errors], 422);
        }

        return response()->json(['seq' => $seq, 'bill' => self::bill($draft)]);
    }

    /**
     * What the billing screen needs of a counter, and what its receipt
     * prints above the lines (CGST Rule 46).
     *
     * @return array<string, mixed>
     */
    private function till(User $user, Counter $counter, Settings $settings): array
    {
        $branch = $counter->branch;
        $company = $branch->company ?? throw new \LogicException('A branch belongs to a company.');
        $state = GstState::query()->find($company->state_code);
        $shownName = trim((string) $settings->get('business.display_name', $company));
        /** @var list<string> $modes */
        $modes = array_values(array_map('strval', (array) $settings->get('billing.payment_modes', $counter)));

        return [
            'id' => $counter->id,
            'name' => $counter->name,
            'code' => $counter->code,
            'branch' => $branch->name,
            'payment_modes' => $modes,
            'max_discount_basis_points' => $this->webCounters->maxDiscount($user, $counter),
            'paper' => (string) $settings->get('printing.paper', $counter),
            'registered' => self::registered($counter),
            'receipt' => [
                'name' => $shownName !== '' ? $shownName : $company->name,
                'legal_name' => $company->legal_name ?? $company->name,
                'gstin' => $company->gstin,
                'address' => trim((string) $settings->get('business.address', $branch)),
                'signatory' => trim((string) $settings->get('business.signatory_name', $branch)),
                'state_code' => $company->state_code,
                'state_name' => $state->name ?? $company->state_code,
                'intra_state_levy' => $state->intra_state_levy ?? 'SGST',
            ],
            'today' => TaxRates::today()->toDateString(),
        ];
    }

    private static function registered(Counter $counter): bool
    {
        return trim((string) $counter->branch->company?->gstin) !== '';
    }

    private static function unregisteredReason(): string
    {
        return (string) __('This business has no GSTIN, so it can\'t charge GST or issue a tax invoice. An Admin adds the GSTIN under Settings, in Business profile.');
    }

    private function counterFor(User $user, string $id): Counter
    {
        $counter = Counter::query()->with('branch.company')->find($id);

        abort_if($counter === null || ! $this->webCounters->mayBill($user, $counter), 403);

        return $counter;
    }

    /**
     * What a search found, each variant as one thing to sell: its name, the
     * unit, and the packs it is sold in.
     *
     * @param  list<array{0: ItemVariant, 1: ItemPack|null}>  $found
     * @return list<array<string, mixed>>
     */
    private function matches(array $found): array
    {
        if ($found === []) {
            return [];
        }

        $itemIds = array_values(array_unique(array_map(fn (array $one): string => $one[0]->item_id, $found)));
        $items = Item::query()->with('baseUnit:id,name,symbol,system_key,decimals,uqc_code')->whereIn('id', $itemIds)->get()->keyBy('id');
        $packs = ItemPack::query()->with('unit:id,name,symbol,system_key,decimals')->whereIn('item_id', $itemIds)->whereNull('archived_at')
            ->where('purpose', '!=', 'purchase')->orderBy('factor')->get()->groupBy('item_id');

        return array_map(function (array $one) use ($items, $packs): array {
            [$variant, $pack] = $one;
            /** @var Item $item */
            $item = $items->get($variant->item_id);
            $unit = $item->baseUnit;
            $options = array_values($variant->options);

            return [
                'variant_id' => $variant->id,
                'name' => $options === [] ? $item->name : $item->name.' ('.implode(', ', $options).')',
                'sku' => $variant->sku,
                'unit' => DefaultMasters::shownSymbol($unit->system_key, $unit->symbol),
                // For exactly one: "1 pc".
                'per_unit' => DefaultMasters::shownPerSymbol($unit->system_key, $unit->symbol),
                'decimals' => $unit->decimals,
                'pack_id' => $pack !== null && $pack->archived_at === null && $pack->purpose !== 'purchase' ? $pack->id : null,
                'packs' => array_values(($packs->get($item->id) ?? collect())->map(fn (ItemPack $one): array => [
                    'id' => $one->id,
                    'unit' => DefaultMasters::shownSymbol($one->unit->system_key, $one->unit->symbol),
                    'per_unit' => DefaultMasters::shownPerSymbol($one->unit->system_key, $one->unit->symbol),
                    'decimals' => $one->unit->decimals,
                    'factor' => Decimal::trim($one->factor),
                ])->all()),
            ];
        }, $found);
    }

    private static function discount(mixed $basisPoints, mixed $paise): ?Discount
    {
        return match (true) {
            is_numeric($basisPoints) && (int) $basisPoints > 0 => Discount::percent((int) $basisPoints),
            is_numeric($paise) && (int) $paise > 0 => Discount::amount((int) $paise),
            default => null,
        };
    }

    /**
     * The bill as the screen and the receipt preview show it.
     *
     * @return array<string, mixed>
     */
    private static function bill(InvoiceDraft $draft): array
    {
        $tax = $draft->tax;
        $summary = [];

        $state = GstState::query()->find($draft->placeOfSupply);
        // Each line's tax kind names the document (Rules 46, 46A, 49).
        $kindOf = fn (DraftLine $line): string => $line->tax->taxKind;

        // Tax by rate, with exempt, nil-rated and non-GST lines apart from
        // a taxable 0%.
        foreach ($draft->lines as $line) {
            $key = $line->tax->rate.'|'.$line->tax->cessRate.'|'.$kindOf($line);
            $summary[$key] ??= ['rate' => $line->tax->rate, 'cess_rate' => $line->tax->cessRate, 'tax_kind' => $kindOf($line), 'taxable_paise' => 0, 'cgst_paise' => 0, 'sgst_paise' => 0, 'igst_paise' => 0, 'cess_paise' => 0];
            $summary[$key]['taxable_paise'] += $line->tax->taxablePaise;
            $summary[$key]['cgst_paise'] += $line->tax->cgstPaise;
            $summary[$key]['sgst_paise'] += $line->tax->sgstPaise;
            $summary[$key]['igst_paise'] += $line->tax->igstPaise;
            $summary[$key]['cess_paise'] += $line->tax->cessPaise;
        }

        return [
            'date' => $draft->documentDate,
            'document_kind' => DocumentKind::of(array_map($kindOf, $draft->lines)),
            'place_of_supply' => ['code' => $draft->placeOfSupply, 'name' => $state->name ?? $draft->placeOfSupply],
            'inter_state' => $draft->interState,
            'prices_include_tax' => $draft->pricesIncludeTax,
            'lines' => array_map(fn (DraftLine $line): array => [
                'variant_id' => $line->variant->id,
                'name' => $line->name(),
                'hsn' => $line->item->hsn_code,
                'uqc' => $line->unit->uqc_code,
                'unit' => DefaultMasters::shownSymbol($line->unit->system_key, $line->unit->symbol),
                'per_unit' => DefaultMasters::shownPerSymbol($line->unit->system_key, $line->unit->symbol),
                'quantity' => Decimal::trim($line->quantity),
                'tax_kind' => $kindOf($line),
                'price_paise' => $line->price->pricePaise,
                'gross_paise' => $line->tax->grossPaise,
                'discount_paise' => $line->tax->lineDiscountPaise + $line->tax->billDiscountPaise,
                'taxable_paise' => $line->tax->taxablePaise,
                'rate' => Decimal::trim($line->tax->rate),
                'cess_rate' => Decimal::trim($line->tax->cessRate),
                'tax_paise' => $line->tax->cgstPaise + $line->tax->sgstPaise + $line->tax->igstPaise + $line->tax->cessPaise,
                'total_paise' => $line->tax->totalPaise,
            ], $draft->lines),
            'tax_summary' => array_values(array_map(fn (array $row): array => [...$row, 'rate' => Decimal::trim($row['rate']), 'cess_rate' => Decimal::trim($row['cess_rate'])], $summary)),
            'totals' => [
                'gross_paise' => $tax->grossPaise,
                'discount_paise' => $tax->discountPaise,
                'taxable_paise' => $tax->taxablePaise,
                'exempt_paise' => $tax->exemptPaise,
                'nil_rated_paise' => $tax->nilRatedPaise,
                'non_gst_paise' => $tax->nonGstPaise,
                'cgst_paise' => $tax->cgstPaise,
                'sgst_paise' => $tax->sgstPaise,
                'igst_paise' => $tax->igstPaise,
                'cess_paise' => $tax->cessPaise,
                'round_off_paise' => $tax->roundOffPaise,
                'total_paise' => $tax->totalPaise,
            ],
        ];
    }
}
