<?php

declare(strict_types=1);

use App\Audit\AuditChain;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/*
 * Sign-in events and changes to users go into the platform audit chain
 * (ADR 0015, ADR 0017). Secrets are never logged.
 */

/** @return list<object> */
function auditEntriesFor(string $userId): array
{
    return DB::select(
        'SELECT action, actor_type, actor_id, old_values, new_values, context FROM public.platform_audit_log WHERE subject_id = ? ORDER BY seq',
        [$userId],
    );
}

function lastPlatformEntry(string $action): ?object
{
    return DB::selectOne('SELECT * FROM public.platform_audit_log WHERE action = ? ORDER BY seq DESC LIMIT 1', [$action]);
}

it('records sign-in and sign-out with the user and the request', function () {
    $user = User::factory()->create();

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);
    $this->post(route('logout'));

    $actions = array_column(auditEntriesFor($user->id), 'action');
    expect($actions)->toContain('auth.signed_in', 'auth.signed_out');

    $signedIn = lastPlatformEntry('auth.signed_in');
    expect($signedIn->actor_type)->toBe('user')
        ->and($signedIn->actor_id)->toBe($user->id)
        ->and(json_decode($signedIn->context, true))->toHaveKey('ip', '127.0.0.1');
});

it('records failed sign-ins with the email tried, for known and unknown accounts', function () {
    $user = User::factory()->create();

    $this->post(route('login.store'), ['email' => strtoupper($user->email), 'password' => 'wrong']);
    $this->post(route('login.store'), ['email' => 'nobody@example.com', 'password' => 'wrong']);

    $failures = DB::select("SELECT subject_id, context FROM public.platform_audit_log WHERE action = 'auth.sign_in_failed' ORDER BY seq DESC LIMIT 2");

    expect(json_decode($failures[1]->context, true))->toHaveKey('email', $user->email)
        ->and($failures[1]->subject_id)->toBe($user->id)
        ->and(json_decode($failures[0]->context, true))->toHaveKey('email', 'nobody@example.com')
        ->and($failures[0]->subject_id)->toBeNull();
});

it('records password, email and two-factor changes without the secrets', function () {
    $user = User::factory()->create(['email' => 'before@example.com']);

    $user->update(['email' => 'after@example.com']);
    $user->update(['password' => 'a long new password 2026']);
    $user->forceFill(['two_factor_secret' => encrypt('s'), 'two_factor_recovery_codes' => encrypt('[]')])->save();
    $user->forceFill(['two_factor_confirmed_at' => now()])->save();
    $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();

    $entries = auditEntriesFor($user->id);
    $actions = array_column($entries, 'action');

    expect($actions)->toContain('user.created', 'user.email_changed', 'user.password_changed', 'user.two_factor_enabled', 'user.two_factor_disabled');

    $all = json_encode($entries);
    expect($all)->not->toContain('a long new password 2026')
        ->and($all)->not->toContain((string) $user->fresh()?->password);

    $emailChange = collect($entries)->firstWhere('action', 'user.email_changed');
    expect(json_decode($emailChange->old_values, true))->toBe(['email' => 'before@example.com'])
        ->and(json_decode($emailChange->new_values, true))->toBe(['email' => 'after@example.com']);
});

it('keeps the platform chain intact after all of this', function () {
    $user = User::factory()->create();
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'wrong']);
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);

    expect(AuditChain::platform()->verify(DB::connection())->intact)->toBeTrue();
});
