<?php

declare(strict_types=1);

use App\Accounting\DraftLine;
use App\Accounting\PostingService;
use App\Accounting\VoucherDraft;
use App\Authorization\RoleService;
use App\Business\CompanyService;
use App\Models\Account;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CustomerGroup;
use App\Models\Party;
use App\Models\Role;
use App\Models\User;
use App\Parties\CustomerGroupService;
use App\Parties\PartyBalances;
use App\Parties\PartyList;
use App\Parties\PartyService;
use App\Settings\Gstin;
use App\Support\FieldErrors;
use App\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Customers and suppliers (ADR 0029): GST registration and the place of
 * supply, one active party per GSTIN, phone numbers as E.164 with a
 * warning for a shared one, credit for the whole business only, customer
 * groups, personal data audited by name only and masked for viewers, the
 * owner's anonymise, and nothing ever deleted.
 */

beforeEach(function () {
    $this->tenant = tenantWithRoles('Party shop');
    $this->context = app(TenantContext::class);
    $this->admin = User::factory()->withTwoFactor()->create();
    $this->context->run($this->tenant, function () {
        // The business's own state: Maharashtra.
        Company::factory()->create(['state_code' => '27']);
        giveRole($this->admin, 'admin', owner: true);
    });
    $this->parties = app(PartyService::class);
});

