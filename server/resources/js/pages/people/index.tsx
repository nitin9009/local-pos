import { EmptyState } from '@local-pos/ui';
import { Form, Head, usePage } from '@inertiajs/react';
import { Users } from 'lucide-react';
import { useState } from 'react';
import FormErrors from '@/components/form-errors';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { tk, useTrans } from '@/lib/i18n';
import { deactivate, index as peopleIndex, reactivate } from '@/routes/people';
import { issue as issuePin, unlock as unlockPin } from '@/routes/people/pin';
import { resetAll as resetAllPins } from '@/routes/people/pins';
import { assign, remove } from '@/routes/people/roles';
import { formatDateTime } from '@/lib/dates';

type Member = {
    id: string;
    name: string;
    email: string;
    is_you: boolean;
    is_owner: boolean;
    active: boolean;
    roles: { id: string; role: string; where: string | null }[];
    can_manage: boolean;
    pin: PinState | null;
};

type PinState = {
    state: 'none' | 'set' | 'temporary' | 'expired' | 'locked';
    locked_until: string | null;
    expires_at: string | null;
};

type Role = {
    id: string;
    name: string;
    scope_type: 'tenant' | 'company' | 'branch' | 'counter';
};

type Counter = { id: string; name: string; branch_id: string };

type TemporaryPin = { name: string; pin: string };

type Props = {
    members: Member[];
    roles: Role[];
    companies: { id: string; name: string }[];
    branches: { id: string; name: string }[];
    counters: Counter[];
    canManage: boolean;
    canResetAllPins: boolean;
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
    counters,
    canManage,
    canResetAllPins,
}: Props) {
    const { t } = useTrans();
    const page = usePage();
    const temporaryPins = Array.isArray(page.flash?.temporaryPins)
        ? (page.flash.temporaryPins as TemporaryPin[])
        : [];
    const hasCashiers = members.some((member) => member.pin !== null);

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

                {temporaryPins.length > 0 && (
                    <TemporaryPins pins={temporaryPins} />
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
                                counters={counters}
                                canManage={canManage}
                            />
                        ))}
                    </ul>
                )}

                {canResetAllPins && hasCashiers && <ResetAllPins />}
            </div>
        </>
    );
}

