<?php

declare(strict_types=1);

use App\Accounting\FinancialYears;
use App\Business\CompanyService;
use App\Models\Company;
use App\Models\FinancialYear;
use App\Models\Membership;
use App\Models\Notice;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Notices\Notices;
use App\Support\FieldErrors;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Financial years and locking the books (ADR 0031): the day books begin,
 * a year for each 1 April, and the lock, which only Admins may touch.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00', 'Asia/Kolkata'));

    $this->tenant = tenantWithRoles('Years shop');
    $this->context = app(TenantContext::class);
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->admin = User::factory()->withTwoFactor()->create(['name' => 'Anil Admin']);
    $this->accountant = User::factory()->create();
    $this->years = app(FinancialYears::class);
    $this->company = $this->context->run($this->tenant, function (): Company {
        giveRole($this->owner, 'admin', owner: true);
        giveRole($this->admin, 'admin');
        $company = app(CompanyService::class)->create($this->admin, ['name' => 'Asha Stores', 'state_code' => '27']);
        giveRole($this->accountant, 'accountant', $company);

        return $company;
    });
});

/** @return list<array{string, string, bool}> start, the day books begin, closed */
function yearRows(Company $company): array
{
    return array_values(app(FinancialYears::class)->years($company)->map(fn (FinancialYear $year): array => [
        $year->starts_on->toDateString(),
        $year->books_begin_on->toDateString(),
        $year->isLocked(),
    ])->all());
}

function lockedThrough(Company $company): ?string
{
    return Company::query()->findOrFail($company->id)->books_locked_through?->toDateString();
}

/** @return list<string> the fields refused */
function yearFieldsRefused(Closure $change): array
{
    try {
        $change();
    } catch (FieldErrors $e) {
        return array_keys($e->errors);
    }

    return [];
}

it('begins a new company’s books on 1 April, or the day the wizard is given', function () {
    $this->context->run($this->tenant, function () {
        expect(yearRows($this->company))->toBe([['2026-04-01', '2026-04-01', false]]);

        $company = app(CompanyService::class)->create($this->admin, ['name' => 'Earlier', 'state_code' => '27'], '2025-07-15');
        expect(yearRows($company))->toBe([['2025-04-01', '2025-07-15', false], ['2026-04-01', '2026-04-01', false]])
            ->and(DB::table('audit_log')->where('action', 'financial_year.opened')->count())->toBe(3);

        $refused = fn (string $day): array => yearFieldsRefused(fn () => app(CompanyService::class)->create($this->admin, ['name' => "On {$day}", 'state_code' => '27'], $day));
        expect($refused('2017-03-31'))->toBe(['books_begin_on'])
            ->and($refused('2027-04-01'))->toBe(['books_begin_on'])
            ->and($refused('2026-02-30'))->toBe(['books_begin_on'])
            ->and(Company::query()->count())->toBe(2);
    });
});

it('opens the new year on 1 April in India, once', function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-31 23:50', 'Asia/Kolkata'));
    $this->artisan('financial-years:open')->assertSuccessful();
    $this->context->run($this->tenant, fn () => expect(yearRows($this->company))->toHaveCount(1));

    $this->travelTo(CarbonImmutable::parse('2027-04-01 00:05', 'Asia/Kolkata'));
    $this->artisan('financial-years:open')->assertSuccessful();
    $this->artisan('financial-years:open')->assertSuccessful();

    $this->context->run($this->tenant, function () {
        expect(yearRows($this->company))->toBe([['2026-04-01', '2026-04-01', false], ['2027-04-01', '2027-04-01', false]])
            ->and(DB::table('audit_log')->where('action', 'financial_year.opened')->pluck('actor_type')->last())->toBe('system');
    });
});

it('opens the next year early, one ahead at most, for those who may', function () {
    $open = fn (User $user) => $this->actingAs($user)->from(route('financial-years.index'))->post(route('financial-years.open'), ['company_id' => $this->company->id]);

    $open($this->accountant)->assertForbidden();
    $open($this->admin)->assertSessionHasNoErrors();
    $open($this->admin)->assertSessionHasErrors('financial_years');

    $this->context->run($this->tenant, fn () => expect(yearRows($this->company))->toHaveCount(2)
        ->and(yearRows($this->company)[1][0])->toBe('2027-04-01'));
});

