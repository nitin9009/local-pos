<?php

declare(strict_types=1);

use App\Devices\CounterService;
use App\Devices\DeviceService;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CounterCustomerLink;
use App\Models\Device;
use App\Models\DeviceBill;
use App\Models\Membership;
use App\Models\Notice;
use App\Models\Party;
use App\Models\SyncHeldDecision;
use App\Models\SyncHeldEntry;
use App\Models\User;
use App\Notices\Notices;
use App\Parties\PartyService;
use App\Support\FieldErrors;
use App\Sync\Push\PushBatch;
use App\Sync\Push\SyncHeldEntries;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\DeviceKeyPair;

/*
 * What a counter pushes (ADR 0039): signed batches of entries, each with
 * its UUID and its place in the device's sequence. Bills are stored and
 * numbered on receipt, then posted (ADR 0044, DeviceBillPostingTest); these
 * bills carry no lines, so the poster holds them as old_format. What can't be
 * applied is held for an Admin, never refused; a batch that reuses a
 * sequence number with other content is refused and the device needs
 * attention; a revoked device pushes by its signature alone, into the
 * quarantine.
 *
 * Counter F1 numbers invoices F1/2627/00001 in 2026-27, by the default
 * format.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00', 'Asia/Kolkata'));

    $this->tenant = tenantWithRoles('Push shop');
    $this->context = app(TenantContext::class);
    $this->admin = User::factory()->withTwoFactor()->create(['name' => 'Asha Admin']);

    $this->context->run($this->tenant, function () {
        giveRole($this->admin, 'admin', owner: true);
        $company = Company::factory()->create(['state_code' => '27']);
        $this->branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'GWL']);
        $this->counter = app(CounterService::class)->create($this->admin, $this->branch, 'Front', 'F1')->load('branch');
    });

    $this->pair = DeviceKeyPair::generate();
    [$this->device, $this->token] = approvedCounterDevice($this->tenant, $this->counter, ['device', 'pin-login', 'sync'], $this->pair);
});

/**
 * A bill's data as a counter sends it: its UUID, the number it printed
 * (prefix and running number), its date, and the rest for the poster.
 *
 * @return array<string, mixed>
 */
function puBill(int $running, ?string $id = null, string $date = '2026-12-10', string $prefix = 'F1/2627/', int $width = 5): array
{
    return [
        'id' => $id ?? (string) Str::uuid7(),
        'number' => $prefix.str_pad((string) $running, $width, '0', STR_PAD_LEFT),
        'prefix' => $prefix,
        'running_number' => $running,
        'date' => $date,
        'total_paise' => 50_000,
    ];
}

/**
 * @param  array<string, mixed>  $data
 * @return array<string, mixed>
 */
function puEntry(int $seq, string $kind, array $data, ?string $id = null): array
{
    return ['id' => $id ?? (string) Str::uuid7(), 'seq' => $seq, 'kind' => $kind, 'at' => '2026-12-10T11:58:00+05:30', 'data' => $data];
}

/**
 * @param  list<array<string, mixed>>  $entries
 * @param  array<string, mixed>|null  $outbox
 */
function puBody(array $entries, ?array $outbox = null, ?Device $device = null, ?string $tenantId = null): string
{
    $device ??= test()->device;

    return json_encode(array_filter([
        'v' => 1,
        'tenant_id' => $tenantId ?? $device->tenant_id,
        'device_id' => $device->id,
        'outbox' => $outbox,
        'entries' => $entries,
    ], fn (mixed $value): bool => $value !== null), JSON_THROW_ON_ERROR);
}

/**
 * Pushes $body, signed by the test device's key unless $signature is
 * given, with its token unless $token is null.
 *
 * @return TestResponse<JsonResponse>
 */
function puPush(string $body, ?string $token = 'device', ?string $signature = null, bool $strict = true): TestResponse
{
    // A failure inside the push surfaces as itself, not as the tenant
    // clean-up that follows it in the same aborted transaction.
    $strict ? test()->withoutExceptionHandling() : test()->withExceptionHandling();

    $server = [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_BATCH_SIGNATURE' => $signature ?? test()->pair->sign(PushBatch::message($body)),
    ];

    if ($token !== null) {
        $server['HTTP_AUTHORIZATION'] = 'Bearer '.($token === 'device' ? test()->token : $token);
    }

    return test()->call('POST', route('api.v1.sync.push'), [], [], [], $server, $body);
}

/**
 * @template T
 *
 * @param  Closure(): T  $read
 * @return T
 */
function puIn(Closure $read): mixed
{
    return app(TenantContext::class)->run(test()->tenant, $read);
}

/** @return array<string, int> */
function puCounts(): array
{
    return puIn(fn () => [
        'batches' => DB::table('sync_batches')->count(),
        'entries' => DB::table('sync_entries')->count(),
        'held' => DB::table('sync_held_entries')->count(),
        'bills' => DB::table('device_bills')->count(),
        'numbers' => DB::table('document_numbers')->count(),
    ]);
}

function puRevoke(string $reason = 'Restored from a backup'): void
{
    puIn(fn () => app(DeviceService::class)->revoke(test()->admin, Device::query()->with(['branch', 'counter'])->findOrFail(test()->device->id), $reason));
}

