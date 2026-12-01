<?php

declare(strict_types=1);

namespace App\Audit;

use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Laravel\Fortify\Fortify;

/**
 * Shows a user their recovery codes once (ADR 0017 amendment): as Inertia
 * flash data, which reaches only the next page and is not kept in the
 * browser's history, so the codes are gone after navigation. The session
 * that carries them for that one request is encrypted (SESSION_ENCRYPT).
 * Each showing is audited.
 */
final class RecoveryCodesShown
{
    public const FLASH_KEY = 'recoveryCodes';

    public function __construct(private readonly PlatformAuditLogger $audit) {}

    public function flash(User $user, Request $request): void
    {
        if ($user->two_factor_recovery_codes === null) {
            return;
        }

        $codes = json_decode((string) Fortify::currentEncrypter()->decrypt($user->two_factor_recovery_codes), true);

        if (! is_array($codes) || $codes === []) {
            return;
        }

        Inertia::flash(self::FLASH_KEY, array_values(array_filter($codes, 'is_string')));

        $this->audit->record(
            'user.recovery_codes_shown',
            Actor::user($user->id),
            'user',
            $user->id,
            null,
            ['count' => count($codes)],
            RequestContext::fromRequest($request),
        );
    }
}
