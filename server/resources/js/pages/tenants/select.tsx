import { EmptyState } from '@local-pos/ui';
import { Form, Head } from '@inertiajs/react';
import { Building2, Check, Inbox } from 'lucide-react';
import FormErrors from '@/components/form-errors';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { tk, useTrans } from '@/lib/i18n';
import { select, switchMethod } from '@/routes/tenant';
import type { Tenant } from '@/types';

type Props = {
    tenants: Tenant[];
    currentTenantId: string | null;
};

/**
 * The tenant picker (ADR 0019): only the signed-in user's own active
 * memberships, from public.platform_user_tenants().
 */
export default function SelectTenant({ tenants, currentTenantId }: Props) {
    const { t } = useTrans();

    return (
        <>
            <Head title={t('Choose a business')} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <Heading
                    title={t('Choose a business')}
                    description={t(
                        'The businesses you belong to. Your roles and permissions are different in each.',
                    )}
                />

                {tenants.length === 0 ? (
                    <EmptyState
                        icon={<Inbox />}
                        title={t('You don’t belong to a business yet')}
                        description={t(
                            'Ask the owner of your business to invite you. Once you accept, it appears here.',
                        )}
                    />
                ) : (
                    <ul className="grid max-w-xl gap-3">
                        {tenants.map((tenant) => {
                            const isCurrent = tenant.id === currentTenantId;

                            return (
                                <li key={tenant.id}>
                                    <Form
                                        noValidate
                                        {...switchMethod.form(tenant.id)}
                                        className="flex items-center justify-between gap-4 rounded-lg border p-4"
                                    >
                                        {({ processing }) => (
                                            <>
                                                <FormErrors />
                                                <span className="flex items-center gap-3 font-medium">
                                                    <Building2
                                                        className="size-5 text-muted-foreground"
                                                        aria-hidden
                                                    />
                                                    {tenant.name}
                                                </span>
                                                {isCurrent ? (
                                                    <span className="flex items-center gap-1 text-sm text-muted-foreground">
                                                        <Check
                                                            className="size-4"
                                                            aria-hidden
                                                        />
                                                        {t('Current')}
                                                    </span>
                                                ) : (
                                                    <Button
                                                        type="submit"
                                                        size="sm"
                                                        disabled={processing}
                                                        aria-label={t(
                                                            'Open :name',
                                                            {
                                                                name: tenant.name,
                                                            },
                                                        )}
                                                    >
                                                        {t('Open')}
                                                    </Button>
                                                )}
                                            </>
                                        )}
                                    </Form>
                                </li>
                            );
                        })}
                    </ul>
                )}
            </div>
        </>
    );
}

SelectTenant.layout = {
    breadcrumbs: [
        {
            title: tk('Choose a business'),
            href: select(),
        },
    ],
};
