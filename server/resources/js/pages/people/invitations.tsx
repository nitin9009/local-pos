import { EmptyState } from '@local-pos/ui';
import { Form, Head, usePage } from '@inertiajs/react';
import { Mail } from 'lucide-react';
import { useState } from 'react';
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
import {
    index as invitationsIndex,
    resend,
    revoke,
    store,
} from '@/routes/people/invitations';

type Role = {
    id: string;
    name: string;
    scope_type: 'tenant' | 'company' | 'branch' | 'counter';
};

type Props = {
    roles: Role[];
    companies: { id: string; name: string }[];
    branches: { id: string; name: string; company_id: string }[];
    invitations: {
        id: string;
        email: string;
        role: string;
        where: string | null;
        status: string;
        open: boolean;
        expires_at: string | null;
        accepted_at: string | null;
        revoked_at: string | null;
    }[];
    validHours: number;
};

const selectClass =
    'h-9 w-full rounded-md border border-input bg-background px-3 text-sm focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none';

/**
 * Invite people into the business with one role (ADR 0020). The server
 * checks each invitation like giving the role: only below your level, and
 * only where you manage users.
 */
export default function PeopleInvitations({
    roles,
    companies,
    branches,
    invitations,
    validHours,
}: Props) {
    const { t } = useTrans();
    const { tenant } = usePage().props;
    const [roleId, setRoleId] = useState(roles[0]?.id ?? '');
    const scopeType = roles.find((role) => role.id === roleId)?.scope_type;

    return (
        <>
            <Head title={t('Invitations')} />
            <div className="flex flex-1 flex-col gap-8 p-4 md:p-6">
                <Heading
                    title={t('Invitations')}
                    description={t('Invite people to :business.', {
                        business: tenant?.name ?? '',
                    })}
                />

                <section
                    aria-labelledby="invite-heading"
                    className="max-w-xl space-y-4"
                >
                    <h2 id="invite-heading" className="text-base font-semibold">
                        {t('Invite someone')}
                    </h2>
                    {roles.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            {t('There is no role you can give.')}
                        </p>
                    ) : (
                        <Form
                            noValidate
                            {...store.form()}
                            resetOnSuccess={['email']}
                            className="grid gap-4"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <FormErrors />
                                    <div className="grid gap-2">
                                        <Label htmlFor="email">
                                            {t('Email address')}
                                        </Label>
                                        <Input
                                            id="email"
                                            name="email"
                                            type="email"
                                            required
                                            autoComplete="off"
                                        />
                                        <InputError
                                            id="email-error"
                                            message={errors.email}
                                        />
                                    </div>

                                    <div className="grid gap-2">
                                        <Label htmlFor="role_id">
                                            {t('Role')}
                                        </Label>
                                        <select
                                            id="role_id"
                                            name="role_id"
                                            className={selectClass}
                                            value={roleId}
                                            onChange={(event) =>
                                                setRoleId(event.target.value)
                                            }
                                        >
                                            {roles.map((role) => (
                                                <option
                                                    key={role.id}
                                                    value={role.id}
                                                >
                                                    {role.name}
                                                </option>
                                            ))}
                                        </select>
                                        <InputError
                                            id="role_id-error"
                                            message={errors.role_id}
                                        />
                                    </div>

                                    {scopeType === 'company' && (
                                        <div className="grid gap-2">
                                            <Label htmlFor="company_id">
                                                {t('Company')}
                                            </Label>
                                            <select
                                                id="company_id"
                                                name="company_id"
                                                required
                                                className={selectClass}
                                            >
                                                {companies.map((company) => (
                                                    <option
                                                        key={company.id}
                                                        value={company.id}
                                                    >
                                                        {company.name}
                                                    </option>
                                                ))}
                                            </select>
                                            <InputError
                                                id="company_id-error"
                                                message={errors.company_id}
                                            />
                                        </div>
                                    )}

                                    {(scopeType === 'branch' ||
                                        scopeType === 'counter') && (
                                        <div className="grid gap-2">
                                            <Label htmlFor="branch_id">
                                                {t('Branch')}
                                            </Label>
                                            <select
                                                id="branch_id"
                                                name="branch_id"
                                                required
                                                className={selectClass}
                                            >
                                                {branches.map((branch) => (
                                                    <option
                                                        key={branch.id}
                                                        value={branch.id}
                                                    >
                                                        {branch.name}
                                                    </option>
                                                ))}
                                            </select>
                                            <InputError
                                                id="branch_id-error"
                                                message={errors.branch_id}
                                            />
                                        </div>
                                    )}

                                    <p className="text-sm text-muted-foreground">
                                        {t(
                                            'The link works once and expires in :hours hours.',
                                            { hours: validHours },
                                        )}
                                    </p>
                                    <div>
                                        <Button
                                            type="submit"
                                            disabled={processing}
                                        >
                                            {t('Send invitation')}
                                        </Button>
                                    </div>
                                </>
                            )}
                        </Form>
                    )}
                </section>

                <section aria-labelledby="sent-heading" className="space-y-4">
                    <h2 id="sent-heading" className="text-base font-semibold">
                        {t('Sent invitations')}
                    </h2>
                    {invitations.length === 0 ? (
                        <EmptyState
                            icon={<Mail />}
                            title={t('No invitations yet')}
                            description={t(
                                'People you invite appear here until they accept.',
                            )}
                        />
                    ) : (
                        <div className="overflow-x-auto rounded-lg border">
                            <table className="w-full text-left text-sm">
                                <thead className="bg-muted text-muted-foreground">
                                    <tr>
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
                                            {t('Role')}
                                        </th>
                                        <th
                                            scope="col"
                                            className="px-3 py-2 font-medium"
                                        >
                                            {t('Where')}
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
                                                {invitation.email}
                                            </td>
                                            <td className="px-3 py-2">
                                                {invitation.role}
                                            </td>
                                            <td className="px-3 py-2">
                                                {invitation.where ??
                                                    t('Whole business')}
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
            </div>
        </>
    );
}

PeopleInvitations.layout = {
    breadcrumbs: [
        {
            title: tk('Invitations'),
            href: invitationsIndex(),
        },
    ],
};
