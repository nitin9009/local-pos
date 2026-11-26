import { EmptyState } from '@local-pos/ui';
import { Head } from '@inertiajs/react';
import { Lock, ShieldCheck, Users } from 'lucide-react';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { tk, useTrans } from '@/lib/i18n';
import { index as rolesIndex } from '@/routes/roles';

type Role = {
    id: string;
    name: string;
    level: number;
    scope_type: 'tenant' | 'company' | 'branch' | 'counter';
    requires_two_factor: boolean;
    /** locked: the Admin role; system: other built-in roles; custom: made by an Admin. */
    kind: 'locked' | 'system' | 'custom';
    members_count: number;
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
 * The tenant's roles, read-only (ADR 0018). Editing arrives with PR-07b;
 * the Admin role is shown as fixed, because it always holds every
 * permission.
 */
export default function RolesIndex({ roles }: { roles: Role[] }) {
    const { t } = useTrans();

    const limitText = (role: Role): string[] => {
        const limits = role.limits;
        const discount = Number(limits.max_discount_basis_points ?? 0) / 100;
        const returns = Number(limits.max_return_paise ?? 0) / 100;

        return [
            t('Discount up to :percent%', { percent: discount }),
            t('Edit bills for :minutes minutes', {
                minutes: Number(limits.bill_edit_window_minutes ?? 0),
            }),
            t('Returns up to ₹:amount', {
                amount: returns.toLocaleString('en-IN'),
            }),
            limits.see_cost_and_margin
                ? t('Sees cost and margin')
                : t('Doesn’t see cost or margin'),
        ];
    };

    return (
        <>
            <Head title={t('Roles')} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <Heading
                    title={t('Roles')}
                    description={t(
                        'What each role can do and where. People can only manage roles below their own level.',
                    )}
                />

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
                                    {role.requires_two_factor && (
                                        <Badge variant="outline">
                                            <ShieldCheck aria-hidden />
                                            {t('Two-factor sign-in')}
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
                                        {t(':count permissions', {
                                            count: role.permissions.length,
                                        })}
                                    </summary>
                                    <ul className="mt-2 grid gap-1 pl-4">
                                        {role.permissions.map((permission) => (
                                            <li key={permission.key}>
                                                {permission.description}
                                            </li>
                                        ))}
                                    </ul>
                                </details>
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
