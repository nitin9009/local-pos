<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;

/*
 * Recovery codes are shown once (ADR 0017 amendment): never fetched or
 * rendered on load; shown only on the page after two-factor sign-in is
 * confirmed or the codes are regenerated; gone after navigation.
 * Regenerating needs a password confirmation from the last 5 minutes.
 */

/** @return list<string> */
function recoveryCodesOf(User $user): array
{
    /** @var list<string> $codes */
    $codes = json_decode((string) Fortify::currentEncrypter()->decrypt((string) $user->fresh()?->two_factor_recovery_codes), true);

    return $codes;
}

function auditActions(User $user): array
{
    return array_map(fn ($row) => $row->action, DB::select('SELECT action FROM public.platform_audit_log WHERE subject_id = ? ORDER BY seq', [$user->id]));
}

beforeEach(function () {
    $this->user = User::factory()->withTwoFactor()->create();
});

it('never puts the codes in the Security page, its HTML or its props', function () {
    $html = $this->actingAs($this->user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('security.edit'))
        ->assertOk()
        ->getContent();

    expect($html)->not->toContain('recovery-code-1')
        ->and($html)->not->toContain('recoveryCodes');
});

it('never hands out the codes from Fortify\'s endpoint', function () {
    $this->actingAs($this->user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->getJson(route('two-factor.recovery-codes'))
        ->assertNotFound();
});

it('asks for the password again when the last confirmation is over 5 minutes old', function () {
    $before = recoveryCodesOf($this->user);

    $this->actingAs($this->user)
        ->withSession(['auth.password_confirmed_at' => time() - 600])
        ->post(route('two-factor.regenerate-recovery-codes'))
        ->assertRedirect(route('password.confirm'));

    expect(recoveryCodesOf($this->user))->toBe($before)
        ->and(session('url.intended'))->toBe(route('security.edit'));
});

it('shows new codes once after regenerating, audits it, and never again', function () {
    $response = $this->actingAs($this->user)
        ->withSession(['auth.password_confirmed_at' => time() - 60])
        ->post(route('two-factor.regenerate-recovery-codes'));
    $response->assertRedirect(route('security.edit'));

    $codes = recoveryCodesOf($this->user);
    expect($codes)->not->toContain('recovery-code-1');

    // The next page shows them...
    $shown = $this->get(route('security.edit'))->assertOk()->getContent();
    expect($shown)->toContain($codes[0])->toContain($codes[count($codes) - 1]);

    // ...and the one after doesn't.
    $again = $this->get(route('security.edit'))->assertOk()->getContent();
    expect($again)->not->toContain($codes[0]);

    expect(auditActions($this->user))->toContain('user.recovery_codes_regenerated', 'user.recovery_codes_shown');
});

it('shows the codes once right after two-factor sign-in is confirmed', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);

    $this->post(route('two-factor.enable'))->assertSessionHasNoErrors();
    $secret = Fortify::currentEncrypter()->decrypt((string) $user->fresh()?->two_factor_secret);

    $this->from(route('security.edit'))
        ->post(route('two-factor.confirm'), ['code' => app(Google2FA::class)->getCurrentOtp($secret)])
        ->assertRedirect(route('security.edit'));

    $codes = recoveryCodesOf($user);
    expect($this->get(route('security.edit'))->getContent())->toContain($codes[0])
        ->and($this->get(route('security.edit'))->getContent())->not->toContain($codes[0])
        ->and(auditActions($user))->toContain('user.two_factor_enabled', 'user.recovery_codes_shown');
});
