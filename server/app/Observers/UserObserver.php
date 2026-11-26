<?php

declare(strict_types=1);

namespace App\Observers;

use App\Audit\PlatformAuditLogger;
use App\Audit\RequestContext;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

/**
 * Records every change to a user in the platform audit chain, whichever path
 * made it: settings pages, password reset, Fortify's two-factor endpoints,
 * UserAdministration or a console command (ADR 0015, ADR 0017, ADR 0018).
 * Passwords and two-factor secrets are never written to the log; only the
 * fact that they changed. A reason set on the model (auditReason) goes into
 * the entry's context. Users are never deleted, so there is no deleted().
 */
final class UserObserver
{
    public function __construct(private readonly PlatformAuditLogger $audit) {}

    public function created(User $user): void
    {
        $this->record('user.created', $user, null, [
            'name' => $user->name,
            'email' => $user->email,
            'is_super_admin' => $user->is_super_admin,
        ]);
    }

    public function updated(User $user): void
    {
        if ($user->wasChanged('email')) {
            $this->record('user.email_changed', $user, ['email' => $user->getPrevious()['email'] ?? null], ['email' => $user->email]);
        }

        if ($user->wasChanged('name')) {
            $this->record('user.renamed', $user, ['name' => $user->getPrevious()['name'] ?? null], ['name' => $user->name]);
        }

        if ($user->wasChanged('password')) {
            $this->record('user.password_changed', $user);
        }

        if ($user->wasChanged('two_factor_confirmed_at') && $user->two_factor_confirmed_at !== null) {
            $this->record('user.two_factor_enabled', $user);
        }

        if ($user->wasChanged('two_factor_secret') && $user->two_factor_secret === null) {
            $this->record('user.two_factor_disabled', $user);
        }

        if ($user->wasChanged('two_factor_recovery_codes') && $user->two_factor_recovery_codes !== null && ! $user->wasChanged('two_factor_secret')) {
            $this->record('user.recovery_codes_regenerated', $user);
        }

        if ($user->wasChanged('is_super_admin')) {
            $this->record('user.super_admin_changed', $user, ['is_super_admin' => ! $user->is_super_admin], ['is_super_admin' => $user->is_super_admin]);
        }

        if ($user->wasChanged('deactivated_at')) {
            $this->record($user->deactivated_at === null ? 'user.reactivated' : 'user.deactivated', $user);
        }

        $user->auditReason = null;
        $user->auditActor = null;
    }

    /**
     * @param  array<string, mixed>|null  $old
     * @param  array<string, mixed>|null  $new
     */
    private function record(string $action, User $user, ?array $old = null, ?array $new = null): void
    {
        $signedIn = Auth::user();
        $actor = $user->auditActor ?? RequestContext::actor($signedIn instanceof User ? $signedIn : null);
        $context = RequestContext::fromRequest(request());

        if ($user->auditReason !== null) {
            $context = [...($context ?? []), 'reason' => $user->auditReason];
        }

        $this->audit->record(
            $action,
            $actor,
            'user',
            $user->id,
            $old,
            $new,
            $context,
        );
    }
}
