<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Middleware\SetLocale;
use App\Models\User;
use App\Support\Locales;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Switches the interface language (ADR 0019). Saved on the user when signed
 * in, and in the session either way, so the sign-in page follows it too.
 */
final class LocaleController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'locale' => ['required', 'string', Rule::in(array_keys(Locales::SUPPORTED))],
        ]);
        $locale = (string) $validated['locale'];

        $user = $request->user();
        if ($user instanceof User && $user->locale !== $locale) {
            $user->locale = $locale;
            $user->save();
        }

        $request->session()->put(SetLocale::SESSION_KEY, $locale);

        return back();
    }
}