function MemberCard({
    member,
    roles,
    companies,
    branches,
    counters,
    canManage,
}: {
    member: Member;
    roles: Role[];
    companies: Props['companies'];
    branches: Props['branches'];
    counters: Counter[];
    canManage: boolean;
}) {
    const { t } = useTrans();
    const [roleId, setRoleId] = useState(roles[0]?.id ?? '');
    const [branchId, setBranchId] = useState(branches[0]?.id ?? '');
    const branchCounters = counters.filter(
        (counter) => counter.branch_id === branchId,
    );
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
                            className="flex flex-wrap items-center gap-2 rounded-md border px-2 py-1 text-sm"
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
                                    noValidate
                                    {...remove.form({
                                        membership: member.id,
                                        assignment: assignment.id,
                                    })}
                                    options={{ preserveScroll: true }}
                                >
                                    {({ processing }) => (
                                        <>
                                            <FormErrors />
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
                                        </>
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
                            noValidate
                            {...assign.form(member.id)}
                            options={{ preserveScroll: true }}
                            className="grid gap-2"
                        >
                            {({ processing, errors }) => (
                                <fieldset className="grid gap-2">
                                    <legend className="text-sm font-medium">
                                        {t('Give a role')}
                                    </legend>
                                    <FormErrors />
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
                                    {(scopeType === 'branch' ||
                                        scopeType === 'counter') && (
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
                                                value={branchId}
                                                onChange={(event) =>
                                                    setBranchId(
                                                        event.target.value,
                                                    )
                                                }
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
                                    {scopeType === 'counter' && (
                                        <>
                                            <Label
                                                htmlFor={`counter-${member.id}`}
                                            >
                                                {t('Counter')}
                                            </Label>
                                            <select
                                                id={`counter-${member.id}`}
                                                name="counter_id"
                                                className={selectClass}
                                            >
                                                <option value="">
                                                    {t(
                                                        'Every counter in this branch',
                                                    )}
                                                </option>
                                                {branchCounters.map(
                                                    (counter) => (
                                                        <option
                                                            key={counter.id}
                                                            value={counter.id}
                                                        >
                                                            {counter.name}
                                                        </option>
                                                    ),
                                                )}
                                            </select>
                                        </>
                                    )}
                                    <InputError
                                        id={`role-${member.id}-error`}
                                        message={errors.role_id}
                                    />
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

                    {member.pin !== null && member.active && (
                        <PinControls member={member} pin={member.pin} />
                    )}

                    <Form
                        noValidate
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
                                <FormErrors />
                                <Label htmlFor={`reason-${member.id}`}>
                                    {t('Reason (kept in the audit log)')}
                                </Label>
                                <Input
                                    id={`reason-${member.id}`}
                                    name="reason"
                                    required
                                    maxLength={500}
                                />
                                <InputError
                                    id={`reason-${member.id}-error`}
                                    message={errors.reason}
                                />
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

/** A cashier's PIN state, with Set or Reset, and Unlock while locked (ADR 0023). */
function PinControls({ member, pin }: { member: Member; pin: PinState }) {
    const { t, locale } = useTrans();
    const status = {
        none: t('No PIN yet'),
        set: t('PIN set'),
        temporary: t('Temporary PIN, valid until :time', {
            time: formatDateTime(pin.expires_at, locale),
        }),
        expired: t('Temporary PIN expired'),
        locked: t('Locked until :time', {
            time: formatDateTime(pin.locked_until, locale),
        }),
    }[pin.state];

    return (
        <section
            aria-label={t('Counter PIN for :name', { name: member.name })}
            className="grid content-start gap-2"
        >
            <h3 className="text-sm font-medium">{t('Counter PIN')}</h3>
            <p className="text-sm text-muted-foreground">{status}</p>
            <div className="flex flex-wrap gap-2">
                <Form
                    noValidate
                    {...issuePin.form(member.id)}
                    options={{ preserveScroll: true }}
                >
                    {({ processing }) => (
                        <>
                            <FormErrors />
                            <Button
                                type="submit"
                                size="sm"
                                variant="secondary"
                                disabled={processing}
                            >
                                {pin.state === 'none'
                                    ? t('Set a PIN for :name', {
                                          name: member.name,
                                      })
                                    : t('Reset the PIN of :name', {
                                          name: member.name,
                                      })}
                            </Button>
                        </>
                    )}
                </Form>
                {pin.state === 'locked' && (
                    <Form
                        noValidate
                        {...unlockPin.form(member.id)}
                        options={{ preserveScroll: true }}
                    >
                        {({ processing }) => (
                            <>
                                <FormErrors />
                                <Button
                                    type="submit"
                                    size="sm"
                                    variant="secondary"
                                    disabled={processing}
                                >
                                    {t('Unlock the PIN of :name', {
                                        name: member.name,
                                    })}
                                </Button>
                            </>
                        )}
                    </Form>
                )}
            </div>
        </section>
    );
}

/**
 * Temporary PINs, shown once (ADR 0023 §5): after one Set or Reset, or as
 * the printable list from "Reset all PINs".
 */
function TemporaryPins({ pins }: { pins: TemporaryPin[] }) {
    const { t } = useTrans();

    return (
        <section
            role="status"
            aria-labelledby="temporary-pins-heading"
            className="grid gap-3 rounded-xl border-2 border-primary p-4"
        >
            <h2 id="temporary-pins-heading" className="text-base font-semibold">
                {t('Temporary PINs')}
            </h2>
            <p className="text-sm">
                {t(
                    'Each works once, for 24 hours, and must be changed at the counter. They are shown only now.',
                )}
            </p>
            <table className="w-full max-w-md text-sm">
                <thead>
                    <tr className="text-left">
                        <th scope="col" className="py-1 font-medium">
                            {t('Name')}
                        </th>
                        <th scope="col" className="py-1 font-medium">
                            {t('Temporary PIN')}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    {pins.map((entry) => (
                        <tr key={entry.name} className="border-t">
                            <td className="py-1">{entry.name}</td>
                            <td className="py-1 font-mono text-lg tracking-widest select-all">
                                {entry.pin}
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
            <p className="text-sm font-medium">
                {t(
                    'Destroy this list after each cashier has changed their PIN.',
                )}
            </p>
            <div className="print:hidden">
                <Button
                    type="button"
                    size="sm"
                    variant="secondary"
                    onClick={() => window.print()}
                >
                    {t('Print this list')}
                </Button>
            </div>
        </section>
    );
}

/**
 * "Reset all PINs" (ADR 0023 §5): for a lost pepper, or the end of a
 * rotation. The server asks for the password first if needed.
 */
function ResetAllPins() {
    const { t } = useTrans();

    return (
        <Form
            noValidate
            {...resetAllPins.form()}
            options={{ preserveScroll: true }}
            resetOnSuccess
            className="grid max-w-xl gap-2 rounded-xl border p-4"
        >
            {({ processing, errors }) => (
                <fieldset className="grid gap-2">
                    <legend className="text-base font-semibold">
                        {t('Reset all PINs')}
                    </legend>
                    <FormErrors />
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'Gives every cashier you manage a new temporary PIN and signs everyone out of the counters. Use it only if PINs can no longer be trusted.',
                        )}
                    </p>
                    <Label htmlFor="reset-all-reason">
                        {t('Reason (kept in the audit log)')}
                    </Label>
                    <Input
                        id="reset-all-reason"
                        name="reason"
                        required
                        maxLength={500}
                    />
                    <InputError
                        id="reset-all-reason-error"
                        message={errors.reason}
                    />
                    <div>
                        <Button
                            type="submit"
                            size="sm"
                            variant="destructive"
                            disabled={processing}
                        >
                            {t('Reset all PINs')}
                        </Button>
                    </div>
                </fieldset>
            )}
        </Form>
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
