<?php

declare(strict_types=1);

use App\Console\Commands\SyncTestDeviceCommand;
use App\Devices\CounterService;
use App\Devices\DeviceService;
use App\Devices\EscrowKeys;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Device;
use App\Models\DeviceKeyEscrow;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * The offline key escrow (ADR 0047 §7): a counter sends its database key,
 * wrapped on the device to the escrow public key it carries. The server
 * checks only what binds the blob to the device and the current key,
 * keeps the first blob for each device, escrow key and database key, adds
 * a row for a new database key, and never logs, audits or returns a blob.
 */

beforeEach(function () {
    $this->tenant = tenantWithRoles('Escrow shop');
    $this->context = app(TenantContext::class);
    $this->admin = User::factory()->withTwoFactor()->create();

    $this->counter = $this->context->run($this->tenant, function () {
        giveRole($this->admin, 'admin', owner: true);
        $branch = Branch::factory()->create(['company_id' => Company::factory()->create()->id]);

        return app(CounterService::class)->create($this->admin, $branch, 'Counter 1');
    });

    [$this->device, $this->token] = approvedCounterDevice($this->tenant, $this->counter, ['device', 'pin-login', 'sync']);

    config([
        'escrow.directory' => base_path('tests/Fixtures/escrow'),
        'escrow.current' => 'v1',
        'escrow.keys' => [
            'v1' => '5d24fff750121055485dd9bc03776e7ffe8cf60c990b5f287f7968b2c04a210a',
            'v2' => 'b9d136b7b7cc3f3f05e6b85eb72e8132fa7d067c20f2ee05a2488cf8cf4cd4ef',
        ],
    ]);
});

/**
 * @param  array<string, string>  $overrides
 * @return array<string, string>
 */
function keBody(Device $device, array $overrides = []): array
{
    return [
        'escrow_key_id' => 'v1',
        'db_key_id' => (string) Str::uuid7(),
        'label' => EscrowKeys::label($device->id),
        'blob' => base64_encode(random_bytes(EscrowKeys::BLOB_BYTES)),
        ...$overrides,
    ];
}

/**
 * @param  array<string, string>  $body
 * @return TestResponse<JsonResponse>
 */
function keSend(string $token, array $body): TestResponse
{
    return test()->postJson(route('api.v1.device.key-escrow'), $body, ['Authorization' => "Bearer {$token}"]);
}

/**
 * @return list<DeviceKeyEscrow>
 */
function keRows(object $test): array
{
    return $test->context->run($test->tenant, fn () => DeviceKeyEscrow::query()->orderBy('created_at')->orderBy('id')->get()->all());
}

it('stores a blob as received, audited with its hash and never the blob', function () {
    $body = keBody($this->device);

    $answer = keSend($this->token, $body)->assertCreated()
        ->assertJsonPath('status', 'stored')
        ->assertJsonPath('escrow_key_id', 'v1')
        ->assertJsonPath('db_key_id', $body['db_key_id'])
        ->assertJsonPath('blob_sha256', hash('sha256', (string) base64_decode($body['blob'], true)))
        ->json();

    expect(json_encode($answer))->not->toContain($body['blob']);

    [$row] = keRows($this);
    expect($row->device_id)->toBe($this->device->id)
        ->and($row->blob)->toBe($body['blob'])
        ->and($row->label)->toBe(EscrowKeys::LABEL_PREFIX.$this->device->id)
        ->and($row->toArray())->not->toHaveKey('blob');

    $this->context->run($this->tenant, function () use ($row, $body) {
        $entry = DB::table('audit_log')->where('action', 'device.key_escrowed')->sole();

        expect($entry->actor_type)->toBe('device')
            ->and($entry->device_id)->toBe($this->device->id)
            ->and($entry->subject_type)->toBe('device_key_escrow')
            ->and($entry->subject_id)->toBe($row->id)
            ->and((string) $entry->new_values)->toContain($row->blob_sha256)
            ->and((string) $entry->new_values)->not->toContain($body['blob'])
            ->and((string) $entry->context)->not->toContain($body['blob']);
    });
});

it('answers already held for the same device, escrow key and database key, and keeps the first blob', function () {
    $body = keBody($this->device);
    keSend($this->token, $body)->assertCreated();

    // RSA-OAEP is randomised: wrapping the same key again gives another blob.
    keSend($this->token, [...$body, 'blob' => base64_encode(random_bytes(EscrowKeys::BLOB_BYTES))])
        ->assertOk()
        ->assertJsonPath('status', 'already_held');

    $rows = keRows($this);
    expect($rows)->toHaveCount(1)
        ->and($rows[0]->blob)->toBe($body['blob'])
        ->and($this->context->run($this->tenant, fn () => DB::table('audit_log')->where('action', 'device.key_escrowed')->count()))->toBe(1);
});

it('adds a row, never replaces one, when the device has a new database key', function () {
    $first = keBody($this->device);
    $second = keBody($this->device);

    keSend($this->token, $first)->assertCreated();
    keSend($this->token, $second)->assertCreated();

    expect(array_map(fn (DeviceKeyEscrow $row): string => $row->db_key_id, keRows($this)))->toBe([$first['db_key_id'], $second['db_key_id']]);
});