/** A GSTIN with its check character, from the first 14. */
function partyGstin(string $first14): string
{
    return $first14.Gstin::checkCharacter($first14);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array{name: string, is_customer: bool, is_supplier: bool, registration_type: string, gstin?: string|null, state_code?: string|null, customer_group_id?: string|null, phone?: string|null, email?: string|null, address?: string|null, city?: string|null, pin_code?: string|null, credit_limit_paise?: int|null, credit_days?: int|null}
 */
function partyData(array $overrides = []): array
{
    return [
        'name' => 'Sharma Traders',
        'is_customer' => true,
        'is_supplier' => false,
        'registration_type' => 'regular',
        'gstin' => partyGstin('27AAPFU0939F1Z'),
        ...$overrides,
    ];
}

/** A manager at one branch: parties.manage "anywhere", not the whole business. */
function branchManager(): User
{
    $user = User::factory()->create();
    giveRole($user, 'manager', Branch::factory()->create(['company_id' => Company::query()->firstOrFail()->id]));

    return $user;
}

it('takes a registered party’s state from its GSTIN, and audits business fields by value', function () {
    $this->context->run($this->tenant, function () {
        $party = $this->parties->create($this->admin, partyData([
            'gstin' => ' '.strtolower(partyGstin('29AAPFU0939F1Z')).' ',
            'phone' => '98123 45621',
            'email' => ' Accounts@Sharma.example ',
        ]));

        expect($party->gstin)->toBe(partyGstin('29AAPFU0939F1Z'))
            ->and($party->state_code)->toBe('29')
            ->and($party->phone)->toBe('+919812345621')
            ->and($party->email)->toBe('accounts@sharma.example');

        $entry = DB::table('audit_log')->where('subject_id', $party->id)->sole();
        $new = json_decode((string) $entry->new_values, true);

        // A registered party's name is a business's, so it is kept; the
        // phone and email only by name.
        expect($entry->action)->toBe('party.created')
            ->and($new['name'])->toBe('Sharma Traders')
            ->and($new['gstin'])->toBe(partyGstin('29AAPFU0939F1Z'))
            ->and($new['state_code'])->toBe('29')
            ->and($new['personal_fields'])->toEqualCanonicalizing(['phone', 'email'])
            ->and((string) $entry->new_values)->not->toContain('9812345621')
            ->and((string) $entry->new_values)->not->toContain('sharma.example');
    });
});

it('places an unregistered party or a consumer by its address, the business’s own state by default, and an overseas one in 96', function () {
    $this->context->run($this->tenant, function () {
        $walkIn = $this->parties->create($this->admin, partyData(['name' => 'Ravi Kumar', 'registration_type' => 'consumer', 'gstin' => null]));
        $local = $this->parties->create($this->admin, partyData(['name' => 'Corner shop', 'registration_type' => 'unregistered', 'gstin' => null, 'state_code' => '24']));
        $abroad = $this->parties->create($this->admin, partyData(['name' => 'Dubai Imports', 'registration_type' => 'overseas', 'gstin' => null, 'state_code' => '07']));

        expect($walkIn->state_code)->toBe('27')
            ->and($local->state_code)->toBe('24')
            ->and($abroad->state_code)->toBe('96');

        // A consumer's name is a person's: audited by name only.
        $new = json_decode((string) DB::table('audit_log')->where('subject_id', $walkIn->id)->value('new_values'), true);
        expect($new)->not->toHaveKey('name')
            ->and($new['personal_fields'])->toBe(['name']);

        expect(fn () => $this->parties->create($this->admin, partyData(['registration_type' => 'consumer', 'gstin' => null, 'state_code' => '96'])))
            ->toThrow(FieldErrors::class, 'Choose the state of the party’s address.');
    });
});

it('checks a party’s GSTIN: required when registered, blank otherwise, well-formed, in a GST state', function () {
    $this->context->run($this->tenant, function () {
        $refusal = fn (array $overrides): string => (function () use ($overrides): string {
            try {
                $this->parties->create($this->admin, partyData($overrides));
            } catch (FieldErrors $e) {
                return $e->errors['gstin'] ?? '';
            }

            return '';
        })();

        expect($refusal(['gstin' => null]))->toBe('A party registered under GST needs its GSTIN.')
            ->and($refusal(['registration_type' => 'composition', 'gstin' => '27AAPFU0939F1ZA']))->toContain('doesn’t match the rest')
            ->and($refusal(['gstin' => 'NOT A GSTIN']))->toContain('15 characters')
            ->and($refusal(['gstin' => partyGstin('96AAPFU0939F1Z')]))->toContain('which isn’t a GST state code')
            ->and($refusal(['gstin' => partyGstin('99AAPFU0939F1Z')]))->toContain('which isn’t a GST state code')
            ->and($refusal(['registration_type' => 'unregistered']))->toContain('Leave the GSTIN blank')
            // A mistyped one is told so, whatever the registration says.
            ->and($refusal(['registration_type' => 'consumer', 'gstin' => '27AAPFU0939F1ZA']))->toContain('doesn’t match the rest')
            ->and($refusal(['registration_type' => 'overseas']))->toContain('Leave the GSTIN blank');

        foreach (['sez_unit' => '08', 'sez_developer' => '33', 'composition' => '24'] as $type => $state) {
            expect($this->parties->create($this->admin, partyData(['name' => $type, 'registration_type' => $type, 'gstin' => partyGstin($state.'AAPFU0939F1Z')]))->state_code)
                ->toBe($state);
        }
    });
});

it('refuses a second active party with the same GSTIN, until the first is archived', function () {
    $this->context->run($this->tenant, function () {
        $first = $this->parties->create($this->admin, partyData());

        expect(fn () => $this->parties->create($this->admin, partyData(['name' => 'Sharma & Sons'])))
            ->toThrow(FieldErrors::class, '“Sharma Traders” already has this GSTIN.');
        expectSqlState('23505', fn () => DB::table('parties')->insert([
            'id' => (string) Str::uuid7(), 'tenant_id' => $this->tenant->id, 'name' => 'Copy', 'is_customer' => true, 'is_supplier' => false,
            'registration_type' => 'regular', 'gstin' => $first->gstin, 'state_code' => '27', 'created_at' => now(), 'updated_at' => now(),
        ]));

        $this->parties->archive($this->admin, $first);
        $second = $this->parties->create($this->admin, partyData(['name' => 'Sharma & Sons']));

        expect(fn () => $this->parties->restore($this->admin, $first))
            ->toThrow(InvalidArgumentException::class, '“Sharma & Sons” has this GSTIN now');

        $this->parties->archive($this->admin, $second);
        expect($this->parties->restore($this->admin, $first)->archived_at)->toBeNull();
    });
});

it('keeps phones as E.164, refusing what isn’t an Indian number, and warns of a shared one or a PIN code in another state', function () {
    $this->context->run($this->tenant, function () {
        $first = $this->parties->create($this->admin, partyData(['name' => 'Ravi Kumar', 'registration_type' => 'consumer', 'gstin' => null, 'phone' => '+91-98123-45621']));
        $second = $this->parties->create($this->admin, partyData(['name' => 'Ravi K', 'registration_type' => 'consumer', 'gstin' => null, 'phone' => '09812345621', 'pin_code' => '110 001']));

        expect($first->phone)->toBe('+919812345621')
            ->and($second->phone)->toBe('+919812345621')
            ->and($second->pin_code)->toBe('110001')
            // Maharashtra (the default state) and a Delhi PIN code.
            ->and($this->parties->warnings($second))->toBe([
                'The same phone number is saved for “Ravi Kumar”.',
                'PIN code 110001 is not usually in Maharashtra. Check the PIN code and the state.',
            ])
            ->and($this->parties->warnings($this->parties->create($this->admin, partyData(['name' => 'Delhi shop', 'registration_type' => 'unregistered', 'gstin' => null, 'state_code' => '07', 'pin_code' => '110001']))))->toBe([]);

        foreach (['12345', '+1 415 555 0100', '0000000000', 'call me'] as $phone) {
            expect(fn () => $this->parties->create($this->admin, partyData(['name' => 'X', 'registration_type' => 'consumer', 'gstin' => null, 'phone' => $phone])))
                ->toThrow(FieldErrors::class, 'Enter a 10-digit Indian phone number');
        }
    });
});

it('reports every refused field of a party at once', function () {
    $this->context->run($this->tenant, function () {
        try {
            $this->parties->create($this->admin, partyData([
                'name' => ' ',
                'is_customer' => false,
                'registration_type' => 'overseas',
                'gstin' => null,
                'phone' => '123',
                'email' => 'not an email',
                'pin_code' => '400001',
                'credit_days' => 400,
            ]));
            $this->fail('The party was accepted.');
        } catch (FieldErrors $e) {
            expect(array_keys($e->errors))->toEqualCanonicalizing(['name', 'is_customer', 'phone', 'email', 'pin_code', 'credit_days']);
        }

        expect(Party::query()->count())->toBe(0);
    });
});

it('lets parties.manage anywhere add parties, but credit, archiving and restoring need the whole business', function () {
    $this->context->run($this->tenant, function () {
        $manager = branchManager();
        $party = $this->parties->create($manager, partyData());

        expect(fn () => $this->parties->create($manager, partyData(['name' => 'Credit shop', 'gstin' => partyGstin('27AAPFU0939F2Z'), 'credit_limit_paise' => 50_000_00])))
            ->toThrow(FieldErrors::class, 'Changing credit needs “Add and change customers and suppliers” for the whole business.')
            ->and(fn () => $this->parties->archive($manager, $party))
            ->toThrow(AuthorizationException::class, 'for the whole business');

        // Left out, credit stays as it is; the admin sets it.
        $this->parties->update($this->admin, $party, partyData(['credit_limit_paise' => 50_000_00, 'credit_days' => 30]));
        $this->parties->update($manager, $party, partyData(['name' => 'Sharma Traders Pvt Ltd']));
        expect($party->fresh()?->credit_limit_paise)->toBe(50_000_00)
            ->and($party->fresh()?->credit_days)->toBe(30)
            ->and(fn () => $this->parties->update($manager, $party, partyData(['credit_days' => 45])))
            ->toThrow(FieldErrors::class, 'Changing credit needs');

        $changed = DB::table('audit_log')->where('subject_id', $party->id)->where('action', 'party.changed')->orderBy('seq')->get();
        // jsonb orders keys its own way.
        expect(json_decode((string) $changed[0]->new_values, true))->toEqual(['credit_limit_paise' => 50_000_00, 'credit_days' => 30])
            ->and(json_decode((string) $changed[1]->old_values, true))->toBe(['name' => 'Sharma Traders']);

        $this->parties->archive($this->admin, $party);
        expect(fn () => $this->parties->update($this->admin, $party, partyData()))
            ->toThrow(InvalidArgumentException::class, 'This party is archived. Restore it to change it.');
    });
});

it('lets only the owner anonymise a party: personal fields blanked for good, the row and GST details kept', function () {
    $this->context->run($this->tenant, function () {
        $party = $this->parties->create($this->admin, partyData([
            'name' => 'Ravi Kumar', 'registration_type' => 'consumer', 'gstin' => null,
            'phone' => '9812345621', 'email' => 'ravi@example.com', 'address' => '12 MG Road', 'city' => 'Pune', 'pin_code' => '411001',
        ]));
        $registered = $this->parties->create($this->admin, partyData(['phone' => '9812345622']));

        $otherAdmin = User::factory()->withTwoFactor()->create();
        giveRole($otherAdmin, 'admin');
        expect(fn () => $this->parties->anonymise($otherAdmin, $party))
            ->toThrow(AuthorizationException::class, 'Only the business’s owner can anonymise a party.');

        $done = $this->parties->anonymise($this->admin, $party);
        $row = DB::table('parties')->where('id', $party->id)->sole();

        expect($done->id)->toBe($party->id)
            ->and($row->name)->toBe(PartyService::ANONYMISED_NAME)
            ->and([$row->phone, $row->email, $row->address, $row->city, $row->pin_code])->toBe([null, null, null, null, null])
            ->and($row->anonymised_at)->not->toBeNull()
            ->and($row->archived_at)->not->toBeNull()
            ->and($row->state_code)->toBe('27');

        $entry = DB::table('audit_log')->where('subject_id', $party->id)->where('action', 'party.anonymised')->sole();
        expect(json_decode((string) $entry->new_values, true)['personal_fields'])->toBe(['name', 'phone', 'email', 'address', 'city', 'pin_code'])
            ->and(DB::table('audit_log')->where('subject_id', $party->id)->pluck('new_values')->implode(' '))
            ->not->toContain('Ravi')->not->toContain('9812345621')->not->toContain('MG Road')->not->toContain('411001');

        expect(fn () => $this->parties->restore($this->admin, $done))
            ->toThrow(InvalidArgumentException::class, 'An anonymised party can’t be restored.')
            ->and(fn () => $this->parties->anonymise($this->admin, $done))
            ->toThrow(InvalidArgumentException::class, 'already anonymised');

        // A registered party keeps its GSTIN, for the returns.
        $this->parties->anonymise($this->admin, $registered);
        expect($registered->fresh()?->gstin)->toBe(partyGstin('27AAPFU0939F1Z'));
    });
});

it('asks for the password before anonymising, as turning off two-factor sign-in does', function () {
    $party = $this->context->run($this->tenant, fn () => $this->parties->create($this->admin, partyData()));

    // Not confirmed, or confirmed too long ago: nothing changes, and the
    // password page leads back to the party.
    foreach ([[], ['auth.password_confirmed_at' => time() - (int) config('auth.password_timeout') - 1]] as $session) {
        $this->actingAs($this->admin)->withSession($session)->from(route('parties.edit', $party->id))
            ->post(route('parties.anonymise', $party->id))
            ->assertRedirect(route('password.confirm'))
            ->assertSessionHas('url.intended', route('parties.edit', $party->id));
        expect($this->context->run($this->tenant, fn () => $party->fresh()?->isAnonymised()))->toBeFalse();
    }

    $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()])
        ->from(route('parties.edit', $party->id))
        ->post(route('parties.anonymise', $party->id))
        ->assertRedirect(route('parties.edit', $party->id))
        ->assertSessionHasNoErrors();
    expect($this->context->run($this->tenant, fn () => $party->fresh()?->isAnonymised()))->toBeTrue();

    // The same rule as two-factor sign-in, so the two can't drift apart.
    $middleware = fn (string $route): array => Route::getRoutes()->getByName($route)?->gatherMiddleware() ?? [];
    $aliases = Route::getMiddleware();
    $confirms = fn (string $route): bool => collect($middleware($route))
        ->contains(fn (mixed $name): bool => is_string($name) && ($aliases[$name] ?? $name) === RequirePassword::class);
    expect($confirms('two-factor.disable'))->toBeTrue()
        ->and($confirms('parties.anonymise'))->toBeTrue();
});

