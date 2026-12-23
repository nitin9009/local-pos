<?php

declare(strict_types=1);

namespace App\Http\Controllers\Counter;

use App\Counter\ReceiptBill;
use App\Counter\WebCounterReturns;
use App\Counter\WebCounters;
use App\Counter\WebCounterSales;
use App\Http\Controllers\Controller;
use App\Items\ItemList;
use App\Masters\DefaultMasters;
use App\Models\Counter;
use App\Models\GstState;
use App\Models\Item;
use App\Models\ItemPack;
use App\Models\ItemVariant;
use App\Models\Party;
use App\Models\SalesInvoice;
use App\Models\User;
use App\Parties\PartyAccess;
use App\Parties\Phone;
use App\Sales\Buyer;
use App\Sales\Discount;
use App\Sales\InvoiceBuilder;
use App\Sales\InvoiceRequest;
use App\Sales\InvoiceRequestLine;
use App\Sales\Payment;
use App\Settings\Settings;
use App\Support\Decimal;
use App\Support\FieldErrors;
use App\Support\Rupees;
use App\Tax\TaxRates;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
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
 *    discount limit there, dated today in India. Nothing is saved. Each
 *    answer echoes the request's sequence, so the screen ignores one that
 *    arrives late.
 *  - save(): saves, numbers and posts the bill (W2a, WebCounterSales),
 *    refusing whatever the preview refuses; answers with what its receipt
 *    prints.
 *  - upiQr(): the QR for a UPI payment of an amount, to the counter's UPI
 *    ID (ADR 0035 §12).
 *  - customers(): the customer picker (W2a-2), by phone or GSTIN exactly,
 *    with the phone masked for those who may not manage parties.
 *
 * Behind `can:sales.bill` (held somewhere); each action checks the counter.
 */
final class WebCounterController extends Controller
{
    /** Matches a name search shows. */
    public const FOUND = 20;

    /** Customers the picker shows for one phone number. */
    public const CUSTOMERS = 10;

