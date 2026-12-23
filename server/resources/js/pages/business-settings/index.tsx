import { Form, Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import FormErrors from '@/components/form-errors';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { SeriesProblem } from '@/components/series-problem';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { tk, useTrans } from '@/lib/i18n';
import { paiseToRupees, rupeesToPaise } from '@/lib/limits';
import { seriesPreview, seriesProblem } from '@/lib/series';
import {
    index as settingsIndex,
    profile as saveProfile,
    reset as resetSetting,
    update as updateSetting,
} from '@/routes/business-settings';
import { selectClass } from '@/lib/select';

type Value = string | number | boolean | string[];

type Setting = {
    key: string;
    label: string;
    group: string;
    type: string;
    options: Record<string, string>;
    value: Value;
    source: string;
    set_here: boolean;
    can_change: boolean;
};

type BusinessProfile = {
    company_id: string;
    name: string;
    legal_name: string | null;
    gstin: string | null;
    state_code: string;
    address: string;
    signatory_name: string;
    /** No turnover declared for its PAN: HSN length can't follow it. */
    turnover_undeclared: boolean;
    /** E-invoicing, where turnover is declared, for those who may see it. */
    turnover_link: string | null;
    /** How many companies the business has. */
    one_of: number;
    can_change: boolean;
    states: { code: string; name: string }[];
};

type Props = {
    level: string;
    levels: { value: string; label: string }[];
    settings: Setting[];
    codes: { branch: string; counter: string };
    seriesProblem: string | null;
    businessProfile: BusinessProfile | null;
};

/**
 * The business's settings (ADR 0025): choose a level, see each setting's
 * value and where it comes from, set it here or reset it to the level above.
 */
export default function BusinessSettings({
    level,
    levels,
    settings,
    codes,
    seriesProblem,
    businessProfile,
}: Props) {
    const { t } = useTrans();
    const groups = [...new Set(settings.map((setting) => setting.group))];

    return (
        <>
            <Head title={t('Settings')} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <Heading
                    title={t('Settings')}
                    description={t(
                        'A setting made for a company, branch or counter overrides the one above it. Every change is recorded.',
                    )}
                />

                <div className="grid max-w-md gap-2">
                    <Label htmlFor="settings-level">{t('Settings for')}</Label>
                    <select
                        id="settings-level"
                        className={selectClass}
                        value={level}
                        onChange={(event) =>
                            router.get(
                                settingsIndex({
                                    query: { level: event.target.value },
                                }).url,
                                {},
                                { preserveScroll: true },
                            )
                        }
                    >
                        {levels.map((option) => (
                            <option key={option.value} value={option.value}>
                                {option.label}
                            </option>
                        ))}
                    </select>
                </div>

                {seriesProblem && (
                    <p
                        role="status"
                        className="rounded-md border border-warning-foreground/40 bg-warning px-4 py-3 text-sm text-warning-foreground"
                    >
                        {seriesProblem}
                    </p>
                )}

                {businessProfile !== null && (
                    <ProfileSection
                        key={businessProfile.company_id}
                        profile={businessProfile}
                    />
                )}

                {settings.length === 0 && (
                    <p className="text-sm text-muted-foreground">
                        {t('Nothing can be set at this level.')}
                    </p>
                )}

                {groups.map((group) => (
                    <section
                        key={group}
                        aria-label={group}
                        className="grid gap-3"
                    >
                        <h2 className="text-lg font-semibold">{group}</h2>
                        <ul className="grid gap-3">
                            {settings
                                .filter((setting) => setting.group === group)
                                .map((setting) => (
                                    <SettingRow
                                        key={setting.key}
                                        setting={setting}
                                        level={level}
                                        codes={codes}
                                    />
                                ))}
                        </ul>
                    </section>
                ))}
            </div>
        </>
    );
}

/**
 * The company's name, legal name, state and GSTIN, and the address and
 * signatory name printed on its bills (ADR 0035 §10, §11), as set up in
 * Set up your business.
 */
function ProfileSection({ profile }: { profile: BusinessProfile }) {
    const { t } = useTrans();
    const disabled = !profile.can_change;

    return (
        <section
            id="business-profile"
            aria-labelledby="business-profile-heading"
            className="grid max-w-xl gap-3"
        >
            <h2 id="business-profile-heading" className="text-lg font-semibold">
                {t('Business profile')}
            </h2>
            {profile.turnover_undeclared && (
                <p
                    role="status"
                    className="rounded-md border border-warning-foreground/40 bg-warning p-3 text-sm text-warning-foreground"
                >
                    {t(
                        'Declare your turnover so the right HSN length applies.',
                    )}{' '}
                    {profile.turnover_link !== null && (
                        <Link
                            href={profile.turnover_link}
                            className="underline underline-offset-4"
                        >
                            {t('Declare it under E-invoicing')}
                        </Link>
                    )}
                </p>
            )}
            {profile.one_of > 1 && (
                <p className="text-sm text-muted-foreground">
                    {t(
                        'This is :name. To see another company’s profile, choose it under Settings for.',
                        { name: profile.name },
                    )}
                </p>
            )}
            <Form
                noValidate
                {...saveProfile.form(profile.company_id)}
                options={{ preserveScroll: true }}
                className="grid gap-2 rounded-xl border p-4"
            >
                {({ processing, errors }) => (
                    <>
                        <FormErrors />
                        <Label htmlFor="profile-name">
                            {t('Business name')}
                        </Label>
                        <Input
                            id="profile-name"
                            name="name"
                            required
                            maxLength={150}
                            disabled={disabled}
                            defaultValue={profile.name}
                        />
                        <InputError
                            id="profile-name-error"
                            message={errors.name}
                        />
                        <Label htmlFor="profile-legal-name">
                            {t('Legal name (if different)')}
                        </Label>
                        <Input
                            id="profile-legal-name"
                            name="legal_name"
                            maxLength={200}
                            disabled={disabled}
                            defaultValue={profile.legal_name ?? ''}
                        />
                        <InputError
                            id="profile-legal-name-error"
                            message={errors.legal_name}
                        />
                        <Label htmlFor="profile-state">{t('State')}</Label>
                        <select
                            id="profile-state"
                            name="state_code"
                            required
                            disabled={disabled}
                            className={selectClass}
                            defaultValue={profile.state_code}
                        >
                            {profile.states.map(({ code, name }) => (
                                <option key={code} value={code}>
                                    {code} · {name}
                                </option>
                            ))}
                        </select>
                        <InputError
                            id="profile-state-error"
                            message={errors.state_code}
                        />
                        <Label htmlFor="profile-gstin">
                            {t('GSTIN (leave empty if not registered)')}
                        </Label>
                        <Input
                            id="profile-gstin"
                            name="gstin"
                            maxLength={15}
                            disabled={disabled}
                            className="font-mono uppercase"
                            defaultValue={profile.gstin ?? ''}
                        />
                        <InputError
                            id="profile-gstin-error"
                            message={errors.gstin}
                        />
                        <Label htmlFor="profile-address">
                            {t('Address printed on bills')}
                        </Label>
                        <Input
                            id="profile-address"
                            name="address"
                            maxLength={200}
                            disabled={disabled}
                            defaultValue={profile.address}
                        />
                        <InputError
                            id="profile-address-error"
                            message={errors.address}
                        />
                        <Label htmlFor="profile-signatory">
                            {t('Signatory name printed on bills')}
                        </Label>
                        <Input
                            id="profile-signatory"
                            name="signatory_name"
                            maxLength={60}
                            disabled={disabled}
                            defaultValue={profile.signatory_name}
                            aria-describedby="profile-signatory-hint"
                        />
                        <p
                            id="profile-signatory-hint"
                            className="text-sm text-muted-foreground"
                        >
                            {t(
                                'Printed under “Authorised signatory”. Leave it empty to leave the line out.',
                            )}
                        </p>
                        <InputError
                            id="profile-signatory-error"
                            message={errors.signatory_name}
                        />
                        {profile.can_change ? (
                            <div>
                                <Button type="submit" disabled={processing}>
                                    {t('Save business profile')}
                                </Button>
                            </div>
                        ) : (
                            <p className="text-sm text-muted-foreground">
                                {t(
                                    'You can see the business profile, but not change it.',
                                )}
                            </p>
                        )}
                    </>
                )}
            </Form>
        </section>
    );
}

function SettingRow({
    setting,
    level,
    codes,
}: {
    setting: Setting;
    level: string;
    codes: Props['codes'];
}) {
    const { t } = useTrans();
    const [value, setValue] = useState<Value>(
        setting.type === 'paise'
            ? paiseToRupees(Number(setting.value))
            : setting.value,
    );
    const [saving, setSaving] = useState(false);
    // A refusal belongs to this setting's value: it shows in the row, next to
    // the field, with the summary that moves focus to it.
    const [error, setError] = useState<string | undefined>();
    const sample = {
        year: currentYear(),
        branch: codes.branch,
        counter: codes.counter,
    };
    const problem =
        setting.type === 'series_format'
            ? seriesProblem(String(value), sample)
            : null;
    const id = `setting-${setting.key.replace(/\./g, '-')}`;
    const source = {
        default: t('Standard value'),
        platform: t('Platform default'),
        tenant: t('Set for the whole business'),
        company: t('Set for the company'),
        branch: t('Set for the branch'),
        counter: t('Set for the counter'),
    }[setting.source];

    const answer = {
        preserveScroll: true,
        onSuccess: () => setError(undefined),
        onError: (errors: Record<string, string>) =>
            setError(Object.values(errors)[0]),
        onFinish: () => setSaving(false),
    };

    const save = (event: React.FormEvent) => {
        event.preventDefault();
        const sent =
            setting.type === 'paise' ? rupeesToPaise(String(value)) : value;
        setSaving(true);
        router.put(
            updateSetting().url,
            { key: setting.key, level, value: sent },
            answer,
        );
    };

    return (
        <li className="rounded-xl border p-4">
            <form noValidate onSubmit={save} className="grid gap-2">
                <FormErrors errors={{ value: error }} />
                <div className="flex flex-wrap items-center gap-2">
                    <Label htmlFor={id} className="text-base font-medium">
                        {setting.label}
                    </Label>
                    <Badge variant={setting.set_here ? 'default' : 'secondary'}>
                        {setting.set_here ? t('Set here') : source}
                    </Badge>
                </div>

                <SettingInput
                    id={id}
                    setting={setting}
                    value={value}
                    onChange={setValue}
                    disabled={!setting.can_change}
                />

                <InputError id={`${id}-error`} message={error} />

                {setting.type === 'series_format' && (
                    <>
                        <p className="text-sm text-muted-foreground">
                            {t('First number this year: :example', {
                                example: seriesPreview(String(value), sample),
                            })}
                        </p>
                        <SeriesProblem problem={problem} />
                    </>
                )}

                {setting.can_change && (
                    <div className="flex flex-wrap gap-2">
                        <Button
                            type="submit"
                            size="sm"
                            disabled={saving || problem !== null}
                        >
                            {t('Save :setting', { setting: setting.label })}
                        </Button>
                        {setting.set_here && (
                            <Button
                                type="button"
                                size="sm"
                                variant="secondary"
                                disabled={saving}
                                onClick={() => {
                                    setSaving(true);
                                    router.post(
                                        resetSetting().url,
                                        { key: setting.key, level },
                                        answer,
                                    );
                                }}
                            >
                                {t('Reset :setting to the level above', {
                                    setting: setting.label,
                                })}
                            </Button>
                        )}
                    </div>
                )}
            </form>
        </li>
    );
}

function SettingInput({
    id,
    setting,
    value,
    onChange,
    disabled,
}: {
    id: string;
    setting: Setting;
    value: Value;
    onChange: (value: Value) => void;
    disabled: boolean;
}) {
    const { t } = useTrans();

    if (setting.type === 'bool') {
        return (
            <input
                id={id}
                data-field="value"
                type="checkbox"
                checked={Boolean(value)}
                disabled={disabled}
                onChange={(event) => onChange(event.target.checked)}
            />
        );
    }

    if (setting.type === 'enum') {
        return (
            <select
                id={id}
                data-field="value"
                className={selectClass}
                value={String(value)}
                disabled={disabled}
                onChange={(event) => onChange(event.target.value)}
            >
                {Object.entries(setting.options).map(([key, label]) => (
                    <option key={key} value={key}>
                        {label}
                    </option>
                ))}
            </select>
        );
    }

    if (setting.type === 'list' || setting.type === 'expense_accounts') {
        const chosen = Array.isArray(value) ? value : [];

        if (Object.keys(setting.options).length === 0) {
            return (
                <p id={id} className="text-sm text-muted-foreground">
                    {setting.type === 'expense_accounts'
                        ? t(
                              'No expense accounts to choose from. Add one under Direct or Indirect expenses in the chart of accounts.',
                          )
                        : t('Nothing to choose from.')}
                </p>
            );
        }

        return (
            <fieldset id={id} className="flex flex-wrap gap-4">
                <legend className="sr-only">{setting.label}</legend>
                {Object.entries(setting.options).map(([key, label]) => (
                    <label
                        key={key}
                        className="flex items-center gap-2 text-sm"
                    >
                        <input
                            type="checkbox"
                            checked={chosen.includes(key)}
                            disabled={disabled}
                            onChange={(event) =>
                                onChange(
                                    event.target.checked
                                        ? [...chosen, key]
                                        : chosen.filter((item) => item !== key),
                                )
                            }
                        />
                        {label}
                    </label>
                ))}
            </fieldset>
        );
    }

    return (
        <Input
            id={id}
            data-field="value"
            value={String(value)}
            disabled={disabled}
            inputMode={
                setting.type === 'paise' || setting.type === 'int'
                    ? 'decimal'
                    : undefined
            }
            className={
                setting.type === 'series_format'
                    ? 'max-w-sm font-mono'
                    : 'max-w-md'
            }
            onChange={(event) => onChange(event.target.value)}
        />
    );
}

function currentYear(): number {
    const now = new Date();

    return now.getMonth() >= 3 ? now.getFullYear() : now.getFullYear() - 1;
}

BusinessSettings.layout = {
    breadcrumbs: [{ title: tk('Settings'), href: settingsIndex() }],
};