it('refuses to anonymise a party with a balance', function () {
    app()->instance(PartyBalances::class, new class extends PartyBalances
    {
        public function hasOpenBalance(Party $party): bool
        {
            return true;
        }
    });

    $this->context->run($this->tenant, function () {
        $party = app(PartyService::class)->create($this->admin, partyData());

        expect(fn () => app(PartyService::class)->anonymise($this->admin, $party))
            ->toThrow(InvalidArgumentException::class, 'This party has a balance.')
            ->and($party->fresh()?->isAnonymised())->toBeFalse();
    });
});

it('refuses before asking for the password: a balance, or anyone but the owner', function () {
    app()->instance(PartyBalances::class, new class extends PartyBalances
    {
        public function hasOpenBalance(Party $party): bool
        {
            return true;
        }
    });
    [$party, $otherAdmin] = $this->context->run($this->tenant, function (): array {
        $otherAdmin = User::factory()->withTwoFactor()->create();
        giveRole($otherAdmin, 'admin');

        return [app(PartyService::class)->create($this->admin, partyData()), $otherAdmin];
    });

    // No password confirmed: the refusal comes back to the party, and the
    // password page is never shown.
    foreach ([
        [$this->admin, 'This party has a balance. Settle it before anonymising the party.'],
        [$otherAdmin, 'Only the business’s owner can anonymise a party.'],
    ] as [$user, $reason]) {
        $this->actingAs($user)->from(route('parties.edit', $party->id))
            ->post(route('parties.anonymise', $party->id))
            ->assertRedirect(route('parties.edit', $party->id))
            ->assertSessionHasErrors(['party' => $reason])
            ->assertSessionMissing('url.intended');
    }

    expect($this->context->run($this->tenant, fn () => $party->fresh()?->isAnonymised()))->toBeFalse();
});

