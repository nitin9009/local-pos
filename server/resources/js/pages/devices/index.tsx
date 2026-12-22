import { EmptyState } from '@local-pos/ui';
import { Form, Head, usePage } from '@inertiajs/react';
import { Monitor } from 'lucide-react';
import FormErrors from '@/components/form-errors';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { tk, useTrans } from '@/lib/i18n';
import {
    approve,
    handover,
    index as devicesIndex,
    reject,
    revoke,
} from '@/routes/devices';
import { store as createCode } from '@/routes/devices/codes';
import {
    archive as archiveCounter,
    rename as renameCounter,
    store as storeCounter,
} from '@/routes/devices/counters';
import { formatDateTime, formatTime } from '@/lib/dates';
import { selectClass } from '@/lib/select';

type Branch = { id: string; name: string };

type Counter = {
    id: string;
    branch_id: string;
    name: string;
    devices_in_use: number;
    code: string | null;
};

type Device = {
    id: string;
    name: string;
    status: 'pending' | 'active' | 'rejected' | 'revoked';
    branch: string;
    counter: string | null;
    fingerprint: string | null;
    app_version: string | null;
    key_protection: 'tpm' | 'software' | null;
    last_seen_at: string | null;
    signed_up_at: string | null;
    approved_by: string | null;
    reason: string | null;
    awaits_handover: boolean;
    /** Only for someone who may record the handover (ADR 0037). */
    handover: { invoice_example: string; credit_note_example: string } | null;
};

type Props = {
    branches: Branch[];
    counters: Counter[];
    devices: Device[];
    confirmLength: number;
};

type Enrolment = {
    counter_id: string;
    counter: string;
    code: string;
    expires_at: string;
};

/**
 * Counters and devices (ADR 0022). A counter PC signs up with a one-time
 * code, then waits here until someone approves it by typing the start of
 * the key code the PC shows. Approved devices can be revoked at once.
 * The server checks every change again at the branch concerned.
 */
export default function DevicesIndex({
    branches,
    counters,
    devices,
    confirmLength,
}: Props) {
    const { t } = useTrans();
    const page = usePage();
    const enrolment = page.flash?.enrolment as Enrolment | undefined;
    const pending = devices.filter((device) => device.status === 'pending');
    const active = devices.filter((device) => device.status === 'active');
    const ended = devices.filter(
        (device) => device.status === 'revoked' || device.status === 'rejected',
    );
    const replaced = devices.filter((device) => device.awaits_handover);

    return (
        <>
            <Head title={t('Counters and devices')} />
            <div className="flex flex-1 flex-col gap-8 p-4 md:p-6">
                <Heading
                    title={t('Counters and devices')}
                    description={t(
                        'Counter PCs sign up with a one-time code and work only after you approve them. Revoke a lost or replaced PC here.',
                    )}
                />

                {enrolment && <SignUpCode enrolment={enrolment} />}

                {branches.length === 0 ? (
                    <EmptyState
                        icon={<Monitor />}
                        title={t('No branches to manage')}
                        description={t(
                            'You can manage counters and devices only at branches where you hold that permission.',
                        )}
                    />
                ) : (
                    <>
                        {pending.length > 0 && (
                            <section
                                aria-labelledby="pending-heading"
                                className="grid gap-4"
                            >
                                <h2
                                    id="pending-heading"
                                    className="text-lg font-semibold"
                                >
                                    {t('Waiting for approval')}
                                </h2>
                                <ul className="grid gap-4">
                                    {pending.map((device) => (
                                        <PendingDevice
                                            key={device.id}
                                            device={device}
                                            confirmLength={confirmLength}
                                        />
                                    ))}
                                </ul>
                            </section>
                        )}

                        {replaced.length > 0 && (
                            <section
                                aria-labelledby="replaced-heading"
                                className="grid gap-4"
                            >
                                <h2
                                    id="replaced-heading"
                                    className="text-lg font-semibold"
                                >
                                    {t(
                                        'Replaced PCs: record their last numbers',
                                    )}
                                </h2>
                                <p className="text-sm text-muted-foreground">
                                    {t(
                                        'A replaced PC may have printed bills it never sent. Before its counter gets a new device, an Admin enters the last numbers on its receipts, or confirms that nothing is missing. The new device starts after them.',
                                    )}
                                </p>
                                <ul className="grid gap-4">
                                    {replaced.map((device) => (
                                        <ReplacedDevice
                                            key={device.id}
                                            device={device}
                                        />
                                    ))}
                                </ul>
                            </section>
                        )}

                        <CountersSection
                            branches={branches}
                            counters={counters}
                        />

                        <section
                            aria-labelledby="devices-heading"
                            className="grid gap-4"
                        >
                            <h2
                                id="devices-heading"
                                className="text-lg font-semibold"
                            >
                                {t('Approved devices')}
                            </h2>
                            {active.length === 0 ? (
                                <p className="text-sm text-muted-foreground">
                                    {t(
                                        'No approved devices yet. Create a sign-up code for a counter to add one.',
                                    )}
                                </p>
                            ) : (
                                <ul className="grid gap-4">
                                    {active.map((device) => (
                                        <ActiveDevice
                                            key={device.id}
                                            device={device}
                                        />
                                    ))}
                                </ul>
                            )}
                        </section>

                        {ended.length > 0 && (
                            <section
                                aria-labelledby="ended-heading"
                                className="grid gap-4"
                            >
                                <h2
                                    id="ended-heading"
                                    className="text-lg font-semibold"
                                >
                                    {t('Revoked and rejected')}
                                </h2>
                                <ul className="grid gap-2">
                                    {ended.map((device) => (
                                        <EndedDevice
                                            key={device.id}
                                            device={device}
                                        />
                                    ))}
                                </ul>
                            </section>
                        )}
                    </>
                )}
            </div>
        </>
    );
}

