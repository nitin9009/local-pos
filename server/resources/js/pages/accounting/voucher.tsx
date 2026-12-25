import { voucherFlagLabel } from '@local-pos/ui';
import { Form, Head, Link } from '@inertiajs/react';
import { useId } from 'react';
import DateField from '@/components/date-field';
import FormErrors from '@/components/form-errors';
import FormField from '@/components/form-field';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatCalendarDate, formatDateTime } from '@/lib/dates';
import { tk, useTrans } from '@/lib/i18n';
import { formatRupees } from '@/lib/money';
import { formatQuantity } from '@/lib/quantity';
import {
    account as accountLedger,
    party as partyLedger,
} from '@/routes/ledgers';
import {
    creditNote as creditNoteRoute,
    invoice as billRoute,
} from '@/routes/bills';
import { index, reverse, show } from '@/routes/vouchers';
import { show as writeDownRoute } from '@/routes/stock-write-downs';
import type { VoucherKind } from './vouchers';
import { kindLabel } from './vouchers';

type Voucher = {
    id: string;
    company_id: string;
    company: string;
    number: string;
    kind: VoucherKind;
    document_date: string;
    posting_date: string;
    reported_late: boolean;
    narration: string | null;
    total_paise: number;
    posted_by: string | null;
    // A counter app's posting (S7b): the device, its counter and the cashier.
    posted_by_device: {
        device: string;
        counter: string;
        cashier: string | null;
    } | null;
    posted_at: string;
    /** Its review flags, each once (VoucherFlags). */
    flags: string[];
    reverses: { id: string; number: string } | null;
    reversal: { id: string; number: string } | null;
    /** The bill or credit note it posts, if the viewer may see it there (S8). */
    document: {
        kind: 'invoice' | 'credit_note';
        id: string;
        number: string;
    } | null;
    lines: {
        line_no: number;
        account_id: string;
        account: string;
        party_id: string | null;
        party: string | null;
        /** A sale's split, as GSTR-1 reads it: "5% · B2C · Madhya Pradesh (23)". */
        split: string | null;
        debit_paise: number;
        credit_paise: number;
    }[];
    /** The stock it moved, in each item's base unit; value only with see_cost_and_margin. */
    stock: StockLine[];
    /** A write-down run (ADR 0032, #121): its reason, and its two vouchers. */
    write_down: {
        id: string;
        reason: string;
        as_on: string;
        /** This is the run's second voucher, dated the day it was posted. */
        is_correction: boolean;
        voucher: { id: string; number: string };
        correction: { id: string; number: string } | null;
    } | null;
    /** Why the stock was adjusted, on a stock adjustment only (ADR 0032). */
    adjustment: {
        reason: string;
        note: string | null;
        itc: boolean;
    } | null;
};

type StockLine = {
    line_no: number;
    item: string;
    variant: string | null;
    godown: string;
    quantity: string;
    unit: string;
    /** The unit for exactly one: "pc". */
    per_unit: string;
    value_paise: number | null;
    /** A value written down or back, moving no quantity (ADR 0032, #121). */
    value_only?: 'down' | 'up' | null;
};

type Props = {
    voucher: Voucher;
    canReverse: boolean;
    reverseDefaults: ReverseDefaults;
};

/** The original's day; when it is locked, "first open day" ticked and the lock named. */
type ReverseDefaults = {
    date: string;
    first_open_day: boolean;
    locked_through: string | null;
};

const textareaClass =
    'min-h-20 w-full rounded-md border border-input bg-background px-3 py-2 text-sm focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none';

/**
 * One posted voucher (ADR 0031 §5): its two dates, its lines, and what
 * reversed it. It can't be edited; it can be reversed once.
 */
