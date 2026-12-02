<?php

declare(strict_types=1);

namespace App\SupportAccess;

use App\Audit\Actor;
use App\Audit\PlatformAuditLogger;
use App\Models\User;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Http\Request;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Throwable;

/**
 * Step-up for support access (ADR 0024 §2): the Super Admin's password and
 * a current TOTP code, valid for 5 minutes. Entering a business and asking
 * for write access each need a fresh one. Fortify's provider refuses a code
 * already used. What was typed is never recorded.
 */
final readonly class StepUp
{
    public const SESSION_KEY = 'support.stepped_up_at';

    public function __construct(
        private Hasher $hasher,
        private TwoFactorAuthenticationProvider $totp,
        private PlatformAuditLogger $audit,
    ) {}

    public function attempt(Request $request, User $user, string $password, string $code): bool
    {
        $ok = $user->hasConfirmedTwoFactor()
            && $this->hasher->check($password, $user->password)
            && $this->codeMatches($user, $code);

        $this->audit->record($ok ? 'support.stepped_up' : 'support.step_up_failed', Actor::user($user->id), 'user', $user->id);

        if ($ok) {
            $request->session()->put(self::SESSION_KEY, time());
        }

        return $ok;
    }

    public static function isFresh(Request $request): bool
    {
        $at = (int) $request->session()->get(self::SESSION_KEY, 0);

        return $at > 0 && time() - $at <= (int) config('support.step_up_seconds', 300);
    }

    /** Used up once acted on: each action needs its own step-up. */
    public static function consume(Request $request): void
    {
        $request->session()->forget(self::SESSION_KEY);
    }

    private function codeMatches(User $user, string $code): bool
    {
        try {
            $secret = Fortify::currentEncrypter()->decrypt((string) $user->two_factor_secret);
        } catch (Throwable) {
            return false;
        }

        return $this->totp->verify(is_string($secret) ? $secret : '', $code);
    }
}
