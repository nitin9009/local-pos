<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Devices\DeviceTokens;
use App\Devices\EscrowKeys;
use App\Models\Device;
use App\Models\DeviceBillHold;
use App\Models\DeviceShiftSettlement;
use App\Models\Membership;
use App\Models\SalesCreditNote;
use App\Models\SalesInvoice;
use App\Models\ShiftCashMove;
use App\Models\ShiftCashMoveDecision;
use App\Models\ShiftCashMoveHold;
use App\Models\ShiftClose;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherFlag;
use App\Shifts\DeviceShiftSettling;
use App\Sync\Push\DeviceShiftEntries;
use App\Sync\Push\EntryOutcome;
use App\Sync\Push\PushBatch;
use App\Sync\Push\PushEntry;
use App\Sync\TestDevice\TestDeviceKey;
use App\Sync\TestDevice\TestDeviceScenario;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

/**
 * A counter app for staging, before there is one (ADR 0044): signs up with
 * a sign-up code through the real device API, waits for an Admin to
 * approve it on the Devices page, then pushes scenario files, signed with
 * its own key, keeping its sequence numbers as a counter would.
 *
 * Refused unless APP_ENV isn't production and `.env` has
 * SYNC_TEST_DEVICE=true. The key and state live in storage/app/sync-test/,
 * readable by the owner only, never packaged (deploy/package.sh) and
 * excluded from backups (runbook sync-test-device.md); `forget` deletes
 * them. Nothing here logs a key, a token, a signature or a batch's body.
 *
 *   sync:test-device enrol <sign-up code> [--name=]
 *   sync:test-device push <device ID> <scenario> [--cashier=<email>] [--var=name=value]
 *   sync:test-device push <device ID> --replay
 *   sync:test-device escrow <device ID> [--db-key=1]
 *   sync:test-device forget <device ID>
 */
final class SyncTestDeviceCommand extends Command
{
    /** @var string */
    protected $signature = 'sync:test-device
        {action : enrol, push, escrow or forget}
        {target : The sign-up code (enrol), or the device ID (push, escrow, forget)}
        {scenario? : For push: a file in resources/sync-scenarios, without .json}
        {--name=Staging test device : For enrol: the name the Devices page shows}
        {--cashier= : For push: the email of the cashier the bills name}
        {--replay : For push: send the last batch again, exactly as it was sent}
        {--var=* : For push: name=value, filling {{name}} in the scenario}
        {--db-key=1 : For escrow: which test database key to send, 1, 2, … (a new number is a new key)}';

    /** @var string */
    protected $description = 'A test counter device for staging: enrol, push scenario files, send a key escrow, forget its key';

    public const FOLDER = 'app/sync-test';

