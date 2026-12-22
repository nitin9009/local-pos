<?php

declare(strict_types=1);

use App\Business\CompanyService;
use App\Devices\CounterService;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Counter;
use App\Models\Tenant;
use App\Models\User;
use App\Settings\Gstin;
use App\Settings\SeriesFormat;
use App\Settings\SettingsService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
 * Invoice number formats (CGST Rule 46) and GSTINs (ADR 0025 §5), and the
 * counter codes the formats use.
 */

beforeEach(function () {
    $this->tenant = tenantWithRoles('Series shop');
    $this->context = app(TenantContext::class);
    $this->context->initialize($this->tenant);

    $this->admin = User::factory()->withTwoFactor()->create();
    giveRole($this->admin, 'admin', owner: true);

    $this->company = Company::factory()->create(['state_code' => '27']);
    $this->main = Branch::factory()->create(['company_id' => $this->company->id, 'code' => 'MAIN']);
    $this->station = Branch::factory()->create(['company_id' => $this->company->id, 'code' => 'STN']);
    $this->counters = app(CounterService::class);
    $this->service = app(SettingsService::class);
});

afterEach(fn () => $this->context->end());

it('parses formats and refuses what Rule 46 doesn\'t allow', function (string $format, ?string $refusal) {
    $attempt = fn () => SeriesFormat::assertFits($format, 6, 4);

    $refusal === null
        ? expect($attempt)->not->toThrow(InvalidArgumentException::class)
        : expect($attempt)->toThrow(InvalidArgumentException::class, $refusal);
})->with([
    'the default' => ['{CTR}/{FY}/{SEQ:5}', null],
    'fixed text' => ['INV-{FY}{SEQ:6}', null],
    'too long' => ['{BR}/{FY:-}/{SEQ:4}', 'can reach 17 characters'],
    'no year' => ['{SEQ:5}', 'the financial year'],
    'number not last' => ['{FY}/{SEQ:5}/X', 'at the end'],
    'a space' => ['A B/{FY}/{SEQ:3}', 'only letters, digits'],
    'unknown token' => ['{XY}/{FY}/{SEQ:3}', 'Use only {FY}'],
]);

it('previews the first number of the year', function () {
    expect(SeriesFormat::example('{CTR}/{FY}/{SEQ:5}', 2026, 'MAIN', 'C1'))->toBe('C1/2627/00001')
        ->and(SeriesFormat::example('{BR}-{FY:-}/{SEQ:3}', 2026, 'MAIN', 'C1'))->toBe('MAIN-26-27/001')
        ->and(SeriesFormat::yearOf(CarbonImmutable::parse('2027-03-31')))->toBe(2026)
        ->and(SeriesFormat::yearOf(CarbonImmutable::parse('2027-04-01')))->toBe(2027);
});

it('numbers new counters across the company, so the default format never collides', function () {
    $a = $this->counters->create($this->admin, $this->main, 'Front');
    $b = $this->counters->create($this->admin, $this->station, 'Front');
    $c = $this->counters->create($this->admin, $this->main, 'Back', 'bk');

    expect([$a->code, $b->code, $c->code])->toBe(['C1', 'C2', 'BK']);
});

it('refuses a code already used in the branch, or one that makes two counters share numbers', function () {
    $this->counters->create($this->admin, $this->main, 'Front', 'F1');

    expect(fn () => $this->counters->create($this->admin, $this->main, 'Other', 'F1'))->toThrow(InvalidArgumentException::class, 'already has a counter with that code')
        // The default format has no {BR}: F1 at another branch would repeat F1's numbers.
        ->and(fn () => $this->counters->create($this->admin, $this->station, 'Front', 'F1'))->toThrow(InvalidArgumentException::class, 'could issue the same invoice number');

    // With {BR} in every format, the same code at another branch is fine.
    $this->service->set($this->admin, 'billing.series_format', $this->company, '{BR}{CTR}/{FY}/{SEQ:4}');
    expect(fn () => $this->counters->create($this->admin, $this->station, 'Front', 'F1'))->toThrow(InvalidArgumentException::class, 'could issue the same bill of supply number');

    $this->service->set($this->admin, 'billing.bill_of_supply_series_format', $this->company, '{BR}{CTR}B{FY}/{SEQ:4}');
    expect(fn () => $this->counters->create($this->admin, $this->station, 'Front', 'F1'))->toThrow(InvalidArgumentException::class, 'could issue the same credit note number');

    $this->service->set($this->admin, 'billing.credit_note_series_format', $this->company, '{BR}{CTR}R{FY}/{SEQ:4}');
    expect($this->counters->create($this->admin, $this->station, 'Front', 'F1')->code)->toBe('F1');
});

it('refuses a format that would let two counters issue the same number', function () {
    $this->counters->create($this->admin, $this->main, 'Front');
    $this->counters->create($this->admin, $this->main, 'Back');

    expect(fn () => $this->service->set($this->admin, 'billing.series_format', $this->company, 'INV/{FY}/{SEQ:5}'))->toThrow(InvalidArgumentException::class, 'could issue the same invoice number');

    // One counter with its own fixed prefix is fine.
    $back = Counter::query()->where('name', 'Back')->sole()->load('branch.company');
    $this->service->set($this->admin, 'billing.series_format', $back, 'B/{FY}/{SEQ:5}');
});

it('checks lengths with the real codes', function () {
    $this->counters->create($this->admin, $this->main, 'Front', 'FRNT');
    $long = Branch::factory()->create(['company_id' => $this->company->id, 'code' => 'LONGCODE10']);
    $this->counters->create($this->admin, $long, 'Front', 'LG');

    expect(fn () => $this->service->set($this->admin, 'billing.series_format', $this->company, '{BR}{CTR}/{FY}/{SEQ:4}'))->toThrow(InvalidArgumentException::class, 'the GST limit is 16');
});

it('checks the GSTIN\'s state and check character', function () {
    expect(Gstin::isValid('27AAPFU0939F1ZV', '27'))->toBeTrue()
        ->and(Gstin::refusal('27AAPFU0939F1ZX', '27'))->toContain('last character')
        ->and(Gstin::refusal('27AAPFU0939F1ZV', '29'))->toContain('not the company’s state')
        ->and(Gstin::refusal('27AAPFU0939', '27'))->toContain('15 characters');

    expect(fn () => app(CompanyService::class)->update($this->admin, $this->company, ['name' => 'Shop', 'state_code' => '27', 'gstin' => '27AAPFU0939F1ZX']))
        ->toThrow(InvalidArgumentException::class, 'last character');

    app(CompanyService::class)->update($this->admin, $this->company, ['name' => 'Shop', 'state_code' => '27', 'gstin' => '27aapfu0939f1zv']);
    expect($this->company->refresh()->gstin)->toBe('27AAPFU0939F1ZV')
        ->and(DB::table('audit_log')->where('action', 'company.changed')->exists())->toBeTrue();
});

it('lists stored GSTINs that fail the check character, without changing them', function () {
    // Saved before the check existed: the database accepts the pattern.
    DB::table('companies')->where('id', $this->company->id)->update(['gstin' => '27AAPFU0939F1ZX']);
    $this->context->end();

    $this->artisan('companies:gstin-report')->expectsOutputToContain('27AAPFU0939F1ZX')->assertSuccessful();

    $this->context->initialize(Tenant::query()->findOrFail($this->tenant->id));
    expect($this->company->refresh()->gstin)->toBe('27AAPFU0939F1ZX');
});