it('moves the day the books begin, opening and closing years', function () {
    $this->context->run($this->tenant, function () {
        $this->years->changeBegin($this->admin, $this->company, '2025-08-01');
        expect(yearRows($this->company))->toBe([['2025-04-01', '2025-08-01', false], ['2026-04-01', '2026-04-01', false]]);

        $this->years->changeBegin($this->admin, $this->company, '2026-05-01');
        expect(yearRows($this->company))->toBe([['2025-04-01', '2025-08-01', true], ['2026-04-01', '2026-05-01', false]])
            ->and($this->years->beginOf($this->years->years($this->company)))->toBe('2026-05-01');

        // Back again: the closed year opens.
        $this->years->changeBegin($this->admin, $this->company, '2025-04-01');
        expect(yearRows($this->company))->toBe([['2025-04-01', '2025-04-01', false], ['2026-04-01', '2026-04-01', false]]);

        $entries = DB::table('audit_log')->where('action', 'books.begin_changed')->orderBy('seq')->get();
        expect($entries)->toHaveCount(3)
            ->and(json_decode((string) $entries[1]->old_values, true))->toBe(['books_begin_on' => '2025-08-01'])
            ->and(json_decode((string) $entries[1]->new_values, true))->toBe(['books_begin_on' => '2026-05-01']);

        $this->years->lock($this->admin, $this->company, '2026-10-31');
        expect(yearFieldsRefused(fn () => $this->years->changeBegin($this->admin, $this->company, '2026-04-01')))->toBe(['books_begin_on'])
            ->and(fn () => $this->years->changeBegin($this->accountant, $this->company, '2026-04-01'))->toThrow(AuthorizationException::class);
    });
});

it('locks the books up to a day before today, only forwards', function () {
    $this->context->run($this->tenant, function () {
        $refused = fn (string $day): array => yearFieldsRefused(fn () => $this->years->lock($this->admin, $this->company, $day));

        expect($refused('2026-12-10'))->toBe(['locked_through'])
            ->and($refused('2026-03-31'))->toBe(['locked_through'])
            ->and($refused('31/10/2026'))->toBe(['locked_through']);

        $this->years->lock($this->admin, $this->company, '2026-10-31');
        expect(lockedThrough($this->company))->toBe('2026-10-31')
            ->and($refused('2026-10-31'))->toBe(['locked_through'])
            ->and($refused('2026-09-30'))->toBe(['locked_through']);

        $this->years->lock($this->admin, $this->company, '2026-12-09');
        expect(lockedThrough($this->company))->toBe('2026-12-09')
            ->and(DB::table('audit_log')->where('action', 'books.locked')->count())->toBe(2);
    });
});

it('unlocks only with a reason, audits it and tells the owner', function () {
    $this->context->run($this->tenant, function () {
        expect(fn () => $this->years->unlock($this->admin, $this->company, null, 'Why not'))->toThrow(InvalidArgumentException::class, 'not locked');
        $this->years->lock($this->admin, $this->company, '2026-10-31');

        $refused = fn (?string $to, string $reason): array => yearFieldsRefused(fn () => $this->years->unlock($this->admin, $this->company, $to, $reason));
        expect($refused('2026-10-31', ' '))->toBe(['unlocked_to', 'reason'])
            ->and($refused('2026-03-31', 'Late bill'))->toBe(['unlocked_to'])
            ->and(lockedThrough($this->company))->toBe('2026-10-31');

        $this->years->unlock($this->admin, $this->company, '2026-09-30', 'October return revised');
        expect(lockedThrough($this->company))->toBe('2026-09-30');

        $entry = DB::table('audit_log')->where('action', 'books.unlocked')->sole();
        expect(json_decode((string) $entry->old_values, true))->toBe(['books_locked_through' => '2026-10-31'])
            ->and(json_decode((string) $entry->new_values, true))->toEqual(['books_locked_through' => '2026-09-30', 'reason' => 'October return revised']);

        // The owner, not every Admin, with the reason and the days before and after.
        $notice = Notice::query()->where('kind', Notices::BOOKS_UNLOCKED)->sole();
        expect($notice->membership_id)->toBe(Membership::query()->where('user_id', $this->owner->id)->value('id'))
            ->and($notice->data)->toEqual(['name' => 'Anil Admin', 'company' => 'Asha Stores', 'from' => '2026-10-31', 'to' => '2026-09-30', 'reason' => 'October return revised']);

        $this->years->unlock($this->admin, $this->company, null, 'Start again');
        expect(lockedThrough($this->company))->toBeNull();
    });
});