    public function handle(Kernel $kernel, TenantContext $tenants, TestDeviceScenario $scenarios): int
    {
        if (app()->environment('production') || config('sync.test_device') !== true) {
            $this->error('The test device works only outside production, with SYNC_TEST_DEVICE=true in .env.');

            return self::FAILURE;
        }

        try {
            return match ((string) $this->argument('action')) {
                'enrol' => $this->enrol($kernel),
                'push' => $this->push($kernel, $tenants, $scenarios),
                'escrow' => $this->escrow($kernel),
                'forget' => $this->forget(),
                default => throw new InvalidArgumentException('The action is enrol, push, escrow or forget.'),
            };
        } catch (InvalidArgumentException|RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    public static function folder(string $deviceId): string
    {
        if (! Str::isUuid($deviceId)) {
            throw new InvalidArgumentException('A device ID is a UUID.');
        }

        return storage_path(self::FOLDER.'/'.strtolower($deviceId));
    }

    private function enrol(Kernel $kernel): int
    {
        $key = TestDeviceKey::generate();
        $deviceId = (string) Str::uuid7();
        [$status, $answer] = $this->api($kernel, 'POST', '/api/v1/devices/enrol', [
            'code' => (string) $this->argument('target'),
            'public_key' => $key->spki(),
            'device_id' => $deviceId,
            'name' => (string) $this->option('name'),
            'app_version' => 'sync:test-device',
            'key_protection' => 'software',
        ]);

        if ($status !== 201 && $status !== 200) {
            $this->error("The server refused the sign-up ({$status}): ".(string) ($answer['message'] ?? ''));

            return self::FAILURE;
        }

        $this->save($deviceId, $key, [
            'tenant_id' => (string) $answer['tenant_id'],
            'device_id' => $deviceId,
            'seq' => 0,
            'running' => [],
            'customers' => [],
            'bills' => [],
            'shift' => null,
            'held_back' => [],
            'last_batch' => null,
        ]);

        $this->info("Signed up as device {$deviceId}. Its key code starts ".(string) ($answer['fingerprint'] ?? '').'.');
        $this->line('An Admin approves it on the Devices page, by typing the start of that key code. Then push scenarios to it.');

        return self::SUCCESS;
    }

    private function push(Kernel $kernel, TenantContext $tenants, TestDeviceScenario $scenarios): int
    {
        $deviceId = (string) $this->argument('target');
        [$key, $state] = $this->load($deviceId);
        $token = $this->token($kernel, $key, $state);

        if ($this->option('replay')) {
            $body = $state['last_batch'] ?? throw new InvalidArgumentException('Nothing was pushed yet, so there is nothing to replay.');

            return $this->send($kernel, $key, $token, (string) $body, $tenants);
        }

        $name = (string) $this->argument('scenario');

        if (preg_match('/^[a-z0-9-]+$/', $name) !== 1) {
            throw new InvalidArgumentException('Name a scenario from resources/sync-scenarios, such as plain-bills.');
        }

        $path = resource_path("sync-scenarios/{$name}.json");

        if (! is_file($path)) {
            throw new InvalidArgumentException("There is no scenario {$name}.");
        }

        try {
            $scenario = json_decode($this->filled((string) file_get_contents($path)), true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException("The scenario {$name} isn't valid JSON: {$e->getMessage()}");
        }

        if (! is_array($scenario)) {
            throw new InvalidArgumentException("The scenario {$name} isn't an object.");
        }

        $tenant = Tenant::query()->findOrFail($state['tenant_id']);
        $running = $state['running'];
        $customers = $state['customers'];
        $bills = $state['bills'];
        $shift = $state['shift'];
        $built = $tenants->run($tenant, function () use ($deviceId, $scenarios, $scenario, &$running, &$customers, &$bills, &$shift): array {
            $device = Device::query()->with('counter.branch.company')->findOrFail($deviceId);
            $counter = $device->counter ?? throw new InvalidArgumentException('The test device has no counter.');

            return $scenarios->entries($counter, $scenario, $running, $customers, $this->cashier(), $bills, $shift);
        });

        // Held-back entries (a jump in the sequence) go first when asked for.
        $sendHeldBack = ($scenario['send_held_back'] ?? false) === true;
        $entries = $sendHeldBack ? $state['held_back'] : [];
        $heldBack = $sendHeldBack ? [] : $state['held_back'];
        $seq = $state['seq'];

        foreach ($built as $entry) {
            $one = ['id' => (string) Str::uuid7(), 'seq' => ++$seq, 'kind' => $entry['kind'], 'at' => now()->toIso8601String(), 'data' => $entry['data']];

            if ($entry['hold_back']) {
                $heldBack[] = $one;
            } else {
                $entries[] = $one;
            }
        }

        $state = [...$state, 'seq' => $seq, 'running' => $running, 'customers' => $customers, 'bills' => $bills, 'shift' => $shift, 'held_back' => $heldBack];

        if ($entries === []) {
            $this->warn('Nothing to send: every entry is held back.');
            $this->save($deviceId, null, $state);

            return self::SUCCESS;
        }

        $body = json_encode(['v' => 1, 'tenant_id' => $state['tenant_id'], 'device_id' => $deviceId, 'entries' => $entries], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $state['last_batch'] = $body;
        $this->save($deviceId, null, $state);

        $this->line(sprintf('Pushing %d entries%s.', count($entries), $heldBack === [] ? '' : sprintf(', holding back %d', count($heldBack))));

        return $this->send($kernel, $key, $token, $body, $tenants);
    }

    /**
     * The scenario's text with each --var filled in; a {{name}} left over
     * is refused.
     */
    private function filled(string $text): string
    {
        foreach ($this->option('var') as $var) {
            [$name, $value] = array_pad(explode('=', (string) $var, 2), 2, '');

            if (preg_match('/^[a-z_]+$/', $name) !== 1) {
                throw new InvalidArgumentException('Give each --var as name=value.');
            }

            $text = str_replace('{{'.$name.'}}', addcslashes($value, '"\\'), $text);
        }

        if (preg_match('/\{\{([a-z_]+)\}\}/', $text, $left) === 1) {
            throw new InvalidArgumentException("This scenario needs --var {$left[1]}=<value>.");
        }

        return $text;
    }

    /**
     * Asks a pull which escrow key is current, then sends a key escrow for
     * a test database key (ADR 0047 §7). The blob is 512 random bytes, not
     * a real wrap: this checks what the server stores, not what restores.
     * Sending the same --db-key again shows it is already held; a new
     * number is a new key, and a new row.
     */
    private function escrow(Kernel $kernel): int
    {
        $deviceId = (string) $this->argument('target');
        $generation = (string) $this->option('db-key');

        if (preg_match('/^[1-9][0-9]{0,3}$/', $generation) !== 1) {
            throw new InvalidArgumentException('--db-key is a number from 1 to 9999.');
        }

        [$key, $state] = $this->load($deviceId);
        $auth = ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token($kernel, $key, $state)];

        [$status, $page] = $this->api($kernel, 'GET', '/api/v1/sync/pull', null, $auth, '');
        $escrow = is_array($page['escrow'] ?? null) ? $page['escrow'] : [];
        $current = is_string($escrow['key_id'] ?? null) ? $escrow['key_id'] : null;
        $stored = is_array($escrow['stored_db_key_ids'] ?? null) ? $escrow['stored_db_key_ids'] : [];

        if ($status !== 200) {
            throw new RuntimeException("The pull was refused ({$status}).");
        }

        $this->line('The pull names escrow key '.($current ?? 'none').' and lists '.count($stored).' of this device’s database keys as held.');

        $dbKeyId = self::testDbKeyId($deviceId, $generation);
        [$status, $answer] = $this->api($kernel, 'POST', '/api/v1/device/key-escrow', [
            // With no key in place, it still sends, to show the refusal.
            'escrow_key_id' => $current ?? 'v1',
            'db_key_id' => $dbKeyId,
            'label' => EscrowKeys::label($deviceId),
            'blob' => base64_encode(random_bytes(EscrowKeys::BLOB_BYTES)),
        ], $auth);

        $this->line("Database key {$generation} is {$dbKeyId}. The server answered {$status}.");
        // The answer carries IDs, a status and the blob's hash: never the blob.
        $this->line((string) json_encode($answer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return $status === 201 || $status === 200 ? self::SUCCESS : self::FAILURE;
    }

    /** A test database key's ID: the same for a device and number every time. */
    public static function testDbKeyId(string $deviceId, string $generation): string
    {
        $hex = substr(hash('sha256', 'sync-test-db-key:'.strtolower($deviceId).':'.$generation), 0, 32);
        // Version 8 (custom) and the RFC 4122 variant.
        $hex[12] = '8';
        $hex[16] = dechex(8 | (hexdec($hex[16]) & 3));

        return vsprintf('%s-%s-%s-%s-%s', [substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20, 12)]);
    }

    private function forget(): int
    {
        $folder = self::folder((string) $this->argument('target'));

        if (! is_dir($folder)) {
            $this->warn('This server holds no key for that device.');

            return self::SUCCESS;
        }

        foreach (['key.pem', 'state.json'] as $file) {
            if (is_file("{$folder}/{$file}")) {
                unlink("{$folder}/{$file}");
            }
        }

        rmdir($folder);
        $this->info('The test device’s key and state are deleted. Revoke the device on the Devices page too.');

        return self::SUCCESS;
    }

    private function cashier(): ?string
    {
        $email = $this->option('cashier');

        if (! is_string($email) || $email === '') {
            return null;
        }

        $user = User::query()->where('email', strtolower($email))->first() ?? throw new InvalidArgumentException('No user has that email.');
        $membership = Membership::query()->where('user_id', $user->id)->value('id');

        return is_string($membership) ? $membership : throw new InvalidArgumentException('That user isn’t a member of the test device’s business.');
    }

    /**
     * @param  array{tenant_id: string, device_id: string}  $state
     */
    private function token(Kernel $kernel, TestDeviceKey $key, array $state): string
    {
        [$status, $challenge] = $this->api($kernel, 'POST', '/api/v1/devices/challenge', ['tenant_id' => $state['tenant_id'], 'device_id' => $state['device_id']]);
        $nonce = (string) ($challenge['nonce'] ?? '');

        if ($status !== 200 || $nonce === '') {
            throw new RuntimeException("The server gave no challenge ({$status}).");
        }

        [$status, $issued] = $this->api($kernel, 'POST', '/api/v1/devices/token', [
            'tenant_id' => $state['tenant_id'],
            'device_id' => $state['device_id'],
            'nonce' => $nonce,
            'signature' => $key->sign(DeviceTokens::message($state['tenant_id'], $state['device_id'], $nonce)),
        ]);

        if ($status !== 200 || ! is_string($issued['token'] ?? null)) {
            throw new RuntimeException("The server gave no token ({$status}). Has an Admin approved the device?");
        }

        return $issued['token'];
    }

    private function send(Kernel $kernel, TestDeviceKey $key, string $token, string $body, TenantContext $tenants): int
    {
        [$status, $answer] = $this->api($kernel, 'POST', '/api/v1/sync/push', null, [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'HTTP_X_BATCH_SIGNATURE' => $key->sign(PushBatch::message($body)),
        ], $body);

        $this->line("The server answered {$status}.");
        // The answer names entries by ID, sequence and outcome: never a customer.
        $this->line((string) json_encode($answer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        if ($status === 200) {
            foreach ($this->documents($body, $answer, $tenants) as $line) {
                $this->line($line);
            }
        }

        return $status === 200 ? self::SUCCESS : self::FAILURE;
    }

    /** What the Devices page calls each hold reason (DeviceBillHold::REASONS). */
    private const HOLD_REASONS = [
        DeviceBillHold::FIGURES_INCONSISTENT => 'Figures don’t add up',
        DeviceBillHold::UNKNOWN_ITEM => 'Item not on the server',
        DeviceBillHold::NO_OPEN_YEAR => 'No financial year for its date',
        DeviceBillHold::CUSTOMER_REFUSED => 'Customer not found',
        DeviceBillHold::OLD_FORMAT => 'Sent in an old format',
        DeviceBillHold::BILL_HELD => 'Its bill is held',
        DeviceBillHold::BILL_REJECTED => 'Its bill was rejected',
        DeviceBillHold::RETURN_EXCEEDS_SALE => 'Returns more than is left',
    ];

    /**
     * Each document the batch carried, by its number, with what became of
     * it: "Credit note DEV1/R2627/0010: stored, held (Returns more than is
     * left)". Two queries per document; a test batch carries a handful.
     *
     * @param  array<array-key, mixed>  $answer
     * @return list<string>
     */
    private function documents(string $body, array $answer, TenantContext $tenants): array
    {
        $batch = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        $entries = is_array($batch) && is_array($batch['entries'] ?? null) ? $batch['entries'] : [];
        $results = collect(is_array($answer['results'] ?? null) ? $answer['results'] : [])->keyBy('id');
        $tenant = Tenant::query()->findOrFail((string) ($batch['tenant_id'] ?? ''));

        return $tenants->run($tenant, function () use ($entries, $results): array {
            $lines = [];

            foreach ($entries as $entry) {
                $kind = (string) ($entry['kind'] ?? '');
                $data = is_array($entry['data'] ?? null) ? $entry['data'] : [];
                $result = $results->get($entry['id'] ?? null);

                if (in_array($kind, DeviceShiftEntries::KINDS, true)) {
                    $lines[] = $this->shiftLine($kind, $data, is_array($result) ? $result : []);

                    continue;
                }

                if (! in_array($kind, PushEntry::BILLS, true) || ! isset($data['id'], $data['number'])) {
                    continue;
                }

                $name = match ($kind) {
                    PushEntry::CREDIT_NOTE => 'Credit note',
                    PushEntry::BILL_OF_SUPPLY => 'Bill of supply',
                    default => 'Invoice',
                };
                $exchange = is_array($data['exchange'] ?? null) && isset($data['exchange']['number'])
                    ? sprintf(' (exchange, new bill %s)', $data['exchange']['number'])
                    : '';
                $lines[] = sprintf('%s %s%s: %s', $name, $data['number'], $exchange, $this->becameOf($kind, (string) $data['id'], is_array($result) ? $result : []));
            }

            return $lines;
        });
    }

    /**
     * A shift entry and what became of it: "Shift close (counted ₹3,620.00,
     * the device expected ₹3,630.00): stored, settled; the difference posted
     * as CD/2627/0001".
     *
     * @param  array<array-key, mixed>  $data
     * @param  array<array-key, mixed>  $result
     */
    private function shiftLine(string $kind, array $data, array $result): string
    {
        $rupees = fn (mixed $paise): string => '₹'.number_format((is_int($paise) ? $paise : 0) / 100, 2);
        $name = match ($kind) {
            PushEntry::SHIFT_OPEN => sprintf('Shift open (float %s)', $rupees($data['float_paise'] ?? 0)),
            PushEntry::SHIFT_HANDOVER => 'Shift handover',
            PushEntry::CASH_MOVE => sprintf('Cash move %s %s', (string) ($data['reason'] ?? ''), $rupees($data['amount_paise'] ?? 0)),
            PushEntry::BILL_CLEARED => sprintf('Cleared bill (%d lines, %s)', (int) ($data['line_count'] ?? 0), $rupees($data['total_paise'] ?? 0)),
            default => sprintf('Shift close (counted %s, the device expected %s)', $rupees($data['cash_paise'] ?? 0), $rupees($data['expected_cash_paise'] ?? 0)),
        };

        if (($result['result'] ?? null) === EntryOutcome::HELD) {
            return sprintf('%s: held for review (%s)', $name, (string) ($result['reason'] ?? ''));
        }

        if ($kind === PushEntry::CASH_MOVE) {
            return $this->payLine($name, (string) ($data['move_id'] ?? ''));
        }

        if ($kind !== PushEntry::SHIFT_CLOSE) {
            return "{$name}: stored";
        }

        $shiftId = (string) ($data['shift_id'] ?? '');
        $settlement = DeviceShiftSettlement::query()->where('shift_id', $shiftId)->first();

        if ($settlement === null) {
            $waiting = app(DeviceShiftSettling::class)->waiting([$shiftId])[$shiftId] ?? 0;

            return $waiting > 0
                ? sprintf('%s: stored, waiting for %d %s', $name, $waiting, $waiting === 1 ? 'bill or note' : 'bills or notes')
                : "{$name}: stored, not settled (is its close day's financial year open?)";
        }

        $voucher = $settlement->voucher_id !== null ? Voucher::query()->whereKey($settlement->voucher_id)->value('number') : null;
        $differs = $settlement->expected_differs ? '; the server expected other figures' : '';

        return match (true) {
            is_string($voucher) => sprintf('%s: stored, settled; the difference posted as %s%s', $name, $voucher, $differs),
            ShiftClose::query()->where('shift_id', $shiftId)->value('needs_approval') === true => sprintf('%s: stored, settled; waits for approval%s', $name, $differs),
            default => sprintf('%s: stored, settled; nothing to post%s', $name, $differs),
        };
    }

    /**
     * A cash move and what became of it (S7b-3b): "Cash move petty_expense
     * ₹300.00: stored, posted as CP/2627/0001 (without_right)", or held for
     * an Admin with the hold's reason. A move to or from the safe posts
     * nothing.
     */
    private function payLine(string $name, string $moveId): string
    {
        $move = ShiftCashMove::query()->find($moveId);

        if (! $move instanceof ShiftCashMove) {
            return "{$name}: stored";
        }

        $hold = ShiftCashMoveHold::query()->where('move_id', $move->id)->first();
        $voucherId = $move->voucher_id ?? ($hold === null ? null : ShiftCashMoveDecision::query()->where('hold_id', $hold->id)->value('voucher_id'));

        if ($hold !== null && $voucherId === null) {
            return sprintf('%s: stored, held for an Admin (%s)', $name, $hold->reason);
        }

        if (! is_string($voucherId)) {
            return "{$name}: stored";
        }

        $flags = VoucherFlag::query()->where('voucher_id', $voucherId)->orderBy('flag')->pluck('flag')->all();

        return sprintf('%s: stored, posted as %s%s', $name, (string) Voucher::query()->whereKey($voucherId)->value('number'), $flags === [] ? '' : ' ('.implode(', ', $flags).')');
    }

    /**
     * @param  array<array-key, mixed>  $result  the entry's line of the answer
     */
    private function becameOf(string $kind, string $id, array $result): string
    {
        if (($result['result'] ?? null) === EntryOutcome::HELD) {
            return sprintf('held for review (%s)', (string) ($result['reason'] ?? ''));
        }

        $posted = $kind === PushEntry::CREDIT_NOTE
            ? SalesCreditNote::query()->whereKey($id)->exists()
            : SalesInvoice::query()->whereKey($id)->exists();

        if ($posted) {
            return 'stored, posted';
        }

        $hold = DeviceBillHold::query()->where('device_bill_id', $id)->value('reason');

        return is_string($hold)
            ? sprintf('stored, held (%s)', self::HOLD_REASONS[$hold] ?? $hold)
            : 'stored, waiting to post';
    }

    /**
     * A request to this server's own API, in-process.
     *
     * @param  array<string, mixed>|null  $json
     * @param  array<string, string>  $headers
     * @return array{0: int, 1: array<array-key, mixed>}
     */
    private function api(Kernel $kernel, string $method, string $uri, ?array $json, array $headers = [], ?string $raw = null): array
    {
        $request = Request::create($uri, $method, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'REMOTE_ADDR' => '127.0.0.1',
            ...$headers,
        ], $raw ?? json_encode($json, JSON_THROW_ON_ERROR));
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        $decoded = json_decode((string) $response->getContent(), true);

        return [$response->getStatusCode(), is_array($decoded) ? $decoded : []];
    }

    /**
     * @return array{0: TestDeviceKey, 1: array{tenant_id: string, device_id: string, seq: int, running: array<string, int>, customers: array<string, array{id: string, gstin: string|null, state_code: string|null}>, bills: array<string, string>, shift: array{id: string, cashier: string, cash: int, upi: int, card: int, credit: int, moves: array<string, array{id: string, signed: int}>}|null, held_back: list<array<string, mixed>>, last_batch: string|null}}
     */
    private function load(string $deviceId): array
    {
        $folder = self::folder($deviceId);

        if (! is_file("{$folder}/key.pem") || ! is_file("{$folder}/state.json")) {
            throw new InvalidArgumentException('This server holds no key for that device: enrol a test device first.');
        }

        $saved = json_decode((string) file_get_contents("{$folder}/state.json"), true, 64, JSON_THROW_ON_ERROR);

        return [TestDeviceKey::fromPem((string) file_get_contents("{$folder}/key.pem")), self::state(is_array($saved) ? $saved : [])];
    }

    /**
     * The saved state, checked field by field.
     *
     * @param  array<array-key, mixed>  $saved
     * @return array{tenant_id: string, device_id: string, seq: int, running: array<string, int>, customers: array<string, array{id: string, gstin: string|null, state_code: string|null}>, bills: array<string, string>, shift: array{id: string, cashier: string, cash: int, upi: int, card: int, credit: int, moves: array<string, array{id: string, signed: int}>}|null, held_back: list<array<string, mixed>>, last_batch: string|null}
     */
    private static function state(array $saved): array
    {
        $running = [];
        $customers = [];
        $bills = [];
        $heldBack = [];

        foreach (is_array($saved['running'] ?? null) ? $saved['running'] : [] as $prefix => $number) {
            $running[(string) $prefix] = is_int($number) ? $number : 0;
        }

        foreach (is_array($saved['customers'] ?? null) ? $saved['customers'] : [] as $ref => $customer) {
            if (is_array($customer) && is_string($customer['id'] ?? null)) {
                $customers[(string) $ref] = [
                    'id' => $customer['id'],
                    'gstin' => is_string($customer['gstin'] ?? null) ? $customer['gstin'] : null,
                    'state_code' => is_string($customer['state_code'] ?? null) ? $customer['state_code'] : null,
                ];
            }
        }

        // Bills by the ref a scenario gave them, for later returns (S7b-2).
        foreach (is_array($saved['bills'] ?? null) ? $saved['bills'] : [] as $ref => $id) {
            if (is_string($id) && Str::isUuid($id)) {
                $bills[(string) $ref] = $id;
            }
        }

        foreach (is_array($saved['held_back'] ?? null) ? $saved['held_back'] : [] as $entry) {
            if (is_array($entry)) {
                $heldBack[] = array_combine(array_map('strval', array_keys($entry)), array_values($entry));
            }
        }

        if (! is_string($saved['tenant_id'] ?? null) || ! is_string($saved['device_id'] ?? null) || ! is_int($saved['seq'] ?? null)) {
            throw new RuntimeException('The test device’s state can’t be read: forget it and enrol again.');
        }

        return [
            'tenant_id' => $saved['tenant_id'],
            'device_id' => $saved['device_id'],
            'seq' => $saved['seq'],
            'running' => $running,
            'customers' => $customers,
            'bills' => $bills,
            'shift' => self::shift($saved['shift'] ?? null),
            'held_back' => $heldBack,
            'last_batch' => is_string($saved['last_batch'] ?? null) ? $saved['last_batch'] : null,
        ];
    }

    /**
     * The device's open shift as saved (S7b-3a), or none.
     *
     * @return array{id: string, cashier: string, cash: int, upi: int, card: int, credit: int, moves: array<string, array{id: string, signed: int}>}|null
     */
    private static function shift(mixed $saved): ?array
    {
        if (! is_array($saved) || ! is_string($saved['id'] ?? null) || ! is_string($saved['cashier'] ?? null)) {
            return null;
        }

        $moves = [];

        foreach (is_array($saved['moves'] ?? null) ? $saved['moves'] : [] as $ref => $move) {
            if (is_array($move) && is_string($move['id'] ?? null) && is_int($move['signed'] ?? null)) {
                $moves[(string) $ref] = ['id' => $move['id'], 'signed' => $move['signed']];
            }
        }

        $figure = fn (string $key): int => is_int($saved[$key] ?? null) ? $saved[$key] : 0;

        return [
            'id' => $saved['id'],
            'cashier' => $saved['cashier'],
            'cash' => $figure('cash'),
            'upi' => $figure('upi'),
            'card' => $figure('card'),
            'credit' => $figure('credit'),
            'moves' => $moves,
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function save(string $deviceId, ?TestDeviceKey $key, array $state): void
    {
        $folder = self::folder($deviceId);

        if (! is_dir($folder) && ! mkdir($folder, 0700, true) && ! is_dir($folder)) {
            throw new RuntimeException('The test device’s folder can’t be made.');
        }

        if ($key !== null) {
            file_put_contents("{$folder}/key.pem", $key->pem());
            chmod("{$folder}/key.pem", 0600);
        }

        file_put_contents("{$folder}/state.json", json_encode($state, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        chmod("{$folder}/state.json", 0600);
    }
}
