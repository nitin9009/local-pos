import { EmptyState } from '@local-pos/ui';
import { Form, Head, Link } from '@inertiajs/react';
import { Building2 } from 'lucide-react';
import FormErrors from '@/components/form-errors';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import {
    InvitationStatus,
    InvitationWhen,
} from '@/components/invitation-status';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { tk, useTrans } from '@/lib/i18n';
import { resend, revoke, store } from '@/routes/platform/invitations';
import { show as supportShow } from '@/routes/platform/support';
import { index as tenantsIndex } from '@/routes/platform/tenants';
import { formatTime } from '@/lib/dates';

type Props = {
    tenants: {
        id: string;
        name: string;
        status: string;
        created_at: string | null;
        // From the platform audit chain (ADR 0024).
        support: { status: 'pending' | 'active'; until: string } | null;
        // Whether the owner uses two-factor sign-in; null when no owner is noted (ADR 0027).
        owner_two_factor: boolean | null;
    }[];
    invitations: {
        id: string;
        business_name: string;
        email: string;
        status: string;
        open: boolean;
        expires_at: string | null;
        accepted_at: string | null;
        revoked_at: string | null;
        send_count: number;
    }[];
    validHours: number;
};

const tenantStatus: Record<string, string> = {
    active: tk('Active'),
    suspended: tk('Suspended'),
};

/**
 * Businesses and invitations to own a new one (ADR 0012, ADR 0020).
 * Super Admins see names and status here, never a business's data.
 */
