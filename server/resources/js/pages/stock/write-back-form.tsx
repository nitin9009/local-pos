import { EmptyState } from '@local-pos/ui';
import { Form, Head, Link, router } from '@inertiajs/react';
import { TrendingUp } from 'lucide-react';
import { useState } from 'react';
import type { BranchOption } from '@/components/branch-picker';
import BranchPicker from '@/components/branch-picker';
import DateField from '@/components/date-field';
import FormErrors from '@/components/form-errors';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatCalendarDate } from '@/lib/dates';
import { useTrans } from '@/lib/i18n';
import { formatRupees, rupeesToPaise } from '@/lib/money';
import { typedRupees, writeBackFigures } from '@/lib/nrv';
import { formatQuantity, signedThousandths } from '@/lib/quantity';
import { selectClass } from '@/lib/select';
import { ratioHalfUp } from '@/lib/stock-value';
import { create, store } from '@/routes/stock-write-backs';
import { show } from '@/routes/stock-write-downs';

/** A variant a run could write back: quantities in the base unit, money in paise per base unit. */
type OfferLine = {
    variant_id: string;
    item: string;
    variant: string | null;
    unit: string;
    per_unit: string;
    held_on_date: string;
    held_now: string;
    value_on_date_paise: number;
    /** What is left of its write-downs on the units still held, in all. */
    left_paise: number;
    selling_price_paise: number;
    selling_cost_paise: number;
    offered_nrv_paise: number;
    /** Moves out since the day, as [out, on hand before], in thousandths. */
    outflows_since: [number, number][];
};

type Offer = {
    lines: OfferLine[];
    more: boolean;
    refused: Record<string, string> | null;
};

type Run = {
    id: string;
    kind: 'write_down' | 'write_back';
    as_on: string;
    reason: string;
    voucher: string;
    correction: string | null;
};

type Props = {
    branches: BranchOption[];
    branchId: string | null;
    today: string;
    canSeeCost: boolean;
    entryId: string;
    recent: Run[];
    offer?: Offer;
};

/**
 * Stock → Write back a write-down (ADR 0032 amendment of 25 Dec 2026, #121
 * part 2; provisional until the CA confirms). Choose the day and the
 * selling cost, show what was written down and is still held, change any
 * NRV, give a reason and post. Each line comes back by the rise of NRV
 * over its value, at most what is left of its write-downs, so never above
 * cost. A backdated run's units that left since go to cost of goods sold,
 * dated today.
 */
export default function WriteBackFormPage({
    branches,
    branchId,
    today,
    entryId,
    recent,
    offer,
}: Props) {
    const { t, locale } = useTrans();

    return (
        <>
            <Head title={t('Write back a write-down')} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <Heading
                    title={t('Write back a write-down')}
                    description={t(
                        'When stock written down to net realisable value is worth more again, its write-down comes back here: up to what was written down, and never above its cost.',
                    )}
                />
                <BranchPicker
                    branches={branches}
                    current={branchId}
                    href={(id) => create.url({ query: { branch: id } })}
                />
                {branchId === null ? (
                    <EmptyState
                        icon={<TrendingUp />}
                        title={t('No branch to write stock back at')}
                        description={t(
                            'You need the permission “:permission” at a branch, and a role that may see cost and margin.',
                            { permission: t('Adjust and transfer stock') },
                        )}
                    />
                ) : (
                    <WriteBackForm
                        key={branchId}
                        branchId={branchId}
                        today={today}
                        entryId={entryId}
                        offer={offer}
                    />
                )}
                {recent.length > 0 && (
                    <section
                        aria-labelledby="recent-runs"
                        className="grid max-w-3xl gap-2"
                    >
                        <h2
                            id="recent-runs"
                            className="text-base font-semibold"
                        >
                            {t('Earlier write-backs at this branch')}
                        </h2>
                        <ul className="grid gap-1 text-sm">
                            {recent.map((run) => (
                                <li key={run.id}>
                                    <Link
                                        href={show.url(run.id)}
                                        className="underline underline-offset-4"
                                    >
                                        {run.correction === null
                                            ? run.voucher
                                            : `${run.voucher}, ${run.correction}`}
                                    </Link>
                                    {' · '}
                                    {t('On :date', {
                                        date: formatCalendarDate(
                                            run.as_on,
                                            locale,
                                        ),
                                    })}
                                    {' · '}
                                    {run.reason}
                                </li>
                            ))}
                        </ul>
                    </section>
                )}
            </div>
        </>
    );
}

