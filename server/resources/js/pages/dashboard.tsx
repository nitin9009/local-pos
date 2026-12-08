import { EmptyState } from '@local-pos/ui';
import { Head, Link, usePage } from '@inertiajs/react';
import { Building2, Inbox, LayoutGrid, ServerCog } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { tk, useTrans } from '@/lib/i18n';
import { dashboard } from '@/routes';
import { index as tenantsIndex } from '@/routes/platform/tenants';
import { show as setupShow } from '@/routes/setup';
import { select as selectTenant } from '@/routes/tenant';

type Props = {
    /** tenant: inside a business; platform: a Super Admin; choose or none: no business chosen. */
    view: 'tenant' | 'platform' | 'choose' | 'none';
    /** The setup wizard's progress, for those who can finish it (ADR 0025). */
    setup: { done: number; total: number } | null;
};

export default function Dashboard({ view, setup }: Props) {
    const { tenant } = usePage().props;
    const { t } = useTrans();

    return (
        <>
            <Head title={t('Dashboard')} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                {view === 'tenant' && tenant && (
                    <>
                        <h1 className="text-2xl font-semibold tracking-tight">
                            {tenant.name}
                        </h1>
                        {setup && setup.done < setup.total && (
                            <section className="grid max-w-xl gap-2 rounded-xl border p-4">
                                <h2 className="text-base font-semibold">
                                    {t('Finish setting up your business')}
                                </h2>
                                <p className="text-sm text-muted-foreground">
                                    {t(':done of :total steps done.', {
                                        done: setup.done,
                                        total: setup.total,
                                    })}
                                </p>
                                <div>
                                    <Button asChild size="sm">
                                        <Link href={setupShow()}>
                                            {t('Continue setup')}
                                        </Link>
                                    </Button>
                                </div>
                            </section>
                        )}
                        <EmptyState
                            icon={<LayoutGrid />}
                            title={t('Nothing to show yet')}
                            description={t(
                                'Sales, stock and accounts will appear here once billing and masters are set up.',
                            )}
                        />
                    </>
                )}

                {view === 'platform' && (
                    <>
                        <h1 className="text-2xl font-semibold tracking-tight">
                            {t('Platform administration')}
                        </h1>
                        <EmptyState
                            icon={<ServerCog />}
                            title={t('Businesses')}
                            description={t(
                                'Invite the owner of a new business, see each business’s status, and ask for support access on the Tenants page. Super Admins see a business’s data only through support access. System health arrives in a later release.',
                            )}
                            action={
                                <Button asChild>
                                    <Link href={tenantsIndex()}>
                                        {t('Go to Tenants')}
                                    </Link>
                                </Button>
                            }
                        />
                    </>
                )}

                {view === 'choose' && (
                    <EmptyState
                        icon={<Building2 />}
                        title={t('Choose a business')}
                        description={t(
                            'You belong to more than one business. Choose the one to work in.',
                        )}
                        action={
                            <Button asChild>
                                <Link href={selectTenant()}>
                                    {t('Choose a business')}
                                </Link>
                            </Button>
                        }
                    />
                )}

                {view === 'none' && (
                    <EmptyState
                        icon={<Inbox />}
                        title={t('You don’t belong to a business yet')}
                        description={t(
                            'Ask the owner of your business to invite you. Once you accept, it appears here.',
                        )}
                    />
                )}
            </div>
        </>
    );
}

Dashboard.layout = {
    breadcrumbs: [
        {
            title: tk('Dashboard'),
            href: dashboard(),
        },
    ],
};
