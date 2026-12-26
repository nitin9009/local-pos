<?php

namespace App\Providers;

use App\Audit\AuditSource;
use App\Audit\AuthenticationAuditor;
use App\Authorization\PermissionCatalogue;
use App\Authorization\TenantAccess;
use App\Http\Middleware\AuthenticateDevice;
use App\Invitations\OwnerInvitations;
use App\Models\Account;
use App\Models\AccountGroup;
use App\Models\Branch;
use App\Models\Brand;
use App\Models\CashierPin;
use App\Models\ClearedBill;
use App\Models\Company;
use App\Models\CompanyDirector;
use App\Models\Counter;
use App\Models\CounterSession;
use App\Models\CounterShift;
use App\Models\CustomerGroup;
use App\Models\Device;
use App\Models\DeviceKeyEscrow;
use App\Models\DeviceToken;
use App\Models\EinvoiceCoverage;
use App\Models\EinvoiceCoverageWithdrawal;
use App\Models\FinancialYear;
use App\Models\Godown;
use App\Models\Import;
use App\Models\Item;
use App\Models\ItemBarcode;
use App\Models\ItemCategory;
use App\Models\ItemPack;
use App\Models\ItemVariant;
use App\Models\MemberInvitation;
use App\Models\Membership;
use App\Models\Party;
use App\Models\PriceList;
use App\Models\PriceListPrice;
use App\Models\Role;
use App\Models\SalesCreditNote;
use App\Models\SalesInvoice;
use App\Models\ShiftCashMove;
use App\Models\StockWriteDown;
use App\Models\SupportElevation;
use App\Models\SupportSession;
use App\Models\TaxRate;
use App\Models\Tenant;
use App\Models\TenantInvitation;
use App\Models\TurnoverDeclaration;
use App\Models\Unit;
use App\Models\UnitConversion;
use App\Models\User;
use App\Models\Voucher;
use App\Observers\UserObserver;
use App\Settings\Settings;
use App\SupportAccess\SupportContext;
use App\SupportAccess\SupportPermissions;
use App\Sync\Push\BillPoster;
use App\Sync\Push\DeviceBillPoster;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One per request or job, never shared between them (ADR 0002: no
        // request or tenant state in singletons).
        $this->app->scoped(TenantAccess::class);
        // The support session of one request (ADR 0024).
        $this->app->scoped(SupportContext::class);
        $this->app->scoped(AuditSource::class);
        // Settings read once per request or job (ADR 0025).
        $this->app->scoped(Settings::class);
        // Received counter bills wait until S3 posts sales (ADR 0039).
        $this->app->bind(BillPoster::class, DeviceBillPoster::class);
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
            'company_director' => CompanyDirector::class,
            'branch' => Branch::class,
            'godown' => Godown::class,
            'financial_year' => FinancialYear::class,
            'role' => Role::class,
            'membership' => Membership::class,
            'member_invitation' => MemberInvitation::class,
            'tenant_invitation' => TenantInvitation::class,
            'counter' => Counter::class,
            'device' => Device::class,
            'device_key_escrow' => DeviceKeyEscrow::class,
            'cashier_pin' => CashierPin::class,
            'counter_session' => CounterSession::class,
            'support_session' => SupportSession::class,
            'support_elevation' => SupportElevation::class,
            'unit' => Unit::class,
            'unit_conversion' => UnitConversion::class,
            'tax_rate' => TaxRate::class,
            'turnover_declaration' => TurnoverDeclaration::class,
            'einvoice_coverage' => EinvoiceCoverage::class,
            'einvoice_coverage_withdrawal' => EinvoiceCoverageWithdrawal::class,
            'item_category' => ItemCategory::class,
            'brand' => Brand::class,
            'item' => Item::class,
            'item_variant' => ItemVariant::class,
            'item_pack' => ItemPack::class,
            'item_barcode' => ItemBarcode::class,
            'customer_group' => CustomerGroup::class,
            'party' => Party::class,
            'price_list' => PriceList::class,
            'price_list_price' => PriceListPrice::class,
            'account_group' => AccountGroup::class,
            'account' => Account::class,
            'voucher' => Voucher::class,
            'import' => Import::class,
            'counter_shift' => CounterShift::class,
            'cleared_bill' => ClearedBill::class,
            'shift_cash_move' => ShiftCashMove::class,
            'stock_write_down' => StockWriteDown::class,
            'sales_invoice' => SalesInvoice::class,
            'sales_credit_note' => SalesCreditNote::class,
        ]);

        // Device tokens: UUIDv7 keys and the device's tenant (ADR 0022).
        Sanctum::usePersonalAccessTokenModel(DeviceToken::class);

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

        $this->configureAuthorization();
        $this->configureDeviceRateLimits();

        // Support may never be handed people, roles, devices or exports (ADR 0024).
        SupportPermissions::assertSafeConfiguration();

        // Invitation links last 1 to 168 hours (ADR 0020 amendment).
        OwnerInvitations::assertSafeConfiguration();
    }

    /**
     * The public device API (ADR 0022): sign-up codes and challenges are
     * guessed only slowly. Limits count per IP address, and per device ID
     * for challenges and tokens.
     */
    protected function configureDeviceRateLimits(): void
    {
        // Support access (ADR 0024): named, so they don't share the one
        // per-user counter that every numeric throttle:N,1 uses.
        RateLimiter::for('support-step-up', fn (Request $request): Limit => Limit::perMinute(5)->by('support-step-up:'.$request->user()?->getAuthIdentifier()));
        RateLimiter::for('support-action', fn (Request $request): Limit => Limit::perMinute(10)->by('support-action:'.$request->user()?->getAuthIdentifier()));

        // PIN sign-in (ADR 0023): on top of the per-cashier lock and the
        // per-device pause in CounterSessions.
        RateLimiter::for('counter-pin', fn (Request $request): array => [
            Limit::perMinute(30)->by('counter-pin-ip:'.$request->ip()),
        ]);

        RateLimiter::for('device-enrol', fn (Request $request): array => [
            Limit::perMinute(10)->by('enrol-minute:'.$request->ip()),
            Limit::perHour(50)->by('enrol-hour:'.$request->ip()),
            // Across all addresses: bounds guessing from many IPs at once.
            Limit::perHour(300)->by('enrol-all'),
        ]);

        // Pushed batches (ADR 0039): per address, and per device named in the
        // body (a revoked device has no token to count by).
        RateLimiter::for('sync-push', fn (Request $request): array => [
            Limit::perMinute(60)->by('sync-push-ip:'.$request->ip()),
            Limit::perMinute(30)->by('sync-push-device:'.$request->string('device_id')->limit(64, '')),
        ]);

        // Key escrow (ADR 0047 §7): a device sends a blob only when its
        // database key is new, so a few an hour is plenty. Per address, and
        // per device the guard proved (the route's throttle runs after it).
        RateLimiter::for('key-escrow', fn (Request $request): array => [
            Limit::perMinute(10)->by('key-escrow-ip:'.$request->ip()),
            Limit::perHour(10)->by('key-escrow-device:'.(($device = $request->attributes->get(AuthenticateDevice::ATTRIBUTE)) instanceof Device ? $device->id : 'none')),
        ]);

        RateLimiter::for('device-auth', fn (Request $request): array => [
            Limit::perMinute(30)->by('device-auth-ip:'.$request->ip()),
            Limit::perMinute(10)->by('device-auth-device:'.$request->string('device_id')->limit(64, '')),
        ]);
    }

    /**
     * Permission keys from the catalogue are answered here, before any
     * policy (ADR 0018): platform keys by Super Admin status, tenant keys by
     * the user's roles in the current tenant, for the model passed as the
     * first argument when there is one. A false answer is final. Other
     * abilities fall through to policies.
     */
    protected function configureAuthorization(): void
    {
        Gate::before(function (User $user, string $ability, array $arguments): ?bool {
            $catalogue = $this->app->make(PermissionCatalogue::class);

            if ($catalogue->isPlatform($ability)) {
                return $user->is_super_admin && $user->isActive();
            }

            if ($catalogue->isTenant($ability)) {
                // A Super Admin in support mode (ADR 0024): read permissions,
                // plus those of a current approved elevation. Nothing else.
                $support = $this->app->make(SupportContext::class);
                if ($support->active() && $support->isFor($user)) {
                    $permissions = $this->app->make(SupportPermissions::class);

                    return $support->allows($ability, $permissions->readable(), $permissions->writable());
                }

                return $this->app->make(TenantAccess::class)->allows($user, $ability, $arguments[0] ?? null);
            }

            return null;
        });

        // The Shifts page (ADR 0042, S5-2): approving shift closes, or working
        // shifts, held somewhere. The page then shows each branch's shifts as
        // the user may see them there.
        Gate::define('viewShifts', fn (User $user): bool => Gate::forUser($user)->any(['shifts.approve', 'shifts.own']));
    }
}
