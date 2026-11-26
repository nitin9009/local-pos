import { Head, Link, usePage } from '@inertiajs/react';
import AppLogoIcon from '@/components/app-logo-icon';
import { LanguageSwitcher } from '@/components/language-switcher';
import { Button } from '@/components/ui/button';
import { useTrans } from '@/lib/i18n';
import { dashboard, login } from '@/routes';

/**
 * The public front page: the product name and a way in. Tenants are
 * invite-only (ADR 0012), so there is no sign-up.
 */
export default function Welcome() {
    const { auth, name } = usePage().props;
    const { t } = useTrans();

    return (
        <>
            <Head title={t('Welcome')} />
            <div className="flex min-h-svh flex-col items-center justify-center gap-10 bg-background p-6 text-foreground">
                <main className="flex max-w-md flex-col items-center gap-6 text-center">
                    <AppLogoIcon
                        className="size-12 fill-current"
                        aria-hidden="true"
                    />
                    <h1 className="text-3xl font-semibold tracking-tight">
                        {name}
                    </h1>
                    <p className="text-muted-foreground">
                        {t(
                            'Billing, stock and accounts for Indian retailers, with GST built in.',
                        )}
                    </p>
                    <Button asChild size="lg">
                        {auth.user ? (
                            <Link href={dashboard()}>
                                {t('Open dashboard')}
                            </Link>
                        ) : (
                            <Link href={login()}>{t('Log in')}</Link>
                        )}
                    </Button>
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'Accounts are by invitation. Ask your business owner for one.',
                        )}
                    </p>
                </main>
                <LanguageSwitcher />
            </div>
        </>
    );
}
