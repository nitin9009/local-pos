<?php

namespace App\Http\Controllers\Settings;

use App\Authorization\TwoFactorRule;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireTwoFactor;
use App\Http\Requests\Settings\PasswordUpdateRequest;
use App\Http\Requests\Settings\TwoFactorAuthenticationRequest;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Features;

class SecurityController extends Controller
{
    public function __construct(private readonly TwoFactorRule $rule) {}

    /**
     * Show the user's security settings page.
     */
    public function edit(TwoFactorAuthenticationRequest $request, #[CurrentUser] User $user): Response
    {
        $props = [
            'canManageTwoFactor' => Features::canManageTwoFactorAuthentication(),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
            // Why the user was sent here, e.g. two-factor sign-in is required (RequireTwoFactor).
            'status' => $request->session()->get('status'),
        ];

        if (Features::canManageTwoFactorAuthentication()) {
            $request->ensureStateIsValid();

            $props['twoFactorEnabled'] = $user->hasEnabledTwoFactorAuthentication();
            $props['requiresConfirmation'] = Features::optionEnabled(Features::twoFactorAuthentication(), 'confirm');
            // Super Admins, and where the business requires it (ADR 0027);
            // RequireTwoFactor refuses the request too.
            $requiredBy = $this->rule->requiredBy($user);
            $props['mustKeepTwoFactor'] = $requiredBy !== null;
            $props['keepTwoFactorReason'] = $requiredBy === null ? null : RequireTwoFactor::keepReason($requiredBy);
        }

        return Inertia::render('settings/security', $props);
    }

    /**
     * Update the user's password.
     */
    public function update(PasswordUpdateRequest $request, #[CurrentUser] User $user): RedirectResponse
    {
        $user->update([
            'password' => $request->password,
        ]);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Password updated.')]);

        return back();
    }
}