it('shows the party’s balance in each company: every company to the owner, only their own to others', function () {
    [$party, $second, $accountant] = $this->context->run($this->tenant, function (): array {
        $first = app(CompanyService::class)->create($this->admin, ['name' => 'Asha Retail', 'state_code' => '27']);
        $second = app(CompanyService::class)->create($this->admin, ['name' => 'Zed Wholesale', 'state_code' => '27']);
        $accountant = User::factory()->create();
        giveRole($accountant, 'accountant', $first);
        $party = app(PartyService::class)->create($this->admin, partyData(['is_customer' => true]));

        $post = fn (Company $company, int $paise) => app(PostingService::class)->post($this->admin, $company, new VoucherDraft('journal', 'journal_entry', (string) Str::uuid7(), now()->toDateString(), [
            new DraftLine(Account::query()->where('company_id', $company->id)->where('system_key', 'customers')->firstOrFail()->id, $paise, 0, $party->id),
            new DraftLine(Account::query()->where('company_id', $company->id)->where('system_key', 'sales')->firstOrFail()->id, 0, $paise),
        ], null, false));
        $post($first, 500_000);
        $post($second, 20_000);

        return [$party, $second, $accountant];
    });

    $this->actingAs($this->admin)->get(route('parties.edit', $party->id))->assertInertia(fn (Assert $page) => $page
        ->where('canAnonymise', true)
        ->has('balances', 2)
        ->where('balances.0.balance_paise', 500_000)
        ->where('balances.0.ledger', true)
        ->where('balances.1.company', 'Zed Wholesale')
        ->where('balances.1.balance_paise', 20_000));

    // Only the company whose books they may see.
    $this->actingAs($accountant)->get(route('parties.edit', $party->id))->assertInertia(fn (Assert $page) => $page
        ->where('canAnonymise', false)
        ->has('balances', 1)
        ->where('balances.0.balance_paise', 500_000)
        ->where('balances', fn ($rows): bool => collect($rows)->doesntContain('company_id', $second->id)));
});