export default function VoucherPage({
    voucher,
    canReverse,
    reverseDefaults,
}: Props) {
    const { t, locale } = useTrans();

    return (
        <>
            <Head title={voucher.number} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <Heading
                    title={t(':kind :number', {
                        kind: t(kindLabel(voucher.kind)),
                        number: voucher.number,
                    })}
                    description={voucher.company}
                />

                <dl className="grid max-w-2xl gap-x-6 gap-y-2 text-sm sm:grid-cols-[max-content_1fr]">
                    <dt className="text-muted-foreground">{t('Date')}</dt>
                    <dd>{formatCalendarDate(voucher.document_date, locale)}</dd>
                    <dt className="text-muted-foreground">
                        {t('Entered in the books on')}
                    </dt>
                    <dd className="flex flex-wrap items-center gap-2">
                        {formatCalendarDate(voucher.posting_date, locale)}
                        {voucher.reported_late && (
                            <Badge variant="outline">
                                {t('Reported late')}
                            </Badge>
                        )}
                    </dd>
                    <dt className="text-muted-foreground">{t('Posted by')}</dt>
                    <dd>
                        {t(':name, :when', {
                            name: postedBy(voucher, t),
                            when: formatDateTime(voucher.posted_at, locale),
                        })}
                    </dd>
                    {voucher.flags.length > 0 && (
                        <>
                            <dt className="text-muted-foreground">
                                {t('Flags')}
                            </dt>
                            <dd>
                                <ul className="flex flex-col gap-1">
                                    {voucher.flags.map((flag) => (
                                        <li key={flag}>
                                            <Badge
                                                variant="outline"
                                                className="h-auto text-left whitespace-normal"
                                            >
                                                {voucherFlagLabel(
                                                    flag,
                                                    voucher.document_date,
                                                    t,
                                                )}
                                            </Badge>
                                        </li>
                                    ))}
                                </ul>
                            </dd>
                        </>
                    )}
                    {voucher.adjustment !== null && (
                        <>
                            <dt className="text-muted-foreground">
                                {t('Reason')}
                            </dt>
                            <dd>{voucher.adjustment.reason}</dd>
                        </>
                    )}
                    {voucher.write_down !== null && (
                        <>
                            <dt className="text-muted-foreground">
                                {t('Write-down')}
                            </dt>
                            <dd>
                                <Link
                                    href={writeDownRoute.url(
                                        voucher.write_down.id,
                                    )}
                                    className="underline underline-offset-4"
                                >
                                    {t(
                                        'Written down to net realisable value on :date',
                                        {
                                            date: formatCalendarDate(
                                                voucher.write_down.as_on,
                                                locale,
                                            ),
                                        },
                                    )}
                                </Link>
                                <span className="block">
                                    {t('Reason: :reason', {
                                        reason: voucher.write_down.reason,
                                    })}
                                </span>
                            </dd>
                            {voucher.write_down.is_correction ? (
                                <>
                                    <dt className="text-muted-foreground">
                                        {t('Corrects')}
                                    </dt>
                                    <dd>
                                        <Link
                                            href={show.url(
                                                voucher.write_down.voucher.id,
                                            )}
                                            className="underline underline-offset-4"
                                        >
                                            {voucher.write_down.voucher.number}
                                        </Link>
                                        <span className="block text-muted-foreground">
                                            {t(
                                                'The share of units that left after the write-down’s day, back from cost of goods sold.',
                                            )}
                                        </span>
                                    </dd>
                                </>
                            ) : (
                                voucher.write_down.correction !== null && (
                                    <>
                                        <dt className="text-muted-foreground">
                                            {t('Corrected by')}
                                        </dt>
                                        <dd>
                                            <Link
                                                href={show.url(
                                                    voucher.write_down
                                                        .correction.id,
                                                )}
                                                className="underline underline-offset-4"
                                            >
                                                {
                                                    voucher.write_down
                                                        .correction.number
                                                }
                                            </Link>
                                        </dd>
                                    </>
                                )
                            )}
                        </>
                    )}
                    {voucher.narration !== null && (
                        <>
                            <dt className="text-muted-foreground">
                                {voucher.kind === 'reversal'
                                    ? t('Reason')
                                    : voucher.kind === 'stock_adjustment'
                                      ? t('Note')
                                      : t('Narration')}
                            </dt>
                            <dd className="whitespace-pre-line">
                                {voucher.narration}
                            </dd>
                        </>
                    )}
                    {voucher.document !== null && (
                        <>
                            <dt className="text-muted-foreground">
                                {voucher.document.kind === 'invoice'
                                    ? t('Bill')
                                    : t('Credit note')}
                            </dt>
                            <dd>
                                <Link
                                    href={
                                        voucher.document.kind === 'invoice'
                                            ? billRoute.url(voucher.document.id)
                                            : creditNoteRoute.url(
                                                  voucher.document.id,
                                              )
                                    }
                                    className="underline underline-offset-4"
                                >
                                    {voucher.document.number}
                                </Link>
                            </dd>
                        </>
                    )}
                    {voucher.reverses !== null && (
                        <>
                            <dt className="text-muted-foreground">
                                {t('Reverses')}
                            </dt>
                            <dd>
                                <Link
                                    href={show.url(voucher.reverses.id)}
                                    className="underline underline-offset-4"
                                >
                                    {voucher.reverses.number}
                                </Link>
                            </dd>
                        </>
                    )}
                    {voucher.reversal !== null && (
                        <>
                            <dt className="text-muted-foreground">
                                {t('Reversed by')}
                            </dt>
                            <dd>
                                <Link
                                    href={show.url(voucher.reversal.id)}
                                    className="underline underline-offset-4"
                                >
                                    {voucher.reversal.number}
                                </Link>
                            </dd>
                        </>
                    )}
                </dl>

                <div className="overflow-x-auto rounded-xl border">
                    <table className="w-full text-left text-sm">
                        <caption className="sr-only">
                            {t('Lines of :number', { number: voucher.number })}
                        </caption>
                        <thead className="bg-muted text-muted-foreground">
                            <tr>
                                <th
                                    scope="col"
                                    className="px-3 py-2 font-medium"
                                >
                                    {t('Account')}
                                </th>
                                <th
                                    scope="col"
                                    className="px-3 py-2 text-right font-medium"
                                >
                                    {t('Debit (₹)')}
                                </th>
                                <th
                                    scope="col"
                                    className="px-3 py-2 text-right font-medium"
                                >
                                    {t('Credit (₹)')}
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {voucher.lines.map((line) => (
                                <tr key={line.line_no} className="border-t">
                                    <td className="px-3 py-2">
                                        <Link
                                            href={accountLedger.url(
                                                line.account_id,
                                            )}
                                            className="underline-offset-4 hover:underline"
                                        >
                                            {line.account}
                                        </Link>
                                        {line.split !== null && (
                                            <span className="text-muted-foreground">
                                                {' · '}
                                                {line.split}
                                            </span>
                                        )}
                                        {line.party !== null &&
                                            line.party_id !== null && (
                                                <Link
                                                    href={partyLedger.url(
                                                        line.party_id,
                                                        {
                                                            query: {
                                                                company:
                                                                    voucher.company_id,
                                                            },
                                                        },
                                                    )}
                                                    className="block text-muted-foreground underline-offset-4 hover:underline"
                                                >
                                                    {line.party}
                                                </Link>
                                            )}
                                    </td>
                                    <td className="px-3 py-2 text-right tabular-nums">
                                        {line.debit_paise > 0
                                            ? formatRupees(line.debit_paise)
                                            : ''}
                                    </td>
                                    <td className="px-3 py-2 text-right tabular-nums">
                                        {line.credit_paise > 0
                                            ? formatRupees(line.credit_paise)
                                            : ''}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                        <tfoot>
                            <tr className="border-t font-semibold">
                                <th scope="row" className="px-3 py-2">
                                    {t('Total')}
                                </th>
                                <td className="px-3 py-2 text-right tabular-nums">
                                    {formatRupees(voucher.total_paise)}
                                </td>
                                <td className="px-3 py-2 text-right tabular-nums">
                                    {formatRupees(voucher.total_paise)}
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>

                {voucher.adjustment?.itc && (
                    <p className="max-w-2xl rounded-md border border-warning-foreground/40 bg-warning px-4 py-3 text-sm text-warning-foreground">
                        {t(
                            'Input tax credit on these goods may need reversing in GSTR-3B; check with your CA.',
                        )}
                    </p>
                )}

                {voucher.stock.length > 0 && (
                    <StockTable number={voucher.number} lines={voucher.stock} />
                )}

                {canReverse && (
                    <ReverseForm voucher={voucher} defaults={reverseDefaults} />
                )}
            </div>
        </>
    );
}

/** What the voucher put into (or took out of) stock (ADR 0032). */
function StockTable({ number, lines }: { number: string; lines: StockLine[] }) {
    const { t } = useTrans();
    const showValue = lines.some((line) => line.value_paise !== null);

    return (
        <section className="grid gap-2">
            <h2 className="text-base font-semibold">{t('Stock')}</h2>
            <div className="overflow-x-auto rounded-xl border">
                <table className="w-full text-left text-sm">
                    <caption className="sr-only">
                        {t('Stock moved by :number', { number })}
                    </caption>
                    <thead className="bg-muted text-muted-foreground">
                        <tr>
                            <th scope="col" className="px-3 py-2 font-medium">
                                {t('Item')}
                            </th>
                            <th
                                scope="col"
                                className="hidden px-3 py-2 font-medium md:table-cell"
                            >
                                {t('Godown')}
                            </th>
                            <th
                                scope="col"
                                className="px-3 py-2 text-right font-medium"
                            >
                                {t('Quantity')}
                            </th>
                            {showValue && (
                                <th
                                    scope="col"
                                    className="px-3 py-2 text-right font-medium"
                                >
                                    {t('Value (₹)')}
                                </th>
                            )}
                        </tr>
                    </thead>
                    <tbody>
                        {lines.map((line) => (
                            <tr key={line.line_no} className="border-t">
                                <td className="px-3 py-2">
                                    {line.item}
                                    {line.variant !== null && (
                                        <span className="block text-muted-foreground">
                                            {line.variant}
                                        </span>
                                    )}
                                </td>
                                <td className="hidden px-3 py-2 md:table-cell">
                                    {line.godown}
                                </td>
                                <td className="px-3 py-2 text-right whitespace-nowrap tabular-nums">
                                    {/* In or out, as a balance says Dr or Cr; a value written down or back is neither. */}
                                    {line.value_only === 'down'
                                        ? t('Value written down')
                                        : line.value_only === 'up'
                                          ? t('Value written back')
                                          : line.quantity.startsWith('-')
                                            ? t(':quantity out', {
                                                  quantity: formatQuantity(
                                                      line.quantity.slice(1),
                                                      line.unit,
                                                      line.per_unit,
                                                  ),
                                              })
                                            : t(':quantity in', {
                                                  quantity: formatQuantity(
                                                      line.quantity,
                                                      line.unit,
                                                      line.per_unit,
                                                  ),
                                              })}
                                </td>
                                {showValue && (
                                    <td className="px-3 py-2 text-right tabular-nums">
                                        {line.value_paise === null
                                            ? ''
                                            : formatRupees(
                                                  Math.abs(line.value_paise),
                                              )}
                                    </td>
                                )}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </section>
    );
}

function ReverseForm({
    voucher,
    defaults,
}: {
    voucher: Voucher;
    defaults: ReverseDefaults;
}) {
    const { t, locale } = useTrans();
    const lateId = useId();

    return (
        <details className="max-w-xl rounded-xl border p-4">
            <summary className="cursor-pointer font-medium">
                {t('Reverse this voucher')}
            </summary>
            <Form
                noValidate
                {...reverse.form(voucher.id)}
                options={{ preserveScroll: true }}
                className="mt-3 grid gap-3"
            >
                {({ processing, errors }) => (
                    <>
                        <FormErrors errors={errors} />
                        <p className="text-sm text-muted-foreground">
                            {t(
                                'A reversal posts the same lines the other way round, so this voucher no longer counts. It can’t be undone; post a new journal instead.',
                            )}
                        </p>
                        <DateField
                            id="reversal-date"
                            name="date"
                            label={t('Reversal date')}
                            min={voucher.posting_date}
                            defaultValue={defaults.date}
                            shown={(date) => t('On :date', { date })}
                            error={errors.date}
                        />
                        <div className="flex items-center gap-2">
                            <input
                                id={lateId}
                                type="checkbox"
                                name="first_open_day"
                                value="1"
                                defaultChecked={defaults.first_open_day}
                                className="size-4"
                            />
                            <label htmlFor={lateId} className="text-sm">
                                {t(
                                    'If the books are locked on that day, post it on the first open day (marked as reported late)',
                                )}
                            </label>
                        </div>
                        {defaults.locked_through !== null && (
                            <p className="text-sm">
                                {t(
                                    'The books are locked up to :date, which includes the day this voucher was posted. The reversal keeps that date, and is entered in the books on the first open day, marked as reported late.',
                                    {
                                        date: formatCalendarDate(
                                            defaults.locked_through,
                                            locale,
                                        ),
                                    },
                                )}
                            </p>
                        )}
                        <FormField
                            id="reversal-reason"
                            label={t('Reason')}
                            error={errors.reason}
                        >
                            <textarea
                                id="reversal-reason"
                                name="reason"
                                required
                                maxLength={500}
                                className={textareaClass}
                            />
                        </FormField>
                        <div>
                            <Button
                                type="submit"
                                variant="destructive"
                                disabled={processing}
                            >
                                {t('Reverse :number', {
                                    number: voucher.number,
                                })}
                            </Button>
                        </div>
                    </>
                )}
            </Form>
        </details>
    );
}

VoucherPage.layout = {
    breadcrumbs: [{ title: tk('Vouchers'), href: index() }],
};

function postedBy(
    voucher: Pick<Voucher, 'posted_by' | 'posted_by_device'>,
    t: ReturnType<typeof useTrans>['t'],
): string {
    if (voucher.posted_by !== null) {
        return voucher.posted_by;
    }

    const device = voucher.posted_by_device;

    if (device === null) {
        return t('the system');
    }

    return device.cashier === null
        ? t(':device (counter :counter)', {
              device: device.device,
              counter: device.counter,
          })
        : t(':device (counter :counter), cashier :cashier', {
              device: device.device,
              counter: device.counter,
              cashier: device.cashier,
          });
}