function SignUpCode({ enrolment }: { enrolment: Enrolment }) {
    const { t, locale } = useTrans();

    return (
        <section
            role="status"
            aria-labelledby="code-heading"
            className="grid gap-2 rounded-xl border-2 border-primary p-4"
        >
            <h2 id="code-heading" className="text-base font-semibold">
                {t('Sign-up code for :counter', {
                    counter: enrolment.counter,
                })}
            </h2>
            <p className="font-mono text-3xl tracking-widest select-all">
                {enrolment.code}
            </p>
            <p className="text-sm text-muted-foreground">
                {t(
                    'Type this code on the counter PC before :time. It works once and is shown only now.',
                    { time: formatTime(enrolment.expires_at, locale) },
                )}
            </p>
        </section>
    );
}

function PendingDevice({
    device,
    confirmLength,
}: {
    device: Device;
    confirmLength: number;
}) {
    const { t, locale } = useTrans();

    return (
        <li className="grid gap-4 rounded-xl border p-4">
            <DeviceTitle device={device} />
            <p className="text-sm text-muted-foreground">
                {t('Signed up :when', {
                    when: formatRelative(device.signed_up_at, locale),
                })}
            </p>
            <p className="text-sm">
                {t('Key storage: :storage', {
                    storage: keyStorage(device.key_protection, t),
                })}
            </p>
            <div className="grid gap-4 md:grid-cols-2">
                <Form
                    noValidate
                    {...approve.form(device.id)}
                    options={{ preserveScroll: true }}
                    className="grid gap-2"
                >
                    {({ processing, errors }) => (
                        <fieldset className="grid gap-2">
                            <legend className="text-sm font-medium">
                                {t('Approve')}
                            </legend>
                            <FormErrors />
                            <Label htmlFor={`confirm-${device.id}`}>
                                {t(
                                    'First :count characters of the key code shown on the PC',
                                    { count: confirmLength },
                                )}
                            </Label>
                            <Input
                                id={`confirm-${device.id}`}
                                name="fingerprint_start"
                                required
                                autoComplete="off"
                                maxLength={confirmLength + 2}
                                className="font-mono uppercase"
                            />
                            <InputError
                                id={`confirm-${device.id}-error`}
                                message={errors.fingerprint_start}
                            />
                            <div>
                                <Button
                                    type="submit"
                                    size="sm"
                                    disabled={processing}
                                >
                                    {t('Approve :name', { name: device.name })}
                                </Button>
                            </div>
                        </fieldset>
                    )}
                </Form>
                <ReasonForm
                    action={reject.form(device.id)}
                    id={`reject-${device.id}`}
                    legend={t('Reject')}
                    submit={t('Reject :name', { name: device.name })}
                />
            </div>
        </li>
    );
}

