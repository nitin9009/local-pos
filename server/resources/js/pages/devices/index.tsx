import { EmptyState, moveReasonLabel } from '@local-pos/ui';
import { Form, Head, Link, usePage } from '@inertiajs/react';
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
import { show as counterShow } from '@/routes/counter';
import { store as createCode } from '@/routes/devices/codes';
import {
    accept as acceptHeld,
    reject as rejectHeld,
} from '@/routes/devices/held';
import {
    accept as acceptBill,
    reject as rejectBill,
} from '@/routes/devices/bills';
import { decide as decidePayOut } from '@/routes/devices/pay-outs';
import { index as companiesIndex } from '@/routes/companies';
import { index as billsIndex } from '@/routes/bills';
import {
    archive as archiveCounter,
    rename as renameCounter,
    store as storeCounter,
} from '@/routes/devices/counters';
import { formatDate, formatDateTime, formatTime } from '@/lib/dates';
import { selectClass } from '@/lib/select';
import { formatRupees } from '@/lib/money';
import { useState } from 'react';

type Branch = { id: string; name: string };

type Counter = {
    id: string;
    branch_id: string;
    name: string;
    devices_in_use: number;
    code: string | null;
    /** Chosen when it is created, never changed (ADR 0035). */
    kind: 'device' | 'web';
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
    handover:
        | (HandoverExamples & {
              /** This financial year, like "2026-27". */
              year: string;
              /** The year before, while it is open (ADR 0037 amendment). */
              earlier: (HandoverExamples & { year: number; label: string })[];
          })
        | null;
    /** A counter device's sync (ADR 0039); null for one never approved. */
    sync: DeviceSync | null;
    attention: 'sequence_conflict' | null;
};

type HandoverExamples = {
    invoice_example: string;
    bill_of_supply_example: string;
    credit_note_example: string;
};

type DeviceSync = {
    last_pull_at: string | null;
    last_push_at: string | null;
    outbox_count: number | null;
    /** By the counter's own clock. */
    outbox_oldest_at: string | null;
    outbox_reported_at: string | null;
    /** How long the oldest unsent bill has waited, by the server. */
    outbox_warning: 'hour' | 'day' | null;
    /** The counter's bills (ADR 0044): posted, waiting, held by the poster, and posted with figures that differ. */
    posted: number;
    waiting_to_post: number;
    bills_held: number;
    figures_differ: number;
    counter_id: string | null;
    /** Entries in the quarantine (ADR 0039). */
    held: number;
    /** Bills and notes a closed shift waits for (S7b-3a); null when none waits. */
    shift_close_waiting?: number | null;
};

type HeldEntry = {
    id: string;
    device: string;
    counter: string | null;
    counter_code: string | null;
    kind: string;
    /** An exchange's new bill, sent in the same entry (ADR 0044). */
    exchange_number: string | null;
    seq: number;
    reason: string;
    detail: string | null;
    received_at: string | null;
    device_time: string | null;
    /** The number a bill printed, if it is a bill that can be read. */
    number: string | null;
    date: string | null;
    can_decide: boolean;
};

/** A counter's bill, stored and numbered, that the poster held (ADR 0044). */
type HeldBill = {
    id: string;
    device: string;
    counter: string | null;
    counter_code: string | null;
    kind: string;
    /** A credit note that settles a new bill sent with it. */
    exchange: boolean;
    number: string;
    date: string;
    /** As held, or what its bill became since (bill_posted, bill_rejected). */
    reason: string;
    detail: string | null;
    /** Why only Reject is offered; null when accepting may post it. */
    accept_refusal: string | null;
    held_at: string | null;
    can_decide: boolean;
};

/** A counter app's pay-out the server couldn't post (S7b-3b). */
type HeldPayOut = {
    id: string;
    device: string;
    counter: string | null;
    counter_code: string | null;
    /** petty_expense, owner_drawings or owner_capital */
    what: string;
    direction: 'in' | 'out';
    amount_paise: number;
    note: string | null;
    /** Null when the account it named isn't in the company's chart. */
    recorded_account: string | null;
    cashier: string;
    moved_at: string;
    reason: string;
    detail: string;
    held_at: string | null;
    can_decide: boolean;
    by_directors: boolean;
    /** The company's petty expense accounts. */
    accounts: { id: string; name: string }[];
    /** The director the counter named, when it is one in use (ADR 0044 D3). */
    director_id: string | null;
    /** A company's owner's cash: each director the Admin may choose, with the checks on their balance as on the move's day (D6). */
    directors: { id: string; name: string; warnings: string[] }[];
    /** While the shared Directors' loan account isn't split: the line each warning adds. */
    shared_note: string | null;
};