it('stores and numbers a bill on receipt, where it waits to post, and records the outbox report', function () {
    $bill = puBill(1);

    puPush(puBody([puEntry(1, 'sales_invoice', $bill)], ['count' => 2, 'oldest_at' => '2026-12-10T10:30:00+05:30']))
        ->assertOk()
        ->assertJsonPath('accepted_through', 1)
        ->assertJsonPath('results.0.seq', 1)
        ->assertJsonPath('results.0.result', 'stored')
        ->assertJsonPath('results.0.reason', null);

    expect(puCounts())->toBe(['batches' => 1, 'entries' => 1, 'held' => 0, 'bills' => 1, 'numbers' => 1]);

    puIn(function () use ($bill) {
        $saved = DeviceBill::query()->findOrFail($bill['id']);
        $device = Device::query()->findOrFail($this->device->id);

        expect($saved->number)->toBe('F1/2627/00001')
            ->and($saved->document_date->toDateString())->toBe('2026-12-10')
            ->and(DB::table('document_numbers')->where('document_id', $bill['id'])->value('number'))->toBe('F1/2627/00001')
            ->and($device->sync_last_seq)->toBe(1)
            ->and($device->sync_last_push_at)->not->toBeNull()
            ->and($device->outbox_count)->toBe(2)
            ->and($device->outbox_oldest_at?->equalTo(CarbonImmutable::parse('2026-12-10T10:30:00+05:30')))->toBeTrue();
    });
});

it('stores a bill of supply in its own series, beside the invoices', function () {
    $invoice = puBill(1);
    $supply = puBill(1, prefix: 'F1/B2627/', width: 4);

    puPush(puBody([puEntry(1, 'sales_invoice', $invoice), puEntry(2, 'bill_of_supply', $supply)]))
        ->assertOk()
        ->assertJsonPath('accepted_through', 2)
        ->assertJsonPath('results.1.result', 'stored');

    puIn(function () use ($supply) {
        expect(DeviceBill::query()->findOrFail($supply['id'])->only(['doc_type', 'number']))->toBe(['doc_type' => 'bill_of_supply', 'number' => 'F1/B2627/0001'])
            ->and(DB::table('document_series')->where('counter_id', $this->counter->id)->orderBy('doc_type')->pluck('last_number', 'doc_type')->all())
            ->toBe(['bill_of_supply' => 1, 'sales_invoice' => 1]);
    });
});

it('gives the same answers to a batch sent again, and stores nothing twice', function () {
    $body = puBody([
        puEntry(1, 'sales_invoice', puBill(1)),
        puEntry(2, 'sales_invoice', puBill(2)),
    ]);

    $first = puPush($body)->assertOk()->json('results');
    $counts = puCounts();

    expect(puPush($body)->assertOk()->json('results'))->toBe($first)
        ->and(puCounts())->toBe($counts);

    // The same entries again in a later batch, keys in another order: the same entries.
    $reordered = json_decode($body, true);
    $reordered['entries'][0] = array_reverse($reordered['entries'][0], true);
    $reordered['entries'][1]['data'] = array_reverse($reordered['entries'][1]['data'], true);

    expect(puPush((string) json_encode($reordered))->assertOk()->json('results'))->toBe($first)
        ->and(puCounts())->toBe($counts);
});

it('refuses a forged or altered batch, the same way before the key is proven', function () {
    $body = puBody([puEntry(1, 'sales_invoice', puBill(1))]);

    puPush($body, signature: DeviceKeyPair::generate()->sign(PushBatch::message($body)))
        ->assertStatus(422)
        ->assertJsonPath('status', 'invalid');

    $altered = str_replace('50000', '5000', $body);
    puPush($altered, signature: $this->pair->sign(PushBatch::message($body)))
        ->assertStatus(422)
        ->assertJsonPath('status', 'invalid');

    puPush($body, signature: '')->assertStatus(422);

    expect(puCounts())->toBe(['batches' => 0, 'entries' => 0, 'held' => 0, 'bills' => 0, 'numbers' => 0]);
});

it('refuses a batch that names another device, or isn\'t in sequence', function () {
    [$other] = approvedCounterDevice($this->tenant, puIn(fn () => app(CounterService::class)->create($this->admin, $this->branch, 'Back', 'B1')), ['sync']);

    puPush(puBody([puEntry(1, 'sales_invoice', puBill(1))], device: $other))
        ->assertStatus(422)
        ->assertJsonPath('status', 'malformed');

    puPush(puBody([puEntry(1, 'sales_invoice', puBill(1)), puEntry(3, 'sales_invoice', puBill(2))]))
        ->assertStatus(422)
        ->assertJsonPath('status', 'malformed');

    expect(puCounts()['entries'])->toBe(0);
});