it('refuses a label naming another device, a wrong size or bad base64, and a key that is not current', function () {
    $other = (string) Str::uuid7();

    keSend($this->token, keBody($this->device, ['label' => EscrowKeys::label($other)]))
        ->assertUnprocessable()->assertJsonValidationErrors(['label']);
    keSend($this->token, keBody($this->device, ['blob' => base64_encode(random_bytes(511))]))
        ->assertUnprocessable()->assertJsonValidationErrors(['blob']);
    keSend($this->token, keBody($this->device, ['blob' => str_repeat('*', 684)]))
        ->assertUnprocessable()->assertJsonValidationErrors(['blob']);
    // Padded to the right length, but 513 bytes would need more: not 512.
    keSend($this->token, keBody($this->device, ['blob' => substr(base64_encode(random_bytes(513)), 0, 682).'==']))
        ->assertUnprocessable()->assertJsonValidationErrors(['blob']);
    keSend($this->token, keBody($this->device, ['escrow_key_id' => 'v2']))
        ->assertUnprocessable()->assertJsonValidationErrors(['escrow_key_id']);
    keSend($this->token, keBody($this->device, ['db_key_id' => 'not-a-uuid']))
        ->assertUnprocessable()->assertJsonValidationErrors(['db_key_id']);

    expect(keRows($this))->toBe([]);
});

it('takes no blob until an escrow key is in place', function () {
    config(['escrow.current' => null]);

    keSend($this->token, keBody($this->device))->assertStatus(409)->assertJsonPath('status', 'no_escrow_key');

    expect(keRows($this))->toBe([]);
});

it('refuses a revoked device, and a token without the device ability', function () {
    [, $syncOnly] = approvedCounterDevice($this->tenant, $this->counter, ['sync']);
    keSend($syncOnly, keBody($this->device))->assertForbidden();

    $this->context->run($this->tenant, fn () => app(DeviceService::class)->revoke(
        $this->admin,
        Device::query()->with(['branch', 'counter'])->findOrFail($this->device->id),
        'Stolen from the shop',
    ));

    keSend($this->token, keBody($this->device))->assertUnauthorized();
    expect(keRows($this))->toBe([]);
});

it('limits how often a device sends', function () {
    foreach (range(1, 10) as $attempt) {
        keSend($this->token, keBody($this->device))->assertCreated();
    }

    keSend($this->token, keBody($this->device))->assertStatus(429);
});

it('names the current key and the held database keys at the start of every pull', function () {
    $pull = fn (?string $cursor = null) => $this->getJson(route('api.v1.sync.pull', array_filter(['cursor' => $cursor])), ['Authorization' => "Bearer {$this->token}"])->assertOk();

    expect($pull()->json('escrow'))->toBe(['key_id' => 'v1', 'stored_db_key_ids' => []]);

    $body = keBody($this->device);
    keSend($this->token, $body)->assertCreated();
    $first = $pull();

    // A finished pull's cursor starts the next pull, which begins with it again.
    expect($first->json('escrow'))->toBe(['key_id' => 'v1', 'stored_db_key_ids' => [$body['db_key_id']]])
        ->and($first->json('has_more'))->toBeFalse()
        ->and($pull((string) $first->json('cursor'))->json('escrow'))->toBe(['key_id' => 'v1', 'stored_db_key_ids' => [$body['db_key_id']]]);

    // A blob on another key isn't listed against the current one.
    config(['escrow.current' => 'v2']);
    expect($pull()->json('escrow'))->toBe(['key_id' => 'v2', 'stored_db_key_ids' => []]);

    config(['escrow.current' => null]);
    expect($pull()->json('escrow'))->toBe(['key_id' => null, 'stored_db_key_ids' => []]);
});

it('keeps a key escrow as received: the model and the database refuse changes', function () {
    keSend($this->token, keBody($this->device))->assertCreated();
    [$row] = keRows($this);

    $this->context->run($this->tenant, function () use ($row) {
        expect(fn () => $row->forceFill(['label' => 'x'])->save())->toThrow(LogicException::class)
            ->and(fn () => $row->delete())->toThrow(LogicException::class);
    });
});

it('refuses in the database a row whose label names another device', function () {
    $this->context->run($this->tenant, function () {
        $row = (new DeviceKeyEscrow)->forceFill([
            'device_id' => $this->device->id,
            'escrow_key_id' => 'v1',
            'db_key_id' => (string) Str::uuid7(),
            'label' => EscrowKeys::label((string) Str::uuid7()),
            'blob' => base64_encode(random_bytes(EscrowKeys::BLOB_BYTES)),
            'blob_sha256' => str_repeat('a', 64),
        ]);

        // In a savepoint, so the refused statement doesn't abort the test's transaction.
        expect(fn () => DB::transaction(fn () => $row->save()))->toThrow(QueryException::class, 'device_key_escrows_label');
    });
});

it('lists active devices with and without a key escrow', function () {
    [$without] = approvedCounterDevice($this->tenant, $this->counter, ['device']);
    keSend($this->token, keBody($this->device))->assertCreated();

    expect(Artisan::call('escrow:status'))->toBe(0);
    $output = Artisan::output();

    expect($output)->toContain('Current escrow key: v1')
        ->toContain($this->device->id)
        ->toContain('yes (1)')
        ->toContain($without->id);

    config(['escrow.current' => null]);
    expect(Artisan::call('escrow:status'))->toBe(0)
        ->and(Artisan::output())->toContain('No escrow key is in place yet');
});

it('gives the test device the same database key ID for the same number, and another for the next', function () {
    $device = (string) Str::uuid7();
    $one = SyncTestDeviceCommand::testDbKeyId($device, '1');

    expect($one)->toBe(SyncTestDeviceCommand::testDbKeyId(strtoupper($device), '1'))
        ->and($one)->not->toBe(SyncTestDeviceCommand::testDbKeyId($device, '2'))
        ->and(Str::isUuid($one))->toBeTrue()
        ->and($one[14])->toBe('8')
        ->and(in_array($one[19], ['8', '9', 'a', 'b'], true))->toBeTrue();
});
