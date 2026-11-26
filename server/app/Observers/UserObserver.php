<?php

declare(strict_types=1);

namespace App\Observers;

use App\Audit\PlatformAuditLogger;
use App\Audit\RequestContext;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

/**
 * Records every change to a user in the platform audit chain, whichever path
 * made it: settings pages, password reset, Fortify's two-factor endpoints or
 * a console command (ADR 0015, ADR 0017). Passwords and two-factor secrets
 * are never written to the log; only the fact that they changed.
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
    }

    public function deleted(User $user): void
    {
        $this->record('user.deleted', $user, ['email' => $user->email]);
    }

    /**
     * @param  array<string, mixed>|null  $old
     * @param  array<string, mixed>|null  $new
     */
    private function record(string $action, User $user, ?array $old = null, ?array $new = null): void
    {
        $actor = Auth::user();

        $this->audit->record(
            $action,
            RequestContext::actor($actor instanceof User ? $actor : null),
            'user',
            $user->id,
            $old,
            $new,
            RequestContext::fromRequest(request()),
        );
    }
}
