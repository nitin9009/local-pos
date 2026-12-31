<?php

declare(strict_types=1);

use App\Authorization\MembershipService;
use App\Counter\CounterAccess;
use App\Devices\CounterService;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Membership;
use App\Models\Role;
use App\Models\User;
use App\Pins\CashierPins;
use App\Sync\SyncTables;
use App\Tenancy\TenantContext;
use Illuminate\Support\Str;

/*
 * The counter app's applier is tested on recorded pull answers
 * (tests/Fixtures/sync/pull-answers.json, read by
 * counter/src-tauri/src/store/pull/tests.rs). This holds them to what
 * SyncPull sends today, so a change to the pull fails here until the
 * answers, and with them the counter, follow it: the same keys on a first
 * page, a later page and a full resync; every SyncTables table, each row
 * with exactly its columns and their types; the settings marked for
 * counters; the cashier (with their counter rights, A7-0, and pay-out
 * rights, A8-0), shop (with its annual returns), series and escrow
 * fields, and the credit balances and petty expense accounts (A8-0).
 */

const PULL_ANSWERS = 'tests/Fixtures/sync/pull-answers.json';

beforeEach(function () {
    $this->tenant = tenantWithRoles('Recorded pull shop');
    $admin = User::factory()->withTwoFactor()->create();
    $cashierUser = User::factory()->create(['name' => 'Chhaya Cashier']);

    $counter = app(TenantContext::class)->run($this->tenant, function () use ($admin, $cashierUser) {
        giveRole($admin, 'admin', owner: true);
        $company = Company::factory()->create(['state_code' => '27']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'REC']);
        $counter = app(CounterService::class)->create($admin, $branch, 'Front', 'F1');

        $cashier = Membership::query()->firstOrCreate(['user_id' => $cashierUser->id]);
        app(MembershipService::class)->assignRole($admin, $cashier, Role::query()->with('permissions')->where('system_key', 'cashier')->firstOrFail(), $counter);
        app(CashierPins::class)->issueTemporary($admin, $cashier);

        return $counter;
    });

    [, $this->token] = approvedCounterDevice($this->tenant, $counter, ['device', 'pin-login', 'sync']);
});

/**
 * @return list<array{about: string, answer: array<string, mixed>}>
 */
function pullAnswers(): array
{
    /** @var array{pages: list<array{about: string, answer: array<string, mixed>}>} $fixture */
    $fixture = json_decode((string) file_get_contents(base_path(PULL_ANSWERS)), true, 64, JSON_THROW_ON_ERROR);

    return $fixture['pages'];
}

/**
 * @return array<string, mixed>
 */
function livePull(string $token, ?string $cursor = null): array
{
    test()->withoutExceptionHandling();

    return test()->getJson(route('api.v1.sync.pull', $cursor === null ? [] : ['cursor' => $cursor]), ['Authorization' => "Bearer {$token}"])
        ->assertOk()
        ->json();
}

function matchesPullType(mixed $value, string $type): bool
{
    return $value === null || match ($type) {
        's' => is_string($value),
        'i' => is_int($value),
        'b' => is_bool($value),
        'd' => is_string($value) && preg_match('/^-?\d+(\.\d+)?$/', $value) === 1,
        'j' => is_array($value),
        't' => is_string($value) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $value) === 1,
        'date' => is_string($value) && preg_match('/^\d{4}-\d\d-\d\d$/', $value) === 1,
        default => false,
    };
}

it('records answers with the keys the pull sends: a first page, a later page and a full resync', function () {
    $first = livePull($this->token);
    $later = array_values(array_diff(array_keys($first), ['cashiers', 'settings', 'shop', 'series', 'escrow', 'credit', 'expense_accounts']));
    $resync = livePull($this->token, 'not-a-cursor');

    $kinds = [];
    foreach (pullAnswers() as $index => ['answer' => $answer]) {
        $keys = array_keys($answer);
        $kind = match (true) {
            isset($answer['full_resync']) => 'resync',
            isset($answer['cashiers']) => 'first',
            default => 'later',
        };
        $kinds[$kind] = true;

        expect($keys)->toBe(match ($kind) {
            'resync' => array_keys($resync),
            'first' => array_keys($first),
            'later' => $later,
        }, "page {$index}");

        if ($kind === 'resync') {
            expect($answer['full_resync'])->toBeTrue()->and($answer['accepted_through'])->toBeInt();

            continue;
        }

        expect($answer['has_more'])->toBeBool("page {$index}")
            ->and($answer['cursor'])->toBeString()->not->toBe('')
            ->and($answer['accepted_through'])->toBeInt();
    }

    expect(array_keys($kinds))->toEqualCanonicalizing(['first', 'later', 'resync']);
});

