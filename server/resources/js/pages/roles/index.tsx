import { EmptyState, isNoLimit } from '@local-pos/ui';
import { Form, Head, Link } from '@inertiajs/react';
import { Lock, ShieldCheck, Users } from 'lucide-react';
import FormErrors from '@/components/form-errors';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { tk, useTrans } from '@/lib/i18n';
import { basisPointsToPercent } from '@/lib/limits';
import { formatRupees } from '@/lib/money';
import {
    archive,
    create as createRole,
    edit as editRole,
    index as rolesIndex,
} from '@/routes/roles';

type Role = {
    id: string;
    name: string;
    level: number;
    scope_type: 'tenant' | 'company' | 'branch' | 'counter';
    /** locked: the Admin role; system: other built-in roles; custom: made by an Admin. */
    kind: 'locked' | 'system' | 'custom';
    members_count: number;
    /** You may change this role (the editor checks again). */
    can_edit: boolean;
    limits: Record<string, number | boolean>;
    permissions: { key: string; description: string }[];
};

const scopeLabels: Record<Role['scope_type'], string> = {
    tenant: tk('Whole business'),
    company: tk('One company'),
    branch: tk('One branch'),
    counter: tk('One counter'),
};

const levelLabels: Record<number, string> = {
    2: tk('Level 2 · Admin'),
    3: tk('Level 3 · Staff'),
    4: tk('Level 4 · Counter'),
};

/**
 * The business's roles (ADR 0018). The Admin role is shown as fixed,
 * because it always holds every permission. Roles below your level can be
 * edited, and custom ones archived, when you hold roles.manage.
 */
export default function RolesIndex({
    roles,
    canCreate,
}: {
    roles: Role[];
    canCreate: boolean;
}) {
    const { t, tc } = useTrans();

    const limitText = (role: Role): string[] => {
        const limits = role.limits;
        const discount = basisPointsToPercent(
            Number(limits.max_discount_basis_points ?? 0),
        );
        // Shown with Indian grouping (₹2,000), as amounts are everywhere.
        const returns = formatRupees(Number(limits.max_return_paise ?? 0));

        const minutes = Number(limits.bill_edit_window_minutes ?? 0);

        return [
            isNoLimit(
                'max_discount_basis_points',
                Number(limits.max_discount_basis_points ?? 0),
            )
                ? t('Discount: No limit')
                : t('Discount up to :percent%', { percent: discount }),
            isNoLimit('bill_edit_window_minutes', minutes)
                ? t('Edit bills: No limit')
                : t('Edit bills for :minutes minutes', { minutes }),
            isNoLimit('max_return_paise', Number(limits.max_return_paise ?? 0))
                ? t('Returns: No limit')
                : t('Returns up to ₹:amount', { amount: returns }),
            limits.see_cost_and_margin
                ? t('Sees cost and margin')
                : t('Doesn’t see cost or margin'),
        ];
    };

    return (
        <>
            <Head title={t('Roles')} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <Heading
                        title={t('Roles')}
                        description={t(
                            'What each role can do and where. People can only manage roles below their own level.',
                        )}
                    />
                    {canCreate && (
                        <Button asChild>
                            <Link href={createRole()}>{t('New role')}</Link>
                        </Button>
                    )}
                </div>

                {roles.length === 0 ? (
                    <EmptyState
                        icon={<ShieldCheck />}
                        title={t('No roles yet')}
                        description={t(
                            'System roles are added when the business is created.',
                        )}
                    />
                ) : (
                    <ul className="grid gap-4 lg:grid-cols-2">
                        {roles.map((role) => (
                            <li
                                key={role.id}
                                className="flex flex-col gap-3 rounded-xl border p-4"
                            >
                                <div className="flex flex-wrap items-center gap-2">
                                    <h2 className="text-base font-semibold">
                                        {role.name}
                                    </h2>
                                    {role.kind === 'locked' && (
                                        <Badge variant="secondary">
                                            <Lock aria-hidden />
                                            {t('System, not editable')}
                                        </Badge>
                                    )}
                                    {role.kind === 'system' && (
                                        <Badge variant="secondary">
                                            {t('System')}
                                        </Badge>
                                    )}
                                </div>

                                <dl className="grid grid-cols-2 gap-x-4 gap-y-1 text-sm">
                                    <dt className="text-muted-foreground">
                                        {t('Level')}
                                    </dt>
                                    <dd>
                                        {t(
                                            levelLabels[role.level] ??
                                                String(role.level),
                                        )}
                                    </dd>
                                    <dt className="text-muted-foreground">
                                        {t('Applies to')}
                                    </dt>
                                    <dd>{t(scopeLabels[role.scope_type])}</dd>
                                    <dt className="text-muted-foreground">
                                        {t('People')}
                                    </dt>
                                    <dd className="flex items-center gap-1">
                                        <Users
                                            className="size-4 text-muted-foreground"
                                            aria-hidden
                                        />
                                        {role.members_count}
                                    </dd>
                                </dl>

                                <ul className="flex flex-wrap gap-x-4 gap-y-1 text-sm text-muted-foreground">
                                    {limitText(role).map((text) => (
                                        <li key={text}>{text}</li>
                                    ))}
                                </ul>

                                <details className="text-sm">
                                    <summary className="cursor-pointer rounded font-medium focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none">
                                        {tc(
                                            ':count permission|:count permissions',
                                            role.permissions.length,
                                        )}
                                    </summary>
                                    <ul className="mt-2 grid gap-1 pl-4">
                                        {role.permissions.map((permission) => (
                                            <li key={permission.key}>
                                                {permission.description}
                                            </li>
                                        ))}
                                    </ul>
                                </details>

                                {role.can_edit && (
                                    <div className="flex flex-wrap items-end gap-3 border-t pt-3">
                                        <Button
                                            asChild
                                            size="sm"
                                            variant="outline"
                                        >
                                            <Link
                                                href={editRole(role.id)}
                                                aria-label={t('Edit :role', {
                                                    role: role.name,
                                                })}
                                            >
                                                {t('Edit')}
                                            </Link>
                                        </Button>
                                        {role.kind === 'custom' && (
                                            <Form
                                                noValidate
                                                {...archive.form(role.id)}
                                                options={{
                                                    preserveScroll: true,
                                                }}
                                                className="flex flex-wrap items-end gap-2"
                                            >
                                                {({ processing, errors }) => (
                                                    <>
                                                        <FormErrors className="basis-full" />
                                                        <div className="grid gap-1">
                                                            <Label
                                                                htmlFor={`archive-${role.id}`}
                                                            >
                                                                {t(
                                                                    'Reason (kept in the audit log)',
                                                                )}
                                                            </Label>
                                                            <Input
                                                                id={`archive-${role.id}`}
                                                                name="reason"
                                                                required
                                                                maxLength={500}
                                                            />
                                                            <InputError
                                                                id={`archive-${role.id}-error`}
                                                                message={
                                                                    errors.reason
                                                                }
                                                            />
                                                        </div>
                                                        <Button
                                                            type="submit"
                                                            size="sm"
                                                            variant="destructive"
                                                            disabled={
                                                                processing
                                                            }
                                                            aria-label={t(
                                                                'Archive :role',
                                                                {
                                                                    role: role.name,
                                                                },
                                                            )}
                                                        >
                                                            {t('Archive')}
                                                        </Button>
                                                    </>
                                                )}
                                            </Form>
                                        )}
                                    </div>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </>
    );
}

RolesIndex.layout = {
    breadcrumbs: [
        {
            title: tk('Roles'),
            href: rolesIndex(),
        },
    ],
};
