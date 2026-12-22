import { createInertiaApp, router } from '@inertiajs/react';
import { TooltipProvider } from '@/components/ui/tooltip';
import { initializeTheme } from '@/hooks/use-appearance';
import AppLayout from '@/layouts/app-layout';
import AuthLayout from '@/layouts/auth-layout';
import SettingsLayout from '@/layouts/settings/layout';

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

void createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),
    layout: (name) => {
        switch (true) {
            case name === 'welcome':
                return null;
            // Chooses its own: the app's layout when signed in (ErrorPage).
            case name === 'error':
                return null;
            // The web counter is full screen, without the sidebar (ADR 0035).
            case name.startsWith('counter/'):
                return null;
            case name.startsWith('auth/'):
                return AuthLayout;
            case name.startsWith('settings/'):
                return [AppLayout, SettingsLayout];
            default:
                return AppLayout;
        }
    },
    strictMode: true,
    withApp(app) {
        return (
            // The toaster lives in the layouts, inside the app, so it can
            // translate its label (ADR 0019).
            <TooltipProvider delayDuration={0}>{app}</TooltipProvider>
        );
    },
    progress: {
        color: '#4B5563',
    },
});

// This will set light / dark mode on load...
initializeTheme();

// Keep <html lang> in step with the interface language, so screen readers
// and fonts switch with it (ADR 0019). `success` fires after every visit,
// including the POST and redirect of an instant language switch, which
// `navigate` alone missed; `navigate` covers back and forward.
const syncHtmlLang = (locale: unknown): void => {
    if (
        typeof locale === 'string' &&
        document.documentElement.lang !== locale
    ) {
        document.documentElement.lang = locale;
    }
};

router.on('success', (event) => syncHtmlLang(event.detail.page.props.locale));
router.on('navigate', (event) => syncHtmlLang(event.detail.page.props.locale));
