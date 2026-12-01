<?php

declare(strict_types=1);

namespace App\Http\Responses;

use App\Audit\RecoveryCodesShown;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Laravel\Fortify\Contracts\TwoFactorConfirmedResponse as Contract;
use Laravel\Fortify\Fortify;

/**
 * After two-factor sign-in is confirmed, the recovery codes are shown once
 * on the Security page (ADR 0017 amendment). Replaces Fortify's response.
 */
final class TwoFactorConfirmedResponse implements Contract
{
    public function __construct(private readonly RecoveryCodesShown $codes) {}

    public function toResponse($request): JsonResponse|RedirectResponse
    {
        $user = $request->user();

        if ($request->wantsJson() && ! $request->header('X-Inertia')) {
            return new JsonResponse('', 200);
        }

        if ($user instanceof User) {
            $this->codes->flash($user, $request);
        }

        return back()->with('status', Fortify::TWO_FACTOR_AUTHENTICATION_CONFIRMED);
    }
}
