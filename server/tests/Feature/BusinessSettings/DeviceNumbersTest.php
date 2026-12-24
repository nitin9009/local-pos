<?php

declare(strict_types=1);

use App\Accounting\FinancialYears;
use App\Authorization\RoleService;
use App\Devices\CounterHandovers;
use App\Devices\CounterService;
use App\Devices\DeviceService;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Counter;
use App\Models\Device;
use App\Models\DocumentNumberConflict;
use App\Models\Role;
use App\Models\User;
use App\Settings\DocumentNumbering;
use App\Settings\NumberGap;
use App\Settings\NumberGaps;
use App\Settings\RecordedNumber;
use App\Settings\SettingsService;
use App\Support\FieldErrors;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\DeviceKeyPair;

/*
 * Device-issued numbers (ADR 0037; CGST Rules 46 and 53). A counter's
 * device numbers its bills offline; the server records each number it
 * printed, the next, a later one (a gap) or an earlier missing one (a late
 * arrival), and keeps in a quarantine what it can't record. A counter has
 * one device at a time, and a replaced one is handed over by an Admin.
 *
 * Counter 1 (C1) numbers invoices C1/2627/00001 and credit notes
 * C1/R2627/0001 in 2026-27, by the default formats.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00', 'Asia/Kolkata'));

    $this->tenant = tenantWithRoles('Numbers shop');
    $this->context = app(TenantContext::class);
    $this->context->initialize($this->tenant);

    $this->admin = User::factory()->withTwoFactor()->create(['name' => 'Asha Admin']);
    giveRole($this->admin, 'admin', owner: true);

    $this->company = Company::factory()->create();
    $this->branch = Branch::factory()->create(['company_id' => $this->company->id, 'code' => 'MAIN']);
    $this->counter = app(CounterService::class)->create($this->admin, $this->branch, 'Counter 1', 'C1');
    $this->device = dnDevice($this->counter, 'Front PC');

    $this->numbering = app(DocumentNumbering::class);
});

afterEach(fn () => $this->context->end());

function dnDevice(Counter $counter, string $name, string $status = Device::STATUS_ACTIVE, ?DeviceKeyPair $pair = null): Device
{
    $pair ??= DeviceKeyPair::generate();
    $device = new Device;
    $device->forceFill([
        'branch_id' => $counter->branch_id,
        'counter_id' => $counter->id,
        'kind' => Device::KIND_COUNTER,
        'name' => $name,
        'public_key' => $pair->spki,
        'key_fingerprint' => $pair->fingerprint(),
        'status' => $status,
        'approved_at' => $status === Device::STATUS_ACTIVE ? now() : null,
    ])->save();

    return $device->load('branch', 'counter.branch');
}

/** Records the bill $documentId (a new one if null) that $device numbered $seq. */
function dnRecord(Device $device, int $seq, ?string $documentId = null, string $docType = 'sales_invoice', string $date = '2026-12-10', ?string $prefix = null, ?int $width = null): RecordedNumber
{
    $prefix ??= match ($docType) {
        'credit_note' => 'C1/R2627/',
        'bill_of_supply' => 'C1/B2627/',
        default => 'C1/2627/',
    };
    $width ??= $docType === 'sales_invoice' ? 5 : 4;
    $number = $prefix.str_pad((string) $seq, $width, '0', STR_PAD_LEFT);

    return DB::transaction(fn () => test()->numbering->record($device, $docType, $documentId ?? (string) Str::uuid7(), CarbonImmutable::parse($date), $number, $prefix, $seq));
}

/** @return list<array{0: string, 1: string, 2: int, 3: string|null, 4: string|null}> [from, to, count, reason, device] */
function dnGaps(): array
{
    return array_map(fn (NumberGap $gap): array => [$gap->from, $gap->to, $gap->count, $gap->reason, $gap->device], app(NumberGaps::class)->forCompany(test()->company, 2026));
}

function dnNotices(string $kind): int
{
    return DB::table('notices')->where('kind', $kind)->count();
}

function dnAudits(string $action): int
{
    return DB::table('audit_log')->where('action', $action)->count();
}

