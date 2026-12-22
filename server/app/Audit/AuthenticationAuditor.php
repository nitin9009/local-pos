<?php

declare(strict_types=1);

namespace App\Audit;

use App\Http\Middleware\EnforceAbsoluteSessionLifetime;
use App\Http\Middleware\LandAfterSignIn;
use App\Models\User;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Str;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Laravel\Fortify\Fortify;

/**
 * Writes sign-in events to the platform audit chain (ADR 0015, ADR 0017).
 * Users are global (ADR 0007), so these belong to no tenant.
 *
 * Changes to users themselves (password, email, two-factor) are recorded by
 * App\Observers\UserObserver, whichever path made them.
 */
final class AuthenticationAuditor
{
    public function __construct(private readonly PlatformAuditLogger $audit) {}

    public function onLogin(Login $event): void
    {
        if (request()->hasSession()) {
            request()->session()->put(EnforceAbsoluteSessionLifetime::SESSION_KEY, now()->getTimestamp());
            // The first page after sign-in is checked (ADR 0035 §9).
            request()->session()->put(LandAfterSignIn::SESSION_KEY, true);
        }

        if ($event->user instanceof User) {
            $this->record('auth.signed_in', $event->user, $event->user);
        }
    }

    public function onLogout(Logout $event): void
    {
        if ($event->user instanceof User) {
            $this->record('auth.signed_out', $event->user, $event->user);
        }
    }

    public function onFailed(Failed $event): void
    {
        $email = $event->credentials[Fortify::username()] ?? null;
        $email = is_string($email) ? Str::lower($email) : null;

        // Fortify's sign-in callback (ADR 0018) reports failures without the
        // user, so look the account up: wrong passwords and deactivated
        // accounts are still recorded against it. Known and unknown emails
        // both cost this one query, after the response time is fixed.
        $user = $event->user instanceof User
            ? $event->user
            : ($email === null ? null : User::query()->where('email', $email)->first());

        $this->record('auth.sign_in_failed', null, $user, [
            'email' => $email,
        ]);
    }

    public function onLockout(Lockout $event): void
    {
        $email = $event->request->input(Fortify::username());

        $this->record('auth.locked_out', null, null, [
            'email' => is_string($email) ? Str::lower($email) : null,
        ]);
    }

    public function onTwoFactorFailed(TwoFactorAuthenticationFailed $event): void
    {
        $this->record('auth.two_factor_failed', null, $event->user);
    }

    public function onPasswordReset(PasswordReset $event): void
    {
        if ($event->user instanceof User) {
            $this->record('auth.password_reset', null, $event->user);
        }
    }

    /**
     * @return array<class-string, string>
     */
    public function subscribe(Dispatcher $events): array
    {
        return [
            Login::class => 'onLogin',
            Logout::class => 'onLogout',
            Failed::class => 'onFailed',
            Lockout::class => 'onLockout',
            TwoFactorAuthenticationFailed::class => 'onTwoFactorFailed',
            PasswordReset::class => 'onPasswordReset',
        ];
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function record(string $action, ?User $actor, ?User $subject, array $extra = []): void
    {
        $context = [...(RequestContext::fromRequest(request()) ?? []), ...array_filter($extra, fn ($v) => $v !== null)];

        $this->audit->record(
            $action,
            RequestContext::actor($actor),
            $subject === null ? null : 'user',
            $subject?->id,
            null,
            null,
            $context === [] ? null : $context,
        );
    }
}
