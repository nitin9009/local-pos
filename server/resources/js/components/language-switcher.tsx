import { router, usePage } from '@inertiajs/react';
import { Languages } from 'lucide-react';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { update as updateLocale } from '@/routes/locale';

/**
 * English / हिन्दी. Saved on the user when signed in, and in the session
 * either way, so the sign-in pages follow it (ADR 0019). Each language is
 * shown in its own script, so anyone can find theirs.
 */
export function LanguageSwitcher({ className }: { className?: string }) {
    const { locale, locales } = usePage().props;
    const { t } = useTrans();

    return (
        <div
            role="group"
            aria-label={t('Language')}
            className={cn(
                'inline-flex items-center gap-1 rounded-lg bg-muted p-1',
                className,
            )}
        >
            <Languages
                className="mx-1 size-4 text-muted-foreground"
                aria-hidden
            />
            {Object.entries(locales).map(([code, name]) => (
                <button
                    key={code}
                    type="button"
                    lang={code}
                    aria-pressed={locale === code}
                    onClick={() =>
                        locale !== code &&
                        router.post(
                            updateLocale().url,
                            { locale: code },
                            { preserveScroll: true },
                        )
                    }
                    className={cn(
                        'rounded-md px-3 py-1 text-sm transition-colors',
                        locale === code
                            ? 'bg-background font-medium text-foreground shadow-xs'
                            : 'text-muted-foreground hover:text-foreground',
                    )}
                >
                    {name}
                </button>
            ))}
        </div>
    );
}