it('records the next number, a later one leaving a gap, an earlier missing one, and the same bill again', function () {
    $fourth = (string) Str::uuid7();

    $first = dnRecord($this->device, 1);
    $later = dnRecord($this->device, 4, $fourth);

    expect(dnGaps())->toBe([['C1/2627/00002', 'C1/2627/00003', 2, null, null]]);

    $late = dnRecord($this->device, 2);
    $again = dnRecord($this->device, 4, $fourth);

    expect([$first->status, $later->status, $late->status, $again->status])->toBe([RecordedNumber::RECORDED, RecordedNumber::RECORDED, RecordedNumber::RECORDED, RecordedNumber::ALREADY_RECORDED])
        ->and([$later->fillsGap, $late->fillsGap])->toBe([false, true])
        ->and($again->id)->toBe($later->id)
        ->and(DB::table('document_numbers')->where('counter_id', $this->counter->id)->orderBy('seq')->pluck('number')->all())->toBe(['C1/2627/00001', 'C1/2627/00002', 'C1/2627/00004'])
        ->and(DB::table('document_series')->where('doc_type', 'sales_invoice')->sole())->mode->toBe('device')
        ->and(DB::table('document_series')->where('doc_type', 'sales_invoice')->value('last_number'))->toBe(4)
        ->and(dnGaps())->toBe([['C1/2627/00003', 'C1/2627/00003', 1, null, null]]);
});

it('quarantines a number already recorded for another bill, with a notice and an audit entry, never refusing it', function () {
    dnRecord($this->device, 1);
    $bill = (string) Str::uuid7();

    $quarantined = dnRecord($this->device, 1, $bill);

    expect($quarantined->status)->toBe(RecordedNumber::QUARANTINED)
        ->and($quarantined->reason)->toBe(DocumentNumberConflict::NUMBER_TAKEN)
        ->and(DocumentNumberConflict::query()->sole()->only(['number', 'document_id', 'reason']))->toBe(['number' => 'C1/2627/00001', 'document_id' => $bill, 'reason' => 'number_taken'])
        ->and(DocumentNumberConflict::query()->sole()->existing_number_id)->toBe(DB::table('document_numbers')->value('id'))
        ->and(DB::table('document_numbers')->count())->toBe(1)
        ->and(dnNotices('numbers.quarantined'))->toBe(1)
        ->and(dnAudits('document_number.quarantined'))->toBe(1);

    // Sent again, the same bill finds its place in the quarantine; with another number it is refused.
    expect(dnRecord($this->device, 1, $bill)->status)->toBe(RecordedNumber::QUARANTINED)
        ->and(DocumentNumberConflict::query()->count())->toBe(1)
        ->and(fn () => dnRecord($this->device, 2, $bill))->toThrow(InvalidArgumentException::class, 'already recorded as C1/2627/00001');
});

it('refuses a number for another financial year, outside the counter\'s series, or not its own running number', function () {
    $other = app(CounterService::class)->create($this->admin, $this->branch, 'Counter 2', 'C2');

    expect(fn () => dnRecord($this->device, 1, date: '2027-04-02'))->toThrow(InvalidArgumentException::class, 'another financial year')
        ->and(fn () => dnRecord($this->device, 1, prefix: 'C2/2627/'))->toThrow(InvalidArgumentException::class, 'isn’t in counter Counter 1’s series')
        ->and(fn () => DB::transaction(fn () => $this->numbering->record($this->device, 'sales_invoice', (string) Str::uuid7(), CarbonImmutable::parse('2026-12-10'), 'C1/2627/00002', 'C1/2627/', 3)))
        ->toThrow(InvalidArgumentException::class, 'doesn’t match its prefix and running number')
        ->and(DB::table('document_numbers')->count())->toBe(0);

    // A counter the server numbers takes no device numbers, and the reverse.
    DB::transaction(fn () => $this->numbering->issue($other->load('branch'), 'sales_invoice', CarbonImmutable::parse('2026-12-10')));
    $device = dnDevice($other, 'Back PC');
    expect(fn () => dnRecord($device, 2, prefix: 'C2/2627/'))->toThrow(InvalidArgumentException::class, 'The server numbers counter Counter 2’s bills');

    dnRecord($this->device, 1);
    expect(fn () => DB::transaction(fn () => $this->numbering->issue($this->counter->load('branch'), 'sales_invoice', CarbonImmutable::parse('2026-12-10'))))
        ->toThrow(InvalidArgumentException::class, 'numbers its own bills on its device');
});