type Props = {
    branches: Branch[];
    counters: Counter[];
    devices: Device[];
    held: HeldEntry[];
    heldTotal: number;
    heldBills: HeldBill[];
    heldPayOuts: HeldPayOut[];
    canViewBills: boolean;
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
    held,
    heldTotal,
    heldBills,
    heldPayOuts,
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

                        {heldBills.length > 0 && (
                            <HeldBillsSection bills={heldBills} />
                        )}

                        {heldPayOuts.length > 0 && (
                            <HeldPayOutsSection payOuts={heldPayOuts} />
                        )}

                        {held.length > 0 && (
                            <HeldSection held={held} total={heldTotal} />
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
            {device.key_protection === 'software' && (
                <p
                    role="note"
                    className="rounded-md border border-destructive p-3 text-sm"
                >
                    {t(
                        'Key kept in software (no TPM). Anyone who can sign in to this PC’s Windows account could copy the device’s key. Approve only a PC you trust.',
                    )}
                </p>
            )}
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
            {device.attention && <Attention />}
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
                {device.sync && <SyncRows sync={device.sync} />}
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
        <li className="grid gap-2 rounded-md border px-3 py-2 text-sm">
            <div className="flex flex-wrap items-center gap-2">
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
            </div>
            {/* What it sent stays counted after it is revoked. */}
            {device.sync && (
                <dl className="grid gap-x-6 gap-y-1 sm:grid-cols-[auto_1fr]">
                    <BillCountRows sync={device.sync} />
                </dl>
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
                            <HandoverYear
                                id={device.id}
                                label={form.year}
                                year={null}
                                examples={form}
                                errors={errors}
                            />
                            {form.earlier.map((year) => (
                                <HandoverYear
                                    key={year.year}
                                    id={`${device.id}-${year.year}`}
                                    label={year.label}
                                    year={year.year}
                                    examples={year}
                                    errors={errors}
                                />
                            ))}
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

/**
 * One financial year's last numbers. The current year's fields are
 * last_invoice and the others; an earlier year's are earlier[<year>][…].
 */
function HandoverYear({
    id,
    label,
    year,
    examples,
    errors,
}: {
    id: string;
    label: string;
    /** Null for the current year. */
    year: number | null;
    examples: HandoverExamples;
    errors: Record<string, string | undefined>;
}) {
    const { t } = useTrans();
    const fields = [
        {
            name: 'last_invoice',
            slug: 'last-invoice',
            label: t('Last invoice number on its receipts'),
            example: examples.invoice_example,
        },
        {
            name: 'last_bill_of_supply',
            slug: 'last-bill-of-supply',
            label: t('Last bill of supply number on its receipts'),
            example: examples.bill_of_supply_example,
        },
        {
            name: 'last_credit_note',
            slug: 'last-credit-note',
            label: t('Last credit note number on its receipts'),
            example: examples.credit_note_example,
        },
    ];

    return (
        <fieldset className="grid gap-3">
            <legend className="mb-1 text-sm font-semibold">
                {t('Financial year :year', { year: label })}
            </legend>
            {fields.map((field) => {
                const control = `${field.slug}-${id}`;
                const key =
                    year === null
                        ? field.name
                        : `earlier.${year}.${field.name}`;
                const error = errors[key];

                return (
                    <div key={field.name} className="grid gap-2">
                        <Label htmlFor={control}>{field.label}</Label>
                        <Input
                            id={control}
                            name={
                                year === null
                                    ? field.name
                                    : `earlier[${year}][${field.name}]`
                            }
                            data-field={key}
                            maxLength={16}
                            autoComplete="off"
                            aria-invalid={error ? true : undefined}
                            aria-describedby={`${control}-hint${error ? ` ${control}-error` : ''}`}
                        />
                        <p
                            id={`${control}-hint`}
                            className="text-sm text-muted-foreground"
                        >
                            {t('Like :example', { example: field.example })}
                        </p>
                        <InputError id={`${control}-error`} message={error} />
                    </div>
                );
            })}
        </fieldset>
    );
}

/** The device's batches reused sequence numbers (ADR 0039). */
function Attention() {
    const { t } = useTrans();

    return (
        <div className="grid gap-1 rounded-md border border-destructive p-3 text-sm">
            <p className="font-semibold">{t('Needs attention')}</p>
            <p>
                {t(
                    'This PC sent entries the server already has, with other content: a forged batch, or a PC restored from a backup. Its new entries are refused. Revoke it and record its last numbers; what it sends after that waits here for an Admin.',
                )}
            </p>
        </div>
    );
}

/** When a counter last synced, and what waits on it and here (ADR 0039). */
function SyncRows({ sync }: { sync: DeviceSync }) {
    const { t, tc, locale } = useTrans();

    return (
        <>
            <dt className="text-muted-foreground">{t('Last pull')}</dt>
            <dd>
                <When iso={sync.last_pull_at} />
            </dd>
            <dt className="text-muted-foreground">{t('Last push')}</dt>
            <dd>
                <When iso={sync.last_push_at} />
            </dd>
            <dt className="text-muted-foreground">{t('Waiting on the PC')}</dt>
            <dd>
                {sync.outbox_count === null ? (
                    t('Not reported')
                ) : (
                    <>
                        {tc(
                            ':count entry not yet sent|:count entries not yet sent',
                            sync.outbox_count,
                        )}
                        {sync.outbox_count > 0 && sync.outbox_oldest_at && (
                            <>
                                {' '}
                                <span className="text-muted-foreground">
                                    {t('(the oldest bill made :when)', {
                                        when: formatRelative(
                                            sync.outbox_oldest_at,
                                            locale,
                                        ),
                                    })}
                                </span>
                            </>
                        )}
                        {sync.outbox_warning === 'day' ? (
                            <p className="font-medium text-destructive-foreground">
                                {t(
                                    'Bills have waited more than a day to reach the server. Check the PC’s internet connection today.',
                                )}
                            </p>
                        ) : sync.outbox_warning === 'hour' ? (
                            <p className="font-medium">
                                {t(
                                    'Bills have waited more than an hour to reach the server.',
                                )}
                            </p>
                        ) : null}
                    </>
                )}
            </dd>
            <BillCountRows sync={sync} />
        </>
    );
}

/** What a counter's device sent: posted, waiting, held, and the link to its bills. */
function BillCountRows({ sync }: { sync: DeviceSync }) {
    const { t, tc } = useTrans();
    const canViewBills = usePage<{ canViewBills: boolean }>().props
        .canViewBills;

    return (
        <>
            <dt className="text-muted-foreground">{t('Bills posted')}</dt>
            <dd>
                {sync.posted}
                {sync.figures_differ > 0 && (
                    <>
                        {' '}
                        <span className="text-muted-foreground">
                            {tc(
                                '(:count with figures that differ from the server’s)|(:count with figures that differ from the server’s)',
                                sync.figures_differ,
                            )}
                        </span>
                    </>
                )}
            </dd>
            <dt className="text-muted-foreground">
                {t('Bills waiting to post')}
            </dt>
            <dd>{sync.waiting_to_post}</dd>
            <dt className="text-muted-foreground">{t('Bills held')}</dt>
            <dd>{sync.bills_held}</dd>
            <dt className="text-muted-foreground">{t('Held for review')}</dt>
            <dd>{sync.held}</dd>
            {sync.shift_close_waiting !== undefined &&
                sync.shift_close_waiting !== null && (
                    <>
                        <dt className="text-muted-foreground">
                            {t('Shift close')}
                        </dt>
                        <dd>
                            {sync.shift_close_waiting > 0
                                ? tc(
                                      'Waiting for :count bill|Waiting for :count bills',
                                      sync.shift_close_waiting,
                                  )
                                : t('Not settled yet')}
                        </dd>
                    </>
                )}
            {canViewBills && sync.counter_id && (
                <dd className="sm:col-start-2">
                    <Link
                        href={billsIndex({
                            query: { counter: sync.counter_id },
                        })}
                        className="underline underline-offset-4"
                    >
                        {t('See this counter’s bills')}
                    </Link>
                </dd>
            )}
        </>
    );
}

/**
 * Counter bills stored and numbered that couldn't be posted (ADR 0044).
 * An Admin accepts one, and it posts as printed (figures that don't add
 * up with the gap to Round-off; a reason above ₹1), or rejects it with a
 * reason, and its number counts as cancelled.
 */
function HeldBillsSection({ bills }: { bills: HeldBill[] }) {
    const { t } = useTrans();

    return (
        <section aria-labelledby="held-bills-heading" className="grid gap-4">
            <h2 id="held-bills-heading" className="text-lg font-semibold">
                {t('Bills held before posting')}
            </h2>
            <p className="text-sm text-muted-foreground">
                {t(
                    'These bills are recorded under the numbers they printed, but aren’t in the books yet. Accept one to post it as printed, or reject it with the reason: its number is then reported as cancelled.',
                )}
            </p>
            <ul className="grid gap-4">
                {bills.map((bill) => (
                    <HeldBillItem key={bill.id} bill={bill} />
                ))}
            </ul>
        </section>
    );
}

function HeldBillItem({ bill }: { bill: HeldBill }) {
    const { t, locale } = useTrans();
    const id = `accept-bill-${bill.id}`;

    return (
        <li className="grid gap-3 rounded-xl border p-4">
            <div className="flex flex-wrap items-center gap-2">
                <h3 className="text-base font-semibold">
                    {bill.exchange
                        ? t('Exchange: credit note :number', {
                              number: bill.number,
                          })
                        : heldKind({ kind: bill.kind, number: bill.number }, t)}
                </h3>
                <Badge variant="secondary">{holdReason(bill.reason, t)}</Badge>
            </div>
            <dl className="grid gap-x-6 gap-y-1 text-sm sm:grid-cols-[auto_1fr]">
                <dt className="text-muted-foreground">{t('Sent by')}</dt>
                <dd>{sentBy(bill, t)}</dd>
                <dt className="text-muted-foreground">{t('Bill date')}</dt>
                <dd>{formatDate(bill.date, locale)}</dd>
                <dt className="text-muted-foreground">{t('Held')}</dt>
                <dd>
                    <When iso={bill.held_at} />
                </dd>
                {bill.detail && (
                    <>
                        <dt className="text-muted-foreground">{t('Why')}</dt>
                        <dd>{bill.detail}</dd>
                    </>
                )}
            </dl>
            {!bill.can_decide ? (
                <p className="text-sm text-muted-foreground" role="status">
                    {t('Waiting for an Admin to accept or reject it.')}
                </p>
            ) : (
                <div className="grid gap-4 md:grid-cols-2">
                    {bill.accept_refusal !== null ? (
                        <p className="text-sm text-muted-foreground">
                            {bill.accept_refusal}
                        </p>
                    ) : (
                        <Form
                            noValidate
                            {...acceptBill.form(bill.id)}
                            options={{ preserveScroll: true }}
                            className="grid gap-2"
                        >
                            {({ processing, errors }) => (
                                <fieldset className="grid gap-2">
                                    <legend className="text-sm font-medium">
                                        {t('Accept')}
                                    </legend>
                                    <FormErrors />
                                    <Label htmlFor={id}>
                                        {t(
                                            'Reason (needed when the figures are more than ₹1 apart)',
                                        )}
                                    </Label>
                                    <Input
                                        id={id}
                                        name="reason"
                                        maxLength={500}
                                    />
                                    <InputError
                                        id={`${id}-error`}
                                        message={errors.reason}
                                    />
                                    <InputError
                                        id={`${id}-hold-error`}
                                        message={errors.hold}
                                    />
                                    <div>
                                        <Button
                                            type="submit"
                                            size="sm"
                                            disabled={processing}
                                        >
                                            {bill.kind === 'credit_note'
                                                ? t(
                                                      'Accept and post credit note :number',
                                                      {
                                                          number: bill.number,
                                                      },
                                                  )
                                                : t(
                                                      'Accept and post bill :number',
                                                      {
                                                          number: bill.number,
                                                      },
                                                  )}
                                        </Button>
                                    </div>
                                </fieldset>
                            )}
                        </Form>
                    )}
                    <ReasonForm
                        action={rejectBill.form(bill.id)}
                        id={`reject-bill-${bill.id}`}
                        legend={t('Reject')}
                        submit={
                            bill.kind === 'credit_note'
                                ? t('Reject credit note :number', {
                                      number: bill.number,
                                  })
                                : t('Reject bill :number', {
                                      number: bill.number,
                                  })
                        }
                        destructive
                    />
                </div>
            )}
        </li>
    );
}

/**
 * A counter app's pay-outs the server couldn't post (S7b-3b). The cash has
 * left the drawer, so an Admin never simply rejects one: it posts as
 * recorded, to another petty expense account, or to Cash short or over.
 */
function HeldPayOutsSection({ payOuts }: { payOuts: HeldPayOut[] }) {
    const { t } = useTrans();

    return (
        <section aria-labelledby="held-pay-outs-heading" className="grid gap-4">
            <h2 id="held-pay-outs-heading" className="text-lg font-semibold">
                {t('Pay-outs held before posting')}
            </h2>
            <p className="text-sm text-muted-foreground">
                {t(
                    'A counter paid these out of or into its drawer, but they couldn’t be posted. The cash has moved, so each is posted: as recorded, to another petty expense account, or to Cash short or over to be recovered from the cashier.',
                )}
            </p>
            <ul className="grid gap-4">
                {payOuts.map((payOut) => (
                    <HeldPayOutItem key={payOut.id} payOut={payOut} />
                ))}
            </ul>
        </section>
    );
}

function HeldPayOutItem({ payOut }: { payOut: HeldPayOut }) {
    const { t, locale } = useTrans();
    const petty = payOut.what === 'petty_expense';
    const [decision, setDecision] = useState(petty ? '' : 'as_recorded');
    const ownerOfCompany = !petty && payOut.by_directors;
    const [directorId, setDirectorId] = useState(
        payOut.director_id ??
            (payOut.directors.length === 1
                ? (payOut.directors[0]?.id ?? '')
                : ''),
    );
    const chosen = payOut.directors.find(
        (director) => director.id === directorId,
    );
    const directorWarnings =
        chosen === undefined || chosen.warnings.length === 0
            ? []
            : [
                  ...chosen.warnings,
                  ...(payOut.shared_note === null ? [] : [payOut.shared_note]),
              ];
    const id = `pay-out-${payOut.id}`;
    const what = moveReasonLabel(
        payOut.what,
        payOut.direction,
        t,
        payOut.by_directors,
    );
    const choices: [string, string][] = petty
        ? [
              ['as_recorded', t('Post it as recorded')],
              ['other_account', t('Post it to another petty expense account')],
              [
                  'short_over',
                  t(
                      'Post it to Cash short or over, to be recovered from the cashier',
                  ),
              ],
          ]
        : [['as_recorded', t('Post it as recorded')]];

    return (
        <li className="grid gap-3 rounded-xl border p-4">
            <div className="flex flex-wrap items-center gap-2">
                <h3 className="text-base font-semibold">
                    {t(':what ₹:amount', {
                        what,
                        amount: formatRupees(payOut.amount_paise),
                    })}
                </h3>
                <Badge variant="secondary">
                    {payOutHoldReason(payOut.reason, t)}
                </Badge>
            </div>
            <dl className="grid gap-x-6 gap-y-1 text-sm sm:grid-cols-[auto_1fr]">
                <dt className="text-muted-foreground">{t('Sent by')}</dt>
                <dd>{sentBy(payOut, t)}</dd>
                <dt className="text-muted-foreground">{t('Cashier')}</dt>
                <dd>{payOut.cashier}</dd>
                <dt className="text-muted-foreground">{t('Recorded')}</dt>
                <dd>{formatDateTime(payOut.moved_at, locale)}</dd>
                {petty && (
                    <>
                        <dt className="text-muted-foreground">
                            {t('Account it named')}
                        </dt>
                        <dd>
                            {payOut.recorded_account ??
                                t('Not in this company’s chart of accounts')}
                        </dd>
                    </>
                )}
                {payOut.note !== null && (
                    <>
                        <dt className="text-muted-foreground">
                            {t('What it was for')}
                        </dt>
                        <dd>{payOut.note}</dd>
                    </>
                )}
                <dt className="text-muted-foreground">{t('Why')}</dt>
                <dd>{payOut.detail}</dd>
            </dl>
            {!payOut.can_decide ? (
                <p className="text-sm text-muted-foreground" role="status">
                    {t('Waiting for an Admin to decide it.')}
                </p>
            ) : (
                <Form
                    noValidate
                    {...decidePayOut.form(payOut.id)}
                    errorBag={id}
                    options={{ preserveScroll: true }}
                    className="grid max-w-xl gap-3"
                >
                    {({ processing, errors }) => (
                        <>
                            <FormErrors />
                            <fieldset
                                className="grid gap-1"
                                aria-describedby={
                                    errors.decision
                                        ? `${id}-decision-error`
                                        : undefined
                                }
                            >
                                <legend className="text-sm font-medium">
                                    {t('Post it')}
                                </legend>
                                {choices.map(([value, label]) => (
                                    <label
                                        key={value}
                                        className="flex items-center gap-2 text-sm"
                                    >
                                        <input
                                            type="radio"
                                            name="decision"
                                            value={value}
                                            checked={decision === value}
                                            onChange={() => setDecision(value)}
                                        />
                                        {label}
                                    </label>
                                ))}
                                <InputError
                                    id={`${id}-decision-error`}
                                    message={errors.decision}
                                />
                            </fieldset>
                            {ownerOfCompany && (
                                <div className="grid gap-1">
                                    <Label htmlFor={`${id}-director`}>
                                        {t('Director')}
                                    </Label>
                                    {payOut.directors.length === 0 ? (
                                        <p className="text-sm text-muted-foreground">
                                            {t(
                                                'No director is recorded for this company yet.',
                                            )}{' '}
                                            <Link
                                                href={companiesIndex()}
                                                className="underline underline-offset-4"
                                            >
                                                {t(
                                                    'Add one on the Companies page',
                                                )}
                                            </Link>
                                        </p>
                                    ) : (
                                        <select
                                            id={`${id}-director`}
                                            name="director_id"
                                            className={selectClass}
                                            value={directorId}
                                            onChange={(event) =>
                                                setDirectorId(
                                                    event.target.value,
                                                )
                                            }
                                            aria-invalid={
                                                errors.director_id !== undefined
                                            }
                                            aria-describedby={cnIds(
                                                errors.director_id
                                                    ? `${id}-director-error`
                                                    : undefined,
                                                directorWarnings.length > 0
                                                    ? `${id}-director-warnings`
                                                    : undefined,
                                            )}
                                        >
                                            <option value="">
                                                {t('Choose the director')}
                                            </option>
                                            {payOut.directors.map(
                                                (director) => (
                                                    <option
                                                        key={director.id}
                                                        value={director.id}
                                                    >
                                                        {director.name}
                                                    </option>
                                                ),
                                            )}
                                        </select>
                                    )}
                                    <InputError
                                        id={`${id}-director-error`}
                                        message={errors.director_id}
                                    />
                                    {directorWarnings.length > 0 && (
                                        <div
                                            id={`${id}-director-warnings`}
                                            role="status"
                                            className="grid gap-1 rounded-md border border-warning-foreground/40 bg-warning p-3 text-sm text-warning-foreground"
                                        >
                                            <p className="font-medium">
                                                {t(
                                                    'Posted on this director’s balance as on the day it was recorded, it is flagged:',
                                                )}
                                            </p>
                                            {directorWarnings.map((warning) => (
                                                <p key={warning}>{warning}</p>
                                            ))}
                                        </div>
                                    )}
                                </div>
                            )}
                            {decision === 'other_account' && (
                                <div className="grid gap-1">
                                    <Label htmlFor={`${id}-account`}>
                                        {t('Petty expense account')}
                                    </Label>
                                    {payOut.accounts.length === 0 ? (
                                        <p className="text-sm text-muted-foreground">
                                            {t(
                                                'No petty expense accounts are chosen for this company. An Admin chooses them in Settings, under Shifts.',
                                            )}
                                        </p>
                                    ) : (
                                        <select
                                            id={`${id}-account`}
                                            name="account_id"
                                            className={selectClass}
                                            defaultValue=""
                                            aria-invalid={
                                                errors.account_id !== undefined
                                            }
                                            aria-describedby={
                                                errors.account_id
                                                    ? `${id}-account-error`
                                                    : undefined
                                            }
                                        >
                                            <option value="">
                                                {t('Choose an account')}
                                            </option>
                                            {payOut.accounts.map((account) => (
                                                <option
                                                    key={account.id}
                                                    value={account.id}
                                                >
                                                    {account.name}
                                                </option>
                                            ))}
                                        </select>
                                    )}
                                    <InputError
                                        id={`${id}-account-error`}
                                        message={errors.account_id}
                                    />
                                </div>
                            )}
                            <div className="grid gap-1">
                                <Label htmlFor={`${id}-reason`}>
                                    {t('Reason (kept in the audit log)')}
                                </Label>
                                <Input
                                    id={`${id}-reason`}
                                    name="reason"
                                    required
                                    maxLength={500}
                                    aria-invalid={errors.reason !== undefined}
                                    aria-describedby={
                                        errors.reason
                                            ? `${id}-reason-error`
                                            : undefined
                                    }
                                />
                                <InputError
                                    id={`${id}-reason-error`}
                                    message={errors.reason}
                                />
                            </div>
                            <div>
                                <Button
                                    type="submit"
                                    size="sm"
                                    disabled={processing}
                                >
                                    {t('Decide and post')}
                                </Button>
                            </div>
                        </>
                    )}
                </Form>
            )}
        </li>
    );
}

/** Space-separated IDs for aria-describedby, or undefined when none. */
function cnIds(...ids: (string | undefined)[]): string | undefined {
    const shown = ids.filter((each): each is string => each !== undefined);

    return shown.length === 0 ? undefined : shown.join(' ');
}

function payOutHoldReason(
    reason: string,
    t: ReturnType<typeof useTrans>['t'],
): string {
    switch (reason) {
        case 'account_not_chosen':
            return t('Not a petty expense account');
        case 'unknown_account':
            return t('Account not on the server');
        case 'account_archived':
            return t('Account archived');
        case 'no_open_year':
            return t('No financial year for its date');
        case 'director_not_named':
            return t('No director named');
        case 'unknown_director':
            return t('Director not on the server');
        default:
            return t('Couldn’t be posted');
    }
}

/**
 * Who sent a held entry: the device and its counter, or the device with
 * the counter's code when the two share a name.
 */
function sentBy(
    from: Pick<HeldBill, 'device' | 'counter' | 'counter_code'>,
    t: ReturnType<typeof useTrans>['t'],
): string {
    if (!from.counter) {
        return from.device;
    }

    if (from.counter !== from.device) {
        return t(':device at :counter', {
            device: from.device,
            counter: from.counter,
        });
    }

    return from.counter_code
        ? t(':device (counter :code)', {
              device: from.device,
              code: from.counter_code,
          })
        : from.device;
}

function holdReason(
    reason: string,
    t: ReturnType<typeof useTrans>['t'],
): string {
    switch (reason) {
        case 'figures_inconsistent':
            return t('Figures don’t add up');
        case 'bill_held':
            return t('Its bill is held');
        case 'bill_rejected':
            return t('Its bill was rejected');
        case 'bill_posted':
            return t('Its bill is in the books now');
        case 'return_exceeds_sale':
            return t('Returns more than is left');
        case 'unknown_item':
            return t('Item not on the server');
        case 'no_open_year':
            return t('No financial year for its date');
        case 'customer_refused':
            return t('Customer not found');
        case 'old_format':
            return t('Sent in an old format');
        default:
            return t('Couldn’t be posted');
    }
}

function When({ iso }: { iso: string | null }) {
    const { t, locale } = useTrans();

    return iso ? (
        <time dateTime={iso} title={formatDateTime(iso, locale)}>
            {formatRelative(iso, locale)}
        </time>
    ) : (
        <>{t('Not yet')}</>
    );
}

/**
 * The quarantine (ADR 0039): what a revoked PC sent, bills whose number
 * couldn't be recorded, and entries the server couldn't apply. An Admin
 * accepts a bill under its number or a corrected one, or rejects an entry
 * with a reason; a rejected bill's number is marked cancelled.
 */
function HeldSection({ held, total }: { held: HeldEntry[]; total: number }) {
    const { t } = useTrans();

    return (
        <section aria-labelledby="held-heading" className="grid gap-4">
            <h2 id="held-heading" className="text-lg font-semibold">
                {t('Held for review')}
            </h2>
            <p className="text-sm text-muted-foreground">
                {t(
                    'Counters sent these, but they weren’t applied. Nothing here is lost: accept a bill to record and post it, or reject an entry with the reason. A rejected bill’s number is reported as cancelled.',
                )}
            </p>
            {total > held.length && (
                <p className="text-sm" role="status">
                    {t('Showing the oldest :shown of :total.', {
                        shown: held.length,
                        total,
                    })}
                </p>
            )}
            <ul className="grid gap-4">
                {held.map((entry) => (
                    <HeldItem key={entry.id} entry={entry} />
                ))}
            </ul>
        </section>
    );
}

function HeldItem({ entry }: { entry: HeldEntry }) {
    const { t, locale } = useTrans();
    const isBill = entry.number !== null;

    return (
        <li className="grid gap-3 rounded-xl border p-4">
            <div className="flex flex-wrap items-center gap-2">
                <h3 className="text-base font-semibold">
                    {heldKind(entry, t)}
                </h3>
                <Badge variant="secondary">{heldReason(entry.reason, t)}</Badge>
            </div>
            <dl className="grid gap-x-6 gap-y-1 text-sm sm:grid-cols-[auto_1fr]">
                <dt className="text-muted-foreground">{t('Sent by')}</dt>
                <dd>{sentBy(entry, t)}</dd>
                {entry.exchange_number && (
                    <>
                        <dt className="text-muted-foreground">
                            {t('New bill')}
                        </dt>
                        <dd>{entry.exchange_number}</dd>
                    </>
                )}
                <dt className="text-muted-foreground">{t('Entry')}</dt>
                <dd>
                    {t('No. :seq in the PC’s sequence', { seq: entry.seq })}
                </dd>
                {entry.date && (
                    <>
                        <dt className="text-muted-foreground">
                            {t('Bill date')}
                        </dt>
                        <dd>{formatDate(entry.date, locale)}</dd>
                    </>
                )}
                <dt className="text-muted-foreground">{t('Received at')}</dt>
                <dd>
                    <When iso={entry.received_at} />
                </dd>
                {entry.device_time && (
                    <>
                        <dt className="text-muted-foreground">
                            {t('PC’s own clock')}
                        </dt>
                        <dd>{formatDateTime(entry.device_time, locale)}</dd>
                    </>
                )}
                {entry.detail && (
                    <>
                        <dt className="text-muted-foreground">{t('Why')}</dt>
                        <dd>{entry.detail}</dd>
                    </>
                )}
            </dl>
            {!entry.can_decide ? (
                <p className="text-sm text-muted-foreground" role="status">
                    {t('Waiting for an Admin to accept or reject it.')}
                </p>
            ) : (
                <div className="grid gap-4 md:grid-cols-2">
                    {isBill && <AcceptHeld entry={entry} />}
                    <ReasonForm
                        action={rejectHeld.form(entry.id)}
                        id={`reject-held-${entry.id}`}
                        legend={t('Reject')}
                        submit={
                            isBill
                                ? t('Reject bill :number', {
                                      number: entry.number ?? '',
                                  })
                                : t('Reject entry :seq', { seq: entry.seq })
                        }
                        destructive
                    />
                </div>
            )}
        </li>
    );
}

function AcceptHeld({ entry }: { entry: HeldEntry }) {
    const { t } = useTrans();
    const id = `accept-number-${entry.id}`;

    return (
        <Form
            noValidate
            {...acceptHeld.form(entry.id)}
            options={{ preserveScroll: true }}
            className="grid gap-2"
        >
            {({ processing, errors }) => (
                <fieldset className="grid gap-2">
                    <legend className="text-sm font-medium">
                        {t('Accept')}
                    </legend>
                    <FormErrors />
                    <Label htmlFor={id}>{t('Number to record')}</Label>
                    <Input
                        id={id}
                        name="number"
                        required
                        maxLength={16}
                        autoComplete="off"
                        defaultValue={entry.number ?? ''}
                        className="font-mono uppercase"
                        aria-describedby={`${id}-hint`}
                    />
                    <p
                        id={`${id}-hint`}
                        className="text-sm text-muted-foreground"
                    >
                        {t(
                            'The number it printed, or a missing number of the same counter if that one is taken.',
                        )}
                    </p>
                    <InputError id={`${id}-error`} message={errors.number} />
                    <div>
                        <Button type="submit" size="sm" disabled={processing}>
                            {t('Accept and record')}
                        </Button>
                    </div>
                </fieldset>
            )}
        </Form>
    );
}

function heldKind(
    entry: Pick<HeldEntry, 'kind' | 'number'>,
    t: ReturnType<typeof useTrans>['t'],
): string {
    switch (entry.kind) {
        case 'sales_invoice':
            return entry.number
                ? t('Invoice :number', { number: entry.number })
                : t('Invoice');
        case 'bill_of_supply':
            return entry.number
                ? t('Bill of supply :number', { number: entry.number })
                : t('Bill of supply');
        case 'credit_note':
            return entry.number
                ? t('Credit note :number', { number: entry.number })
                : t('Credit note');
        case 'pin_event':
            return t('PIN event');
        case 'bill_reprinted':
            return t('Bill reprinted');
        case 'credit_note_reprinted':
            return t('Credit note reprinted');
        case 'bill_discarded':
            return t('Held bill discarded');
        case 'customer':
            return t('New customer');
        default:
            return t('Entry of kind :kind', { kind: entry.kind });
    }
}

function heldReason(
    reason: string,
    t: ReturnType<typeof useTrans>['t'],
): string {
    switch (reason) {
        case 'device_revoked':
            return t('Sent after the PC was revoked');
        case 'sequence_conflict':
            return t('Reused a sequence number');
        case 'number_refused':
            return t('Number refused');
        case 'number_quarantined':
            return t('Number already used');
        case 'duplicate_bill':
            return t('Bill sent twice');
        case 'customer_refused':
            return t('Customer not saved');
        case 'unknown_kind':
            return t('Not known to the server');
        default:
            return t('Couldn’t be read');
    }
}

function DeviceTitle({ device }: { device: Device }) {
    const { t } = useTrans();

    return (
        <div className="flex flex-wrap items-center gap-2">
            <h3 className="text-base font-semibold">{device.name}</h3>
            {device.attention && (
                <Badge variant="destructive">{t('Needs attention')}</Badge>
            )}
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
                className="grid max-w-xl gap-2 rounded-xl border p-4"
            >
                {({ processing, errors }) => (
                    <fieldset className="grid gap-2">
                        <legend className="mb-3 text-base font-semibold">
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
                        <fieldset
                            className="grid gap-1"
                            aria-describedby="counter-kind-note"
                            data-field="kind"
                        >
                            <legend className="mb-1 text-sm font-medium">
                                {t('Where it bills')}
                            </legend>
                            <label className="flex items-center gap-2 text-sm">
                                <input
                                    type="radio"
                                    name="kind"
                                    value="device"
                                    defaultChecked
                                />
                                {t('On a PC with the counter app')}
                            </label>
                            <label className="flex items-center gap-2 text-sm">
                                <input type="radio" name="kind" value="web" />
                                {t(
                                    'In the browser, as a web counter at /counter',
                                )}
                            </label>
                            <p
                                id="counter-kind-note"
                                className="text-sm text-muted-foreground"
                            >
                                {t(
                                    'This choice is permanent. To switch later, create a new counter with a new code and archive this one.',
                                )}
                            </p>
                            <InputError
                                id="counter-kind-error"
                                message={errors.kind}
                            />
                        </fieldset>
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
                {counter.kind === 'web' ? (
                    <Badge variant="secondary">{t('Web counter')}</Badge>
                ) : (
                    <span className="text-sm text-muted-foreground">
                        {tc(
                            ':count device in use|:count devices in use',
                            counter.devices_in_use,
                        )}
                    </span>
                )}
            </div>
            <div className="flex flex-wrap items-end gap-3">
                {counter.kind === 'web' ? (
                    <Link
                        href={counterShow({ query: { counter: counter.id } })}
                        className="text-sm font-medium underline underline-offset-4"
                    >
                        {t('Open :counter at /counter', {
                            counter: counter.name,
                        })}
                    </Link>
                ) : (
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
                )}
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
