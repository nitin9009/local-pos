<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Audit\RecoveryCodesShown;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Laravel\Fortify\Http\Controllers\RecoveryCodeController as FortifyRecoveryCodeController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Recovery codes are shown once (ADR 0017 amendment): right after two-factor
 * sign-in is confirmed, or right after they are regenerated, never fetched
 * again. Bound over Fortify's controller, so Fortify's routes can't hand
 * them out.
 */
final class RecoveryCodeController extends FortifyRecoveryCodeController
{
    /** Regenerating needs a password confirmation this recent (seconds). */
    public const CONFIRMATION_WINDOW = 300;

    /**
     * Fortify's GET /user/two-factor-recovery-codes: never answered.
     */
    public function index(Request $request): never
    {
        throw new NotFoundHttpException('Recovery codes are shown only when they are generated.');
    }

    /**
     * New codes, shown once on the page this redirects to.
     */
    public function store(Request $request, GenerateNewRecoveryCodes $generate): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->hasConfirmedTwoFactor(), 403);

        $confirmedAt = (int) $request->session()->get('auth.password_confirmed_at', 0);

        if (time() - $confirmedAt > self::CONFIRMATION_WINDOW) {
            // Confirm the password, then come back and regenerate.
            $request->session()->put('url.intended', route('security.edit'));

            return redirect()->route('password.confirm')
                ->with('status', __('Confirm your password to get new recovery codes.'));
        }

        // UserObserver audits "user.recovery_codes_regenerated".
        $generate($user);

        app(RecoveryCodesShown::class)->flash($user->refresh(), $request);

        return redirect()->route('security.edit');
    }
}