it('records and flags a jump of more than 1,000, but not of 1,000', function () {
    dnRecord($this->device, 1);
    $jump = dnRecord($this->device, 1002);
    $step = dnRecord($this->device, 2002);

    expect([$jump->status, $jump->jumpedFrom, $step->jumpedFrom])->toBe([RecordedNumber::RECORDED, 1, null])
        ->and(DB::table('document_numbers')->where('seq', 1002)->value('jumped_from_seq'))->toBe(1)
        ->and(dnNotices('numbers.jumped'))->toBe(1)
        ->and(json_decode((string) DB::table('notices')->where('kind', 'numbers.jumped')->value('data'), true))->toMatchArray(['number' => 'C1/2627/01002', 'skipped' => 1000])
        ->and(dnAudits('document_number.jumped'))->toBe(1);
});

it('tells the Admins once when a series reaches 90% of its highest number', function () {
    app(SettingsService::class)->set($this->admin, 'billing.series_format', $this->counter->load('branch.company'), '{CTR}/{FY}/{SEQ:2}');

    dnRecord($this->device, 89, width: 2);
    expect(dnNotices('numbers.nearly_full'))->toBe(0);

    dnRecord($this->device, 90, width: 2);
    dnRecord($this->device, 91, width: 2);

    expect(dnNotices('numbers.nearly_full'))->toBe(1)
        ->and(json_decode((string) DB::table('notices')->where('kind', 'numbers.nearly_full')->value('data'), true))->toMatchArray(['number' => 'C1/2627/90', 'highest' => 'C1/2627/99']);
});

it('numbers credit notes and bills of supply in their own series, 16 characters with a 5-character counter code', function () {
    $gwalior = app(CounterService::class)->create($this->admin, $this->branch, 'Gwalior 1', 'gwl01');
    $device = dnDevice($gwalior, 'Gwalior PC');

    expect($gwalior->code)->toBe('GWL01')
        ->and(dnRecord($device, 1, docType: 'credit_note', prefix: 'GWL01/R2627/')->number)->toBe('GWL01/R2627/0001')
        ->and(dnRecord($device, 1, prefix: 'GWL01/2627/')->number)->toBe('GWL01/2627/00001')
        ->and(dnRecord($device, 1, docType: 'bill_of_supply', prefix: 'GWL01/B2627/')->number)->toBe('GWL01/B2627/0001')
        ->and(DB::table('document_series')->where('counter_id', $gwalior->id)->orderBy('doc_type')->pluck('doc_type')->all())->toBe(['bill_of_supply', 'credit_note', 'sales_invoice'])
        ->and(fn () => app(CounterService::class)->create($this->admin, $this->branch, 'Too long', 'GWL012'))->toThrow(InvalidArgumentException::class, '1 to 5 letters or digits');
});

it('refuses a credit note or bill of supply prefix that overlaps another series, and a format too long for the longest counter code', function () {
    $service = app(SettingsService::class);

    expect(fn () => $service->set($this->admin, 'billing.credit_note_series_format', $this->company, '{CTR}/{FY}/{SEQ:4}'))
        ->toThrow(InvalidArgumentException::class, 'could look like invoice numbers')
        ->and(fn () => $service->set($this->admin, 'billing.bill_of_supply_series_format', $this->company, '{CTR}/{FY}/{SEQ:4}'))
        ->toThrow(InvalidArgumentException::class, 'Bill of supply numbers at Counter 1')
        ->and(fn () => $service->set($this->admin, 'billing.bill_of_supply_series_format', $this->company, '{CTR}/R{FY}/{SEQ:4}'))
        ->toThrow(InvalidArgumentException::class, 'could look like bill of supply numbers');

    // C1's own code is 2 characters: 14 with it, but 17 with the company's longest (5).
    app(CounterService::class)->create($this->admin, $this->branch, 'Gwalior 1', 'GWL01');
    expect(fn () => $service->set($this->admin, 'billing.series_format', $this->counter->load('branch.company'), '{CTR}/X{FY}/{SEQ:5}'))
        ->toThrow(InvalidArgumentException::class, 'could reach 17 characters');
});

