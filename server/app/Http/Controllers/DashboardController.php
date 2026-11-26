<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Tenancy\TenantContext;
use App\Tenancy\UserTenants;
use Illuminate\Container\Attributes\CurrentUser;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The landing page after sign-in. Inside a tenant it is the Admin shell's
 * home; a Super Admin outside a tenant sees the platform shell; anyone else
 * is asked to choose a business, or told they belong to none yet.
 */
final class DashboardController extends Controller
{
    public function __invoke(#[CurrentUser] User $user, TenantContext $tenants, UserTenants $userTenants): Response
    {
        $inTenant = $tenants->isInitialized();

        return Inertia::render('dashboard', [
            'view' => match (true) {
                $inTenant => 'tenant',
                $user->is_super_admin => 'platform',
                $userTenants->forSignedInUser($user) !== [] => 'choose',
                default => 'none',
            },
        ]);
    }
}