it('lets only Admins lock, whatever a role stores', function () {
    $keeper = User::factory()->create();
    $this->context->run($this->tenant, function () use ($keeper) {
        $role = Role::query()->create(['name' => 'Keeper', 'level' => 3, 'scope_type' => Role::SCOPE_COMPANY, 'limits' => roleLimits()]);
        // As if slipped past the role editor.
        foreach (['accounts.view', 'financial_years.manage', 'financial_years.lock'] as $key) {
            RolePermission::query()->create(['role_id' => $role->id, 'permission_key' => $key]);
        }
        giveRole($keeper, $role->load('permissions'), $this->company);

        expect(fn () => $this->years->lock($keeper, $this->company, '2026-10-31'))->toThrow(AuthorizationException::class, 'Lock and unlock the books');
    });

    foreach ([$keeper, $this->accountant] as $user) {
        $this->actingAs($user)->get(route('financial-years.index'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('books.canLock', false));
        $this->actingAs($user)->post(route('financial-years.lock'), ['company_id' => $this->company->id, 'locked_through' => '2026-10-31'])->assertForbidden();
        $this->actingAs($user)->post(route('financial-years.unlock'), ['company_id' => $this->company->id, 'reason' => 'Please'])->assertForbidden();
    }

    $this->context->run($this->tenant, fn () => expect(lockedThrough($this->company))->toBeNull());
});

it('shows and changes the years on their page', function () {
    $this->actingAs($this->admin)->get(route('financial-years.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('accounting/financial-years')
        ->where('companies.0.name', 'Asha Stores')
        ->where('books.begin_on', '2026-04-01')
        ->where('books.locked_through', null)
        ->where('books.years.0.label', '2026-27')
        ->where('books.years.0.current', true)
        ->where('books.next', '2027-28')
        ->where('books.yesterday', '2026-12-09')
        ->where('books.last_month_end', '2026-11-30')
        ->where('books.canLock', true));

    $post = fn (string $route, array $data) => $this->actingAs($this->admin)->from(route('financial-years.index'))
        ->post(route($route), ['company_id' => $this->company->id, ...$data]);

    $post('financial-years.lock', ['locked_through' => ''])->assertSessionHasErrors('locked_through');
    $post('financial-years.lock', ['locked_through' => '2026-11-30'])->assertSessionHasNoErrors();
    $post('financial-years.begin', ['books_begin_on' => '2026-06-01'])->assertSessionHasErrors('books_begin_on');
    $post('financial-years.unlock', ['unlocked_to' => ''])->assertSessionHasErrors('reason');
    $post('financial-years.unlock', ['unlocked_to' => '', 'reason' => 'Wrong month'])->assertSessionHasNoErrors();
    $post('financial-years.begin', ['books_begin_on' => '2026-06-01'])->assertSessionHasNoErrors();

    $this->context->run($this->tenant, fn () => expect(yearRows($this->company))->toBe([['2026-04-01', '2026-06-01', false]])
        ->and(lockedThrough($this->company))->toBeNull());

    // Another business's company isn't there to change.
    $other = tenantWithRoles('Other shop');
    $theirs = $this->context->run($other, fn () => Company::factory()->create());
    $post('financial-years.open', ['company_id' => $theirs->id])->assertNotFound();
});

it('asks for the day in the setup wizard, and changes it there', function () {
    $this->actingAs($this->owner)->get(route('setup.show'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('booksBeginOn', '2026-04-01')
        ->where('booksEarliest', '2017-04-01'));

    $save = fn (string $day) => $this->actingAs($this->owner)->from(route('setup.show'))->post(route('setup.business'), [
        'name' => 'Asha Stores', 'state_code' => '27', 'branch_name' => 'Main Road', 'branch_code' => 'MR1', 'books_begin_on' => $day,
    ]);

    $save('2016-04-01')->assertSessionHasErrors('books_begin_on');
    $save('2026-07-01')->assertSessionHasNoErrors();
    $this->context->run($this->tenant, fn () => expect(yearRows($this->company))->toBe([['2026-04-01', '2026-07-01', false]]));
});
