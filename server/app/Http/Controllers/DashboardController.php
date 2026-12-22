<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Counter\WebCounters;
use App\Http\Controllers\Settings\SetupController;
use App\Models\User;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use App\Tenancy\UserTenants;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The landing page after sign-in. Inside a tenant it is the Admin shell's
 * home; a Super Admin outside a tenant sees the platform shell; anyone else
 * is asked to choose a business, or told they belong to none yet.
 *
 * Someone whose only rights are the counter's, a Cashier, goes straight to
 * the web counter (ADR 0035 §6).
 */
final class DashboardController extends Controller
{
    public function __invoke(#[CurrentUser] User $user, TenantContext $tenants, UserTenants $userTenants, Settings $settings, WebCounters $webCounters): Response|RedirectResponse
    {
        $inTenant = $tenants->isInitialized();

        if ($inTenant && $webCounters->onlyBills($user)) {
            return redirect()->route('counter.show');
        }

        return Inertia::render('dashboard', [
            // The setup wizard's prompt, for those who can finish it (ADR 0025).
            'setup' => $inTenant && Gate::forUser($user)->allows('settings.manage') ? SetupController::progress($settings) : null,
            'view' => match (true) {
                $inTenant => 'tenant',
                $user->is_super_admin => 'platform',
                $userTenants->forSignedInUser($user) !== [] => 'choose',
                default => 'none',
            },
        ]);
    }
}
