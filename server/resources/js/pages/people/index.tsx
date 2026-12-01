import { EmptyState } from '@local-pos/ui';
import { Form, Head, usePage } from '@inertiajs/react';
import { Users } from 'lucide-react';
import { useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { tk, useTrans } from '@/lib/i18n';
import { deactivate, index as peopleIndex, reactivate } from '@/routes/people';
import { assign, remove } from '@/routes/people/roles';

type Member = {
    id: string;
    name: string;
    email: string;
    is_you: boolean;
    is_owner: boolean;
    active: boolean;
    roles: { id: string; role: string; where: string | null }[];
    can_manage: boolean;
};

type Role = {
    id: string;
    name: string;
    scope_type: 'tenant' | 'company' | 'branch';
};

type Props = {
    members: Member[];
    roles: Role[];
    companies: { id: string; name: string }[];
    branches: { id: string; name: string }[];
    canManage: boolean;
};

const selectClass =
    'h-9 w-full rounded-md border border-input bg-background px-3 text-sm focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none';

/**
 * People in the business, their roles and where they apply (ADR 0018).
 * Controls appear only where the server says you may manage that person;
 * the server checks again on every change.
 */
export default function PeopleIndex({
    members,
    roles,
    companies,
    branches,
    canManage,
}: Props) {
    const { t } = useTrans();
    const { errors } = usePage().props as { errors?: Record<string, string> };

    return (
        <>
            <Head title={t('People')} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <Heading
                    title={t('People')}
                    description={t(
                        'Who works in this business, their roles, and where each role applies.',
                    )}
                />

                {errors?.people && (
                    <p
                        role="alert"
                        className="rounded-md border border-destructive-foreground/40 px-4 py-3 text-sm text-destructive-foreground"
                    >
                        {errors.people}
                    </p>
                )}

                {members.length === 0 ? (
                    <EmptyState
                        icon={<Users />}
                        title={t('No one here yet')}
                        description={t(
                            'Invite people from Invitations. They appear here once they accept.',
                        )}
                    />
                ) : (
                    <ul className="grid gap-4">
                        {members.map((member) => (
                            <MemberCard
                                key={member.id}
                                member={member}
                                roles={roles}
                                companies={companies}
                                branches={branches}
                                canManage={canManage}
                            />
                        ))}
                    </ul>
                )}
            </div>
        </>
    );
}

function MemberCard({
    member,
    roles,
    companies,
    branches,
    canManage,
}: {
    member: Member;
    roles: Role[];
    companies: Props['companies'];
    branches: Props['branches'];
    canManage: boolean;
}) {
    const { t } = useTrans();
    const [roleId, setRoleId] = useState(roles[0]?.id ?? '');
    const scopeType = roles.find((role) => role.id === roleId)?.scope_type;
    const manage = canManage && member.can_manage;

    return (
        <li className="flex flex-col gap-3 rounded-xl border p-4">
            <div className="flex flex-wrap items-center gap-2">
                <h2 className="text-base font-semibold">{member.name}</h2>
                <span className="text-sm text-muted-foreground">
                    {member.email}
                </span>
                {member.is_you && <Badge variant="outline">{t('You')}</Badge>}
                {member.is_owner && (
                    <Badge variant="secondary">{t('Owner')}</Badge>
                )}
                {!member.active && (
                    <Badge variant="secondary">{t('No access')}</Badge>
                )}
            </div>

            {member.roles.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    {t('No roles yet.')}
                </p>
            ) : (
                <ul aria-label={t('Roles')} className="flex flex-wrap gap-2">
                    {member.roles.map((assignment) => (
                        <li
                            key={assignment.id}
                            className="flex items-center gap-2 rounded-md border px-2 py-1 text-sm"
                        >
                            <span>
                                {assignment.where
                                    ? t(':role at :where', {
                                          role: assignment.role,
                                          where: assignment.where,
                                      })
                                    : assignment.role}
                            </span>
                            {manage && (
                                <Form
                                    {...remove.form({
                                        membership: member.id,
                                        assignment: assignment.id,
                                    })}
                                    options={{ preserveScroll: true }}
                                >
                                    {({ processing }) => (
                                        <Button
                                            type="submit"
                                            size="sm"
                                            variant="ghost"
                                            disabled={processing}
                                            aria-label={t(
                                                'Remove :role from :name',
                                                {
                                                    role: assignment.role,
                                                    name: member.name,
                                                },
                                            )}
                                        >
                                            {t('Remove')}
                                        </Button>
                                    )}
                                </Form>
                            )}
                        </li>
                    ))}
                </ul>
            )}

            {manage && (
                <div className="grid gap-4 md:grid-cols-2">
                    {member.active && roles.length > 0 && (
                        <Form
                            {...assign.form(member.id)}
                            options={{ preserveScroll: true }}
                            className="grid gap-2"
                        >
                            {({ processing, errors }) => (
                                <fieldset className="grid gap-2">
                                    <legend className="text-sm font-medium">
                                        {t('Give a role')}
                                    </legend>
                                    <Label
                                        htmlFor={`role-${member.id}`}
                                        className="sr-only"
                                    >
                                        {t('Role')}
                                    </Label>
                                    <select
                                        id={`role-${member.id}`}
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
                                    {scopeType === 'company' && (
                                        <>
                                            <Label
                                                htmlFor={`company-${member.id}`}
                                            >
                                                {t('Company')}
                                            </Label>
                                            <select
                                                id={`company-${member.id}`}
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
                                        </>
                                    )}
                                    {scopeType === 'branch' && (
                                        <>
                                            <Label
                                                htmlFor={`branch-${member.id}`}
                                            >
                                                {t('Branch')}
                                            </Label>
                                            <select
                                                id={`branch-${member.id}`}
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
                                        </>
                                    )}
                                    <InputError message={errors.role_id} />
                                    <div>
                                        <Button
                                            type="submit"
                                            size="sm"
                                            disabled={processing}
                                        >
                                            {t('Give role')}
                                        </Button>
                                    </div>
                                </fieldset>
                            )}
                        </Form>
                    )}

                    <Form
                        {...(member.active
                            ? deactivate.form(member.id)
                            : reactivate.form(member.id))}
                        options={{ preserveScroll: true }}
                        resetOnSuccess
                        className="grid gap-2"
                    >
                        {({ processing, errors }) => (
                            <fieldset className="grid gap-2">
                                <legend className="text-sm font-medium">
                                    {member.active
                                        ? t('Remove access')
                                        : t('Restore access')}
                                </legend>
                                <Label htmlFor={`reason-${member.id}`}>
                                    {t('Reason (kept in the audit log)')}
                                </Label>
                                <Input
                                    id={`reason-${member.id}`}
                                    name="reason"
                                    required
                                    maxLength={500}
                                />
                                <InputError message={errors.reason} />
                                <div>
                                    <Button
                                        type="submit"
                                        size="sm"
                                        variant={
                                            member.active
                                                ? 'destructive'
                                                : 'secondary'
                                        }
                                        disabled={processing}
                                    >
                                        {member.active
                                            ? t('Remove access')
                                            : t('Restore access')}
                                    </Button>
                                </div>
                            </fieldset>
                        )}
                    </Form>
                </div>
            )}
        </li>
    );
}

PeopleIndex.layout = {
    breadcrumbs: [
        {
            title: tk('People'),
            href: peopleIndex(),
        },
    ],
};
