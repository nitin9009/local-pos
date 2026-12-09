<?php

declare(strict_types=1);

namespace App\Http\Controllers\Masters;

use App\Http\Controllers\Concerns\AttemptsChanges;
use App\Http\Controllers\Controller;
use App\Masters\DefaultMasters;
use App\Masters\MasterAccess;
use App\Masters\UnitService;
use App\Models\Unit;
use App\Models\UnitConversion;
use App\Models\UqcCode;
use App\Models\User;
use App\Support\Decimal;
use Closure;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Units and their fixed conversions (ADR 0026 §2). The page needs
 * units.view; changes need units.manage, then a role for the whole
 * business (MasterAccess, in UnitService).
 */
final class UnitsController extends Controller
{
    use AttemptsChanges;

    public function __construct(
        private readonly UnitService $units,
        private readonly MasterAccess $access,
    ) {}

    /**
     * Three queries, however many units: units (in use and archived),
     * conversions, UQC codes.
     */
    public function index(#[CurrentUser] User $user): Response
    {
        // In use and archived in one query; archived ones are listed to be
        // restored.
        $all = Unit::query()
            ->orderBy('name')
            ->get(['id', 'name', 'symbol', 'uqc_code', 'decimals', 'system_key', 'archived_at']);
        $units = $all->whereNull('archived_at');
        $byId = $units->keyBy('id');

        // A unit with conversions in use can't be archived, so both ends
        // of every conversion in use are among $units.
        $conversions = UnitConversion::query()
            ->whereNull('archived_at')
            ->orderBy('created_at')
            ->get(['id', 'from_unit_id', 'to_unit_id', 'factor']);

        $codes = UqcCode::query()->orderBy('code')->get();
        $codeNames = $codes->pluck('name', 'code');

        return Inertia::render('masters/units', [
            'units' => $units->map(fn (Unit $unit): array => [
                'id' => $unit->id,
                'name' => self::shownName($unit),
                'symbol' => $unit->symbol,
                'uqc_code' => $unit->uqc_code,
                'uqc_name' => __((string) ($codeNames[$unit->uqc_code] ?? $unit->uqc_code)),
                'decimals' => $unit->decimals,
                'is_default' => $unit->system_key !== null,
            ])->values()->all(),
            'conversions' => $conversions->map(fn (UnitConversion $conversion): array => [
                'id' => $conversion->id,
                'from' => self::unitLabel($byId->get($conversion->from_unit_id)),
                'to' => self::unitLabel($byId->get($conversion->to_unit_id)),
                'factor' => Decimal::trim($conversion->factor),
            ])->values()->all(),
            'archivedUnits' => $all->whereNotNull('archived_at')->map(fn (Unit $unit): array => [
                'id' => $unit->id,
                'name' => self::shownName($unit),
                'symbol' => $unit->symbol,
            ])->values()->all(),
            'uqcCodes' => $codes->map(fn (UqcCode $code): array => ['code' => $code->code, 'name' => __($code->name)])->values()->all(),
            'canManage' => $this->access->canManage($user, 'units.manage'),
        ]);
    }

    public function store(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $input = $this->validated($request);

        return $this->attempt(fn () => $this->units->create($user, $input), __('Unit added.'));
    }

    public function update(Request $request, #[CurrentUser] User $user, string $unit): RedirectResponse
    {
        $input = $this->validated($request);
        $found = Unit::query()->findOrFail($unit);

        return $this->attempt(fn () => $this->units->update($user, $found, $input), __('Unit saved.'));
    }

    public function archive(#[CurrentUser] User $user, string $unit): RedirectResponse
    {
        $found = Unit::query()->findOrFail($unit);

        return $this->attempt(fn () => $this->units->archive($user, $found), __('Unit archived.'));
    }

    public function restore(#[CurrentUser] User $user, string $unit): RedirectResponse
    {
        $found = Unit::query()->findOrFail($unit);

        return $this->attempt(fn () => $this->units->restore($user, $found), __('Unit restored.'));
    }

    public function storeConversion(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $input = $request->validate([
            'from_unit_id' => ['required', 'uuid'],
            'to_unit_id' => ['required', 'uuid'],
            'factor' => ['required', 'string', 'max:20'],
        ]);
        $from = Unit::query()->findOrFail((string) $input['from_unit_id']);
        $to = Unit::query()->findOrFail((string) $input['to_unit_id']);

        return $this->attempt(fn () => $this->units->addConversion($user, $from, $to, (string) $input['factor']), __('Conversion added.'));
    }

    public function archiveConversion(#[CurrentUser] User $user, string $conversion): RedirectResponse
    {
        $found = UnitConversion::query()->findOrFail($conversion);

        return $this->attempt(fn () => $this->units->archiveConversion($user, $found), __('Conversion archived.'));
    }

    /**
     * A default the business hasn't renamed is shown in the reader's
     * language; anything else as the business wrote it.
     */
    private static function shownName(Unit $unit): string
    {
        $default = DefaultMasters::defaultName('units', $unit->system_key);

        return $default !== null && $default === $unit->name ? (string) __($default) : $unit->name;
    }

    /**
     * @return array{id: string, name: string, symbol: string}|null
     */
    private static function unitLabel(?Unit $unit): ?array
    {
        return $unit === null ? null : ['id' => $unit->id, 'name' => self::shownName($unit), 'symbol' => $unit->symbol];
    }

    /**
     * @return array{name: string, symbol: string, uqc_code: string, decimals: int}
     */
    private function validated(Request $request): array
    {
        $input = $request->validate([
            'name' => ['required', 'string', 'max:50'],
            'symbol' => ['required', 'string', 'max:10'],
            'uqc_code' => ['required', 'string', 'size:3'],
            'decimals' => ['required', 'integer', 'between:0,3'],
        ]);

        return [
            'name' => (string) $input['name'],
            'symbol' => (string) $input['symbol'],
            'uqc_code' => (string) $input['uqc_code'],
            'decimals' => (int) $input['decimals'],
        ];
    }

    /**
     * @param  Closure(): mixed  $change
     */
    private function attempt(Closure $change, string $done): RedirectResponse
    {
        return $this->attemptChange($change, $done, 'units');
    }
}
