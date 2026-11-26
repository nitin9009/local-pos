<?php

namespace App\Providers;

use App\Actions\Fortify\ResetUserPassword;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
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

        Fortify::confirmPasswordView(fn () => Inertia::render('auth/confirm-password'));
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
