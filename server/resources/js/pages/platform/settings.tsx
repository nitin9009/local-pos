import { Head, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { tk, useTrans } from '@/lib/i18n';
import {
    groupWholeRupees,
    regroupRupees,
    wholeRupeesToPaise,
} from '@/lib/money';
import { index as platformSettings, update } from '@/routes/platform/settings';

type Setting = {
    key: string;
    label: string;
    type: string;
    value: string | number;
    default: string | number;
};

/**
 * Platform defaults (ADR 0025): what every business gets unless the
 * setting says it can be changed lower down.
 */
export default function PlatformSettings({
    settings,
}: {
    settings: Setting[];
}) {
    const { t } = useTrans();
    const { errors } = usePage().props as { errors?: Record<string, string> };

    return (
        <>
            <Head title={t('Platform defaults')} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <Heading
                    title={t('Platform defaults')}
                    description={t(
                        'These apply to every business. Each change is recorded in the platform audit log.',
                    )}
                />
                {errors?.settings && (
                    <p
                        role="alert"
                        className="rounded-md border border-destructive-foreground/40 px-4 py-3 text-sm text-destructive-foreground"
                    >
                        {errors.settings}
                    </p>
                )}
                <ul className="grid max-w-xl gap-3">
                    {settings.map((setting) => (
                        <PlatformRow key={setting.key} setting={setting} />
                    ))}
                </ul>
            </div>
        </>
    );
}

function PlatformRow({ setting }: { setting: Setting }) {
    const { t } = useTrans();
    const paise = setting.type === 'paise';
    const [value, setValue] = useState(
        paise
            ? (groupWholeRupees(Number(setting.value)) ?? String(setting.value))
            : String(setting.value),
    );
    const id = `platform-${setting.key.replace(/\./g, '-')}`;
    const amount = paise ? wholeRupeesToPaise(value) : null;
    const invalid = paise && amount === null;

    return (
        <li className="grid gap-2 rounded-xl border p-4">
            <Label htmlFor={id} id={`${id}-label`}>
                {setting.label}
                {paise ? ` (₹)` : ''}
            </Label>
            <Input
                id={id}
                value={value}
                inputMode={paise ? 'numeric' : undefined}
                aria-invalid={invalid || undefined}
                aria-describedby={invalid ? `${id}-error` : undefined}
                onChange={(event) => setValue(event.target.value)}
                onBlur={() => paise && setValue(regroupRupees(value))}
                className="max-w-xs font-mono"
            />
            {invalid && (
                <p
                    id={`${id}-error`}
                    role="alert"
                    className="text-sm text-destructive-foreground"
                >
                    {t('Enter whole rupees, for example 5,00,00,000.')}
                </p>
            )}
            <div>
                <Button
                    type="button"
                    size="sm"
                    disabled={invalid}
                    aria-describedby={`${id}-label`}
                    onClick={() =>
                        router.put(
                            update().url,
                            { key: setting.key, value: paise ? amount : value },
                            { preserveScroll: true },
                        )
                    }
                >
                    {t('Save')}
                </Button>
            </div>
        </li>
    );
}

PlatformSettings.layout = {
    breadcrumbs: [{ title: tk('Platform defaults'), href: platformSettings() }],
};
