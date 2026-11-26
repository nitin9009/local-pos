<?php

namespace App\Providers;

use App\Audit\AuthenticationAuditor;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FinancialYear;
use App\Models\Godown;
use App\Models\Tenant;
use App\Models\User;
use App\Observers\UserObserver;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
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
        $this->configureDefaults();
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        // Short, stable names for models in polymorphic columns, such as the
        // audit log's subject_type (ADR 0015). Renaming a class must never
        // orphan audit history, so every morphed model must be listed here.
        Relation::enforceMorphMap([
            'user' => User::class,
            'tenant' => Tenant::class,
            'company' => Company::class,
            'branch' => Branch::class,
            'godown' => Godown::class,
            'financial_year' => FinancialYear::class,
        ]);

        // Keyed on configuration, not APP_ENV: local development points at the
        // shared hosted database, so it must be protected too (CLAUDE.md).
        DB::prohibitDestructiveCommands(
            ! config()->boolean('database.allow_destructive_commands'),
        );

        // Passwords (ADR 0017, ASVS 2.1): at least 12 characters, at most 128,
        // and not in a known breach (Have I Been Pwned, k-anonymity range
        // query). No composition rules (ASVS 2.1.9). The same in every
        // environment, so tests and staging behave like production.
        Password::defaults(fn (): Password => Password::min(12)->max(128)->uncompromised());

        // Sign-in, sign-out, lockouts and changes to users go into the
        // platform audit chain (ADR 0015, ADR 0017).
        Event::subscribe(AuthenticationAuditor::class);
        User::observe(UserObserver::class);
    }
}