it('keeps customer groups: one per customer, in use, renamed and archived for the whole business', function () {
    $this->context->run($this->tenant, function () {
        $groups = app(CustomerGroupService::class);
        $manager = branchManager();

        expect(CustomerGroup::query()->count())->toBe(0);

        $wholesale = $groups->create($manager, 'Wholesale');
        expect(fn () => $groups->create($this->admin, ' wholesale '))
            ->toThrow(FieldErrors::class, 'There is already a customer group with that name.')
            ->and(fn () => $groups->rename($manager, $wholesale, 'Trade'))
            ->toThrow(AuthorizationException::class, 'for the whole business');

        $party = $this->parties->create($this->admin, partyData(['customer_group_id' => $wholesale->id]));
        expect(fn () => $this->parties->create($this->admin, partyData(['name' => 'Supplier', 'gstin' => partyGstin('27AAPFU0939F2Z'), 'is_customer' => false, 'is_supplier' => true, 'customer_group_id' => $wholesale->id])))
            ->toThrow(FieldErrors::class, 'Only a customer goes in a customer group.')
            ->and($groups->customerCounts())->toBe([$wholesale->id => 1]);

        // Archived: its customers keep it; no one else joins.
        $groups->archive($this->admin, $wholesale);
        $this->parties->update($this->admin, $party, partyData(['customer_group_id' => $wholesale->id, 'city' => 'Pune']));
        expect(fn () => $this->parties->create($this->admin, partyData(['name' => 'New', 'gstin' => partyGstin('27AAPFU0939F2Z'), 'customer_group_id' => $wholesale->id])))
            ->toThrow(FieldErrors::class, 'Choose a customer group in use.');

        $groups->restore($this->admin, $wholesale);
        expect(DB::table('audit_log')->where('subject_id', $wholesale->id)->orderBy('seq')->pluck('action')->all())
            ->toBe(['customer_group.created', 'customer_group.archived', 'customer_group.restored']);
    });
});