it('keeps a series moving forward and the new tables as written, in the database', function () {
    dnRecord($this->device, 3);
    dnRecord($this->device, 3, (string) Str::uuid7());

    foreach (['last_number' => 1, 'mode' => 'server', 'prefix' => 'X/', 'counter_id' => null] as $column => $value) {
        expectSqlState('42501', fn () => DB::table('document_series')->update([$column => $value]));
    }

    expectSqlState('42501', fn () => DB::table('document_number_conflicts')->update(['reason' => 'after_handover']));
    expectSqlState('42501', fn () => DB::table('document_number_conflicts')->delete());
    expectSqlState('42501', fn () => DB::table('document_numbers')->update(['seq' => 9]));

    // Moving on is allowed.
    expect(DB::table('document_series')->update(['last_number' => 4]))->toBe(1);
});

it('approves one device per counter, and a replacement only after its handover, which only an Admin records', function () {
    $pair = DeviceKeyPair::generate();
    $replacement = dnDevice($this->counter, 'New PC', Device::STATUS_PENDING, $pair);
    $devices = app(DeviceService::class);
    $approve = fn () => $devices->approve($this->admin, $replacement->refresh()->load('branch', 'counter'), substr($pair->fingerprint(), 0, 4));

    expect($approve)->toThrow(InvalidArgumentException::class, 'Counter Counter 1 already has an approved device, Front PC.');

    $devices->revoke($this->admin, $this->device, 'The PC died');
    expect($approve)->toThrow(InvalidArgumentException::class, 'Record the last numbers Front PC printed before approving its replacement.');

    $supervisor = User::factory()->create();
    $role = app(RoleService::class)->create($this->admin, 'Counter supervisor', 3, Role::SCOPE_BRANCH, ['devices.manage'], roleLimits());
    giveRole($supervisor, $role->refresh(), $this->branch);

    expect(fn () => app(CounterHandovers::class)->record($supervisor, $this->device->refresh(), [], true))
        ->toThrow(AuthorizationException::class, 'Record the last numbers a replaced counter PC printed');

    app(CounterHandovers::class)->record($this->admin, $this->device->refresh(), [], true);

    expect($approve()->status)->toBe(Device::STATUS_ACTIVE)
        ->and(dnAudits('device.handed_over'))->toBe(1)
        ->and(fn () => app(CounterHandovers::class)->record($this->admin, $this->device->refresh(), [], true))->toThrow(InvalidArgumentException::class);
});

