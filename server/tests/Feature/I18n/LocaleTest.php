<?php

declare(strict_types=1);

use App\Models\Role;
use App\Models\User;
use App\Tenancy\TenantContext;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * English and Hindi per user (ADR 0019): every page renders in both, the
 * choice is saved on the user, guests can choose too, and the server's own
 * messages follow.
 */

it('lets a guest switch the sign-in pages to Hindi', function () {
    $this->post(route('locale.update'), ['locale' => 'hi'])->assertRedirect();

    $this->get(route('login'))
        ->assertOk()
        ->assertSee('<html lang="hi"', false)
        ->assertInertia(fn (Assert $page) => $page
            ->where('locale', 'hi')
            ->where('translations.Log in', 'लॉग इन करें'));
});

it('saves a signed-in user\'s language on their account', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('locale.update'), ['locale' => 'hi'])->assertRedirect();

    expect($user->fresh()?->locale)->toBe('hi');
});

it('uses the user\'s own language over the session\'s', function () {
    $user = User::factory()->create(['locale' => 'hi']);

    $this->withSession(['locale' => 'en'])->actingAs($user)->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('locale', 'hi'));
});

it('refuses a language it doesn\'t have', function () {
    $this->from(route('login'))->post(route('locale.update'), ['locale' => 'fr'])
        ->assertSessionHasErrors('locale');
});

it('sends no translations for English, whose keys are the text', function () {
    $this->get(route('login'))->assertInertia(fn (Assert $page) => $page
        ->where('locale', 'en')
        ->where('translations', []));
});

it('gives validation and sign-in errors in Hindi', function () {
    $this->withSession(['locale' => 'hi'])
        ->post(route('login.store'), ['email' => 'nobody@example.com', 'password' => 'wrong password'])
        ->assertSessionHasErrors('email');

    expect(sessionError('email'))->toBe('ये विवरण हमारे रिकॉर्ड से मेल नहीं खाते।');

    $this->withSession(['locale' => 'hi'])->post(route('login.store'), []);
    expect(sessionError('email'))->toBe('ईमेल पता लिखें।');
});

it('renders every page in both languages', function (string $locale) {
    $user = User::factory()->withTwoFactor()->create(['locale' => $locale]);
    $tenant = tenantWithRoles();
    app(TenantContext::class)->run($tenant, fn () => giveRole($user, Role::query()->where('system_key', 'admin')->firstOrFail()));

    $guestPages = ['home', 'login', 'password.request'];
    foreach ($guestPages as $name) {
        $this->withSession(['locale' => $locale])->get(route($name))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('locale', $locale));
    }

    $pages = ['home', 'dashboard', 'tenant.select', 'roles.index', 'people.invitations.index', 'profile.edit', 'appearance.edit'];
    foreach ($pages as $name) {
        $this->actingAs($user)->get(route($name))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('locale', $locale));
    }

    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])->get(route('security.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('locale', $locale));
})->with(['en', 'hi']);