function ActiveDevice({ device }: { device: Device }) {
    const { t, locale } = useTrans();

    return (
        <li className="grid gap-4 rounded-xl border p-4">
            <DeviceTitle device={device} />
            <dl className="grid gap-x-6 gap-y-1 text-sm sm:grid-cols-[auto_1fr]">
                <dt className="text-muted-foreground">{t('Last seen')}</dt>
                <dd>
                    {device.last_seen_at ? (
                        <time
                            dateTime={device.last_seen_at}
                            title={formatDateTime(device.last_seen_at, locale)}
                        >
                            {formatRelative(device.last_seen_at, locale)}
                        </time>
                    ) : (
                        t('Not yet')
                    )}
                </dd>
                <dt className="text-muted-foreground">{t('Key code')}</dt>
                <dd className="font-mono">{device.fingerprint}</dd>
                <dt className="text-muted-foreground">{t('App version')}</dt>
                <dd>{device.app_version ?? t('Not reported')}</dd>
                <dt className="text-muted-foreground">{t('Key storage')}</dt>
                <dd>{keyStorage(device.key_protection, t)}</dd>
                <dt className="text-muted-foreground">{t('Approved by')}</dt>
                <dd>{device.approved_by ?? '—'}</dd>
            </dl>
            <ReasonForm
                action={revoke.form(device.id)}
                id={`revoke-${device.id}`}
                legend={t('Revoke')}
                submit={t('Revoke :name', { name: device.name })}
                destructive
            />
        </li>
    );
}

function EndedDevice({ device }: { device: Device }) {
    const { t } = useTrans();

    return (
        <li className="flex flex-wrap items-center gap-2 rounded-md border px-3 py-2 text-sm">
            <span className="font-medium">{device.name}</span>
            <Badge variant="secondary">
                {device.status === 'revoked' ? t('Revoked') : t('Rejected')}
            </Badge>
            <span className="text-muted-foreground">
                {device.counter
                    ? t(':counter at :branch', {
                          counter: device.counter,
                          branch: device.branch,
                      })
                    : device.branch}
            </span>
            {device.reason && (
                <span className="text-muted-foreground">
                    {t('Reason: :reason', { reason: device.reason })}
                </span>
            )}
        </li>
    );
}

function ReplacedDevice({ device }: { device: Device }) {
    const { t } = useTrans();
    const form = device.handover;

    return (
        <li className="grid gap-4 rounded-xl border p-4">
            <DeviceTitle device={device} />
            {form === null ? (
                <p className="text-sm text-muted-foreground" role="status">
                    {t(
                        'Waiting for an Admin to record the last numbers this PC printed.',
                    )}
                </p>
            ) : (
                <Form
                    noValidate
                    {...handover.form(device.id)}
                    options={{ preserveScroll: true }}
                    className="grid gap-3"
                >
                    {({ processing, errors }) => (
                        <>
                            <FormErrors />
                            <div className="grid gap-2">
                                <Label htmlFor={`last-invoice-${device.id}`}>
                                    {t('Last invoice number on its receipts')}
                                </Label>
                                <Input
                                    id={`last-invoice-${device.id}`}
                                    name="last_invoice"
                                    maxLength={16}
                                    autoComplete="off"
                                    aria-describedby={`last-invoice-${device.id}-hint`}
                                />
                                <p
                                    id={`last-invoice-${device.id}-hint`}
                                    className="text-sm text-muted-foreground"
                                >
                                    {t('Like :example', {
                                        example: form.invoice_example,
                                    })}
                                </p>
                                <InputError
                                    id={`last-invoice-${device.id}-error`}
                                    message={errors.last_invoice}
                                />
                            </div>
                            <div className="grid gap-2">
                                <Label
                                    htmlFor={`last-credit-note-${device.id}`}
                                >
                                    {t(
                                        'Last credit note number on its receipts',
                                    )}
                                </Label>
                                <Input
                                    id={`last-credit-note-${device.id}`}
                                    name="last_credit_note"
                                    maxLength={16}
                                    autoComplete="off"
                                    aria-describedby={`last-credit-note-${device.id}-hint`}
                                />
                                <p
                                    id={`last-credit-note-${device.id}-hint`}
                                    className="text-sm text-muted-foreground"
                                >
                                    {t('Like :example', {
                                        example: form.credit_note_example,
                                    })}
                                </p>
                                <InputError
                                    id={`last-credit-note-${device.id}-error`}
                                    message={errors.last_credit_note}
                                />
                            </div>
                            <div className="flex items-start gap-2">
                                <input
                                    id={`nothing-missing-${device.id}`}
                                    type="checkbox"
                                    name="nothing_missing"
                                    value="1"
                                    className="mt-0.5 size-4"
                                />
                                <label
                                    htmlFor={`nothing-missing-${device.id}`}
                                    className="text-sm"
                                >
                                    {t(
                                        'For any number left blank, nothing is missing: the server has every bill this PC printed.',
                                    )}
                                </label>
                            </div>
                            <div>
                                <Button
                                    type="submit"
                                    size="sm"
                                    disabled={processing}
                                >
                                    {t('Record the last numbers of :name', {
                                        name: device.name,
                                    })}
                                </Button>
                            </div>
                        </>
                    )}
                </Form>
            )}
        </li>
    );
}

