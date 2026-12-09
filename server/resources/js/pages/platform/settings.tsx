import { Head, router } from '@inertiajs/react';
import { useState } from 'react';
import FormErrors from '@/components/form-errors';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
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
    // The server's refusal shows in this row, next to the field.
    const [error, setError] = useState<string | undefined>();
    const [saving, setSaving] = useState(false);

    const save = (event: React.FormEvent) => {
        event.preventDefault();
        setSaving(true);
        router.put(
            update().url,
            { key: setting.key, value: paise ? amount : value },
            {
                preserveScroll: true,
                onSuccess: () => setError(undefined),
                onError: (errors) => setError(Object.values(errors)[0]),
                onFinish: () => setSaving(false),
            },
        );
    };

    return (
        <li className="rounded-xl border p-4">
            <form noValidate onSubmit={save} className="grid gap-2">
                <FormErrors errors={{ value: error }} />
                <Label htmlFor={id} id={`${id}-label`}>
                    {setting.label}
                    {paise ? ` (₹)` : ''}
                </Label>
                <Input
                    id={id}
                    data-field="value"
                    value={value}
                    inputMode={paise ? 'numeric' : undefined}
                    aria-invalid={invalid || undefined}
                    aria-describedby={invalid ? `${id}-error` : undefined}
                    onChange={(event) => setValue(event.target.value)}
                    onBlur={() => paise && setValue(regroupRupees(value))}
                    className="max-w-xs font-mono"
                />
                <InputError
                    id={`${id}-error`}
                    message={
                        invalid
                            ? t('Enter whole rupees, for example 5,00,00,000.')
                            : error
                    }
                />
                <div>
                    <Button
                        type="submit"
                        size="sm"
                        disabled={invalid || saving}
                        aria-describedby={`${id}-label`}
                    >
                        {t('Save')}
                    </Button>
                </div>
            </form>
        </li>
    );
}

PlatformSettings.layout = {
    breadcrumbs: [{ title: tk('Platform defaults'), href: platformSettings() }],
};
