import { Form, Link, usePage } from '@inertiajs/react';
import { useState } from 'react';
import FormErrors from '@/components/form-errors';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTrans } from '@/lib/i18n';
import { end, leave, stepUp } from '@/routes/platform/support';
import { store as requestWrite } from '@/routes/platform/support/elevations';
import { index as supportAccessIndex } from '@/routes/support-access';
import { formatTime } from '@/lib/dates';

export type SupportBannerProps = {
    session_id: string;
    read_only: boolean;
    write_permissions: string[];
    access_until: string | null;
    write_until: string | null;
    write_options: { key: string; description: string }[];
    write_minutes: { default: number; max: number };
    stepped_up: boolean;
};

export type SupportActivity = {
    open: { name: string; until: string | null } | null;
    pending: number;
};

/**
 * The Super Admin's banner in support mode (ADR 0024 §6): on every page of
 * the business, not dismissible. Shows read-only or write access, when it
 * ends, and lets the Super Admin ask for write access, leave or end.
 */
export function SupportBanner() {
    const { t, locale } = useTrans();
    const { support, tenant } = usePage().props as {
        support?: SupportBannerProps | null;
        tenant?: { name: string } | null;
    };
    const [asking, setAsking] = useState(false);

    if (!support) {
        return null;
    }

    return (
        <section
            aria-label={t('Support mode')}
            className="border-b-2 border-warning-foreground/40 bg-warning px-4 py-2 text-sm text-warning-foreground"
        >
            <p
                role="status"
                className="flex flex-wrap items-center gap-x-3 gap-y-1"
            >
                <strong>{t('Support mode')}</strong>
                <span>
                    {support.read_only
                        ? t('Read-only')
                        : t('Write access until :time', {
                              time: formatTime(support.write_until, locale),
                          })}
                </span>
                <span>{tenant?.name}</span>
                <span>
                    {t('Ends at :time', {
                        time: formatTime(support.access_until, locale),
                    })}
                </span>
                <span className="ml-auto flex flex-wrap gap-2">
                    {support.read_only && support.write_options.length > 0 && (
                        <Button
                            type="button"
                            size="sm"
                            variant="secondary"
                            onClick={() => setAsking(!asking)}
                            aria-expanded={asking}
                        >
                            {t('Request write access')}
                        </Button>
                    )}
                    <Form noValidate {...leave.form()}>
                        {({ processing }) => (
                            <>
                                <FormErrors />
                                <Button
                                    type="submit"
                                    size="sm"
                                    variant="secondary"
                                    disabled={processing}
                                >
                                    {t('Leave support mode')}
                                </Button>
                            </>
                        )}
                    </Form>
                    <Form noValidate {...end.form()}>
                        {({ processing }) => (
                            <>
                                <FormErrors />
                                <Button
                                    type="submit"
                                    size="sm"
                                    variant="destructive"
                                    disabled={processing}
                                >
                                    {t('End support session')}
                                </Button>
                            </>
                        )}
                    </Form>
                </span>
            </p>
            {asking && <RequestWriteAccess support={support} />}
        </section>
    );
}

function RequestWriteAccess({ support }: { support: SupportBannerProps }) {
    const { t } = useTrans();

    if (!support.stepped_up) {
        return <StepUpForm />;
    }

    return (
        <Form
            noValidate
            {...requestWrite.form()}
            resetOnSuccess
            className="mt-2 grid max-w-xl gap-2"
        >
            {({ processing, errors }) => (
                <fieldset className="grid gap-2">
                    <legend className="font-medium">
                        {t('Request write access')}
                    </legend>
                    <FormErrors />
                    {support.write_options.map((option) => (
                        <label
                            key={option.key}
                            className="flex items-center gap-2"
                        >
                            <input
                                type="checkbox"
                                name="permissions[]"
                                value={option.key}
                            />
                            {option.description}
                        </label>
                    ))}
                    <InputError message={errors.permissions} />
                    <Label htmlFor="write-reason">
                        {t('Reason (the owner sees it)')}
                    </Label>
                    <Input
                        id="write-reason"
                        name="reason"
                        required
                        minLength={20}
                        maxLength={500}
                        className="bg-background text-foreground"
                    />
                    <InputError
                        id="write-reason-error"
                        message={errors.reason}
                    />
                    <Label htmlFor="write-minutes">{t('Minutes')}</Label>
                    <Input
                        id="write-minutes"
                        name="minutes"
                        type="number"
                        min={15}
                        max={support.write_minutes.max}
                        defaultValue={support.write_minutes.default}
                        required
                        className="w-28 bg-background text-foreground"
                    />
                    <InputError
                        id="write-minutes-error"
                        message={errors.minutes}
                    />
                    <div>
                        <Button type="submit" size="sm" disabled={processing}>
                            {t('Ask the owner')}
                        </Button>
                    </div>
                </fieldset>
            )}
        </Form>
    );
}

/**
 * Password and a current authenticator code (ADR 0024 §2): needed, within
 * 5 minutes, before entering a business or asking for write access.
 */
export function StepUpForm() {
    const { t } = useTrans();

    return (
        <Form
            noValidate
            {...stepUp.form()}
            resetOnSuccess
            className="mt-2 grid max-w-sm gap-2"
        >
            {({ processing, errors }) => (
                <fieldset className="grid gap-2">
                    <legend className="font-medium">
                        {t('Confirm it’s you')}
                    </legend>
                    <FormErrors />
                    <Label htmlFor="step-up-password">{t('Password')}</Label>
                    <Input
                        id="step-up-password"
                        name="password"
                        type="password"
                        autoComplete="current-password"
                        required
                        className="bg-background text-foreground"
                    />
                    <InputError
                        id="step-up-password-error"
                        message={errors.password}
                    />
                    <Label htmlFor="step-up-code">
                        {t('Code from your authenticator app')}
                    </Label>
                    <Input
                        id="step-up-code"
                        name="code"
                        inputMode="numeric"
                        autoComplete="one-time-code"
                        required
                        maxLength={10}
                        className="bg-background text-foreground"
                    />
                    <InputError id="step-up-code-error" message={errors.code} />
                    <div>
                        <Button type="submit" size="sm" disabled={processing}>
                            {t('Confirm for 5 minutes')}
                        </Button>
                    </div>
                </fieldset>
            )}
        </Form>
    );
}

/**
 * For the business's Admins (ADR 0024 §6): support is working here now, or
 * a request is waiting. Loaded after the page.
 */
export function SupportActivityBanner() {
    const { t, locale } = useTrans();
    const { supportActivity } = usePage().props as {
        supportActivity?: SupportActivity | null;
    };

    if (
        !supportActivity ||
        (supportActivity.open === null && supportActivity.pending === 0)
    ) {
        return null;
    }

    return (
        <p
            role="status"
            className="border-b border-warning-foreground/40 bg-warning px-4 py-2 text-sm text-warning-foreground"
        >
            {supportActivity.open !== null
                ? t(
                      ':name from support is working in your business until :time.',
                      {
                          name: supportActivity.open.name,
                          time: formatTime(supportActivity.open.until, locale),
                      },
                  )
                : t('A support access request is waiting for the owner.')}{' '}
            <Link
                href={supportAccessIndex()}
                className="font-medium underline underline-offset-4"
            >
                {t('View support access')}
            </Link>
        </p>
    );
}
