<?php

declare(strict_types=1);

namespace App\Http\Controllers\Concerns;

use App\Support\FieldErrors;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use InvalidArgumentException;

/**
 * Runs a service change for a form. A refusal goes back to the form: each
 * field's reason under the field, so the form shows them all at once next
 * to their fields (FormErrors on the page); any other reason under the
 * form's own key, shown in the form's summary. Services give translated
 * reasons (ADR 0019).
 */
trait AttemptsChanges
{
    /**
     * @param  Closure(): mixed  $change
     */
    private function attemptChange(Closure $change, string $done, string $formKey): RedirectResponse
    {
        try {
            $change();
        } catch (FieldErrors $e) {
            return back()->withErrors($e->errors);
        } catch (AuthorizationException|InvalidArgumentException $e) {
            return back()->withErrors([$formKey => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $done]);

        return back();
    }
}