it('records the settings, cashier, shop, series, escrow, credit and expense account fields of a first page as the pull sends them', function () {
    $first = livePull($this->token);
    $cashierKeys = array_keys($first['cashiers'][0]);
    $seriesKeys = array_keys($first['series'][0]);
    $shopKeys = array_keys($first['shop']);
    $hsnKeys = array_keys($first['shop']['six_digit_hsn'][0]);
    $limitKeys = array_keys($first['cashiers'][0]['limits']);

    foreach (pullAnswers() as $index => ['answer' => $answer]) {
        if (! isset($answer['cashiers'])) {
            continue;
        }

        expect(array_keys($answer['credit']))->toBe(array_keys($first['credit']), "page {$index}")
            ->and(matchesPullType($answer['credit']['as_of'], 't'))->toBeTrue()
            ->and($answer['credit']['as_of'])->not->toBeNull()
            ->and(array_is_list($answer['credit']['balances']))->toBeTrue()
            ->and(array_is_list($answer['expense_accounts']))->toBeTrue();

        foreach ($answer['credit']['balances'] as $balance) {
            expect(array_keys($balance))->toBe(['party_id', 'balance_paise'], "page {$index}")
                ->and(Str::isUuid($balance['party_id']))->toBeTrue()
                ->and($balance['balance_paise'])->toBeInt();
        }

        foreach ($answer['expense_accounts'] as $account) {
            expect(array_keys($account))->toBe(['id', 'system_key', 'name'], "page {$index}")
                ->and(Str::isUuid($account['id']))->toBeTrue()
                ->and(matchesPullType($account['system_key'], 's'))->toBeTrue()
                ->and($account['name'])->toBeString()->not->toBe('');
        }

        expect(array_keys($answer['settings']))->toBe(array_keys($first['settings']), "page {$index}")
            ->and(array_keys($answer['escrow']))->toBe(array_keys($first['escrow']))
            ->and($answer['escrow']['stored_db_key_ids'])->toBeArray();

        $shop = $answer['shop'];
        expect(array_keys($shop))->toBe($shopKeys, "page {$index}")
            ->and(Str::isUuid($shop['company_id']))->toBeTrue()
            ->and([$shop['name'], $shop['legal_name'], $shop['address'], $shop['signatory'], $shop['state_code'], $shop['branch_code']])->each->toBeString()
            ->and(matchesPullType($shop['gstin'], 's'))->toBeTrue()
            ->and(matchesPullType($shop['counter_code'], 's'))->toBeTrue()
            ->and(matchesPullType($shop['einvoicing_from'], 'date'))->toBeTrue()
            ->and($shop['six_digit_hsn'])->toHaveCount(count($first['shop']['six_digit_hsn']))
            ->and($shop['annual_returns'])->toBeArray()->and(array_is_list($shop['annual_returns']))->toBeTrue();

        foreach ($shop['annual_returns'] as $year) {
            expect(array_keys($year))->toBe(['ends_on', 'annual_return_filed_on'], "page {$index}")
                ->and(matchesPullType($year['ends_on'], 'date'))->toBeTrue()
                ->and($year['ends_on'])->not->toBeNull()
                ->and(matchesPullType($year['annual_return_filed_on'], 'date'))->toBeTrue();
        }

        foreach ($shop['six_digit_hsn'] as $year) {
            expect(array_keys($year))->toBe($hsnKeys, "page {$index}")
                ->and($year['financial_year'])->toBeInt()
                ->and($year['required'])->toBeBool();
        }

        expect($answer['series'])->toHaveCount(count($first['series']), "page {$index}");

        foreach ($answer['series'] as $series) {
            expect(array_keys($series))->toBe($seriesKeys, "page {$index}")
                ->and($series['doc_type'])->toBeIn(array_column($first['series'], 'doc_type'))
                ->and($series['financial_year'])->toBeInt()
                ->and($series['prefix'])->toBeString()->not->toBe('')
                ->and($series['width'])->toBeInt()->toBeGreaterThan(0)
                ->and($series['last_number'])->toBeInt()->toBeGreaterThanOrEqual(0);
        }

        foreach ($answer['cashiers'] as $cashier) {
            expect(array_keys($cashier))->toBe($cashierKeys, "page {$index}")
                ->and($cashier['membership_id'])->toBeString()
                ->and($cashier['name'])->toBeString()
                ->and($cashier['has_pin'])->toBeBool()
                ->and($cashier['pin_version'] === null || is_int($cashier['pin_version']))->toBeTrue()
                ->and(array_is_list($cashier['permissions']))->toBeTrue()
                ->and(array_diff($cashier['permissions'], CounterAccess::PERMISSIONS))->toBe([])
                ->and(array_is_list($cashier['pay_outs']))->toBeTrue()
                ->and(array_diff($cashier['pay_outs'], CounterAccess::PAY_OUT_PERMISSIONS))->toBe([])
                ->and(array_keys($cashier['limits']))->toBe($limitKeys, "page {$index}");

            foreach ($cashier['limits'] as $limit) {
                expect(is_int($limit) || is_bool($limit))->toBeTrue("page {$index}");
            }
        }
    }
});

it('records every synced table, each row with exactly its columns and their types', function () {
    $seen = [];

    foreach (pullAnswers() as $index => ['answer' => $answer]) {
        foreach ($answer['changes'] ?? [] as $name => $rows) {
            expect(array_key_exists($name, SyncTables::PAYLOAD))->toBeTrue("page {$index}: {$name} isn't a synced table");
            $columns = SyncTables::PAYLOAD[$name]['columns'];
            $seen[$name] = true;

            foreach ($rows as $row) {
                if ($name === 'customers' && ($row['is_customer'] ?? null) === false) {
                    expect(array_keys($row))->toBe(['id', 'is_customer'], "page {$index}");

                    continue;
                }

                expect(array_keys($row))->toBe(['id', ...array_keys($columns)], "page {$index}: {$name}")
                    ->and(Str::isUuid($row['id']))->toBeTrue("page {$index}: {$name}");

                foreach ($columns as $column => $type) {
                    expect(matchesPullType($row[$column], $type))->toBeTrue("page {$index}: {$name}.{$column} isn't of type {$type}");
                }
            }
        }
    }

    expect(array_keys($seen))->toEqualCanonicalizing(array_keys(SyncTables::PAYLOAD));
});
