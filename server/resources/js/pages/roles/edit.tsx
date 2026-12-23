import { isNoLimit } from '@local-pos/ui';
import { Head, Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import FormErrors from '@/components/form-errors';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { tk, useTrans } from '@/lib/i18n';
import { formatRupees } from '@/lib/money';
import {
    basisPointsToPercent,
    paiseToRupees,
    percentToBasisPoints,
    rupeesToPaise,
} from '@/lib/limits';
import { index as rolesIndex, store, update } from '@/routes/roles';
import { selectClass } from '@/lib/select';

type Limits = {
    max_discount_basis_points: number;
    bill_edit_window_minutes: number;
    max_return_paise: number;
    see_cost_and_margin: boolean;
};

type Props = {
    role: {
        id: string;
        name: string;
        kind: 'locked' | 'system' | 'custom';
        level: number;
        scope_type: string;
        permissions: string[];
        limits: Limits;
    } | null;
    groups: {
        group: string;
        permissions: { key: string; description: string; grantable: boolean }[];
    }[];
    limits: Record<string, { label: string; type: string }>;
    /** Your own limits: the most generous you can give. */
    ceiling: Limits;
};

/**
 * Create a custom role, or change a role's permissions and limits
 * (ADR 0018). You can only give permissions you hold for the whole
 * business, and limits no wider than your own; the server checks both.
 */
export default function RoleEdit({ role, groups, limits, ceiling }: Props) {
    const { t } = useTrans();
    const isNew = role === null;
    const start = role?.limits ?? {
        max_discount_basis_points: 0,
        bill_edit_window_minutes: 0,
        max_return_paise: 0,
        see_cost_and_margin: false,
    };

    const form = useForm({
        name: '',
        level: 4,
        scope_type: 'branch',
        permissions: role?.permissions ?? ([] as string[]),
        discount_percent: basisPointsToPercent(start.max_discount_basis_points),
        bill_edit_window_minutes: String(start.bill_edit_window_minutes),
        return_rupees: paiseToRupees(start.max_return_paise),
        see_cost_and_margin: start.see_cost_and_margin,
    });

    const discount = percentToBasisPoints(form.data.discount_percent);
    const returns = rupeesToPaise(form.data.return_rupees);
    const minutes = /^\d{1,6}$/.test(form.data.bill_edit_window_minutes.trim())
        ? Number(form.data.bill_edit_window_minutes.trim())
        : null;
    const errors = form.errors as Record<string, string | undefined>;

    // A manage key includes its view key (ADR 0026 amendment); the server stores both.
    const catalogueKeys = new Set(
        groups.flatMap((group) => group.permissions.map((item) => item.key)),
    );
    const includedByManage = (key: string): boolean => {
        if (!key.endsWith('.view')) {
            return false;
        }

        const manage = `${key.slice(0, -'.view'.length)}.manage`;

        return (
            catalogueKeys.has(manage) && form.data.permissions.includes(manage)
        );
    };

    const toggle = (key: string, on: boolean) =>
        form.setData(
            'permissions',
            on
                ? [...form.data.permissions, key]
                : form.data.permissions.filter((item) => item !== key),
        );

    const submit = (event: FormEvent) => {
        event.preventDefault();

        if (discount === null || returns === null || minutes === null) {
            return;
        }

        form.transform((data) => ({
            ...(isNew
                ? {
                      name: data.name,
                      level: data.level,
                      scope_type: data.scope_type,
                  }
                : {}),
            permissions: data.permissions,
            limits: {
                max_discount_basis_points: discount,
                bill_edit_window_minutes: minutes,
                max_return_paise: returns,
                see_cost_and_margin: data.see_cost_and_margin,
            },
        }));

        if (isNew) {
            form.post(store().url, { preserveScroll: true });
        } else if (role) {
            form.put(update(role.id).url, { preserveScroll: true });
        }
    };

    if (role?.kind === 'locked') {
        return (
            <>
                <Head title={role.name} />
                <div className="flex flex-1 flex-col gap-4 p-4 md:p-6">
                    <Heading title={role.name} />
                    <p role="status" className="text-sm">
                        {t(
                            'The Admin role always holds every permission and can’t be changed.',
                        )}
                    </p>
                </div>
            </>
        );
    }

    return (
        <>
            <Head title={isNew ? t('New role') : role.name} />
            <form
                noValidate
                onSubmit={submit}
                className="flex max-w-3xl flex-1 flex-col gap-8 p-4 md:p-6"
            >
                <Heading
                    title={isNew ? t('New role') : role.name}
                    description={t(
                        'You can give only the permissions you hold for the whole business, and limits no wider than your own.',
                    )}
                />

                <FormErrors errors={errors} />

                {isNew && (
                    <fieldset className="grid gap-4 sm:grid-cols-3">
                        <legend className="sr-only">{t('Role')}</legend>
                        <div className="grid gap-2 sm:col-span-3">
                            <Label htmlFor="name">{t('Name')}</Label>
                            <Input
                                id="name"
                                data-field="name"
                                required
                                maxLength={100}
                                value={form.data.name}
                                onChange={(event) =>
                                    form.setData('name', event.target.value)
                                }
                            />
                            <InputError id="name-error" message={errors.name} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="level">{t('Level')}</Label>
                            <select
                                id="level"
                                data-field="level"
                                className={selectClass}
                                value={form.data.level}
                                onChange={(event) =>
                                    form.setData(
                                        'level',
                                        Number(event.target.value),
                                    )
                                }
                            >
                                <option value={3}>
                                    {t('Level 3 · Staff')}
                                </option>
                                <option value={4}>
                                    {t('Level 4 · Counter')}
                                </option>
                            </select>
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="scope_type">
                                {t('Applies to')}
                            </Label>
                            <select
                                id="scope_type"
                                data-field="scope_type"
                                className={selectClass}
                                value={form.data.scope_type}
                                onChange={(event) =>
                                    form.setData(
                                        'scope_type',
                                        event.target.value,
                                    )
                                }
                            >
                                <option value="company">
                                    {t('One company')}
                                </option>
                                <option value="branch">
                                    {t('One branch')}
                                </option>
                            </select>
                        </div>
                    </fieldset>
                )}

                <fieldset className="grid gap-4">
                    <legend className="text-base font-semibold">
                        {t('Permissions')}
                    </legend>
                    {groups.map((group) => (
                        <fieldset key={group.group} className="grid gap-1">
                            <legend className="text-sm font-medium">
                                {group.group}
                            </legend>
                            {group.permissions.map((permission) => (
                                <label
                                    key={permission.key}
                                    className="flex items-start gap-2 text-sm aria-disabled:text-muted-foreground"
                                    aria-disabled={!permission.grantable}
                                >
                                    <input
                                        type="checkbox"
                                        className="mt-1"
                                        checked={
                                            form.data.permissions.includes(
                                                permission.key,
                                            ) ||
                                            includedByManage(permission.key)
                                        }
                                        disabled={
                                            !permission.grantable ||
                                            includedByManage(permission.key)
                                        }
                                        onChange={(event) =>
                                            toggle(
                                                permission.key,
                                                event.target.checked,
                                            )
                                        }
                                    />
                                    <span>
                                        {permission.description}
                                        {!permission.grantable && (
                                            <span className="ml-1 text-xs">
                                                {t('(you don’t hold this)')}
                                            </span>
                                        )}
                                        {permission.grantable &&
                                            includedByManage(
                                                permission.key,
                                            ) && (
                                                <span className="ml-1 text-xs text-muted-foreground">
                                                    {t(
                                                        '(comes with the manage permission)',
                                                    )}
                                                </span>
                                            )}
                                    </span>
                                </label>
                            ))}
                        </fieldset>
                    ))}
                    <InputError message={errors.permissions} />
                </fieldset>

                <fieldset className="grid gap-4 sm:grid-cols-2">
                    <legend className="text-base font-semibold">
                        {t('Limits')}
                    </legend>
                    <div className="grid gap-2">
                        <Label htmlFor="discount">
                            {t(':label (%)', {
                                label:
                                    limits.max_discount_basis_points?.label ??
                                    '',
                            })}
                        </Label>
                        <Input
                            id="discount"
                            data-field="limits.max_discount_basis_points"
                            inputMode="decimal"
                            aria-describedby="discount-help"
                            value={form.data.discount_percent}
                            onChange={(event) =>
                                form.setData(
                                    'discount_percent',
                                    event.target.value,
                                )
                            }
                        />
                        <p
                            id="discount-help"
                            className="text-xs text-muted-foreground"
                        >
                            {isNoLimit(
                                'max_discount_basis_points',
                                ceiling.max_discount_basis_points,
                            )
                                ? t('Up to :value. :value means no limit.', {
                                      value: '100%',
                                  })
                                : t('Up to :value', {
                                      value: `${basisPointsToPercent(ceiling.max_discount_basis_points)}%`,
                                  })}
                        </p>
                        <InputError
                            id="discount-error"
                            message={
                                discount === null
                                    ? t('Enter a percentage, like 12.5.')
                                    : errors['limits.max_discount_basis_points']
                            }
                        />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="minutes">
                            {t(':label (minutes)', {
                                label:
                                    limits.bill_edit_window_minutes?.label ??
                                    '',
                            })}
                        </Label>
                        <Input
                            id="minutes"
                            data-field="limits.bill_edit_window_minutes"
                            inputMode="numeric"
                            aria-describedby="minutes-help"
                            value={form.data.bill_edit_window_minutes}
                            onChange={(event) =>
                                form.setData(
                                    'bill_edit_window_minutes',
                                    event.target.value,
                                )
                            }
                        />
                        <p
                            id="minutes-help"
                            className="text-xs text-muted-foreground"
                        >
                            {isNoLimit(
                                'bill_edit_window_minutes',
                                ceiling.bill_edit_window_minutes,
                            )
                                ? t('Up to :value. :value means no limit.', {
                                      value: ceiling.bill_edit_window_minutes,
                                  })
                                : t('Up to :value', {
                                      value: ceiling.bill_edit_window_minutes,
                                  })}
                        </p>
                        <InputError
                            id="minutes-error"
                            message={
                                minutes === null
                                    ? t('Enter a whole number of minutes.')
                                    : errors['limits.bill_edit_window_minutes']
                            }
                        />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="returns">
                            {t(':label (₹)', {
                                label: limits.max_return_paise?.label ?? '',
                            })}
                        </Label>
                        <Input
                            id="returns"
                            data-field="limits.max_return_paise"
                            inputMode="decimal"
                            aria-describedby="returns-help"
                            value={form.data.return_rupees}
                            onChange={(event) =>
                                form.setData(
                                    'return_rupees',
                                    event.target.value,
                                )
                            }
                        />
                        <p
                            id="returns-help"
                            className="text-xs text-muted-foreground"
                        >
                            {isNoLimit(
                                'max_return_paise',
                                ceiling.max_return_paise,
                            )
                                ? t('Up to :value. :value means no limit.', {
                                      value: `₹${formatRupees(ceiling.max_return_paise)}`,
                                  })
                                : t('Up to :value', {
                                      value: `₹${formatRupees(ceiling.max_return_paise)}`,
                                  })}
                        </p>
                        <InputError
                            id="returns-error"
                            message={
                                returns === null
                                    ? t(
                                          'Enter an amount in rupees, like 500.50.',
                                      )
                                    : errors['limits.max_return_paise']
                            }
                        />
                    </div>
                    <label className="flex items-center gap-2 self-center text-sm">
                        <input
                            type="checkbox"
                            checked={form.data.see_cost_and_margin}
                            disabled={!ceiling.see_cost_and_margin}
                            onChange={(event) =>
                                form.setData(
                                    'see_cost_and_margin',
                                    event.target.checked,
                                )
                            }
                        />
                        {limits.see_cost_and_margin?.label}
                    </label>
                </fieldset>

                <div className="flex gap-3">
                    <Button type="submit" disabled={form.processing}>
                        {isNew ? t('Create role') : t('Save role')}
                    </Button>
                    <Button asChild variant="ghost">
                        <Link href={rolesIndex()}>{t('Cancel')}</Link>
                    </Button>
                </div>
            </form>
        </>
    );
}

RoleEdit.layout = {
    breadcrumbs: [
        {
            title: tk('Roles'),
            href: rolesIndex(),
        },
    ],
};
