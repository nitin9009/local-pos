<?php

declare(strict_types=1);

namespace App\Audit;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * The actor and request details recorded with an audit entry (ADR 0015).
 */
final class RequestContext
{
    /**
     * IP address and a shortened user agent, or null outside an HTTP request.
     *
     * @return array<string, string>|null
     */
    public static function fromRequest(?Request $request): ?array
    {
        if ($request === null || app()->runningInConsole() && ! app()->runningUnitTests()) {
            return null;
        }

        return array_filter([
            'ip' => (string) $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
        ], fn (string $value): bool => $value !== '');
    }

    /**
     * The signed-in user as the actor, or the system when nobody is signed in
     * (a console command, a queued job).
     */
    public static function actor(?User $user): Actor
    {
        return $user === null ? Actor::system() : Actor::user($user->id);
    }
}