it('hands over with the last printed number: the new device starts after it, the old one fills gaps up to it and is quarantined above it', function () {
    foreach ([1, 2, 3] as $seq) {
        dnRecord($this->device, $seq);
    }
    dnRecord($this->device, 1, docType: 'credit_note');

    app(DeviceService::class)->revoke($this->admin, $this->device, 'The PC died');
    $old = $this->device->refresh()->load('branch', 'counter.branch');

    expect(fn () => app(CounterHandovers::class)->record($this->admin, $old, ['sales_invoice' => 'C1/2627/00007'], false))
        ->toThrow(FieldErrors::class);

    app(CounterHandovers::class)->record($this->admin, $old, ['sales_invoice' => 'c1/2627/00007', 'credit_note' => null], true);

    expect(DB::table('counter_handovers')->orderBy('doc_type')->pluck('cutoff', 'doc_type')->all())->toBe(['bill_of_supply' => 0, 'credit_note' => 1, 'sales_invoice' => 7])
        ->and(dnGaps())->toBe([['C1/2627/00004', 'C1/2627/00007', 4, 'lost_with_device', 'Front PC']]);

    // The new device starts after 7.
    $new = dnDevice($this->counter, 'New PC');
    expect(dnRecord($new, 8)->fillsGap)->toBeFalse();

    // The old PC turns up and syncs: 5 fills its gap; 9 and its next credit note come after its handover.
    $late = dnRecord($old, 5);
    $after = dnRecord($old, 9);
    $creditNote = dnRecord($old, 2, docType: 'credit_note');

    expect([$late->status, $late->fillsGap])->toBe([RecordedNumber::RECORDED, true])
        ->and([$after->status, $after->reason])->toBe([RecordedNumber::QUARANTINED, DocumentNumberConflict::AFTER_HANDOVER])
        ->and([$creditNote->status, $creditNote->reason])->toBe([RecordedNumber::QUARANTINED, DocumentNumberConflict::AFTER_HANDOVER])
        ->and(dnNotices('numbers.quarantined'))->toBe(2)
        ->and(dnGaps())->toBe([
            ['C1/2627/00004', 'C1/2627/00004', 1, 'lost_with_device', 'Front PC'],
            ['C1/2627/00006', 'C1/2627/00007', 2, 'lost_with_device', 'Front PC'],
        ])
        ->and(app(NumberGaps::class)->quarantined($this->company, 2026)->pluck('number')->sort()->values()->all())->toBe(['C1/2627/00009', 'C1/R2627/0002']);
});

it('hands over with nothing missing: the cutoff is the last number recorded, and the old device is quarantined above it', function () {
    dnRecord($this->device, 1);
    dnRecord($this->device, 2);
    app(DeviceService::class)->revoke($this->admin, $this->device, 'Replaced');
    $old = $this->device->refresh()->load('branch', 'counter.branch');
    $handovers = app(CounterHandovers::class);

    expect(fn () => $handovers->record($this->admin, $old, ['sales_invoice' => 'C1/2627/00001'], true))->toThrow(FieldErrors::class)
        ->and(fn () => $handovers->record($this->admin, $old, ['sales_invoice' => 'X/1'], true))->toThrow(FieldErrors::class);

    try {
        $handovers->record($this->admin, $old, ['sales_invoice' => 'C1/2627/00001'], true);
    } catch (FieldErrors $e) {
        expect($e->errors)->toBe(['last_invoice' => 'The server already has C1/2627/00002 from this counter. Enter that or a later number.']);
    }

    $handovers->record($this->admin, $old, [], true);

    expect(DB::table('counter_handovers')->orderBy('doc_type')->pluck('cutoff', 'doc_type')->all())->toBe(['bill_of_supply' => 0, 'credit_note' => 0, 'sales_invoice' => 2])
        ->and(DB::table('document_number_gaps')->count())->toBe(0)
        ->and(dnRecord($old, 3)->reason)->toBe(DocumentNumberConflict::AFTER_HANDOVER)
        ->and(dnGaps())->toBe([]);
});