export default function PlatformTenants({
    tenants,
    invitations,
    validHours,
}: Props) {
    const { t, locale } = useTrans();
    const time = (iso: string) => formatTime(iso, locale);

    return (
        <>
            <Head title={t('Tenants')} />
            <div className="flex flex-1 flex-col gap-8 p-4 md:p-6">
                <Heading
                    title={t('Tenants')}
                    description={t(
                        'Businesses on the platform. A new business is created when its owner accepts the invitation.',
                    )}
                />

                <section
                    aria-labelledby="invite-heading"
                    className="max-w-xl space-y-4"
                >
                    <h2 id="invite-heading" className="text-base font-semibold">
                        {t('Invite a new business')}
                    </h2>
                    <Form
                        noValidate
                        {...store.form()}
                        resetOnSuccess
                        className="grid gap-4"
                    >
                        {({ processing, errors }) => (
                            <>
                                <FormErrors />
                                <div className="grid gap-2">
                                    <Label htmlFor="business_name">
                                        {t('Business name')}
                                    </Label>
                                    <Input
                                        id="business_name"
                                        name="business_name"
                                        required
                                        maxLength={150}
                                    />
                                    <InputError
                                        id="business_name-error"
                                        message={errors.business_name}
                                    />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="owner_email">
                                        {t('Owner’s email address')}
                                    </Label>
                                    <Input
                                        id="owner_email"
                                        name="email"
                                        type="email"
                                        required
                                        autoComplete="off"
                                    />
                                    <InputError
                                        id="owner_email-error"
                                        message={errors.email}
                                    />
                                </div>
                                <p className="text-sm text-muted-foreground">
                                    {t(
                                        'The link works once and expires in :hours hours.',
                                        { hours: validHours },
                                    )}
                                </p>
                                <div>
                                    <Button type="submit" disabled={processing}>
                                        {t('Send invitation')}
                                    </Button>
                                </div>
                            </>
                        )}
                    </Form>
                </section>

                <section
                    aria-labelledby="invitations-heading"
                    className="space-y-4"
                >
                    <h2
                        id="invitations-heading"
                        className="text-base font-semibold"
                    >
                        {t('Owner invitations')}
                    </h2>
                    {invitations.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            {t('No invitations yet.')}
                        </p>
                    ) : (
                        <div className="overflow-x-auto rounded-lg border">
                            <table className="w-full text-left text-sm">
                                <thead className="bg-muted text-muted-foreground">
                                    <tr>
                                        <th
                                            scope="col"
                                            className="px-3 py-2 font-medium"
                                        >
                                            {t('Business name')}
                                        </th>
                                        <th
                                            scope="col"
                                            className="px-3 py-2 font-medium"
                                        >
                                            {t('Email')}
                                        </th>
                                        <th
                                            scope="col"
                                            className="px-3 py-2 font-medium"
                                        >
                                            {t('Status')}
                                        </th>
                                        <th
                                            scope="col"
                                            className="px-3 py-2 font-medium"
                                        >
                                            {t('Status date')}
                                        </th>
                                        <th
                                            scope="col"
                                            className="px-3 py-2 font-medium"
                                        >
                                            <span className="sr-only">
                                                {t('Actions')}
                                            </span>
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {invitations.map((invitation) => (
                                        <tr
                                            key={invitation.id}
                                            className="border-t"
                                        >
                                            <td className="px-3 py-2">
                                                {invitation.business_name}
                                            </td>
                                            <td className="px-3 py-2">
                                                {invitation.email}
                                            </td>
                                            <td className="px-3 py-2">
                                                <InvitationStatus
                                                    status={invitation.status}
                                                />
                                            </td>
                                            <td className="px-3 py-2">
                                                <InvitationWhen
                                                    invitation={invitation}
                                                />
                                            </td>
                                            <td className="px-3 py-2">
                                                {invitation.open && (
                                                    <div className="flex gap-2">
                                                        <Form
                                                            noValidate
                                                            {...resend.form(
                                                                invitation.id,
                                                            )}
                                                            options={{
                                                                preserveScroll: true,
                                                            }}
                                                        >
                                                            {({
                                                                processing,
                                                            }) => (
                                                                <>
                                                                    <FormErrors />
                                                                    <Button
                                                                        type="submit"
                                                                        size="sm"
                                                                        variant="outline"
                                                                        disabled={
                                                                            processing
                                                                        }
                                                                        aria-label={t(
                                                                            'Send again to :email',
                                                                            {
                                                                                email: invitation.email,
                                                                            },
                                                                        )}
                                                                    >
                                                                        {t(
                                                                            'Send again',
                                                                        )}
                                                                    </Button>
                                                                </>
                                                            )}
                                                        </Form>
                                                        <Form
                                                            noValidate
                                                            {...revoke.form(
                                                                invitation.id,
                                                            )}
                                                            options={{
                                                                preserveScroll: true,
                                                            }}
                                                        >
                                                            {({
                                                                processing,
                                                            }) => (
                                                                <>
                                                                    <FormErrors />
                                                                    <Button
                                                                        type="submit"
                                                                        size="sm"
                                                                        variant="destructive"
                                                                        disabled={
                                                                            processing
                                                                        }
                                                                        aria-label={t(
                                                                            'Revoke the invitation for :email',
                                                                            {
                                                                                email: invitation.email,
                                                                            },
                                                                        )}
                                                                    >
                                                                        {t(
                                                                            'Revoke',
                                                                        )}
                                                                    </Button>
                                                                </>
                                                            )}
                                                        </Form>
                                                    </div>
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>

                <section
                    aria-labelledby="tenants-heading"
                    className="space-y-4"
                >
                    <h2
                        id="tenants-heading"
                        className="text-base font-semibold"
                    >
                        {t('Businesses')}
                    </h2>
                    {tenants.length === 0 ? (
                        <EmptyState
                            icon={<Building2 />}
                            title={t('No businesses yet')}
                            description={t(
                                'Invite an owner above. Their business appears here once they accept.',
                            )}
                        />
                    ) : (
                        <ul className="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                            {tenants.map((tenant) => (
                                <li
                                    key={tenant.id}
                                    className="flex items-center justify-between gap-3 rounded-lg border p-3 text-sm"
                                >
                                    <span className="font-medium">
                                        {tenant.name}
                                    </span>
                                    <span className="flex flex-wrap items-center justify-end gap-x-3 gap-y-1">
                                        <span className="text-muted-foreground">
                                            {t(
                                                tenantStatus[tenant.status] ??
                                                    tenant.status,
                                            )}
                                        </span>
                                        <span className="text-muted-foreground">
                                            {tenant.owner_two_factor === null
                                                ? t(
                                                      'Owner two-factor: not known',
                                                  )
                                                : tenant.owner_two_factor
                                                  ? t('Owner two-factor: Yes')
                                                  : t('Owner two-factor: No')}
                                        </span>
                                        {tenant.support && (
                                            <span className="text-muted-foreground">
                                                {tenant.support.status ===
                                                'active'
                                                    ? t(
                                                          'Support active until :time',
                                                          {
                                                              time: time(
                                                                  tenant.support
                                                                      .until,
                                                              ),
                                                          },
                                                      )
                                                    : t(
                                                          'Support request pending',
                                                      )}
                                            </span>
                                        )}
                                        <Link
                                            href={supportShow(tenant.id)}
                                            className="underline underline-offset-4"
                                            aria-label={t(
                                                'Support access to :name',
                                                { name: tenant.name },
                                            )}
                                        >
                                            {t('Support')}
                                        </Link>
                                    </span>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            </div>
        </>
    );
}

PlatformTenants.layout = {
    breadcrumbs: [
        {
            title: tk('Tenants'),
            href: tenantsIndex(),
        },
    ],
};
