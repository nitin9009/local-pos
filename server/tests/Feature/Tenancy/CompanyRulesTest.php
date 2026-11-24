<?php

declare(strict_types=1);

use App\Models\Company;
use App\Models\FinancialYear;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Data rules for companies and financial years (ADR 0014, Nitin's decisions
 * of 24 Nov 2026), enforced by the database where it can.
 */

beforeEach(function () {
    $this->tenant = Tenant::factory()->create();
    $this->company = $this->tenant->run(fn () => Company::factory()->create(['state_code' => '27']));
});

describe('financial years', function () {
    it('accepts only 1 April to 31 March, once per company', function () {
        $this->tenant->run(function () {
            $year = FinancialYear::factory()->create(['company_id' => $this->company->id]);
            expect($year->label())->toBe('26-27');

            expectSqlState('23514', fn () => FinancialYear::factory()->create([
                'company_id' => $this->company->id,
                'starts_on' => '2027-01-01',
                'ends_on' => '2027-12-31',
            ]));
            expectSqlState('23505', fn () => FinancialYear::factory()->create(['company_id' => $this->company->id]));
        });
    });

    it('starts the books on the first day of the year by default', function () {
        $this->tenant->run(function () {
            $year = FinancialYear::factory()->create(['company_id' => $this->company->id]);
            expect($year->books_begin_on->toDateString())->toBe('2026-04-01');

            // The database fills it too, for an insert that leaves it out.
            $id = (string) Str::uuid7();
            DB::insert(
                'INSERT INTO public.financial_years (id, tenant_id, company_id, starts_on, ends_on, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, now(), now())',
                [$id, $this->tenant->id, $this->company->id, '2027-04-01', '2028-03-31'],
            );
            expect(FinancialYear::query()->findOrFail($id)->books_begin_on->toDateString())->toBe('2027-04-01');
        });
    });

    it('keeps books_begin_on inside the year', function (string $booksBeginOn) {
        $this->tenant->run(function () use ($booksBeginOn) {
            expectSqlState('23514', fn () => FinancialYear::factory()->create([
                'company_id' => $this->company->id,
                'books_begin_on' => $booksBeginOn,
            ]));
        });
    })->with([
        'before the year' => '2026-03-31',
        'after the year' => '2027-04-01',
    ]);

    it('accepts postings only from books_begin_on to the end of an open year', function () {
        $this->tenant->run(function () {
            $year = FinancialYear::factory()->create([
                'company_id' => $this->company->id,
                'books_begin_on' => '2026-10-15',
            ]);

            expect($year->acceptsPostingsOn(CarbonImmutable::parse('2026-10-14')))->toBeFalse()
                ->and($year->acceptsPostingsOn(CarbonImmutable::parse('2026-10-15')))->toBeTrue()
                ->and($year->acceptsPostingsOn(CarbonImmutable::parse('2027-03-31')))->toBeTrue()
                ->and($year->acceptsPostingsOn(CarbonImmutable::parse('2027-04-01')))->toBeFalse();

            $year->forceFill(['locked_at' => now()])->save();
            expect($year->acceptsPostingsOn(CarbonImmutable::parse('2026-12-01')))->toBeFalse();
        });
    });
});

describe('GSTIN', function () {
    it('is optional', function () {
        $this->tenant->run(function () {
            expect(Company::factory()->create(['gstin' => null])->gstin)->toBeNull()
                ->and(Company::factory()->create(['gstin' => '  '])->gstin)->toBeNull();
        });
    });

    it('is stored trimmed and in upper case', function () {
        $this->tenant->run(function () {
            $company = Company::factory()->create(['state_code' => '27', 'gstin' => ' 27aaaaa1111a1z1 ']);

            expect($company->fresh()?->gstin)->toBe('27AAAAA1111A1Z1');
        });
    });

    it('is rejected by the database in the wrong format or for another state', function (string $gstin) {
        $this->tenant->run(function () use ($gstin) {
            // Raw SQL, past the model's upper-casing: the database check itself.
            expectSqlState('23514', fn () => DB::insert(
                'INSERT INTO public.companies (id, tenant_id, name, gstin, state_code, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, now(), now())',
                [(string) Str::uuid7(), $this->tenant->id, 'Bad GSTIN', $gstin, '27'],
            ));
        });
    })->with([
        'too short' => '27AAAAA1111A1Z',
        'lower case' => '27aaaaa1111a1z1',
        'no Z in position 14' => '27AAAAA1111A1X1',
        'other state' => '07AAAAA1111A1Z1',
    ]);

    it('is rejected through the model when it belongs to another state', function () {
        $this->tenant->run(function () {
            expectSqlState('23514', fn () => Company::factory()->create(['state_code' => '27', 'gstin' => '07AAAAA1111A1Z1']));
        });
    });
});
