import { Head, Link, usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { useTrans } from '@/lib/i18n';
import { dashboard } from '@/routes';

type Props = {
    /** 403, 404 or 419, as the response's own status (ErrorPage). */
    httpStatus: number;
};

/**
 * A refused or missing page, inside the app for a signed-in user (with the
 * sidebar), or on its own when the shared props aren't there: signed out,
 * or a 419 refused before the app's middleware ran.
 */
export default function ErrorPage({ httpStatus }: Props) {
    const { t } = useTrans();
    const { auth, navigation } = usePage().props;
    const insideApp = auth?.user != null && Array.isArray(navigation);

    const texts: Record<number, { title: string; message: string }> = {
        403: {
            title: t('No access'),
            message: t(
                'You don’t have access to this page. Ask an Admin if you need it.',
            ),
        },
        404: {
            title: t('Page not found'),
            message: t(
                'There’s no page at this address. It may have moved, or the link may be wrong.',
            ),
        },
        419: {
            title: t('Page expired'),
            message: t(
                'The page was open too long, so nothing was saved. Go back, reload the page and try again.',
            ),
        },
    };
    const text = texts[httpStatus] ?? texts[404];

    const content: ReactNode = (
        <>
            <Head title={text.title} />
            <div className="flex flex-1 items-center justify-center p-6">
                <section
                    aria-labelledby="error-heading"
                    className="grid max-w-md gap-4 text-center"
                >
                    <p className="text-sm text-muted-foreground tabular-nums">
                        {t('Error :code', { code: httpStatus })}
                    </p>
                    <h1 id="error-heading" className="text-2xl font-semibold">
                        {text.title}
                    </h1>
                    <p>{text.message}</p>
                    <div>
                        <Button asChild>
                            <Link href={dashboard()}>
                                {t('Go to the dashboard')}
                            </Link>
                        </Button>
                    </div>
                </section>
            </div>
        </>
    );

    if (insideApp) {
        return <AppLayout>{content}</AppLayout>;
    }

    return (
        <main className="flex min-h-svh flex-col bg-background">{content}</main>
    );
}