function DeviceTitle({ device }: { device: Device }) {
    const { t } = useTrans();

    return (
        <div className="flex flex-wrap items-center gap-2">
            <h3 className="text-base font-semibold">{device.name}</h3>
            <span className="text-sm text-muted-foreground">
                {device.counter
                    ? t(':counter at :branch', {
                          counter: device.counter,
                          branch: device.branch,
                      })
                    : device.branch}
            </span>
        </div>
    );
}

function ReasonForm({
    action,
    id,
    legend,
    submit,
    destructive = false,
}: {
    action: ReturnType<typeof reject.form>;
    id: string;
    legend: string;
    submit: string;
    destructive?: boolean;
}) {
    const { t } = useTrans();

    return (
        <Form
            noValidate
            {...action}
            options={{ preserveScroll: true }}
            resetOnSuccess
            className="grid gap-2"
        >
            {({ processing, errors }) => (
                <fieldset className="grid gap-2">
                    <legend className="text-sm font-medium">{legend}</legend>
                    <FormErrors />
                    <Label htmlFor={id}>
                        {t('Reason (kept in the audit log)')}
                    </Label>
                    <Input id={id} name="reason" required maxLength={500} />
                    <InputError id={`${id}-error`} message={errors.reason} />
                    <div>
                        <Button
                            type="submit"
                            size="sm"
                            variant={destructive ? 'destructive' : 'secondary'}
                            disabled={processing}
                        >
                            {submit}
                        </Button>
                    </div>
                </fieldset>
            )}
        </Form>
    );
}

function CountersSection({
    branches,
    counters,
}: {
    branches: Branch[];
    counters: Counter[];
}) {
    const { t } = useTrans();

    return (
        <section aria-labelledby="counters-heading" className="grid gap-4">
            <h2 id="counters-heading" className="text-lg font-semibold">
                {t('Counters')}
            </h2>

            {branches.map((branch) => {
                const inBranch = counters.filter(
                    (counter) => counter.branch_id === branch.id,
                );

                return (
                    <div
                        key={branch.id}
                        className="grid gap-3 rounded-xl border p-4"
                    >
                        <h3 className="text-base font-semibold">
                            {branch.name}
                        </h3>
                        {inBranch.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                {t('No counters in this branch yet.')}
                            </p>
                        ) : (
                            <ul className="grid gap-3">
                                {inBranch.map((counter) => (
                                    <CounterRow
                                        key={counter.id}
                                        counter={counter}
                                    />
                                ))}
                            </ul>
                        )}
                    </div>
                );
            })}

            <Form
                noValidate
                {...storeCounter.form()}
                options={{ preserveScroll: true }}
                resetOnSuccess
                className="grid max-w-xl gap-2"
            >
                {({ processing, errors }) => (
                    <fieldset className="grid gap-2">
                        <legend className="text-sm font-medium">
                            {t('Add a counter')}
                        </legend>
                        <FormErrors />
                        <Label htmlFor="counter-branch">{t('Branch')}</Label>
                        <select
                            id="counter-branch"
                            name="branch_id"
                            required
                            className={selectClass}
                        >
                            {branches.map((branch) => (
                                <option key={branch.id} value={branch.id}>
                                    {branch.name}
                                </option>
                            ))}
                        </select>
                        <Label htmlFor="counter-name">
                            {t('Counter name')}
                        </Label>
                        <Input
                            id="counter-name"
                            name="name"
                            required
                            maxLength={100}
                            placeholder={t('For example, Counter 1')}
                        />
                        <InputError
                            id="counter-name-error"
                            message={errors.name}
                        />
                        <Label htmlFor="counter-code">
                            {t(
                                'Counter code for invoice numbers (optional, up to 5 letters or digits)',
                            )}
                        </Label>
                        <Input
                            id="counter-code"
                            name="code"
                            maxLength={5}
                            className="max-w-24 font-mono uppercase"
                        />
                        <InputError
                            id="counter-code-error"
                            message={errors.code}
                        />
                        <div>
                            <Button
                                type="submit"
                                size="sm"
                                disabled={processing}
                            >
                                {t('Add counter')}
                            </Button>
                        </div>
                    </fieldset>
                )}
            </Form>
        </section>
    );
}

