<?php

declare(strict_types=1);

/*
 * Controls must have a name a screen reader can say (ADR 0019).
 * lucide-react 1.x marks icons aria-hidden, so an icon alone names nothing.
 *
 * Icon-only buttons and links are caught by the ESLint rule
 * local/no-icon-only-control (server/eslint.config.js, run in CI). These
 * pin that the rule stays on, and that "Switch business" is named on the
 * link itself, so it still has a name with the sidebar collapsed to icons.
 */

function sourceOf(string $relative): string
{
    return (string) file_get_contents(dirname(__DIR__, 2).'/'.$relative);
}

it('keeps the icon-only control rule switched on', function () {
    $config = sourceOf('eslint.config.js');

    expect($config)->toContain("'local/no-icon-only-control': 'error'")
        ->and($config)->toContain("node.source.value === 'lucide-react'");
});

it('names the Switch business link on the link itself', function () {
    $sidebar = sourceOf('resources/js/components/app-sidebar.tsx');

    expect($sidebar)->toMatch('/data-test="switch-tenant"\s+aria-label=\{t\(\s*\'Switch business \(current: :name\)\'/');
});

it('names the sidebar toggle and dialog close buttons with translated screen-reader text', function () {
    expect(sourceOf('resources/js/components/ui/sidebar.tsx'))->toContain("<span className=\"sr-only\">{t('Toggle sidebar')}</span>")
        ->and(sourceOf('resources/js/components/ui/dialog.tsx'))->toContain("<span className=\"sr-only\">{t('Close')}</span>")
        ->and(sourceOf('resources/js/components/password-input.tsx'))->toMatch("/aria-label=\\{\\s*showPassword\\s*\\?\\s*t\\('Hide password'\\)\\s*:\\s*t\\('Show password'\\)\\s*\\}/");
});