it('shows a replaced PC on the Devices page and records its handover there', function () {
    app(DeviceService::class)->revoke($this->admin, $this->device, 'Replaced');
    $this->context->end();

    $this->actingAs($this->admin)->get(route('devices.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('devices.0.awaits_handover', true)
        ->where('devices.0.handover', ['year' => '2026-27', 'invoice_example' => 'C1/2627/00001', 'bill_of_supply_example' => 'C1/B2627/0001', 'credit_note_example' => 'C1/R2627/0001', 'earlier' => []]));

    $this->actingAs($this->admin)->post(route('devices.handover', $this->device->id), ['last_invoice' => '', 'last_bill_of_supply' => '', 'last_credit_note' => ''])
        ->assertSessionHasErrors(['last_invoice', 'last_bill_of_supply', 'last_credit_note']);

    $this->actingAs($this->admin)->post(route('devices.handover', $this->device->id), ['last_invoice' => 'C1/2627/00003', 'nothing_missing' => '1'])
        ->assertSessionHasNoErrors();

    $this->context->initialize($this->tenant);
    expect(DB::table('counter_handovers')->where('doc_type', 'sales_invoice')->value('cutoff'))->toBe(3);
});

it('hands over across a year end: one last number in each open year, the new device starting after each', function () {
    // Billed in March, replaced in April: 2026-27 and 2027-28 are both open.
    $this->travelTo(CarbonImmutable::parse('2027-04-05 12:00', 'Asia/Kolkata'));
    app(FinancialYears::class)->ensureOpen($this->company, null, '2026-04-01');

    foreach ([1, 2, 3] as $seq) {
        dnRecord($this->device, $seq, date: '2027-03-30');
    }
    dnRecord($this->device, 1, date: '2027-04-02', prefix: 'C1/2728/');
    app(DeviceService::class)->revoke($this->admin, $this->device, 'Replaced in April');
    $old = $this->device->refresh()->load('branch', 'counter.branch');
    $handovers = app(CounterHandovers::class);

    expect($handovers->years($this->counter))->toBe([2027, 2026]);

    // A 2026-27 number typed in this year's field is taken as 2026-27's; a second one for that year is refused.
    try {
        $handovers->record($this->admin, $old, ['sales_invoice' => 'C1/2627/00005'], true, [2026 => ['sales_invoice' => 'C1/2627/00004']]);
        $this->fail('Two numbers for one year were taken.');
    } catch (FieldErrors $e) {
        expect($e->errors)->toBe(['earlier.2026.last_invoice' => 'Enter one number for each financial year: 2026-27 already has C1/2627/00005.']);
    }

    try {
        $handovers->record($this->admin, $old, ['sales_invoice' => 'X/1'], true);
        $this->fail('A number from no series was taken.');
    } catch (FieldErrors $e) {
        expect($e->errors)->toBe(['last_invoice' => 'Enter a number from one of this counter’s series, like C1/2728/00001 or C1/2627/00001.']);
    }

    $this->context->end();
    $this->actingAs($this->admin)->get(route('devices.index'))->assertInertia(fn (Assert $page) => $page
        ->where('devices.0.handover.year', '2027-28')
        ->where('devices.0.handover.earlier', [['year' => 2026, 'label' => '2026-27', 'invoice_example' => 'C1/2627/00001', 'bill_of_supply_example' => 'C1/B2627/0001', 'credit_note_example' => 'C1/R2627/0001']]));
    $this->post(route('devices.handover', $this->device->id), [
        'last_invoice' => 'C1/2728/00002',
        'earlier' => [2026 => ['last_invoice' => 'c1/2627/00005']],
        'nothing_missing' => '1',
    ])->assertSessionHasNoErrors();
    $this->context->initialize($this->tenant);

    expect(DB::table('counter_handovers')->join('document_series', 'document_series.id', '=', 'counter_handovers.series_id')
        ->orderBy('document_series.prefix')->pluck('counter_handovers.cutoff', 'document_series.prefix')->all())
        ->toBe(['C1/2627/' => 5, 'C1/2728/' => 2, 'C1/B2728/' => 0, 'C1/R2728/' => 0])
        ->and(dnGaps())->toBe([['C1/2627/00004', 'C1/2627/00005', 2, 'lost_with_device', 'Front PC']])
        ->and(array_map(fn (NumberGap $gap): array => [$gap->from, $gap->to], app(NumberGaps::class)->forCompany($this->company, 2027)))->toBe([['C1/2728/00002', 'C1/2728/00002']]);

    // The new device starts after 5 in 2026-27 and after 2 in 2027-28.
    $new = dnDevice($this->counter, 'New PC');
    expect(dnRecord($new, 6, date: '2027-03-31')->fillsGap)->toBeFalse()
        ->and(dnRecord($new, 3, date: '2027-04-05', prefix: 'C1/2728/')->fillsGap)->toBeFalse();

    // The old PC's unsent March bill fills its gap; anything after its cutoff is quarantined.
    expect(dnRecord($old, 4, date: '2027-03-31')->fillsGap)->toBeTrue()
        ->and(dnRecord($old, 3, date: '2027-04-04', prefix: 'C1/2728/')->reason)->toBe(DocumentNumberConflict::AFTER_HANDOVER);
});