it('finds parties by phone or GSTIN with =, by name otherwise, a page at a time', function () {
    $this->context->run($this->tenant, function () {
        foreach (range(1, 5) as $n) {
            $this->parties->create($this->admin, partyData(['name' => "Customer {$n}", 'registration_type' => 'consumer', 'gstin' => null, 'phone' => '98123 4562'.$n]));
        }
        $supplier = $this->parties->create($this->admin, partyData(['name' => 'Mill', 'is_customer' => false, 'is_supplier' => true]));
        $list = app(PartyList::class);

        expect($list->page('98123 45623', null, null, false, null)['parties']->pluck('name')->all())->toBe(['Customer 3'])
            ->and($list->page(strtolower((string) $supplier->gstin), null, null, false, null)['parties']->pluck('name')->all())->toBe(['Mill'])
            ->and($list->page('customer', null, null, false, null)['parties'])->toHaveCount(5)
            ->and($list->page(null, 'supplier', null, false, null)['parties']->pluck('name')->all())->toBe(['Mill']);

        $first = $list->page(null, 'customer', null, false, null, 2);
        $second = $list->page(null, 'customer', null, false, $first['next'], 2);
        expect($first['parties']->pluck('name')->all())->toBe(['Customer 5', 'Customer 4'])
            ->and($second['parties']->pluck('name')->all())->toBe(['Customer 3', 'Customer 2']);
    });
});

it('lists parties in the same number of queries for 2 or 12, and masks phones without parties.manage', function () {
    $this->context->run($this->tenant, function () {
        $group = app(CustomerGroupService::class)->create($this->admin, 'Retail');
        foreach (range(1, 2) as $n) {
            $this->parties->create($this->admin, partyData(['name' => "Customer {$n}", 'registration_type' => 'consumer', 'gstin' => null, 'phone' => '9812345'.str_pad((string) $n, 3, '0', STR_PAD_LEFT), 'customer_group_id' => $group->id]));
        }
    });

    $this->actingAs($this->admin)->get(route('parties.index'))->assertOk();
    $few = assertMaxQueries(30, fn () => countedQueries(fn () => $this->actingAs($this->admin)->get(route('parties.index'))->assertOk()));

    $this->context->run($this->tenant, function () {
        $group = CustomerGroup::query()->sole();
        foreach (range(3, 12) as $n) {
            $this->parties->create($this->admin, partyData(['name' => "Customer {$n}", 'registration_type' => 'consumer', 'gstin' => null, 'phone' => '9812345'.str_pad((string) $n, 3, '0', STR_PAD_LEFT), 'customer_group_id' => $group->id]));
        }
    });

    expect(countedQueries(fn () => $this->actingAs($this->admin)->get(route('parties.index'))->assertOk()))->toBe($few);

    $this->actingAs($this->admin)->get(route('parties.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('masters/parties')
            ->has('parties', 12)
            ->where('parties.0.name', 'Customer 12')
            ->where('parties.0.phone', '98123 45012')
            ->where('parties.0.group', 'Retail')
            ->where('parties.0.registration_type', 'Consumer')
            ->where('canManage', true));

    // A role that may only look sees the phone masked, everywhere.
    $viewer = User::factory()->create();
    $this->context->run($this->tenant, function () use ($viewer) {
        $role = app(RoleService::class)->create($this->admin, 'Front desk', 4, Role::SCOPE_BRANCH, ['parties.view'], roleLimits());
        giveRole($viewer, $role, Branch::factory()->create(['company_id' => Company::query()->firstOrFail()->id]));
    });
    $party = $this->context->run($this->tenant, fn () => Party::query()->where('name', 'Customer 12')->sole());

    $this->actingAs($viewer)->get(route('parties.index'))
        ->assertInertia(fn (Assert $page) => $page->where('parties.0.phone', '98xxxxxx12')->where('canManage', false));
    $this->actingAs($viewer)->get(route('parties.edit', $party->id))
        ->assertInertia(fn (Assert $page) => $page->component('masters/party')->where('party.phone', '98xxxxxx12')->where('canAnonymise', false));
    $this->actingAs($viewer)->get(route('parties.create'))->assertForbidden();
    $this->actingAs($viewer)->post(route('parties.store'), ['name' => 'X', 'registration_type' => 'consumer', 'is_customer' => '1'])->assertForbidden();
});

/** How many queries a request makes. */
function countedQueries(Closure $request): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $request();
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    return $count;
}

