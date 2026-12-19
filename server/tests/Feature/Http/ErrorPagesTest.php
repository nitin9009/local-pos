<?php

declare(strict_types=1);

use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * 403, 404 and 419 as a page of the app (ErrorPage): the status code kept,
 * the shared props (and so the sidebar) for a signed-in user, translated,
 * and JSON left alone.
 */

it('shows a refused page inside the app, with its 403', function () {
    $tenant = tenantWithRoles('Error pages shop');
    $accountant = User::factory()->withTwoFactor()->create(['locale' => 'hi']);
    app(TenantContext::class)->run($tenant, fn () => giveRole($accountant, 'accountant'));

    $this->actingAs($accountant)->get(route('imports.items.index'))
        ->assertForbidden()
        ->assertInertia(fn (Assert $page) => $page
            ->component('error')
            ->where('httpStatus', 403)
            ->where('auth.user.id', $accountant->id)
            ->where('locale', 'hi')
            ->where('translations', fn ($translations): bool => isset($translations['You don’t have access to this page. Ask an Admin if you need it.']))
            ->has('navigation'));
});

it('shows any unknown address as a 404 page, signed in or not', function () {
    $this->get('/no-such-page/at-all')
        ->assertNotFound()
        ->assertInertia(fn (Assert $page) => $page
            ->component('error')
            ->where('httpStatus', 404)
            ->where('auth.user', null));

    $user = User::factory()->create();

    $this->actingAs($user)->get('/no-such-page')
        ->assertNotFound()
        ->assertInertia(fn (Assert $page) => $page
            ->component('error')
            ->where('auth.user.id', $user->id));
});

it('answers 404, not 405, to any method at an unknown address', function () {
    $this->post('/no-such-page')->assertNotFound();
    $this->put('/no-such-page')->assertNotFound();
    $this->delete('/no-such-page')->assertNotFound();
});

it('shows a 419 refused before the web middleware, without the app around it', function () {
    Route::get('_test/expired-bare', fn () => abort(419));

    $this->get('_test/expired-bare')
        ->assertStatus(419)
        ->assertInertia(fn (Assert $page) => $page
            ->component('error')
            ->where('httpStatus', 419)
            ->where('auth.user', null)
            ->where('locale', 'en')
            ->has('translations'));
});

// A test of its own: the props shared for one request stay shared for the
// next request in the same test.
it('shows a 419 in the visitor’s language from the session', function () {
    // As a refused CSRF token is: the session started, but neither SetLocale
    // nor HandleInertiaRequests has run.
    Route::get('_test/expired', fn () => abort(419))->middleware([StartSession::class]);

    $this->withSession(['locale' => 'hi'])->get('_test/expired')
        ->assertStatus(419)
        ->assertInertia(fn (Assert $page) => $page
            ->component('error')
            ->where('locale', 'hi')
            ->where('auth.user', null)
            ->where('translations', fn ($translations): bool => isset($translations['Page expired'])));
});

it('leaves JSON and API answers as JSON', function () {
    $this->getJson('/no-such-page')->assertNotFound()->assertJsonStructure(['message']);
    $this->get('/api/v1/no-such-endpoint')->assertNotFound()->assertHeaderMissing('X-Inertia');
    expect($this->get('/api/v1/no-such-endpoint')->headers->get('Content-Type'))->toContain('json');
});

it('leaves other statuses to Laravel', function () {
    Route::get('_test/teapot', fn () => abort(418));

    // Laravel's own page (the debug page in tests) carries no Inertia page.
    $this->get('_test/teapot')->assertStatus(418)->assertDontSee('"component":"error"', false);
});
