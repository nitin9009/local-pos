<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;

/**
 * Hides the suggestion to set up two-factor sign-in for 30 days (ADR 0027
 * amendment). Acts only on the signed-in user's own account.
 */
final class TwoFactorPromptController extends Controller
{
    public function __invoke(#[CurrentUser] User $user): RedirectResponse
    {
        $user->forceFill(['two_factor_prompt_dismissed_at' => now()])->save();

        return back();
    }
}
