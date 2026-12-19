<?php

declare(strict_types=1);

namespace App\Http\Controllers\Masters;

use App\Http\Controllers\Concerns\AttemptsChanges;
use App\Http\Controllers\Controller;
use App\Imports\Imports;
use App\Items\ItemAccess;
use App\Masters\DefaultMasters;
use App\Models\Import;
use App\Models\ImportRow;
use App\Models\Unit;
use App\Models\User;
use App\Parties\PartyAccess;
use App\Tax\TaxRateLabels;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Masters → Import items, and Import customers and suppliers (ADR 0033).
 * One page per kind: the route's name says which, and its `can:` asks for that
 * kind's manage permission. Imports asks for it again, and refuses support
 * access; each record's own service checks it once more as it saves.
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
            'canSeeCost' => $kind === 'items' && $this->items->canSeeCost($user),
            'canSetCredit' => $kind === 'parties' && $this->parties->canManageWholeBusiness($user),
            // What the tax_rate and unit columns accept, to copy from.
            'taxRateNames' => $kind === 'items' ? array_column($this->taxRates->today(), 'label') : [],
            'unitNames' => $kind === 'items' ? Unit::query()->whereNull('archived_at')->orderBy('name')->get(['name', 'symbol', 'system_key'])->map(fn (Unit $unit): array => [
                'name' => DefaultMasters::shownName('units', $unit->system_key, $unit->name),
                'symbol' => DefaultMasters::shownSymbol($unit->system_key, $unit->symbol),
            ])->values()->all() : [],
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
        $seeCost = $kind === 'items' && $this->items->canSeeCost($user);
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
                'summary' => $import->summary,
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
        ]);
    }

    public function confirm(Request $request, #[CurrentUser] User $user, string $import): RedirectResponse
    {
        $import = self::find(self::kindOf($request), $import);

        return $this->attemptChange(
            fn () => $this->imports->confirm($user, $import),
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
            'shown' => $row->data === null ? null : ($kind === 'items' ? self::item($row->data, $seeCost) : self::party($row->data)),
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