it('marks a PC restored from a backup as needing attention, refuses its new entries, and quarantines them once it is revoked', function () {
    $entries = [
        puEntry(1, 'sales_invoice', puBill(1)),
        puEntry(2, 'sales_invoice', puBill(2)),
        puEntry(3, 'sales_invoice', puBill(3)),
    ];
    puPush(puBody($entries))->assertOk();

    // Restored from a backup taken after entry 2: it sends 1 and 2 again,
    // unchanged, and gets the same answers…
    puPush(puBody([$entries[0], $entries[1]]))->assertOk()->assertJsonPath('results.1.result', 'stored');

    // …then makes a new entry 3, another bill under the same number.
    $restored = puEntry(3, 'sales_invoice', puBill(3));
    puPush(puBody([$restored]))->assertStatus(409)->assertJsonPath('status', 'sequence_conflict')->assertJsonPath('seq', 3)->assertJsonPath('accepted_through', 3);
    puPush(puBody([$restored, puEntry(4, 'sales_invoice', puBill(4))]))->assertStatus(409);

    puIn(function () use ($restored) {
        expect(Device::query()->findOrFail($this->device->id)->attention_reason)->toBe(Device::ATTENTION_SEQUENCE_CONFLICT)
            ->and(DB::table('audit_log')->where('action', 'device.sequence_conflict')->count())->toBe(1)
            ->and(DB::table('audit_log')->where('action', 'device.sequence_conflict')->value('actor_type'))->toBe('device')
            ->and(Notice::query()->where('kind', Notices::SYNC_SEQUENCE_CONFLICT)->count())->toBe(1)
            ->and(DB::table('sync_entries')->where('id', $restored['id'])->exists())->toBeFalse();
    });

    $this->actingAs($this->admin)->get(route('devices.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('devices.0.attention', 'sequence_conflict'));

    // Recovery: revoke. What it sends after that waits for an Admin.
    puRevoke();
    puPush(puBody([$restored, puEntry(4, 'sales_invoice', puBill(4))]), token: null)
        ->assertOk()
        ->assertJsonPath('results.0.result', 'held')
        ->assertJsonPath('results.0.reason', 'sequence_conflict')
        ->assertJsonPath('results.1.reason', 'device_revoked');

    expect(puCounts())->toMatchArray(['entries' => 3, 'held' => 2, 'bills' => 3, 'numbers' => 3]);
});

it('accepts a jump in the sequence, audits it and tells the Admins, and takes the skipped entries later', function () {
    puPush(puBody([puEntry(1, 'sales_invoice', puBill(1))]))->assertOk();

    // Accepted through 1, not 5: the counter resends from 2.
    puPush(puBody([puEntry(5, 'sales_invoice', puBill(5))]))->assertOk()->assertJsonPath('accepted_through', 1);

    puIn(function () {
        $audit = DB::table('audit_log')->where('action', 'device.sequence_jumped')->sole();

        expect(json_decode((string) $audit->context, true))->toMatchArray(['from_seq' => 1, 'seq' => 5, 'skipped' => 3])
            ->and(Notice::query()->where('kind', Notices::SYNC_SEQUENCE_JUMPED)->sole()->data)->toMatchArray(['skipped' => 3]);
    });

    puPush(puBody([
        puEntry(2, 'sales_invoice', puBill(2)),
        puEntry(3, 'sales_invoice', puBill(3)),
        puEntry(4, 'sales_invoice', puBill(4)),
    ]))->assertOk()->assertJsonPath('accepted_through', 5)->assertJsonPath('results.2.result', 'stored');

    expect(puCounts())->toMatchArray(['entries' => 5, 'bills' => 5])
        ->and(puIn(fn () => DB::table('audit_log')->where('action', 'device.sequence_jumped')->count()))->toBe(1);
});

it('tells the counter where its entries are complete with every push and pull, so it resends what the server lacks', function () {
    $sent = [
        puEntry(1, 'sales_invoice', puBill(1)),
        puEntry(2, 'pin_event', ['event' => 'unheard_of', 'membership_id' => (string) Str::uuid7()]),
        puEntry(3, 'sales_invoice', puBill(3)),
    ];
    $pull = fn () => $this->getJson(route('api.v1.sync.pull'), ['Authorization' => "Bearer {$this->token}"])->assertOk();

    // Nothing yet: 0, on the pull's first page as on every other.
    $pull()->assertJsonPath('accepted_through', 0);

    puPush(puBody([$sent[0]]))->assertOk()->assertJsonPath('accepted_through', 1);

    // Entry 2 lost on the way (or with a database restored to an earlier
    // point): 3 arrives, and both answers stay at 1.
    puPush(puBody([$sent[2]]))->assertOk()->assertJsonPath('accepted_through', 1);
    $pull()->assertJsonPath('accepted_through', 1);

    // The counter resends from 2: entry 3 gets its first answer again,
    // and nothing is stored twice. A held entry counts as received.
    puPush(puBody([$sent[1], $sent[2]]))
        ->assertOk()
        ->assertJsonPath('accepted_through', 3)
        ->assertJsonPath('results.0.result', 'held')
        ->assertJsonPath('results.1.result', 'stored');
    expect(puCounts())->toMatchArray(['entries' => 3, 'held' => 1, 'bills' => 2]);

    // A refused batch says it too.
    puPush(puBody([puEntry(3, 'sales_invoice', puBill(3))]))->assertStatus(409)->assertJsonPath('accepted_through', 3);

    // A value lost (a rollback, then forward again) is worked out again.
    puIn(fn () => Device::query()->whereKey($this->device->id)->toBase()->update(['sync_accepted_through' => null]));
    $pull()->assertJsonPath('accepted_through', 3);
    expect(puIn(fn () => Device::query()->whereKey($this->device->id)->value('sync_accepted_through')))->toBe(3);
});

it('holds the whole bill when its number is refused, acknowledges it and tells the Admins', function () {
    // Dated this year, numbered in last year's series.
    $bill = puBill(1, prefix: 'F1/2526/');

    puPush(puBody([puEntry(1, 'sales_invoice', $bill)]))
        ->assertOk()
        ->assertJsonPath('accepted_through', 1)
        ->assertJsonPath('results.0.result', 'held')
        ->assertJsonPath('results.0.reason', 'number_refused');

    puIn(function () use ($bill) {
        $held = SyncHeldEntry::query()->sole();

        expect($held->detail)->toBe('The number F1/2526/… is for another financial year than the bill’s date.')
            ->and($held->sync_entry_id)->not->toBeNull()
            ->and(json_decode($held->payload, true)['data'])->toMatchArray(['id' => $bill['id'], 'number' => 'F1/2526/00001'])
            ->and(Notice::query()->where('kind', Notices::SYNC_HELD)->sole()->data)->toMatchArray(['count' => 1, 'revoked' => false]);
    });

    expect(puCounts())->toMatchArray(['entries' => 1, 'held' => 1, 'bills' => 0, 'numbers' => 0]);
});

it('holds a bill whose number another bill already has, with the quarantined number', function () {
    puPush(puBody([
        puEntry(1, 'sales_invoice', puBill(1)),
        puEntry(2, 'sales_invoice', puBill(1)),
    ]))->assertOk()
        ->assertJsonPath('results.0.result', 'stored')
        ->assertJsonPath('results.1.reason', 'number_quarantined');

    puIn(function () {
        $held = SyncHeldEntry::query()->sole();

        expect($held->conflict_id)->toBe(DB::table('document_number_conflicts')->value('id'))
            ->and($held->detail)->toBe('Another bill already has this number.')
            // record() told the Admins already.
            ->and(Notice::query()->where('kind', Notices::NUMBERS_QUARANTINED)->count())->toBe(1)
            ->and(Notice::query()->where('kind', Notices::SYNC_HELD)->count())->toBe(0);
    });
});

it('audits PIN events with the device as actor, its own time and the time received, and never a PIN', function () {
    $cashier = puIn(fn () => Membership::query()->firstOrCreate(['user_id' => User::factory()->create()->id]));

    puPush(puBody([
        puEntry(1, 'pin_event', ['event' => 'failed', 'membership_id' => $cashier->id]),
        puEntry(2, 'pin_event', ['event' => 'session_started', 'membership_id' => $cashier->id, 'session_id' => (string) Str::uuid7()]),
        puEntry(3, 'pin_event', ['event' => 'guessed', 'membership_id' => $cashier->id]),
    ]))->assertOk()
        ->assertJsonPath('results.0.result', 'stored')
        ->assertJsonPath('results.1.result', 'stored')
        ->assertJsonPath('results.2.reason', 'invalid_entry');

    puIn(function () use ($cashier) {
        $failed = DB::table('audit_log')->where('action', 'cashier.pin_failed_offline')->sole();
        $context = json_decode((string) $failed->context, true);

        expect($failed->actor_type)->toBe('device')
            ->and($failed->device_id)->toBe($this->device->id)
            ->and($failed->subject_type)->toBe('membership')
            ->and($failed->subject_id)->toBe($cashier->id)
            ->and($context)->toMatchArray(['seq' => 1, 'device_time' => '2026-12-10T11:58:00+05:30', 'received_at' => CarbonImmutable::now()->toIso8601String(), 'offline' => true])
            ->and((string) $failed->context.(string) $failed->new_values)->not->toContain('"pin"')
            ->and(DB::table('audit_log')->where('action', 'counter_session.started_offline')->count())->toBe(1);
    });
});

it('audits a counter’s reprints and discarded held bills with the device as actor, never a bill’s contents, and holds one it can’t read (A6-0)', function () {
    $cashier = puIn(fn () => Membership::query()->firstOrCreate(['user_id' => User::factory()->create()->id]));
    $billId = (string) Str::uuid7();
    $heldId = (string) Str::uuid7();

    puPush(puBody([
        puEntry(1, 'bill_reprinted', ['bill_id' => strtoupper($billId), 'format' => 'receipt', 'print_number' => 2, 'printer' => 'TVS RP 3160', 'nothing_came_out' => true, 'membership_id' => $cashier->id]),
        puEntry(2, 'bill_reprinted', ['bill_id' => $billId, 'format' => 'A5', 'print_number' => 3, 'printer' => null, 'membership_id' => $cashier->id]),
        puEntry(3, 'bill_discarded', ['held_bill_id' => $heldId, 'line_count' => 4, 'total_paise' => 52_000, 'membership_id' => $cashier->id]),
        puEntry(4, 'bill_discarded', ['held_bill_id' => (string) Str::uuid7(), 'line_count' => 0, 'total_paise' => null, 'membership_id' => $cashier->id]),
        // Can't be read: held, never refused.
        puEntry(5, 'bill_reprinted', ['bill_id' => $billId, 'format' => 'receipt', 'print_number' => 1, 'membership_id' => $cashier->id]),
        puEntry(6, 'bill_reprinted', ['bill_id' => $billId, 'format' => 'A3', 'print_number' => 2, 'membership_id' => $cashier->id]),
        puEntry(7, 'bill_discarded', ['held_bill_id' => $heldId, 'line_count' => -1, 'membership_id' => $cashier->id]),
        puEntry(8, 'bill_discarded', ['held_bill_id' => $heldId, 'line_count' => 1, 'total_paise' => '100.00', 'membership_id' => $cashier->id]),
        puEntry(9, 'bill_reprinted', ['bill_id' => $billId, 'format' => 'receipt', 'print_number' => 2, 'membership_id' => 'Chhaya']),
    ]))->assertOk()
        ->assertJsonPath('accepted_through', 9)
        ->assertJsonPath('results.0.result', 'stored')
        ->assertJsonPath('results.1.result', 'stored')
        ->assertJsonPath('results.2.result', 'stored')
        ->assertJsonPath('results.3.result', 'stored')
        ->assertJsonPath('results.4.reason', 'invalid_entry')
        ->assertJsonPath('results.5.reason', 'invalid_entry')
        ->assertJsonPath('results.6.reason', 'invalid_entry')
        ->assertJsonPath('results.7.reason', 'invalid_entry')
        ->assertJsonPath('results.8.reason', 'invalid_entry');

    puIn(function () use ($cashier, $billId, $heldId) {
        $reprints = DB::table('audit_log')->where('action', 'counter_bill.reprinted')->orderBy('id')->get();
        $first = json_decode((string) $reprints[0]->context, true);

        expect($reprints)->toHaveCount(2)
            ->and($reprints[0]->actor_type)->toBe('device')
            ->and($reprints[0]->device_id)->toBe($this->device->id)
            ->and($reprints[0]->subject_type)->toBe('membership')
            ->and($reprints[0]->subject_id)->toBe($cashier->id)
            ->and($first)->toMatchArray([
                'seq' => 1,
                'device_time' => '2026-12-10T11:58:00+05:30',
                'received_at' => CarbonImmutable::now()->toIso8601String(),
                'membership_id' => $cashier->id,
                'counter_id' => $this->device->counter_id,
                'bill_id' => $billId,
                'format' => 'receipt',
                'print_number' => 2,
                'printer' => 'TVS RP 3160',
                'nothing_came_out' => true,
            ])
            ->and(json_decode((string) $reprints[1]->context, true))->toMatchArray(['format' => 'A5', 'print_number' => 3, 'printer' => null, 'nothing_came_out' => false]);

        $discards = DB::table('audit_log')->where('action', 'counter_bill.held_discarded')->orderBy('id')->get();

        expect($discards)->toHaveCount(2)
            ->and($discards[0]->actor_type)->toBe('device')
            ->and($discards[0]->subject_id)->toBe($cashier->id)
            ->and(json_decode((string) $discards[0]->context, true))->toMatchArray(['seq' => 3, 'held_bill_id' => $heldId, 'line_count' => 4, 'total_paise' => 52_000])
            ->and(json_decode((string) $discards[1]->context, true))->toMatchArray(['line_count' => 0, 'total_paise' => null])
            ->and(SyncHeldEntry::query()->where('reason', SyncHeldEntry::INVALID_ENTRY)->orderBy('seq')->pluck('detail')->all())->toBe([
                'A reprint’s print number is 2 or more.',
                'A reprint is a receipt, an A4 copy or an A5 copy.',
                'A discarded bill’s line count is a whole number, 0 or more.',
                'A discarded bill’s total is in whole paise, or empty.',
                'The entry names the cashier’s membership by UUID.',
            ]);
    });
});

it('audits a counter’s credit note reprints with the device as actor, naming the note by UUID, and holds one it can’t read (A7-1c)', function () {
    $cashier = puIn(fn () => Membership::query()->firstOrCreate(['user_id' => User::factory()->create()->id]));
    $noteId = (string) Str::uuid7();

    puPush(puBody([
        puEntry(1, 'credit_note_reprinted', ['credit_note_id' => strtoupper($noteId), 'format' => 'receipt', 'print_number' => 2, 'printer' => 'TVS RP 3160', 'nothing_came_out' => true, 'membership_id' => $cashier->id]),
        // Can't be read: held, never refused.
        puEntry(2, 'credit_note_reprinted', ['bill_id' => $noteId, 'format' => 'receipt', 'print_number' => 2, 'membership_id' => $cashier->id]),
        puEntry(3, 'credit_note_reprinted', ['credit_note_id' => $noteId, 'format' => 'receipt', 'print_number' => 1, 'membership_id' => $cashier->id]),
    ]))->assertOk()
        ->assertJsonPath('accepted_through', 3)
        ->assertJsonPath('results.0.result', 'stored')
        ->assertJsonPath('results.1.reason', 'invalid_entry')
        ->assertJsonPath('results.2.reason', 'invalid_entry');

    puIn(function () use ($cashier, $noteId) {
        $reprint = DB::table('audit_log')->where('action', 'counter_credit_note.reprinted')->sole();

        expect($reprint->actor_type)->toBe('device')
            ->and($reprint->device_id)->toBe($this->device->id)
            ->and($reprint->subject_type)->toBe('membership')
            ->and($reprint->subject_id)->toBe($cashier->id)
            ->and(json_decode((string) $reprint->context, true))->toMatchArray([
                'seq' => 1,
                'membership_id' => $cashier->id,
                'counter_id' => $this->device->counter_id,
                'credit_note_id' => $noteId,
                'format' => 'receipt',
                'print_number' => 2,
                'printer' => 'TVS RP 3160',
                'nothing_came_out' => true,
            ])
            ->and(DB::table('audit_log')->where('action', 'counter_bill.reprinted')->count())->toBe(0)
            ->and(SyncHeldEntry::query()->where('reason', SyncHeldEntry::INVALID_ENTRY)->orderBy('seq')->pluck('detail')->all())->toBe([
                'A credit note’s reprint names the note by UUID.',
                'A reprint’s print number is 2 or more.',
            ]);
    });
});

it('creates counter customers by their own ID, links a GSTIN on file, flags a shared phone, and holds one PartyService refuses', function () {
    [$gupta, $mehta] = puIn(fn () => [
        app(PartyService::class)->create($this->admin, ['name' => 'Gupta Traders', 'is_customer' => true, 'is_supplier' => false, 'registration_type' => 'regular', 'gstin' => '27AAPFU0939F1ZV']),
        app(PartyService::class)->create($this->admin, ['name' => 'Ravi Mehta', 'is_customer' => true, 'is_supplier' => false, 'registration_type' => 'consumer', 'phone' => '9812345621']),
    ]);
    $byGstin = (string) Str::uuid7();
    $byPhone = (string) Str::uuid7();
    $fresh = (string) Str::uuid7();

    puPush(puBody([
        puEntry(1, 'customer', ['id' => $byGstin, 'name' => 'Gupta Traders', 'gstin' => '27 aapfu0939f1zv']),
        puEntry(2, 'customer', ['id' => $byPhone, 'name' => 'R. Mehta', 'phone' => '98123 45621']),
        puEntry(3, 'customer', ['id' => $fresh, 'name' => 'Sunita', 'phone' => '9876543210']),
        puEntry(4, 'customer', ['id' => (string) Str::uuid7(), 'name' => 'Bad phone', 'phone' => '12']),
        // The same customer again, in a later entry: nothing new.
        puEntry(5, 'customer', ['id' => $fresh, 'name' => 'Sunita', 'phone' => '9876543210']),
    ]))->assertOk()
        ->assertJsonPath('results.0.result', 'stored')
        ->assertJsonPath('results.1.result', 'stored')
        ->assertJsonPath('results.2.result', 'stored')
        ->assertJsonPath('results.3.reason', 'customer_refused')
        ->assertJsonPath('results.4.result', 'stored');

    puIn(function () use ($gupta, $mehta, $byGstin, $byPhone, $fresh) {
        $links = CounterCustomerLink::query()->get()->keyBy('counter_customer_id');

        expect($links)->toHaveCount(3)
            ->and($links[$byGstin]->party_id)->toBe($gupta->id)
            ->and($links[$byGstin]->match)->toBe(CounterCustomerLink::GSTIN)
            ->and($links[$byPhone]->party_id)->toBe($byPhone)
            ->and($links[$byPhone]->match)->toBe(CounterCustomerLink::PHONE)
            ->and($links[$byPhone]->duplicate_of_party_id)->toBe($mehta->id)
            ->and($links[$fresh]->match)->toBe(CounterCustomerLink::CREATED)
            ->and(Party::query()->findOrFail($fresh)->phone)->toBe('+919876543210')
            ->and(Party::query()->count())->toBe(4)
            ->and(Notice::query()->where('kind', Notices::PARTIES_POSSIBLE_DUPLICATE)->sole()->data)->toEqual(['counter' => 'Front', 'device' => $this->device->name])
            ->and(SyncHeldEntry::query()->sole()->detail)->toBe('Enter a 10-digit Indian phone number, such as 98123 45621.')
            ->and(DB::table('audit_log')->where('action', 'party.created')->where('actor_type', 'device')->count())->toBe(2);
    });
});

it('takes a revoked device\'s late batches by its signature alone, into the quarantine, for 90 days', function () {
    puPush(puBody([puEntry(1, 'sales_invoice', puBill(1))]))->assertOk();
    puRevoke('PC replaced');

    // Its token is gone.
    puPush(puBody([puEntry(2, 'sales_invoice', puBill(2))]), strict: false)->assertUnauthorized();

    $late = puBody([puEntry(2, 'sales_invoice', puBill(2)), puEntry(3, 'pin_event', ['event' => 'locked', 'membership_id' => (string) Str::uuid7()])]);
    $first = puPush($late, token: null)
        ->assertOk()
        ->assertJsonPath('accepted_through', 3)
        ->assertJsonPath('results.0.reason', 'device_revoked')
        ->assertJsonPath('results.1.reason', 'device_revoked')
        ->json('results');

    // Sent again: the same answers, nothing twice.
    expect(puPush($late, token: null)->assertOk()->json('results'))->toBe($first)
        ->and(puCounts())->toBe(['batches' => 2, 'entries' => 1, 'held' => 2, 'bills' => 1, 'numbers' => 1])
        ->and(puIn(fn () => DB::table('sync_batches')->where('via', 'signature')->count()))->toBe(1)
        ->and(puIn(fn () => Notice::query()->where('kind', Notices::SYNC_HELD)->sole()->data))->toMatchArray(['count' => 2, 'revoked' => true]);

    // A held entry sent again changed, or its sequence number reused under
    // another ID: refused, and nothing more is held.
    $heldBill = json_decode($late, true, flags: JSON_THROW_ON_ERROR)['entries'][0];
    $changed = puBody([[...$heldBill, 'data' => [...$heldBill['data'], 'total_paise' => 1]]]);
    puPush($changed, token: null)->assertStatus(409)->assertJsonPath('status', 'sequence_conflict')->assertJsonPath('seq', 2);
    puPush(puBody([puEntry(2, 'sales_invoice', puBill(2))]), token: null)->assertStatus(409)->assertJsonPath('seq', 2);
    expect(puCounts())->toBe(['batches' => 2, 'entries' => 1, 'held' => 2, 'bills' => 1, 'numbers' => 1]);

    // Not signed by its key, or another business named: the same refusal.
    puPush($late, token: null, signature: DeviceKeyPair::generate()->sign(PushBatch::message($late)))->assertStatus(422)->assertJsonPath('status', 'invalid');
    $elsewhere = puBody([puEntry(4, 'sales_invoice', puBill(4))], tenantId: tenantWithRoles('Other shop')->id);
    puPush($elsewhere, token: null)->assertStatus(422)->assertJsonPath('status', 'invalid');

    // More than 90 days after the revoke: refused the same way.
    $this->travel(91)->days();
    $later = puBody([puEntry(5, 'sales_invoice', puBill(5))]);
    puPush($later, token: null)->assertStatus(422)->assertJsonPath('status', 'invalid');
});

it('refuses a device that was never approved, or one still approved, without a token', function () {
    $body = puBody([puEntry(1, 'sales_invoice', puBill(1))]);

    // Still approved: it has a token, and must use it.
    puPush($body, token: null)->assertStatus(422)->assertJsonPath('status', 'invalid');

    $pendingPair = DeviceKeyPair::generate();
    $pending = puIn(function () use ($pendingPair) {
        $device = new Device;
        $device->forceFill([
            'branch_id' => $this->branch->id,
            'counter_id' => $this->counter->id,
            'kind' => Device::KIND_COUNTER,
            'name' => 'Rejected PC',
            'public_key' => $pendingPair->spki,
            'key_fingerprint' => $pendingPair->fingerprint(),
            'status' => Device::STATUS_REVOKED,
            'revoked_at' => now(),
        ])->save();

        return $device;
    });
    $never = puBody([puEntry(1, 'sales_invoice', puBill(1))], device: $pending);

    puPush($never, token: null, signature: $pendingPair->sign(PushBatch::message($never)))->assertStatus(422)->assertJsonPath('status', 'invalid');

    expect(puCounts()['batches'])->toBe(0);
});

it('answers 413 to a batch over the size limit', function () {
    config(['sync.push_max_bytes' => 600]);

    $entries = [];
    foreach (range(1, 5) as $seq) {
        $entries[] = puEntry($seq, 'sales_invoice', puBill($seq));
    }

    puPush(puBody($entries), strict: false)->assertStatus(413);
    expect(puCounts()['entries'])->toBe(0);
});

it('lets an Admin accept a held bill under its number or a corrected one, and reject one with its number cancelled', function () {
    $held = app(SyncHeldEntries::class);

    // Bill B reuses bill A's number; bill C leaves 2 missing.
    puPush(puBody([
        puEntry(1, 'sales_invoice', puBill(1)),
        puEntry(2, 'sales_invoice', $b = puBill(1)),
        puEntry(3, 'sales_invoice', puBill(3)),
    ]))->assertOk()->assertJsonPath('results.1.reason', 'number_quarantined');

    puIn(function () use ($held, $b) {
        $entry = SyncHeldEntry::query()->sole();

        // The device still prints numbers after 3; 4 isn't missing.
        try {
            $held->accept($this->admin, $entry, 'F1/2627/00004');
            $this->fail('A number the device will still print was accepted.');
        } catch (FieldErrors $e) {
            expect($e->errors)->toBe(['number' => 'The counter’s device will still print numbers after the last one recorded. Choose a missing number.']);
        }

        try {
            $held->accept($this->admin, $entry, 'F1/2627/00001');
            $this->fail('A taken number was accepted.');
        } catch (FieldErrors $e) {
            expect($e->errors['number'])->toBe('The number F1/2627/00001 is already recorded for another bill. Choose a missing number.');
        }

        $saved = $held->accept($this->admin, $entry, 'f1/2627/00002');

        expect($saved->id)->toBe($b['id'])
            ->and($saved->number)->toBe('F1/2627/00002')
            ->and($saved->held_entry_id)->toBe($entry->id)
            ->and(DB::table('document_numbers')->where('document_id', $b['id'])->value('number'))->toBe('F1/2627/00002')
            ->and(SyncHeldDecision::query()->sole()->decision)->toBe(SyncHeldDecision::ACCEPTED)
            ->and(DB::table('audit_log')->where('action', 'sync.held_accepted')->count())->toBe(1);

        expect(fn () => $held->reject($this->admin, $entry->fresh() ?? $entry, 'Twice'))->toThrow(InvalidArgumentException::class, 'This entry was already decided.');
    });

    // A revoked PC's late bill, rejected: its number is reported cancelled.
    puRevoke('PC replaced');
    puPush(puBody([puEntry(4, 'sales_invoice', puBill(4))]), token: null)->assertOk();

    puIn(function () use ($held) {
        $entry = SyncHeldEntry::query()->where('reason', SyncHeldEntry::DEVICE_REVOKED)->sole();
        // Only an Admin may: devices.handover is admin_only.
        $member = User::factory()->create();
        Membership::query()->firstOrCreate(['user_id' => $member->id]);

        expect(fn () => $held->reject($member, $entry, 'Not mine to decide'))->toThrow(AuthorizationException::class);

        $held->reject($this->admin, $entry, 'Customer returned it at once');

        $gap = DB::table('document_number_gaps')->sole();
        expect([$gap->from_seq, $gap->to_seq, $gap->reason])->toBe([4, 4, 'cancelled'])
            ->and(SyncHeldDecision::query()->where('decision', SyncHeldDecision::REJECTED)->sole()->reason)->toBe('Customer returned it at once')
            ->and(json_decode((string) DB::table('audit_log')->where('action', 'sync.held_rejected')->sole()->context, true))
            ->toMatchArray(['number' => 'F1/2627/00004', 'number_cancelled' => true])
            ->and(DB::table('device_bills')->count())->toBe(3);
    });
});

it('reports the outbox with each pull, and shows sync and the quarantine on the Devices page', function () {
    test()->withoutExceptionHandling();
    $this->getJson(route('api.v1.sync.pull', ['outbox_count' => 3, 'outbox_oldest_at' => '2026-12-10T10:30:00+05:30']), ['Authorization' => "Bearer {$this->token}"])->assertOk();
    puPush(puBody([
        puEntry(1, 'sales_invoice', puBill(1)),
        puEntry(2, 'customer', ['id' => (string) Str::uuid7(), 'name' => 'Bad phone', 'phone' => '12']),
    ]))->assertOk();

    $this->actingAs($this->admin)->get(route('devices.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        // Reported with the pull; the push reported nothing new.
        ->where('devices.0.sync.outbox_count', 3)
        // A bill without lines (S7a's format) is held by the poster (ADR 0044).
        ->where('devices.0.sync.posted', 0)
        ->where('devices.0.sync.waiting_to_post', 0)
        ->where('devices.0.sync.bills_held', 1)
        ->where('devices.0.sync.held', 1)
        ->has('heldBills', 1)
        ->where('heldBills.0.reason', 'old_format')
        ->where('devices.0.attention', null)
        ->has('devices.0.sync.last_pull_at')
        ->has('held', 1)
        ->where('held.0.kind', 'customer')
        ->where('held.0.reason', 'customer_refused')
        ->where('held.0.number', null)
        ->where('held.0.can_decide', true)
        ->missing('held.0.payload')
        ->where('heldTotal', 1));
});

it('warns on the Devices page when bills have waited over an hour, and over a day', function () {
    test()->withoutExceptionHandling();
    $pull = fn (string $oldest) => $this->getJson(route('api.v1.sync.pull', ['outbox_count' => 4, 'outbox_oldest_at' => $oldest]), ['Authorization' => "Bearer {$this->token}"])->assertOk();

    $pull('2026-12-10T10:30:00+05:30');
    $this->actingAs($this->admin)->get(route('devices.index'))->assertInertia(fn (Assert $page) => $page
        ->where('devices.0.sync.outbox_count', 4)
        ->where('devices.0.sync.outbox_warning', 'hour'));

    $pull('2026-12-09T10:30:00+05:30');
    $this->actingAs($this->admin)->get(route('devices.index'))->assertInertia(fn (Assert $page) => $page
        ->where('devices.0.sync.outbox_warning', 'day'));
});

it('lets an Admin accept a held bill from the Devices page, under a missing number', function () {
    // Numbered in last year's series by mistake; the next bill has 2.
    $wrong = puBill(1, prefix: 'F1/2526/');
    puPush(puBody([puEntry(1, 'sales_invoice', $wrong), puEntry(2, 'sales_invoice', puBill(2))]))->assertOk();
    $entry = puIn(fn () => SyncHeldEntry::query()->sole());
    test()->withExceptionHandling();

    $this->actingAs($this->admin)->post(route('devices.held.accept', $entry->id), ['number' => ''])
        ->assertSessionHasErrors(['number']);
    $this->actingAs($this->admin)->post(route('devices.held.accept', $entry->id), ['number' => 'F1/2627/00003'])
        ->assertSessionHasErrors(['number' => 'The counter’s device will still print numbers after the last one recorded. Choose a missing number.']);
    $this->actingAs($this->admin)->post(route('devices.held.accept', $entry->id), ['number' => 'F1/2627/00001'])
        ->assertSessionHasNoErrors();

    expect(puIn(fn () => DeviceBill::query()->findOrFail($wrong['id'])->number))->toBe('F1/2627/00001');
});

it('tells the trial balance how many counter bills it doesn’t include yet, waiting or held', function () {
    $this->actingAs($this->admin)->get(route('trial-balance.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('counterBills', ['waiting' => 0, 'held' => 0, 'held_link' => true]));

    puPush(puBody([
        puEntry(1, 'sales_invoice', puBill(1)),
        // Numbered in last year's series: the whole bill is held.
        puEntry(2, 'sales_invoice', puBill(2, prefix: 'F1/2526/')),
        puEntry(3, 'pin_event', ['event' => 'unheard_of', 'membership_id' => (string) Str::uuid7()]),
    ]))->assertOk();

    // A held PIN event isn't a bill.
    assertMaxQueries(30, fn () => $this->actingAs($this->admin)->get(route('trial-balance.index')))
        // The first bill, without lines (S7a's format), is held by the poster (ADR 0044).
        ->assertInertia(fn (Assert $page) => $page->where('counterBills', ['waiting' => 0, 'held' => 2, 'held_link' => true]));
});
