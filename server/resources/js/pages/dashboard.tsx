import { EmptyState } from '@local-pos/ui';
import { Head, Link, usePage } from '@inertiajs/react';
import { Building2, Inbox, LayoutGrid, ServerCog } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { tk, useTrans } from '@/lib/i18n';
import { dashboard } from '@/routes';
import { select as selectTenant } from '@/routes/tenant';

type Props = {
    /** tenant: inside a business; platform: a Super Admin; choose or none: no business chosen. */
    view: 'tenant' | 'platform' | 'choose' | 'none';
};

export default function Dashboard({ view }: Props) {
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
                            title={t('Platform tools are on their way')}
                            description={t(
                                'Tenant management and system health arrive in a later release. Super Admins see tenant data only through support access.',
                            )}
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
