<?php

declare(strict_types=1);

namespace App\Http\Controllers\Masters;

use App\Http\Controllers\Concerns\AttemptsChanges;
use App\Http\Controllers\Controller;
use App\Imports\Imports;
use App\Items\ItemAccess;
use App\Masters\DefaultMasters;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Import;
use App\Models\ImportRow;
use App\Models\Unit;
use App\Models\User;
use App\Parties\PartyAccess;
use App\Tax\TaxRateLabels;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Masters → Import items, Import packs, and Import customers and suppliers; Stock →
 * Import opening stock; Accounts → Import opening balances (ADR 0033).
 * One page per kind: the route's name says which, and its `can:` asks for
 * that kind's permission. Imports asks for it again, and refuses support
 * access; each record's own service checks it once more as it saves.
 * Costs and stock values are sent only where see_cost_and_margin allows.
 */
final class ImportsController extends Controller
{
    use AttemptsChanges;

    /** Imports the page lists. */
    public const RECENT = 20;

    /** Records a check shows before it is confirmed. */
    public const PREVIEW = 100;

    /** Records that couldn't be saved, shown after the run. */
    public const FAILED = 500;

    public function __construct(
        private readonly Imports $imports,
        private readonly ItemAccess $items,
        private readonly PartyAccess $parties,
        private readonly TaxRateLabels $taxRates,
        private readonly Gate $gate,
    ) {}

