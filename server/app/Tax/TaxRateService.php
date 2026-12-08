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
 *  - a version in effect can't be changed; a future one can, until then
 *    (the database refuses it too: tax_rate_versions_frozen).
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
     * always 0%.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function create(User $actor, string $name, string $kind, string $rate, string $effectiveFrom): TaxRate
    {
        $this->access->assertCanManage($actor, 'taxes.manage');
        $name = $this->validName($name);

        if (! in_array($kind, TaxRate::KINDS, true)) {
            throw new InvalidArgumentException((string) __('Choose what kind of rate this is.'));
        }

        $rate = $kind === 'taxable' ? $this->validRate($rate) : '0';
        $from = $this->validDate($effectiveFrom);
        $this->assertNameFree($name);

        return $this->saving(function () use ($actor, $name, $kind, $rate, $from): TaxRate {
            $taxRate = new TaxRate(['name' => $name, 'kind' => $kind]);
            $taxRate->save();
            $version = $this->newVersion($actor, $taxRate, $rate, $from);

            $this->audit->record('tax_rate.created', $taxRate, null, [
                'name' => $name,
                'kind' => $kind,
                'version_id' => $version->id,
                'rate' => $rate,
                'effective_from' => $from,
            ], RequestContext::fromRequest(request()), Actor::user($actor->id));

            return $taxRate;
        });
    }

    /**
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function rename(User $actor, TaxRate $taxRate, string $name): TaxRate
    {
        $this->access->assertCanManage($actor, 'taxes.manage');
        $this->assertInUse($taxRate);
        $name = $this->validName($name);

        if ($name === $taxRate->name) {
            return $taxRate;
        }

        $this->assertNameFree($name, $taxRate->id);

        return $this->saving(function () use ($actor, $taxRate, $name): TaxRate {
            $taxRate->name = $name;
            $taxRate->save();

            $this->audit->recordChange('tax_rate.renamed', $taxRate, RequestContext::fromRequest(request()), Actor::user($actor->id));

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
     * A rate change, such as a GST notification: from today or later, and
     * after the rate's latest version.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function addVersion(User $actor, TaxRate $taxRate, string $rate, string $effectiveFrom): TaxRateVersion
    {
        $this->access->assertCanManage($actor, 'taxes.manage');
        $this->assertInUse($taxRate);
        $this->assertTaxable($taxRate);
        $rate = $this->validRate($rate);
        $from = $this->validDate($effectiveFrom);
        $this->assertNotPast($from);

        return $this->saving(function () use ($actor, $taxRate, $rate, $from): TaxRateVersion {
            // One change to a rate at a time: the latest version is read
            // under the lock the database trigger takes too (ADR 0026).
            TaxRate::query()->whereKey($taxRate->id)->lockForUpdate()->first();
            $latest = TaxRateVersion::query()->where('tax_rate_id', $taxRate->id)->max('effective_from');

            if (is_string($latest) && $from <= substr($latest, 0, 10)) {
                throw new InvalidArgumentException((string) __('A new rate must take effect after the latest one already set.'));
            }

            $version = $this->newVersion($actor, $taxRate, $rate, $from);

            $this->audit->record('tax_rate.version_added', $taxRate, null, [
                'version_id' => $version->id,
                'rate' => $rate,
                'effective_from' => $from,
            ], RequestContext::fromRequest(request()), Actor::user($actor->id));

            return $version;
        });
    }

    /**
     * Corrects a scheduled change before it takes effect.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function changeVersion(User $actor, TaxRateVersion $version, string $rate, string $effectiveFrom): TaxRateVersion
    {
        $this->access->assertCanManage($actor, 'taxes.manage');
        $taxRate = $version->taxRate;
        $this->assertInUse($taxRate);
        $rate = $taxRate->isTaxable() ? $this->validRate($rate) : '0';
        $from = $this->validDate($effectiveFrom);
        $today = TaxRates::today()->toDateString();

        if ($version->effective_from->toDateString() <= $today) {
            throw new InvalidArgumentException((string) __('This rate is already in effect and can’t be changed. Add a new rate from a later date instead.'));
        }

        // Every version in effect is dated today or earlier, so a later
        // date keeps the past as it was. Another scheduled change on the
        // same date is refused by the unique key.
        if ($from <= $today) {
            throw new InvalidArgumentException((string) __('A scheduled change can only move to a later date than today.'));
        }

        return $this->saving(function () use ($actor, $taxRate, $version, $rate, $from): TaxRateVersion {
            $old = ['rate' => Decimal::trim($version->rate), 'effective_from' => $version->effective_from->toDateString()];
            $version->rate = $rate;
            $version->effective_from = CarbonImmutable::parse($from);

            if ($version->isDirty()) {
                $version->save();

                $this->audit->record('tax_rate.version_changed', $taxRate, $old, [
                    'version_id' => $version->id,
                    'rate' => $rate,
                    'effective_from' => $from,
                ], RequestContext::fromRequest(request()), Actor::user($actor->id));
            }

            return $version;
        });
    }

    private function newVersion(User $actor, TaxRate $taxRate, string $rate, string $from): TaxRateVersion
    {
        $version = new TaxRateVersion(['tax_rate_id' => $taxRate->id, 'effective_from' => $from, 'rate' => $rate]);
        $version->created_by = $actor->id;
        $version->save();

        return $version;
    }

    private function validRate(string $rate): string
    {
        $parsed = Decimal::parse(rtrim(trim($rate), '%'), 3, 4);

        if ($parsed === null || Decimal::compare($parsed, '100') > 0) {
            throw new InvalidArgumentException((string) __('Enter a rate from 0 to 100, with up to 4 decimal places, for example 18 or 0.25.'));
        }

        return $parsed;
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

        if ($name === '' || mb_strlen($name) > 60) {
            throw new InvalidArgumentException((string) __('Give the tax rate a name of up to 60 characters.'));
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
            throw new InvalidArgumentException((string) __('There is already a tax rate with that name.'));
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
