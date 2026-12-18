<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Party;
use App\Models\User;
use App\Parties\PartyService;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Asks PartyService whether the party may be anonymised before
 * RequirePassword asks for the password, so the owner isn't made to type
 * it only to be refused for a balance (ADR 0029 §5). A refusal goes back
 * to the form, as PartiesController's own would. The service asks again,
 * under the party's lock, when it anonymises.
 */
final class CheckAnonymiseFirst
{
    public function __construct(private readonly PartyService $parties) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $party = Party::query()->find((string) $request->route('party'));

        if ($user instanceof User && $party instanceof Party) {
            try {
                $this->parties->assertMayAnonymise($user, $party);
            } catch (AuthorizationException|InvalidArgumentException $e) {
                return back()->withErrors(['party' => $e->getMessage()]);
            }
        }

        return $next($request);
    }
}
