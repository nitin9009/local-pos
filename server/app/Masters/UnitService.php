<?php

declare(strict_types=1);

namespace App\Masters;

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Audit\RequestContext;
use App\Models\Unit;
use App\Models\UnitConversion;
use App\Models\UqcCode;
use App\Models\User;
use App\Support\Decimal;
use App\Support\FieldErrors;
use App\Support\Refusals;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use InvalidArgumentException;

/**
 * Adds, changes and archives units and their fixed conversions (ADR 0026
 * §2). Every change needs units.manage for the whole business and is
 * audited. Nothing is deleted; a conversion is never edited, only archived
 * and added again.
 */
final readonly class UnitService
{
    public function __construct(
        private MasterAccess $access,
        private AuditLogger $audit,
        private DatabaseManager $db,
    ) {}

    /**
     * @param  array{name: string, symbol: string, uqc_code: string, decimals: int}  $data
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function create(User $actor, array $data): Unit
    {
        $this->access->assertCanManage($actor, 'units.manage');
        $data = $this->valid($data);
        $this->assertNameFree($data['name']);

        return $this->saving(function () use ($actor, $data): Unit {
            $unit = new Unit($data);
            $unit->save();

            $this->audit->record('unit.created', $unit, null, $data, RequestContext::fromRequest(request()), Actor::user($actor->id));

            return $unit;
        });
    }

    /**
     * @param  array{name: string, symbol: string, uqc_code: string, decimals: int}  $data
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function update(User $actor, Unit $unit, array $data): Unit
    {
        $this->access->assertCanManage($actor, 'units.manage');
        $this->assertInUse($unit);
        $data = $this->valid($data);
        $this->assertNameFree($data['name'], $unit->id);

        return $this->saving(function () use ($actor, $unit, $data): Unit {
            $unit->fill($data);

            if ($unit->isDirty()) {
                $unit->save();
                $this->audit->recordChange('unit.changed', $unit, RequestContext::fromRequest(request()), Actor::user($actor->id));
            }

            return $unit;
        });
    }

    /**
     * A unit with conversions in use can't be archived: archive them first,
     * so nothing converts to a unit nobody sees any more.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function archive(User $actor, Unit $unit): Unit
    {
        $this->access->assertCanManage($actor, 'units.manage');
        $this->assertInUse($unit);

        $converted = UnitConversion::query()
            ->whereNull('archived_at')
            ->where(fn ($query) => $query->where('from_unit_id', $unit->id)->orWhere('to_unit_id', $unit->id))
            ->exists();

        if ($converted) {
            throw new InvalidArgumentException((string) __('Archive this unit’s conversions first.'));
        }

        return $this->db->connection()->transaction(function () use ($actor, $unit): Unit {
            $unit->archived_at = now();
            $unit->save();

            $this->audit->recordChange('unit.archived', $unit, RequestContext::fromRequest(request()), Actor::user($actor->id));

            return $unit;
        });
    }

    /**
     * Brings a unit back, unless a unit in use has its name now. Its
     * conversions stay archived: add them again if they still hold.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function restore(User $actor, Unit $unit): Unit
    {
        $this->access->assertCanManage($actor, 'units.manage');

        if (! $unit->isArchived()) {
            throw new InvalidArgumentException((string) __('This unit is in use.'));
        }

        $this->assertNameFree($unit->name, $unit->id);

        return $this->saving(function () use ($actor, $unit): Unit {
            $unit->archived_at = null;
            $unit->save();

            $this->audit->recordChange('unit.restored', $unit, RequestContext::fromRequest(request()), Actor::user($actor->id));

            return $unit;
        });
    }

    /**
     * 1 $from = $factor $to, for example 1 kg = 1000 g.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function addConversion(User $actor, Unit $from, Unit $to, string $factor): UnitConversion
    {
        $this->access->assertCanManage($actor, 'units.manage');
        $this->assertInUse($from);
        $this->assertInUse($to);

        if ($from->id === $to->id) {
            throw FieldErrors::of('to_unit_id', (string) __('A conversion needs two different units.'));
        }

        $factor = Decimal::parse($factor, 12, 6);

        if ($factor === null || Decimal::isZero($factor)) {
            throw FieldErrors::of('factor', (string) __('Enter how many of the second unit make one of the first, for example 1000.'));
        }

        $taken = UnitConversion::query()
            ->whereNull('archived_at')
            ->where(fn ($query) => $query
                ->where(fn ($pair) => $pair->where('from_unit_id', $from->id)->where('to_unit_id', $to->id))
                ->orWhere(fn ($pair) => $pair->where('from_unit_id', $to->id)->where('to_unit_id', $from->id)))
            ->exists();

        if ($taken) {
            throw new InvalidArgumentException((string) __('These two units already have a conversion. Archive it first to replace it.'));
        }

        return $this->saving(function () use ($actor, $from, $to, $factor): UnitConversion {
            $conversion = new UnitConversion(['from_unit_id' => $from->id, 'to_unit_id' => $to->id, 'factor' => $factor]);
            $conversion->save();

            $this->audit->record('unit_conversion.created', $conversion, null, [
                'from_unit_id' => $from->id,
                'to_unit_id' => $to->id,
                'factor' => $factor,
            ], RequestContext::fromRequest(request()), Actor::user($actor->id));

            return $conversion;
        });
    }

    /**
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function archiveConversion(User $actor, UnitConversion $conversion): UnitConversion
    {
        $this->access->assertCanManage($actor, 'units.manage');

        if ($conversion->isArchived()) {
            throw new InvalidArgumentException((string) __('This conversion is archived.'));
        }

        return $this->db->connection()->transaction(function () use ($actor, $conversion): UnitConversion {
            $conversion->archived_at = now();
            $conversion->save();

            $this->audit->recordChange('unit_conversion.archived', $conversion, RequestContext::fromRequest(request()), Actor::user($actor->id));

            return $conversion;
        });
    }

    /**
     * @param  array{name: string, symbol: string, uqc_code: string, decimals: int}  $data
     * @return array{name: string, symbol: string, uqc_code: string, decimals: int}
     */
    private function valid(array $data): array
    {
        $name = trim($data['name']);
        $symbol = trim($data['symbol']);
        $uqc = strtoupper(trim($data['uqc_code']));
        $refusals = new Refusals;

        if ($name === '' || mb_strlen($name) > 50) {
            $refusals->add('name', (string) __('Give the unit a name of up to 50 characters.'));
        }

        if ($symbol === '' || mb_strlen($symbol) > 10) {
            $refusals->add('symbol', (string) __('Give the unit a short symbol of up to 10 characters.'));
        }

        if (! UqcCode::query()->whereKey($uqc)->exists()) {
            $refusals->add('uqc_code', (string) __('Choose the GST unit code (UQC) for this unit.'));
        }

        if ($data['decimals'] < 0 || $data['decimals'] > 3) {
            $refusals->add('decimals', (string) __('A quantity can have 0 to 3 decimal places.'));
        }

        $refusals->throwIfAny();

        return ['name' => $name, 'symbol' => $symbol, 'uqc_code' => $uqc, 'decimals' => $data['decimals']];
    }

    private function assertInUse(Unit $unit): void
    {
        if ($unit->isArchived()) {
            throw new InvalidArgumentException((string) __('This unit is archived.'));
        }
    }

    private function assertNameFree(string $name, ?string $except = null): void
    {
        $taken = Unit::query()
            ->whereNull('archived_at')
            ->whereRaw('lower(name) = lower(?)', [$name])
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except))
            ->exists();

        if ($taken) {
            throw FieldErrors::of('name', (string) __('There is already a unit with that name.'));
        }
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $change
     * @return T
     */
    private function saving(\Closure $change): mixed
    {
        try {
            return $this->db->connection()->transaction($change);
        } catch (QueryException $e) {
            // Two people saving the same name or pair at once.
            if ((string) $e->getCode() === '23505') {
                throw new InvalidArgumentException((string) __('Someone has just saved a unit or conversion like this one. Reload and check.'));
            }

            throw $e;
        }
    }
}