function CounterRow({ counter }: { counter: Counter }) {
    const { t, tc } = useTrans();

    return (
        <li className="grid gap-3 rounded-md border p-3">
            <div className="flex flex-wrap items-center gap-2">
                <span className="font-medium">{counter.name}</span>
                {counter.code && (
                    <span className="font-mono text-sm">{counter.code}</span>
                )}
                <span className="text-sm text-muted-foreground">
                    {tc(
                        ':count device in use|:count devices in use',
                        counter.devices_in_use,
                    )}
                </span>
            </div>
            <div className="flex flex-wrap items-end gap-3">
                <Form
                    noValidate
                    {...createCode.form(counter.id)}
                    options={{ preserveScroll: true }}
                >
                    {({ processing }) => (
                        <>
                            <FormErrors />
                            <Button
                                type="submit"
                                size="sm"
                                disabled={processing}
                            >
                                {t('Create sign-up code for :counter', {
                                    counter: counter.name,
                                })}
                            </Button>
                        </>
                    )}
                </Form>
                <Form
                    noValidate
                    {...renameCounter.form(counter.id)}
                    options={{ preserveScroll: true }}
                    className="flex flex-wrap items-end gap-2"
                >
                    {({ processing, errors }) => (
                        <>
                            <FormErrors className="basis-full" />
                            <div className="grid gap-1">
                                <Label htmlFor={`rename-${counter.id}`}>
                                    {t('New name')}
                                </Label>
                                <Input
                                    id={`rename-${counter.id}`}
                                    name="name"
                                    required
                                    maxLength={100}
                                    defaultValue={counter.name}
                                />
                                <InputError
                                    id={`rename-${counter.id}-error`}
                                    message={errors.name}
                                />
                            </div>
                            <div className="grid gap-1">
                                <Label htmlFor={`code-${counter.id}`}>
                                    {t('Code')}
                                </Label>
                                <Input
                                    id={`code-${counter.id}`}
                                    name="code"
                                    maxLength={5}
                                    defaultValue={counter.code ?? ''}
                                    className="w-20 font-mono uppercase"
                                />
                                <InputError
                                    id={`code-${counter.id}-error`}
                                    message={errors.code}
                                />
                            </div>
                            <Button
                                type="submit"
                                size="sm"
                                variant="secondary"
                                disabled={processing}
                            >
                                {t('Save :counter', {
                                    counter: counter.name,
                                })}
                            </Button>
                        </>
                    )}
                </Form>
                <Form
                    noValidate
                    {...archiveCounter.form(counter.id)}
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
                            >
                                {t('Archive :counter', {
                                    counter: counter.name,
                                })}
                            </Button>
                        </>
                    )}
                </Form>
            </div>
        </li>
    );
}

/**
 * Where the PC keeps its keys, as it reports it (ADR 0023 §6): in the TPM
 * chip, or in Windows' software key store.
 */
function keyStorage(
    protection: Device['key_protection'],
    t: (key: string) => string,
): string {
    if (protection === 'tpm') {
        return t('TPM chip (hardware)');
    }

    if (protection === 'software') {
        return t('Software only');
    }

    return t('Not reported');
}

function intlLocale(locale: string): string {
    return `${locale}-IN`;
}

/** "5 minutes ago", in the interface language. */
function formatRelative(iso: string | null, locale: string): string {
    if (iso === null) {
        return '';
    }

    const seconds = Math.round((new Date(iso).getTime() - Date.now()) / 1000);
    const format = new Intl.RelativeTimeFormat(intlLocale(locale), {
        numeric: 'auto',
    });
    const units: [Intl.RelativeTimeFormatUnit, number][] = [
        ['day', 86400],
        ['hour', 3600],
        ['minute', 60],
    ];

    for (const [unit, size] of units) {
        if (Math.abs(seconds) >= size) {
            return format.format(Math.round(seconds / size), unit);
        }
    }

    return format.format(seconds, 'second');
}

DevicesIndex.layout = {
    breadcrumbs: [
        {
            title: tk('Counters and devices'),
            href: devicesIndex(),
        },
    ],
};
