import { useTrans } from '@/lib/i18n';

/** The first focusable element on every page: jump past the navigation. */
export function SkipLink() {
    const { t } = useTrans();

    return (
        <a
            href="#main-content"
            className="sr-only z-50 rounded-md bg-primary px-4 py-2 text-primary-foreground focus:not-sr-only focus:fixed focus:top-2 focus:left-2"
        >
            {t('Skip to main content')}
        </a>
    );
}