it('adds a party through the page, opening it with any warnings, and refuses by field', function () {
    $this->actingAs($this->admin)->post(route('parties.store'), [
        'name' => 'Ravi Kumar', 'is_customer' => '1', 'registration_type' => 'consumer', 'phone' => '98123 45621', 'pin_code' => '110001',
        'credit_limit' => '25,000', 'credit_days' => '15',
    ])->assertRedirect();

    $party = $this->context->run($this->tenant, fn () => Party::query()->sole());
    expect($party->credit_limit_paise)->toBe(25_000_00)
        ->and($party->credit_days)->toBe(15)
        ->and(data_get(session('inertia.flash_data'), 'partyWarnings'))->toBe(['PIN code 110001 is not usually in Maharashtra. Check the PIN code and the state.']);

    $this->actingAs($this->admin)->get(route('parties.edit', $party->id))
        ->assertInertia(fn (Assert $page) => $page
            ->where('party.phone', '98123 45621')
            ->where('party.state_code', '27')
            ->where('party.credit_limit', '25000')
            ->where('ownState', '27')
            ->where('canAnonymise', true));

    $this->actingAs($this->admin)->from(route('parties.create'))->post(route('parties.store'), [
        'name' => 'Shop', 'is_customer' => '1', 'registration_type' => 'regular', 'gstin' => '27AAPFU0939F1ZA',
    ])->assertRedirect(route('parties.create'));
    expect(sessionError('gstin'))->toContain('doesn’t match the rest');
});

it('never lets the runtime user delete a party or a group, and keeps one business’s parties from another', function () {
    $other = tenantWithRoles('Other shop');

    $this->context->run($this->tenant, function () {
        $this->parties->create($this->admin, partyData(['phone' => '9812345621']));
        app(CustomerGroupService::class)->create($this->admin, 'Retail');

        foreach (['customer_groups', 'parties'] as $table) {
            expectSqlState('42501', fn () => DB::delete("DELETE FROM public.{$table}"));
        }

        expect(fn () => Party::query()->firstOrFail()->delete())->toThrow(LogicException::class, 'never deleted');
        expectSqlState('23514', fn () => DB::update("UPDATE public.parties SET phone = '9812345621'"));
        expectSqlState('23514', fn () => DB::update("UPDATE public.parties SET state_code = '07'"));
        expectSqlState('23514', fn () => DB::update('UPDATE public.parties SET anonymised_at = now()'));
    });

    $this->context->run($other, function () {
        giveRole($this->admin, 'admin');
        expect(Party::query()->count())->toBe(0)
            ->and(app(PartyList::class)->page('9812345621', null, null, false, null)['parties'])->toHaveCount(0);

        // The same GSTIN in another business is its own party.
        Company::factory()->create(['state_code' => '27']);
        expect(app(PartyService::class)->create($this->admin, partyData())->gstin)->toBe(partyGstin('27AAPFU0939F1Z'));
    });
});