    public function __construct(
        private readonly WebCounters $webCounters,
        private readonly WebCounterReturns $returns,
    ) {}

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
            ...self::billRules(),
            'seq' => ['required', 'integer', 'min:0'],
        ]);
        $counter = $this->counterFor($user, (string) $input['counter_id']);
        $seq = (int) $input['seq'];

        // A business without a GSTIN can't charge GST or issue a tax
        // invoice (ADR 0035 §9): the counter doesn't bill for it yet.
        if (! self::registered($counter)) {
            return response()->json(['seq' => $seq, 'errors' => ['counter_id' => self::unregisteredReason()]], 422);
        }

        if ($input['lines'] === []) {
            return response()->json(['seq' => $seq, 'bill' => null]);
        }

        try {
            // Never saved, so any UUID will do.
            $draft = $builder->build($this->invoiceRequest((string) Str::uuid7(), $user, $counter, $input));
        } catch (FieldErrors $refused) {
            return response()->json(['seq' => $seq, 'errors' => $refused->errors], 422);
        }

        return response()->json(['seq' => $seq, 'bill' => ReceiptBill::ofDraft($draft)]);
    }

    /**
     * Saves, numbers and posts the bill (W2a). `id` is the UUID the browser
     * made when the bill started: sent again, the first invoice comes back.
     * Credit needs the customer, which W2a-2's picker brings.
     */
    public function save(Request $request, #[CurrentUser] User $user, WebCounterSales $sales): JsonResponse
    {
        $input = $request->validate([
            ...self::billRules(),
            'id' => ['required', 'uuid'],
            'lines' => ['required', 'array', 'min:1', 'max:'.InvoiceBuilder::MAX_LINES],
            'payments' => ['required', 'array', 'min:1', 'max:20'],
            'payments.*.mode' => ['required', 'string', 'in:cash,upi,card,credit'],
            'payments.*.amount_paise' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'payments.*.tendered_paise' => ['nullable', 'integer', 'min:1', 'max:100000000000'],
        ]);
        $counter = $this->counterFor($user, (string) $input['counter_id']);

        if (! self::registered($counter)) {
            return response()->json(['errors' => ['counter_id' => self::unregisteredReason()]], 422);
        }

        /** @var list<array{mode: string, amount_paise: int, tendered_paise?: int|null}> $paid */
        $paid = array_values($input['payments']);
        $payments = array_map(fn (array $payment): Payment => new Payment(
            (string) $payment['mode'],
            (int) $payment['amount_paise'],
            isset($payment['tendered_paise']) ? (int) $payment['tendered_paise'] : null,
        ), $paid);

        try {
            $invoice = $sales->save($user, $this->invoiceRequest(strtolower((string) $input['id']), $user, $counter, $input), $payments);
        } catch (FieldErrors $refused) {
            return response()->json(['errors' => $refused->errors], 422);
        }

        return response()->json(['invoice' => self::saved($invoice)]);
    }

    /**
     * The QR a customer scans to pay the amount by UPI: a standard UPI link
     * (pa, pn, am, cu) to the counter's UPI ID, as an SVG image. Null with no
     * UPI ID set: UPI is then taken without a QR.
     */
    public function upiQr(Request $request, #[CurrentUser] User $user, Settings $settings): JsonResponse
    {
        $input = $request->validate([
            'counter' => ['required', 'uuid'],
            'amount_paise' => ['required', 'integer', 'min:1', 'max:100000000000'],
        ]);
        $counter = $this->counterFor($user, (string) $input['counter']);
        $upiId = trim((string) $settings->get('billing.upi_id', $counter));

        if ($upiId === '') {
            return response()->json(['qr' => null]);
        }

        $company = $counter->branch->company ?? throw new \LogicException('A branch belongs to a company.');
        $shownName = trim((string) $settings->get('business.display_name', $company));
        // The UPI ID's characters are checked when it is set, so it goes in
        // as it is; apps differ on reading an escaped "@".
        $link = 'upi://pay?pa='.$upiId
            .'&pn='.rawurlencode($shownName !== '' ? $shownName : $company->name)
            .'&am='.Rupees::fromPaise((int) $input['amount_paise'])
            .'&cu=INR';
        $svg = (new Writer(new ImageRenderer(new RendererStyle(240, 2), new SvgImageBackEnd)))->writeString($link);

        return response()->json([
            'qr' => 'data:image/svg+xml;base64,'.base64_encode($svg),
            'upi_id' => $upiId,
        ]);
    }

    /**
     * The customers a phone number or a GSTIN finds (W2a-2): active
     * customers only, by `=` (ADR 0014: leakproof under row-level
     * security). A basic picker; customers are added in the back office
     * (A8 brings capture at the counter).
     */
    public function customers(Request $request, #[CurrentUser] User $user, PartyAccess $access): JsonResponse
    {
        $input = $request->validate([
            'counter' => ['required', 'uuid'],
            'q' => ['required', 'string', 'max:30'],
        ]);
        $this->counterFor($user, (string) $input['counter']);
        $search = trim((string) $input['q']);
        $phone = Phone::normalise($search);
        $gstin = strtoupper((string) preg_replace('/\s+/', '', $search));
        $gstin = preg_match('/^[0-9]{2}[0-9A-Z]{13}$/', $gstin) === 1 ? $gstin : null;

        if ($phone === null && $gstin === null) {
            return response()->json(['errors' => ['q' => __('Type a 10-digit phone number or a 15-character GSTIN.')]], 422);
        }

        $full = $access->canManage($user);
        $found = Party::query()
            ->whereNull('archived_at')
            ->where('is_customer', true)
            ->where(fn ($query) => $phone !== null ? $query->where('phone', $phone) : $query->where('gstin', $gstin))
            ->orderByDesc('id')
            ->limit(self::CUSTOMERS)
            ->get(['id', 'name', 'gstin', 'phone', 'state_code']);
        $states = GstState::query()->whereIn('code', $found->pluck('state_code')->unique()->values()->all())->pluck('name', 'code');

        return response()->json(['customers' => $found->map(fn (Party $party): array => [
            'id' => $party->id,
            'name' => $party->name,
            'gstin' => $party->gstin,
            'phone' => $party->phone === null ? null : ($full ? Phone::display($party->phone) : Phone::mask($party->phone)),
            'state' => ['code' => $party->state_code, 'name' => (string) ($states[$party->state_code] ?? $party->state_code)],
        ])->values()->all()]);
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
        $limits = $this->returns->limits($user, $counter);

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
            // Empty: UPI is taken without a QR.
            'upi_id' => trim((string) $settings->get('billing.upi_id', $counter)),
            // Rule 46(f): from this total, a buyer without a GSTIN is named.
            'buyer_details_from_paise' => InvoiceBuilder::BUYER_DETAILS_FROM_PAISE,
            // The states a buyer may be from (not legacy codes).
            'states' => GstState::query()->forCompanies()->orderBy('code')->get(['code', 'name'])
                ->map(fn (GstState $one): array => ['code' => $one->code, 'name' => $one->name])->values()->all(),
            'today' => TaxRates::today()->toDateString(),
            // Returns (W2b-1): whether this user may take them here, their
            // return limit, and whether they may refund more in a mode than
            // the bill took in it.
            'returns' => $this->returns->mayReturn($user, $counter) ? [
                'max_return_paise' => $limits->maxReturnPaise,
                'may_exceed_mode_caps' => $limits->mayExceedModeCaps,
            ] : null,
        ];
    }

    /**
     * What the preview and the save both take: the counter, the lines and
     * the discounts.
     *
     * @return array<string, list<mixed>>
     */
    private static function billRules(): array
    {
        return [
            'counter_id' => ['required', 'uuid'],
            'lines' => ['present', 'array', 'max:'.InvoiceBuilder::MAX_LINES],
            'lines.*.variant_id' => ['required', 'uuid'],
            'lines.*.quantity' => ['required', 'string', 'max:20'],
            'lines.*.pack_id' => ['nullable', 'uuid'],
            'lines.*.discount_basis_points' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'lines.*.discount_paise' => ['nullable', 'integer', 'min:0', 'max:100000000000'],
            'bill_discount_basis_points' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'bill_discount_paise' => ['nullable', 'integer', 'min:0', 'max:100000000000'],
            'party_id' => ['nullable', 'uuid'],
            'buyer' => ['nullable', 'array'],
            'buyer.name' => ['nullable', 'string', 'max:200'],
            'buyer.address' => ['nullable', 'string', 'max:500'],
            'buyer.delivery_address' => ['nullable', 'string', 'max:500'],
            'buyer.state_code' => ['nullable', 'string', 'size:2'],
        ];
    }

    /**
     * The bill as asked for, dated today in India, with the user's discount
     * limit at the counter.
     *
     * @param  array<string, mixed>  $input  validated by billRules()
     */
    private function invoiceRequest(string $id, User $user, Counter $counter, array $input): InvoiceRequest
    {
        /** @var list<array<string, mixed>> $asked */
        $asked = array_values((array) $input['lines']);

        return new InvoiceRequest(
            id: $id,
            counter: $counter,
            documentDate: TaxRates::today()->toDateString(),
            lines: array_map(fn (array $line): InvoiceRequestLine => new InvoiceRequestLine(
                variantId: strtolower((string) $line['variant_id']),
                quantity: (string) $line['quantity'],
                packId: isset($line['pack_id']) ? strtolower((string) $line['pack_id']) : null,
                discount: self::discount($line['discount_basis_points'] ?? null, $line['discount_paise'] ?? null),
            ), $asked),
            maxDiscountBasisPoints: $this->webCounters->maxDiscount($user, $counter),
            partyId: isset($input['party_id']) ? strtolower((string) $input['party_id']) : null,
            billDiscount: self::discount($input['bill_discount_basis_points'] ?? null, $input['bill_discount_paise'] ?? null),
            buyer: self::buyer($input['buyer'] ?? null),
        );
    }

    /**
     * A saved invoice, as the screen shows it and its receipt prints it.
     *
     * @return array<string, mixed>
     */
    private static function saved(SalesInvoice $invoice): array
    {
        return [
            'id' => $invoice->id,
            'number' => $invoice->number,
            'bill' => ReceiptBill::ofInvoice($invoice),
            'payments' => ReceiptBill::payments($invoice),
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

    /** What was typed of the buyer, or null with nothing typed. */
    private static function buyer(mixed $typed): ?Buyer
    {
        if (! is_array($typed)) {
            return null;
        }

        $text = fn (string $key): ?string => isset($typed[$key]) && is_string($typed[$key]) ? $typed[$key] : null;
        $buyer = new Buyer($text('name'), $text('address'), $text('delivery_address'), $text('state_code'));

        return $buyer->isEmpty() ? null : $buyer;
    }

    private static function discount(mixed $basisPoints, mixed $paise): ?Discount
    {
        return match (true) {
            is_numeric($basisPoints) && (int) $basisPoints > 0 => Discount::percent((int) $basisPoints),
            is_numeric($paise) && (int) $paise > 0 => Discount::amount((int) $paise),
            default => null,
        };
    }
}
