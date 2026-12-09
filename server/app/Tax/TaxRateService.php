<?php

declare(strict_types=1);

namespace App\Tax;

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Audit\RequestContext;
use App\Masters\MasterAccess;
use App\Models\TaxRate;
use App\Models\TaxRateVersion;
use App\Models\User;
use App\Support\Decimal;
use App\Support\FieldErrors;
use App\Support\Refusals;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use InvalidArgumentException;

/**
 * Adds tax rates and their dated versions, renames and archives rates
 * (ADR 0026 §3). Every change needs taxes.manage for the whole business and
 * is audited. A change never alters what an earlier date resolves to:
 *
 *  - a rate's first version may have any date from 1 Jul 2017;
 *  - a later version takes effect today or later, after the latest one;
 *  - an earlier version extends the history backwards: from 1 Jul 2017 and
 *    before the rate's earliest version, where nothing resolved before
 *    (amendment of 8 Dec 2026; tax_rate_versions_not_backdated);
 *  - a version in effect can't be changed; a future one can, until then
 *    (the database refuses it too: tax_rate_versions_frozen).
 *
 * A taxable version may carry a price slab: `rate` up to a value per piece,
 * a different rate above it (TaxRateVersion::rateFor()).
 *
 * Nothing is deleted.
 */
final readonly class TaxRateService
{
    public const GST_START = '2017-07-01';

    public function __construct(
        private MasterAccess $access,
        private AuditLogger $audit,
        private DatabaseManager $db,
    ) {}

    /**
     * A rate and its first version. Exempt, nil-rated and non-GST rates are
     * always 0%, without a slab. $slabUnit says what a slab's price is per:
     * a piece, or a pair (footwear).
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function create(User $actor, string $name, string $kind, string $rate, string $effectiveFrom, ?int $slabThresholdPaise = null, ?string $rateAbove = null, string $slabUnit = 'piece'): TaxRate
    {
        $this->access->assertCanManage($actor, 'taxes.manage');
        $refusals = new Refusals;
        $name = $refusals->check('name', fn (): string => $this->validName($name)) ?? '';

        if (! in_array($kind, TaxRate::KINDS, true)) {
            $refusals->add('kind', (string) __('Choose what kind of rate this is.'));
        }

        [$rate, $slab, $from] = $this->versionFields($kind === 'taxable', $rate, $slabThresholdPaise, $rateAbove, $effectiveFrom, $refusals);
        $slabUnit = $refusals->check('slab_unit', fn (): string => $this->validSlabUnit($slabUnit)) ?? 'piece';

        if (! $refusals->has('name')) {
            $refusals->check('name', fn () => $this->assertNameFree($name));
        }

        $refusals->throwIfAny();

        return $this->saving(function () use ($actor, $name, $kind, $rate, $slab, $slabUnit, $from): TaxRate {
            $taxRate = new TaxRate(['name' => $name, 'kind' => $kind, 'slab_unit' => $slabUnit]);
            $taxRate->save();
            $version = $this->newVersion($actor, $taxRate, $rate, $from, $slab);

            $this->audit->record('tax_rate.created', $taxRate, null, [
                'name' => $name,
                'kind' => $kind,
                'slab_unit' => $slabUnit,
                ...$this->versionValues($version),
            ], RequestContext::fromRequest(request()), Actor::user($actor->id));

            return $taxRate;
        });
    }

    /**
     * Renames a rate, and sets what its price slab is per (null keeps it).
     * Audited as tax_rate.renamed, or tax_rate.slab_unit_changed when only
     * the unit changes.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function rename(User $actor, TaxRate $taxRate, string $name, ?string $slabUnit = null): TaxRate
    {
        $this->access->assertCanManage($actor, 'taxes.manage');
        $this->assertInUse($taxRate);
        $refusals = new Refusals;
        $name = $refusals->check('name', fn (): string => $this->validName($name)) ?? '';
        $slabUnit = $slabUnit === null ? $taxRate->slab_unit : ($refusals->check('slab_unit', fn (): string => $this->validSlabUnit($slabUnit)) ?? '');
        $refusals->throwIfAny();

        if ($name === $taxRate->name && $slabUnit === $taxRate->slab_unit) {
            return $taxRate;
        }

        if ($name !== $taxRate->name) {
            $this->assertNameFree($name, $taxRate->id);
        }

        return $this->saving(function () use ($actor, $taxRate, $name, $slabUnit): TaxRate {
            $action = $name !== $taxRate->name ? 'tax_rate.renamed' : 'tax_rate.slab_unit_changed';
            $taxRate->name = $name;
            $taxRate->slab_unit = $slabUnit;
            $taxRate->save();

            $this->audit->recordChange($action, $taxRate, RequestContext::fromRequest(request()), Actor::user($actor->id));

            return $taxRate;
        });
    }

    /**
     * Archived rates aren't offered for new items, and still resolve for
     * older documents.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function archive(User $actor, TaxRate $taxRate): TaxRate
    {
        $this->access->assertCanManage($actor, 'taxes.manage');
        $this->assertInUse($taxRate);

        return $this->db->connection()->transaction(function () use ($actor, $taxRate): TaxRate {
            $taxRate->archived_at = now();
            $taxRate->save();

            $this->audit->recordChange('tax_rate.archived', $taxRate, RequestContext::fromRequest(request()), Actor::user($actor->id));

            return $taxRate;
        });
    }

    /**
     * Brings an archived rate back, with its history as it was, unless a
     * rate in use has its name now. A default rate comes back the same way.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function restore(User $actor, TaxRate $taxRate): TaxRate
    {
        $this->access->assertCanManage($actor, 'taxes.manage');

        if (! $taxRate->isArchived()) {
            throw new InvalidArgumentException((string) __('This tax rate is in use.'));
        }

        $this->assertNameFree($taxRate->name, $taxRate->id);

        return $this->saving(function () use ($actor, $taxRate): TaxRate {
            $taxRate->archived_at = null;
            $taxRate->save();

            $this->audit->recordChange('tax_rate.restored', $taxRate, RequestContext::fromRequest(request()), Actor::user($actor->id));

            return $taxRate;
        });
    }

    /**
     * A rate change, such as a GST notification: from today or later, and
     * after the rate's latest version.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function addVersion(User $actor, TaxRate $taxRate, string $rate, string $effectiveFrom, ?int $slabThresholdPaise = null, ?string $rateAbove = null): TaxRateVersion
    {
        $this->access->assertCanManage($actor, 'taxes.manage');
        $this->assertInUse($taxRate);
        $this->assertTaxable($taxRate);
        $refusals = new Refusals;
        [$rate, $slab, $from] = $this->versionFields(true, $rate, $slabThresholdPaise, $rateAbove, $effectiveFrom, $refusals);

        if (! $refusals->has('effective_from')) {
            $refusals->check('effective_from', fn () => $this->assertNotPast($from));
        }

        $refusals->throwIfAny();

        return $this->saving(function () use ($actor, $taxRate, $rate, $slab, $from): TaxRateVersion {
            // One change to a rate at a time: the latest version is read
            // under the lock the database trigger takes too (ADR 0026).
            $this->lock($taxRate);
            $latest = TaxRateVersion::query()->where('tax_rate_id', $taxRate->id)->max('effective_from');

            if (is_string($latest) && $from <= substr($latest, 0, 10)) {
                throw new InvalidArgumentException((string) __('A new rate must take effect after the latest one already set.'));
            }

            $version = $this->newVersion($actor, $taxRate, $rate, $from, $slab);

            $this->audit->record('tax_rate.version_added', $taxRate, null, $this->versionValues($version), RequestContext::fromRequest(request()), Actor::user($actor->id));

            return $version;
        });
    }

    /**
     * Extends a rate's history backwards: a version dated from 1 Jul 2017
     * and before the rate's earliest one. Before the earliest version
     * nothing resolved, and billing refuses such a line, so no document
     * changes (ADR 0026 amendment of 8 Dec 2026). Audited as
     * tax_rate.history_extended, with both earliest dates.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function extendHistory(User $actor, TaxRate $taxRate, string $rate, string $effectiveFrom, ?int $slabThresholdPaise = null, ?string $rateAbove = null): TaxRateVersion
    {
        $this->access->assertCanManage($actor, 'taxes.manage');
        $this->assertInUse($taxRate);
        $refusals = new Refusals;
        [$rate, $slab, $from] = $this->versionFields($taxRate->isTaxable(), $rate, $slabThresholdPaise, $rateAbove, $effectiveFrom, $refusals);
        $refusals->throwIfAny();

        return $this->saving(fn (): TaxRateVersion => $this->prependVersion($taxRate, $rate, $from, $slab, $actor->id, Actor::user($actor->id), RequestContext::fromRequest(request())));
    }

    /**
     * Inserts a version before the rate's earliest one, under the rate's
     * lock, and audits it. Also used by DefaultMasters, inside its own
     * transaction, for a default rate's older versions.
     *
     * @param  array{0: int|null, 1: string|null}  $slab
     * @param  array<string, string>|null  $context  RequestContext::fromRequest()
     *
     * @throws InvalidArgumentException with a translated reason
     */
    public function prependVersion(TaxRate $taxRate, string $rate, string $from, array $slab, ?string $createdBy, Actor $actor, ?array $context = null): TaxRateVersion
    {
        // The rate's row first, as the trigger does: two earlier versions
        // for one rate are taken one after the other, and the second sees
        // the first.
        $this->lock($taxRate);
        $earliest = TaxRateVersion::query()->where('tax_rate_id', $taxRate->id)->min('effective_from');
        $earliest = is_string($earliest) ? substr($earliest, 0, 10) : null;

        if ($earliest === null) {
            throw new InvalidArgumentException((string) __('This tax rate has no rate yet to add an earlier one to.'));
        }

        if ($from >= $earliest) {
            throw new InvalidArgumentException((string) __('An earlier rate must take effect before the earliest date this rate already has.'));
        }

        $version = new TaxRateVersion([
            'tax_rate_id' => $taxRate->id,
            'effective_from' => $from,
            'rate' => $rate,
            'slab_threshold_paise' => $slab[0],
            'rate_above' => $slab[1],
        ]);
        $version->created_by = $createdBy;
        $version->save();

        $this->audit->record('tax_rate.history_extended', $taxRate, ['earliest' => $earliest], [
            'earliest' => $from,
            'previous_earliest' => $earliest,
            ...$this->versionValues($version),
        ], $context, $actor);

        return $version;
    }

    /**
     * Corrects a scheduled change before it takes effect.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function changeVersion(User $actor, TaxRateVersion $version, string $rate, string $effectiveFrom, ?int $slabThresholdPaise = null, ?string $rateAbove = null): TaxRateVersion
    {
        $this->access->assertCanManage($actor, 'taxes.manage');
        $taxRate = $version->taxRate;
        $this->assertInUse($taxRate);
        $today = TaxRates::today()->toDateString();

        if ($version->effective_from->toDateString() <= $today) {
            throw new InvalidArgumentException((string) __('This rate is already in effect and can’t be changed. Add a new rate from a later date instead.'));
        }

        $refusals = new Refusals;
        [$rate, $slab, $from] = $this->versionFields($taxRate->isTaxable(), $rate, $slabThresholdPaise, $rateAbove, $effectiveFrom, $refusals);

        // Every version in effect is dated today or earlier, so a later
        // date keeps the past as it was. Another scheduled change on the
        // same date is refused by the unique key.
        if (! $refusals->has('effective_from') && $from <= $today) {
            $refusals->add('effective_from', (string) __('A scheduled change can only move to a later date than today.'));
        }

        $refusals->throwIfAny();

        return $this->saving(function () use ($actor, $taxRate, $version, $rate, $slab, $from): TaxRateVersion {
            $old = $this->versionValues($version);
            $version->rate = $rate;
            $version->effective_from = CarbonImmutable::parse($from);
            $version->slab_threshold_paise = $slab[0];
            $version->rate_above = $slab[1];

            if ($version->isDirty()) {
                $version->save();

                $this->audit->record('tax_rate.version_changed', $taxRate, $old, $this->versionValues($version), RequestContext::fromRequest(request()), Actor::user($actor->id));
            }

            return $version;
        });
    }

    /**
     * @param  array{0: int|null, 1: string|null}  $slab
     */
    private function newVersion(User $actor, TaxRate $taxRate, string $rate, string $from, array $slab): TaxRateVersion
    {
        $version = new TaxRateVersion([
            'tax_rate_id' => $taxRate->id,
            'effective_from' => $from,
            'rate' => $rate,
            'slab_threshold_paise' => $slab[0],
            'rate_above' => $slab[1],
        ]);
        $version->created_by = $actor->id;
        $version->save();

        return $version;
    }

    /**
     * What the audit log records of a version.
     *
     * @return array{version_id: string, rate: string, effective_from: string, slab_threshold_paise: int|null, rate_above: string|null}
     */
    private function versionValues(TaxRateVersion $version): array
    {
        return [
            'version_id' => $version->id,
            'rate' => Decimal::trim((string) $version->rate),
            'effective_from' => $version->effective_from->toDateString(),
            'slab_threshold_paise' => $version->slab_threshold_paise,
            'rate_above' => $version->rate_above === null ? null : Decimal::trim((string) $version->rate_above),
        ];
    }

    private function lock(TaxRate $taxRate): void
    {
        TaxRate::query()->whereKey($taxRate->id)->lockForUpdate()->first();
    }

    /**
     * A version's rate, slab and date, each refusal filed under its field.
     *
     * @return array{0: string, 1: array{0: int|null, 1: string|null}, 2: string}
     */
    private function versionFields(bool $taxable, string $rate, ?int $thresholdPaise, ?string $rateAbove, string $effectiveFrom, Refusals $refusals): array
    {
        $rate = $taxable ? ($refusals->check('rate', fn (): string => $this->validRate($rate)) ?? '0') : '0';
        $slab = $taxable && ! $refusals->has('rate')
            ? ($refusals->check('slab_threshold', fn (): array => $this->validSlab($rate, $thresholdPaise, $rateAbove)) ?? [null, null])
            : [null, null];
        $from = $refusals->check('effective_from', fn (): string => $this->validDate($effectiveFrom)) ?? '';

        return [$rate, $slab, $from];
    }

    private function validRate(string $rate): string
    {
        $parsed = Decimal::parse(rtrim(trim($rate), '%'), 3, 4);

        if ($parsed === null || Decimal::compare($parsed, '100') > 0) {
            throw new InvalidArgumentException((string) __('Enter a rate from 0 to 100, with up to 4 decimal places, for example 18 or 0.25.'));
        }

        return $parsed;
    }

    private function validSlabUnit(string $unit): string
    {
        if (! in_array($unit, TaxRate::SLAB_UNITS, true)) {
            throw new InvalidArgumentException((string) __('Choose whether the price is per piece or per pair.'));
        }

        return $unit;
    }

    /**
     * Both or neither: a value per piece, and the rate above it.
     *
     * @return array{0: int|null, 1: string|null}
     */
    private function validSlab(string $rate, ?int $thresholdPaise, ?string $rateAbove): array
    {
        $rateAbove = $rateAbove === null || trim($rateAbove) === '' ? null : $rateAbove;

        if ($thresholdPaise === null && $rateAbove === null) {
            return [null, null];
        }

        if ($thresholdPaise === null || $rateAbove === null) {
            throw FieldErrors::of($thresholdPaise === null ? 'slab_threshold' : 'rate_above', (string) __('Enter both the price and the rate above it, or neither.'));
        }

        if ($thresholdPaise <= 0) {
            throw FieldErrors::of('slab_threshold', (string) __('Enter a price of at least ₹1.'));
        }

        try {
            $above = $this->validRate($rateAbove);
        } catch (InvalidArgumentException $e) {
            throw FieldErrors::of('rate_above', $e->getMessage());
        }

        if (Decimal::compare($above, $rate) === 0) {
            throw FieldErrors::of('rate_above', (string) __('The rate above the price must differ from the rate up to it.'));
        }

        return [$thresholdPaise, $above];
    }

    private function validDate(string $date): string
    {
        try {
            $day = TaxRates::day(trim($date));
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException((string) __('Enter the date the rate takes effect.'));
        }

        if ($day < self::GST_START) {
            throw new InvalidArgumentException((string) __('GST rates start on 1 Jul 2017 or later.'));
        }

        return $day;
    }

    private function assertNotPast(string $from): void
    {
        if ($from < TaxRates::today()->toDateString()) {
            throw new InvalidArgumentException((string) __('A rate change takes effect today or later. Earlier documents keep the rate they had.'));
        }
    }

    private function assertTaxable(TaxRate $taxRate): void
    {
        if (! $taxRate->isTaxable()) {
            throw new InvalidArgumentException((string) __('Exempt, nil-rated and non-GST rates are always 0%.'));
        }
    }

    private function assertInUse(TaxRate $taxRate): void
    {
        if ($taxRate->isArchived()) {
            throw new InvalidArgumentException((string) __('This tax rate is archived.'));
        }
    }

    private function validName(string $name): string
    {
        $name = trim($name);

        if ($name === '' || mb_strlen($name) > TaxRate::NAME_MAX) {
            throw new InvalidArgumentException((string) __('Give the tax rate a name of up to :max characters.', ['max' => TaxRate::NAME_MAX]));
        }

        return $name;
    }

    private function assertNameFree(string $name, ?string $except = null): void
    {
        $taken = TaxRate::query()
            ->whereNull('archived_at')
            ->whereRaw('lower(name) = lower(?)', [$name])
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except))
            ->exists();

        if ($taken) {
            throw FieldErrors::of('name', (string) __('There is already a tax rate with that name.'));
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
            if ((string) $e->getCode() === '23505') {
                throw new InvalidArgumentException((string) __('Someone has just saved a tax rate like this one, or one on the same date. Reload and check.'));
            }

            // tax_rate_versions_not_backdated, if the date passed midnight in India meanwhile.
            if ((string) $e->getCode() === '42501' && str_contains($e->getMessage(), 'takes effect today or later')) {
                throw new InvalidArgumentException((string) __('A rate change takes effect today or later. Earlier documents keep the rate they had.'));
            }

            throw $e;
        }
    }
}