function WriteBackForm({
    branchId,
    today,
    entryId,
    offer,
}: {
    branchId: string;
    today: string;
    entryId: string;
    offer?: Offer;
}) {
    const { t, locale } = useTrans();
    // Kept for the form's life: sending it again posts it once.
    const [entry] = useState(entryId);
    const [basis, setBasis] = useState<'amount' | 'percent'>('percent');
    const [cost, setCost] = useState('');
    // What the lines shown were worked out for: changing either asks for them again.
    const [shownFor, setShownFor] = useState<string | null>(null);
    // The day in the field, and the day the lines shown were worked out for.
    const [day, setDay] = useState(today);
    const [asOn, setAsOn] = useState(today);
    const [nrv, setNrv] = useState<Record<string, string>>({});
    const [left, setLeft] = useState<Set<string>>(new Set());
    // Each line's NRV as last sent: a refusal under it goes once it changes.
    const [sent, setSent] = useState<Record<string, string> | null>(null);
    // Showing the items again puts the last save's refusals away until the next save.
    const [errorsAway, setErrorsAway] = useState(false);
    const asked = `${day}|${basis}|${cost}`;
    const lines = (offer?.lines ?? []).filter(
        (line) => !left.has(line.variant_id),
    );
    const fresh = offer !== undefined && shownFor === asked;

    const showItems = () => {
        setErrorsAway(true);
        setAsOn(day);
        setNrv({});
        setLeft(new Set());
        setShownFor(asked);
        router.reload({
            only: ['offer'],
            data: { branch: branchId, as_on: day, cost_basis: basis, cost },
        });
    };

    const nrvOf = (line: OfferLine): number | null => {
        const typed = nrv[line.variant_id];

        return typed === undefined
            ? line.offered_nrv_paise
            : rupeesToPaise(typed);
    };

    const typedNrv = (line: OfferLine): string =>
        nrv[line.variant_id] ?? typedRupees(line.offered_nrv_paise);
    // A line's refusals stay only while its NRV is what was sent.
    const stale = (line: OfferLine): boolean =>
        sent !== null && sent[line.variant_id] !== typedNrv(line);
    // The last save's refusals still standing: none once the items are shown
    // again, and none of a line whose NRV has changed since.
    const shownErrors = (
        errors: Record<string, string>,
    ): Record<string, string> =>
        errorsAway
            ? {}
            : Object.fromEntries(
                  Object.entries(errors).filter(([key]) => {
                      const match = /^lines\.(\d+)\./.exec(key);
                      const line =
                          match === null ? undefined : lines[Number(match[1])];

                      return line === undefined || !stale(line);
                  }),
              );

    const totals = lines.reduce(
        (sum, line) => {
            const found = writeBackFigures(line, nrvOf(line));

            return found === null || found.amount <= 0
                ? sum
                : {
                      amount: sum.amount + found.amount,
                      corrected: sum.corrected + found.corrected,
                  };
        },
        { amount: 0, corrected: 0 },
    );

    return (
        // Each line's NRV as sent, so a refusal under it goes once it changes.
        <div
            className="contents"
            onSubmitCapture={() => {
                setErrorsAway(false);
                setSent(
                    Object.fromEntries(
                        lines.map((line) => [line.variant_id, typedNrv(line)]),
                    ),
                );
            }}
        >
            <Form
                noValidate
                {...store.form()}
                // A refused save comes back to this page: keep the lines, the
                // NRVs typed and the day they were shown for.
                options={{ preserveScroll: true, preserveState: true }}
                className="grid gap-6"
            >
                {({ processing, errors: received }) => {
                    const errors = shownErrors(received);

                    return (
                        <>
                            <FormErrors
                                errors={{
                                    ...(offer?.refused ?? {}),
                                    ...errors,
                                }}
                            />
                            <input
                                type="hidden"
                                name="branch_id"
                                value={branchId}
                            />
                            <input
                                type="hidden"
                                name="entry_id"
                                value={entry}
                            />

                            <div
                                className="grid max-w-xl gap-4"
                                onChange={(event) => {
                                    // The date field keeps its own value: follow it.
                                    const target =
                                        event.target as HTMLInputElement;

                                    if (target.id === 'as-on') {
                                        setDay(target.value);
                                    }
                                }}
                            >
                                <DateField
                                    id="as-on"
                                    name="as_on"
                                    label={t('Value the stock as on')}
                                    max={today}
                                    defaultValue={today}
                                    shown={(date) => t('On :date', { date })}
                                    error={
                                        errors.as_on ?? offer?.refused?.as_on
                                    }
                                />
                                <div className="grid gap-2">
                                    <Label htmlFor="cost">
                                        {t(
                                            'Cost of selling, taken off the price',
                                        )}
                                    </Label>
                                    <div className="flex gap-2">
                                        <select
                                            aria-label={t(
                                                'How the cost of selling is given',
                                            )}
                                            name="cost_basis"
                                            value={basis}
                                            onChange={(event) =>
                                                setBasis(
                                                    event.target.value ===
                                                        'amount'
                                                        ? 'amount'
                                                        : 'percent',
                                                )
                                            }
                                            className={selectClass}
                                        >
                                            <option value="percent">
                                                {t('A share of the price (%)')}
                                            </option>
                                            <option value="amount">
                                                {t('An amount per unit (₹)')}
                                            </option>
                                        </select>
                                        <Input
                                            id="cost"
                                            name="cost"
                                            inputMode="decimal"
                                            value={cost}
                                            onChange={(event) =>
                                                setCost(event.target.value)
                                            }
                                            aria-describedby="cost-help cost-error"
                                            className="max-w-32"
                                        />
                                    </div>
                                    <p
                                        id="cost-help"
                                        className="text-sm text-muted-foreground"
                                    >
                                        {t(
                                            'The price is the item’s sale price without GST. Leave the cost empty for none.',
                                        )}
                                    </p>
                                    <InputError
                                        id="cost-error"
                                        message={
                                            errors.cost ?? offer?.refused?.cost
                                        }
                                    />
                                </div>
                                <div>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        onClick={showItems}
                                    >
                                        {t('Show items written down')}
                                    </Button>
                                </div>
                            </div>

                            {offer !== undefined &&
                                shownFor !== null &&
                                !fresh && (
                                    <p role="status" className="text-sm">
                                        {t(
                                            'The date or the cost of selling has changed. Show the items again before posting.',
                                        )}
                                    </p>
                                )}

                            {fresh &&
                                offer.refused === null &&
                                offer.lines.length === 0 && (
                                    <p role="status" className="text-sm">
                                        {t(
                                            'Nothing held on :date has a write-down left to write back.',
                                            {
                                                date: formatCalendarDate(
                                                    asOn,
                                                    locale,
                                                ),
                                            },
                                        )}
                                    </p>
                                )}

                            {fresh && lines.length > 0 && (
                                <>
                                    {offer.more && (
                                        <p role="status" className="text-sm">
                                            {t(
                                                'Only the first 500 items are shown. Post these, then show the items again.',
                                            )}
                                        </p>
                                    )}
                                    {asOn !== today && (
                                        <p className="max-w-3xl text-sm">
                                            {t(
                                                'This is backdated: units held on :date that have left since went out at their written-down value. Their share goes to cost of goods sold on a second voucher dated today.',
                                                {
                                                    date: formatCalendarDate(
                                                        asOn,
                                                        locale,
                                                    ),
                                                },
                                            )}
                                        </p>
                                    )}
                                    <div className="overflow-x-auto rounded-md border">
                                        <table className="w-full text-sm">
                                            <caption className="sr-only">
                                                {t('Items to write back')}
                                            </caption>
                                            <thead className="bg-muted/50 text-left">
                                                <tr>
                                                    <th className="px-2 py-2">
                                                        {t('Item')}
                                                    </th>
                                                    <th className="px-2 py-2 text-right">
                                                        {t('Held on the day')}
                                                    </th>
                                                    <th className="px-2 py-2 text-right">
                                                        {t('Held now')}
                                                    </th>
                                                    <th className="px-2 py-2 text-right">
                                                        {t('Value on the day')}
                                                    </th>
                                                    <th className="px-2 py-2 text-right">
                                                        {t(
                                                            'Left to write back',
                                                        )}
                                                    </th>
                                                    <th className="px-2 py-2 text-right">
                                                        {t('Price without GST')}
                                                    </th>
                                                    <th className="px-2 py-2">
                                                        {t(
                                                            'Net realisable value (₹)',
                                                        )}
                                                    </th>
                                                    <th className="px-2 py-2 text-right">
                                                        {t('Written back')}
                                                    </th>
                                                    <th className="px-2 py-2 text-right">
                                                        {t(
                                                            'To cost of goods sold',
                                                        )}
                                                    </th>
                                                    <th className="px-2 py-2">
                                                        <span className="sr-only">
                                                            {t('Actions')}
                                                        </span>
                                                    </th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {lines.map((line, i) => {
                                                    const held =
                                                        signedThousandths(
                                                            line.held_on_date,
                                                        );
                                                    const rate =
                                                        held === null ||
                                                        held <= 0
                                                            ? null
                                                            : ratioHalfUp(
                                                                  line.value_on_date_paise,
                                                                  1000,
                                                                  held,
                                                              );
                                                    const found =
                                                        writeBackFigures(
                                                            line,
                                                            nrvOf(line),
                                                        );
                                                    const name =
                                                        line.variant === null
                                                            ? line.item
                                                            : `${line.item} (${line.variant})`;
                                                    const nrvId = `nrv-${line.variant_id}`;

                                                    return (
                                                        <tr
                                                            key={
                                                                line.variant_id
                                                            }
                                                            className="border-t align-top"
                                                        >
                                                            <td className="px-2 py-2">
                                                                {line.item}
                                                                {line.variant !==
                                                                    null && (
                                                                    <span className="block text-muted-foreground">
                                                                        {
                                                                            line.variant
                                                                        }
                                                                    </span>
                                                                )}
                                                                <input
                                                                    type="hidden"
                                                                    name={`lines[${i}][variant_id]`}
                                                                    value={
                                                                        line.variant_id
                                                                    }
                                                                />
                                                            </td>
                                                            <td className="px-2 py-2 text-right whitespace-nowrap tabular-nums">
                                                                {formatQuantity(
                                                                    line.held_on_date,
                                                                    line.unit,
                                                                    line.per_unit,
                                                                )}
                                                            </td>
                                                            <td className="px-2 py-2 text-right whitespace-nowrap tabular-nums">
                                                                {formatQuantity(
                                                                    line.held_now,
                                                                    line.unit,
                                                                    line.per_unit,
                                                                )}
                                                            </td>
                                                            <td className="px-2 py-2 text-right whitespace-nowrap tabular-nums">
                                                                {rate === null
                                                                    ? ''
                                                                    : t(
                                                                          '₹:amount / :unit',
                                                                          {
                                                                              amount: formatRupees(
                                                                                  rate,
                                                                              ),
                                                                              unit: line.per_unit,
                                                                          },
                                                                      )}
                                                            </td>
                                                            <td className="px-2 py-2 text-right whitespace-nowrap tabular-nums">
                                                                {formatRupees(
                                                                    line.left_paise,
                                                                )}
                                                            </td>
                                                            <td className="px-2 py-2 text-right whitespace-nowrap tabular-nums">
                                                                {t(
                                                                    '₹:amount / :unit',
                                                                    {
                                                                        amount: formatRupees(
                                                                            line.selling_price_paise,
                                                                        ),
                                                                        unit: line.per_unit,
                                                                    },
                                                                )}
                                                                <span className="block text-muted-foreground">
                                                                    {t(
                                                                        'less ₹:amount',
                                                                        {
                                                                            amount: formatRupees(
                                                                                line.selling_cost_paise,
                                                                            ),
                                                                        },
                                                                    )}
                                                                </span>
                                                            </td>
                                                            <td className="px-2 py-2">
                                                                <Input
                                                                    id={nrvId}
                                                                    name={`lines[${i}][nrv]`}
                                                                    data-field={`lines.${i}.nrv`}
                                                                    inputMode="decimal"
                                                                    aria-label={t(
                                                                        'Net realisable value of :item per :unit, in rupees',
                                                                        {
                                                                            item: name,
                                                                            unit: line.per_unit,
                                                                        },
                                                                    )}
                                                                    aria-describedby={`${nrvId}-error`}
                                                                    value={
                                                                        nrv[
                                                                            line
                                                                                .variant_id
                                                                        ] ??
                                                                        typedRupees(
                                                                            line.offered_nrv_paise,
                                                                        )
                                                                    }
                                                                    onChange={(
                                                                        event,
                                                                    ) =>
                                                                        setNrv(
                                                                            (
                                                                                current,
                                                                            ) => ({
                                                                                ...current,
                                                                                [line.variant_id]:
                                                                                    event
                                                                                        .target
                                                                                        .value,
                                                                            }),
                                                                        )
                                                                    }
                                                                    className="w-28"
                                                                />
                                                                <InputError
                                                                    id={`${nrvId}-error`}
                                                                    message={
                                                                        errors[
                                                                            `lines.${i}.nrv`
                                                                        ] ??
                                                                        errors[
                                                                            `lines.${i}.variant_id`
                                                                        ]
                                                                    }
                                                                />
                                                            </td>
                                                            <td className="px-2 py-2 text-right whitespace-nowrap tabular-nums">
                                                                {found === null
                                                                    ? ''
                                                                    : found.amount >
                                                                        0
                                                                      ? formatRupees(
                                                                            found.amount,
                                                                        )
                                                                      : t(
                                                                            'Not above its value',
                                                                        )}
                                                                {found !==
                                                                    null &&
                                                                    found.amount >
                                                                        0 &&
                                                                    found.capped && (
                                                                        <span className="block text-muted-foreground">
                                                                            {t(
                                                                                'all that is left',
                                                                            )}
                                                                        </span>
                                                                    )}
                                                            </td>
                                                            <td className="px-2 py-2 text-right whitespace-nowrap tabular-nums">
                                                                {found ===
                                                                    null ||
                                                                found.amount <=
                                                                    0
                                                                    ? ''
                                                                    : formatRupees(
                                                                          found.corrected,
                                                                      )}
                                                            </td>
                                                            <td className="px-2 py-2">
                                                                <Button
                                                                    type="button"
                                                                    variant="ghost"
                                                                    size="sm"
                                                                    onClick={() =>
                                                                        setLeft(
                                                                            (
                                                                                current,
                                                                            ) =>
                                                                                new Set(
                                                                                    [
                                                                                        ...current,
                                                                                        line.variant_id,
                                                                                    ],
                                                                                ),
                                                                        )
                                                                    }
                                                                    aria-label={t(
                                                                        'Leave out :item',
                                                                        {
                                                                            item: name,
                                                                        },
                                                                    )}
                                                                >
                                                                    {t(
                                                                        'Leave out',
                                                                    )}
                                                                </Button>
                                                            </td>
                                                        </tr>
                                                    );
                                                })}
                                            </tbody>
                                            <tfoot>
                                                <tr className="border-t font-medium">
                                                    <td
                                                        colSpan={7}
                                                        className="px-2 py-2"
                                                    >
                                                        {t('Total')}
                                                    </td>
                                                    <td className="px-2 py-2 text-right tabular-nums">
                                                        {formatRupees(
                                                            totals.amount,
                                                        )}
                                                    </td>
                                                    <td className="px-2 py-2 text-right tabular-nums">
                                                        {formatRupees(
                                                            totals.corrected,
                                                        )}
                                                    </td>
                                                    <td />
                                                </tr>
                                            </tfoot>
                                        </table>
                                    </div>

                                    <div className="grid max-w-xl gap-2">
                                        <Label htmlFor="reason">
                                            {t('Reason')}
                                        </Label>
                                        <textarea
                                            id="reason"
                                            name="reason"
                                            maxLength={500}
                                            rows={3}
                                            aria-describedby="reason-help reason-error"
                                            className="rounded-md border border-input bg-transparent px-3 py-2 text-sm"
                                        />
                                        <p
                                            id="reason-help"
                                            className="text-sm text-muted-foreground"
                                        >
                                            {t(
                                                'Shown on the vouchers and kept in the audit log, such as “Prices back up after the season”.',
                                            )}
                                        </p>
                                        <InputError
                                            id="reason-error"
                                            message={errors.reason}
                                        />
                                    </div>
                                    <div>
                                        <Button
                                            type="submit"
                                            disabled={processing}
                                        >
                                            {t('Write back and post')}
                                        </Button>
                                    </div>
                                </>
                            )}
                        </>
                    );
                }}
            </Form>
        </div>
    );
}
