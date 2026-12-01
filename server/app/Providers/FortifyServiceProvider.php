<?php

namespace App\Providers;

use App\Actions\Fortify\ResetUserPassword;
use App\Http\Controllers\Auth\RecoveryCodeController;
use App\Http\Responses\TwoFactorConfirmedResponse;
use App\Models\User;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\TwoFactorConfirmedResponse as TwoFactorConfirmedResponseContract;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Controllers\RecoveryCodeController as FortifyRecoveryCodeController;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Recovery codes are shown once, never fetched (ADR 0017 amendment):
        // our controller answers Fortify's recovery-code routes, and the
        // confirmation response shows the new codes once.
        $this->app->bind(FortifyRecoveryCodeController::class, RecoveryCodeController::class);
        $this->app->singleton(TwoFactorConfirmedResponseContract::class, TwoFactorConfirmedResponse::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);

        // A deactivated user can't sign in (ADR 0018). They get the same
        // error as a wrong password, so the form doesn't reveal which
        // accounts exist. validate() runs inside the guard's timebox, so the
        // response time doesn't reveal it either. Fortify uses this for the
        // password step and before the two-factor challenge.
        Fortify::authenticateUsing(function (Request $request): ?User {
            $guard = Auth::guard('web');

            $valid = $guard->validate([
                Fortify::username() => (string) $request->input(Fortify::username()),
                'password' => (string) $request->input('password'),
                fn (Builder $query) => $query->whereNull('deactivated_at'),
            ]);
            $user = $guard->getLastAttempted();

            return $valid && $user instanceof User ? $user : null;
        });
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(fn (Request $request) => Inertia::render('auth/login', [
            'canResetPassword' => Features::enabled(Features::resetPasswords()),
            'status' => $request->session()->get('status'),
        ]));

        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('auth/reset-password', [
            'email' => $request->email,
            'token' => $request->route('token'),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]));

        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('auth/forgot-password', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::verifyEmailView(fn (Request $request) => Inertia::render('auth/verify-email', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/two-factor-challenge'));

        Fortify::confirmPasswordView(fn (Request $request) => Inertia::render('auth/confirm-password', [
            'status' => $request->session()->get('status'),
        ]));
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        // Two limits (ADR 0017, ASVS 2.2.1): per email address and IP, and per
        // email address from any IP, which stops slow guessing spread across
        // many addresses. Exceeding either is a lockout: audited, and shown
        // as a form error rather than a bare 429 page.
        RateLimiter::for('login', function (Request $request) {
            $email = Str::transliterate(Str::lower((string) $request->input(Fortify::username())));

            $lockedOut = function (Request $request, array $headers) {
                event(new Lockout($request));

                $seconds = (int) ($headers['Retry-After'] ?? 60);

                return back()
                    ->withHeaders($headers)
                    ->withInput($request->only(Fortify::username()))
                    ->withErrors([Fortify::username() => __('auth.throttle', ['seconds' => $seconds, 'minutes' => (int) ceil($seconds / 60)])]);
            };

            return [
                Limit::perMinute(config()->integer('security.login_attempts_per_minute'))
                    ->by('login:'.$email.'|'.$request->ip())
                    ->response($lockedOut),
                Limit::perMinutes(config()->integer('security.login_account_window_minutes'), config()->integer('security.login_attempts_per_account'))
                    ->by('login-account:'.$email)
                    ->response($lockedOut),
            ];
        });
    }
}