    public function index(Request $request, #[CurrentUser] User $user): Response
    {
        $kind = self::kindOf($request);
        $reader = $this->imports->kind($kind);
        $recent = Import::query()
            ->where('kind', $kind)
            ->with('creator:id,name')
            ->orderByDesc('id')
            ->limit(self::RECENT)
            ->get();

        return Inertia::render('imports/index', [
            'kind' => $kind,
            'columns' => array_map(fn (string $column): array => [
                'key' => $column,
                'required' => in_array($column, $reader->required(), true),
            ], $reader->columns()),
            'canImport' => $this->imports->may($user, $kind),
            'canSeeCost' => in_array($kind, ['items', 'opening_stock'], true) && $this->items->canSeeCost($user),
            'canSetCredit' => $kind === 'parties' && $this->parties->canManageWholeBusiness($user),
            // What the tax_rate, unit, pack_unit, branch and company columns accept, to copy from.
            'taxRateNames' => $kind === 'items' ? array_column($this->taxRates->today(), 'label') : [],
            'unitNames' => in_array($kind, ['items', 'opening_stock', 'packs'], true) ? Unit::query()->whereNull('archived_at')->orderBy('name')->get(['name', 'symbol', 'system_key'])->map(fn (Unit $unit): array => [
                'name' => DefaultMasters::shownName('units', $unit->system_key, $unit->name),
                'symbol' => DefaultMasters::shownSymbol($unit->system_key, $unit->symbol),
            ])->values()->all() : [],
            'branchCodes' => $kind === 'opening_stock' ? Branch::query()->whereNull('archived_at')->orderBy('code')->get(['code', 'name'])->map(fn (Branch $branch): string => "{$branch->code} ({$branch->name})")->values()->all() : [],
            'companyNames' => $kind === 'opening_balances' ? Company::query()->whereNull('archived_at')->orderBy('name')->get(['name', 'gstin'])->map(fn (Company $company): string => $company->gstin === null ? $company->name : "{$company->name} ({$company->gstin})")->values()->all() : [],
            'recent' => $recent->map(fn (Import $import): array => [
                'id' => $import->id,
                'status' => Imports::status($import),
                'file_name' => $import->file_name,
                'uploaded_at' => $import->created_at?->toIso8601String(),
                'uploaded_by' => $import->creator?->name,
                'records' => $import->record_count,
                'created' => $import->created_count,
                'skipped' => $import->skipped_count,
                'failed' => $import->failed_count,
                'errors' => $import->error_count,
            ])->values()->all(),
        ]);
    }

    public function store(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $kind = self::kindOf($request);
        $request->validate([
            'file' => ['required', 'file', 'max:1024'],
        ], [
            'file.max' => __('A file can be up to 1 MB. Split it into smaller files.'),
        ]);
        $file = $request->file('file');

        if (! $file instanceof UploadedFile) {
            return back()->withErrors(['file' => __('The file couldn’t be read. Try uploading it again.')]);
        }

        try {
            $import = $this->imports->upload($user, $kind, $file->getClientOriginalName(), (string) $file->get());
        } catch (AuthorizationException|InvalidArgumentException $e) {
            return back()->withErrors(['file' => $e->getMessage()]);
        }

        return to_route("imports.{$kind}.show", ['import' => $import->id]);
    }

    public function show(Request $request, #[CurrentUser] User $user, string $import): Response
    {
        $kind = self::kindOf($request);
        $import = self::find($kind, $import);
        $import->loadMissing('creator:id,name');
        $status = Imports::status($import);
        $seeCost = in_array($kind, ['items', 'opening_stock'], true) && $this->items->canSeeCost($user);
        $earlier = Import::query()
            ->where('kind', $kind)
            ->where('sha256', $import->sha256)
            ->whereKeyNot($import->id)
            ->whereNotNull('confirmed_at')
            ->with('creator:id,name')
            ->orderBy('confirmed_at')
            ->first();
        $rows = ImportRow::query()
            ->where('import_id', $import->id)
            ->orderBy('position')
            ->limit(self::PREVIEW)
            ->get();
        $failed = $import->failed_count === 0 ? collect() : ImportRow::query()
            ->where('import_id', $import->id)
            ->where('status', ImportRow::STATUS_FAILED)
            ->orderBy('position')
            ->limit(self::FAILED)
            ->get();
        $errors = $import->errors ?? [];

        return Inertia::render('imports/show', [
            'kind' => $kind,
            'import' => [
                'id' => $import->id,
                'status' => $status,
                'file_name' => $import->file_name,
                'file_bytes' => $import->file_bytes,
                'uploaded_at' => $import->created_at?->toIso8601String(),
                'uploaded_by' => $import->creator?->name,
                'expires_at' => $status === Import::STATUS_READY ? $import->created_at?->addHours(Imports::EXPIRES_HOURS)->toIso8601String() : null,
                'confirmed_at' => $import->confirmed_at?->toIso8601String(),
                'finished_at' => $import->finished_at?->toIso8601String(),
                'lines' => $import->line_count,
                'records' => $import->record_count,
                'created' => $import->created_count,
                'skipped' => $import->skipped_count,
                'failed' => $import->failed_count,
                'error_count' => $import->error_count,
                'errors' => $errors,
                'summary' => self::summary($kind, $import->summary, $seeCost),
                'adds_to_existing' => Imports::addsToExisting($import),
                'stopped_because' => $import->stopped_because,
                'details_cleared' => $import->contacts_cleared_at !== null,
                'can_confirm' => $status === Import::STATUS_READY && $import->created_by === $user->id && $this->imports->may($user, $kind),
                'can_carry_on' => Imports::canCarryOn($import) && $this->imports->may($user, $kind),
                'earlier' => $earlier === null ? null : [
                    'id' => $earlier->id,
                    'at' => $earlier->confirmed_at?->toIso8601String(),
                    'by' => $earlier->creator?->name,
                ],
            ],
            'rows' => $rows->map(fn (ImportRow $row): array => $this->row($kind, $row, $seeCost))->values()->all(),
            'failedRows' => $failed->map(fn (ImportRow $row): array => $this->row($kind, $row, $seeCost))->values()->all(),
            'canSeeCost' => $seeCost,
            // A locked first day links to Financial years for those who may unlock it.
            'canUnlock' => $this->gate->forUser($user)->allows('financial_years.lock'),
        ]);
    }

    public function confirm(Request $request, #[CurrentUser] User $user, string $import): RedirectResponse
    {
        $import = self::find(self::kindOf($request), $import);

        return $this->attemptChange(
            fn () => $this->imports->confirm($user, $import, $request->boolean('acknowledge')),
            __('Import started. You can leave this page: it carries on without you.'),
            'import',
        );
    }

    public function carryOn(Request $request, #[CurrentUser] User $user, string $import): RedirectResponse
    {
        $import = self::find(self::kindOf($request), $import);

        return $this->attemptChange(
            fn () => $this->imports->carryOn($user, $import),
            __('Import carrying on from where it stopped.'),
            'import',
        );
    }

    /**
     * A record as the page shows it: its lines, what happened, and the few
     * values that tell it apart. Nothing once the details are cleared.
     *
     * @return array<string, mixed>
     */
    private function row(string $kind, ImportRow $row, bool $seeCost): array
    {
        return [
            'position' => $row->position,
            'first_line' => $row->first_line,
            'last_line' => $row->last_line,
            'status' => $row->status,
            'existing_id' => $row->existing_id,
            'record_id' => $row->record_id,
            'differs' => $row->differs ?? [],
            'message' => $row->message,
            'shown' => $row->data === null ? null : match ($kind) {
                'items' => self::item($row->data, $seeCost),
                'parties' => self::party($row->data),
                'opening_stock' => self::openingStock($row->data, $seeCost),
                'packs' => self::pack($row->data),
                default => self::openingBalances($row->data),
            },
        ];
    }

    /**
     * The check's summary; opening stock's values only where cost may be
     * seen.
     *
     * @param  array<string, mixed>|null  $summary
     * @return array<string, mixed>|null
     */
    private static function summary(string $kind, ?array $summary, bool $seeCost): ?array
    {
        if ($summary === null || $kind !== 'opening_stock' || $seeCost || ! is_array($summary['totals'] ?? null)) {
            return $summary;
        }

        $summary['totals'] = array_map(fn (mixed $total): mixed => is_array($total) ? ['value_paise' => null] + $total : $total, $summary['totals']);

        return $summary;
    }

    /**
     * One opening stock voucher of a file: its branch, part, and lines, each
     * in the unit written and the base unit. Values only where cost may be
     * seen.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function openingStock(array $data, bool $seeCost): array
    {
        $lines = is_array($data['lines'] ?? null) ? $data['lines'] : [];

        return [
            'name' => $data['branch'] ?? null,
            'code' => $data['code'] ?? null,
            'company' => $data['company'] ?? null,
            'part' => $data['part'] ?? 1,
            'parts' => $data['parts'] ?? 1,
            'value_paise' => $seeCost ? ($data['value_paise'] ?? null) : null,
            'lines' => array_values(array_map(fn (mixed $line): array => is_array($line) ? [
                'line' => $line['line'] ?? null,
                'item' => $line['item'] ?? null,
                'options' => $line['options'] ?? [],
                'quantity' => $line['quantity_shown'] ?? null,
                'base_quantity' => $line['base_shown'] ?? null,
                'value_paise' => $seeCost ? ($line['value_paise'] ?? null) : null,
                'saved_cost' => (bool) ($line['saved_cost'] ?? false),
                'again' => (bool) ($line['again'] ?? false),
            ] : [], $lines)),
        ];
    }

    /**
     * One opening balance voucher of a file: its company, part, and lines.
     * Parties by name and GSTIN, never their contact details.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function openingBalances(array $data): array
    {
        $lines = is_array($data['lines'] ?? null) ? $data['lines'] : [];

        return [
            'name' => $data['company'] ?? null,
            'part' => $data['part'] ?? 1,
            'parts' => $data['parts'] ?? 1,
            'debit_paise' => $data['debit_paise'] ?? null,
            'credit_paise' => $data['credit_paise'] ?? null,
            'lines' => array_values(array_map(fn (mixed $line): array => is_array($line) ? [
                'line' => $line['line'] ?? null,
                'party' => $line['party'] ?? null,
                'gstin' => $line['gstin'] ?? null,
                'account' => $line['account'] ?? null,
                'side' => $line['side'] ?? null,
                'paise' => $line['paise'] ?? null,
                'again' => (bool) ($line['again'] ?? false),
            ] : [], $lines)),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function item(array $data, bool $seeCost): array
    {
        $item = is_array($data['item'] ?? null) ? $data['item'] : [];
        $shown = is_array($data['shown'] ?? null) ? $data['shown'] : [];
        $variants = is_array($data['variants'] ?? null) ? $data['variants'] : [];

        return [
            'name' => $item['name'] ?? null,
            'unit' => $shown['unit'] ?? null,
            'tax_rate' => $shown['tax_rate'] ?? null,
            'category' => $item['category'] ?? null,
            'brand' => $item['brand'] ?? null,
            'variants' => array_values(array_map(fn (mixed $variant): array => is_array($variant) ? [
                'options' => $variant['options'] ?? [],
                'sku' => $variant['sku'] ?? null,
                'barcode' => $variant['barcode'] ?? null,
                'sale_price_paise' => $variant['sale_price_paise'] ?? null,
                'mrp_paise' => $variant['mrp_paise'] ?? null,
                'cost_paise' => $seeCost ? ($variant['cost_paise'] ?? null) : null,
            ] : [], $variants)),
        ];
    }

    /**
     * A pack of an item, with its price and each variant's barcode for it;
     * links go to the item.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function pack(array $data): array
    {
        $variants = is_array($data['variants'] ?? null) ? $data['variants'] : [];

        return [
            'name' => $data['item'] ?? null,
            'item_id' => $data['item_id'] ?? null,
            'pack' => $data['pack'] ?? null,
            'price_paise' => $data['price_paise'] ?? null,
            'variants' => array_values(array_map(fn (mixed $variant): array => is_array($variant) ? [
                'sku' => $variant['sku'] ?? null,
                'options' => $variant['options'] ?? [],
                'barcode' => $variant['barcode'] ?? null,
            ] : [], $variants)),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function party(array $data): array
    {
        $party = is_array($data['party'] ?? null) ? $data['party'] : [];
        $shown = is_array($data['shown'] ?? null) ? $data['shown'] : [];

        return [
            'name' => $party['name'] ?? null,
            'customer' => (bool) ($party['is_customer'] ?? false),
            'supplier' => (bool) ($party['is_supplier'] ?? false),
            'gstin' => $party['gstin'] ?? null,
            'phone' => $party['phone'] ?? null,
            'city' => $party['city'] ?? null,
            'state' => $shown['state'] ?? null,
            'customer_group' => $data['customer_group'] ?? null,
            'same_name' => (bool) ($shown['same_name'] ?? false),
        ];
    }

    /**
     * An import of this kind, loaded here rather than by route-model binding,
     * which runs before the business is set and so finds no tenant's rows.
     */
    private static function find(string $kind, string $id): Import
    {
        return Import::query()->whereKey($id)->where('kind', $kind)->firstOrFail();
    }

    /**
     * The kind, from the route's name: imports.items.show is items. Not a
     * route default, which Laravel would pass to the action as an argument.
     */
    private static function kindOf(Request $request): string
    {
        $kind = explode('.', (string) $request->route()?->getName())[1] ?? '';

        return in_array($kind, Import::KINDS, true) ? $kind : abort(404);
    }
}
