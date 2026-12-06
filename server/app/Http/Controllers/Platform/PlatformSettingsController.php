<?php

declare(strict_types=1);

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Settings\Settings;
use App\Settings\SettingsCatalogue;
use App\Settings\SettingsService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Platform defaults (ADR 0025 §2): settings that only a Super Admin sets,
 * for every business. Behind can:platform.settings.manage.
 */
final class PlatformSettingsController extends Controller
{
    public function __construct(
        private readonly Settings $settings,
        private readonly SettingsCatalogue $catalogue,
        private readonly SettingsService $service,
    ) {}

    public function index(): Response
    {
        $settings = [];
        foreach ($this->catalogue->all() as $key => $definition) {
            if (($definition['retired'] ?? false) || ! in_array('platform', $definition['scopes'], true)) {
                continue;
            }

            $settings[] = [
                'key' => $key,
                'label' => (string) __($definition['label']),
                'type' => $definition['type'],
                'value' => $this->settings->get($key),
                'default' => $this->catalogue->cast($definition, $definition['default']),
            ];
        }

        return Inertia::render('platform/settings', ['settings' => $settings]);
    }

    public function update(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $input = $request->validate([
            'key' => ['required', 'string', 'max:100'],
            'value' => ['present'],
        ]);

        try {
            $this->service->setPlatform($user, (string) $input['key'], $input['value']);
        } catch (AuthorizationException|InvalidArgumentException $e) {
            return back()->withErrors(['settings' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Platform default saved.')]);

        return back();
    }
}
