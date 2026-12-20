import { Form, Link } from '@inertiajs/react';
import FormErrors from '@/components/form-errors';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/lib/dates';
import type { Replacements } from '@/lib/i18n';
import { formatRupees } from '@/lib/money';
import imports from '@/routes/imports';
import { show as showVoucher } from '@/routes/vouchers';

/*
 * Imports of opening entries (ADR 0033, amendment of 20 Dec 2026): what a
 * checked file would post, voucher by voucher, and confirming it, with a
 * tick when it adds to opening entries already there.
 */

type T = (key: string, replacements?: Replacements) => string;
type TC = (key: string, count: number, replacements?: Replacements) => string;

export type OpeningKind = 'opening_stock' | 'opening_balances';

/** One branch's or company's totals in the check. */
export type OpeningTotal = {
    branch?: string;
    code?: string;
    company: string;
    lines: number;
    again: number;
    /** Opening stock: lines valued at the saved cost. */
    saved_cost?: number;
    /** Opening stock: null without cost visibility. */
    value_paise?: number | null;
    debit_paise?: number;
    credit_paise?: number;
};

export type OpeningStockShown = {
    name: string | null;
    code: string | null;
    company: string | null;
    part: number;
    parts: number;
    value_paise: number | null;
    lines: {
        line: number;
        item: string;
        options: Record<string, string>;
        quantity: string;
        base_quantity: string;
        value_paise: number | null;
        saved_cost: boolean;
        again: boolean;
    }[];
};

export type OpeningBalancesShown = {
    name: string | null;
    part: number;
    parts: number;
    debit_paise: number | null;
    credit_paise: number | null;
    lines: {
        line: number;
        party: string;
        gstin: string | null;
        account: 'customers' | 'suppliers';
        side: 'dr' | 'cr';
        paise: number;
        again: boolean;
    }[];
};

export type OpeningRow = {
    position: number;
    first_line: number;
    last_line: number;
    status: 'pending' | 'skip' | 'created' | 'skipped' | 'failed';
    record_id: string | null;
    message: string | null;
    shown: unknown;
};

const rupees = (paise: number) => `₹${formatRupees(paise)}`;

export function isOpeningStock(shown: unknown): shown is OpeningStockShown {
    return (
        typeof shown === 'object' &&
        shown !== null &&
        'value_paise' in shown &&
        'lines' in shown
    );
}

export function isOpeningBalances(
    shown: unknown,
): shown is OpeningBalancesShown {
    return (
        typeof shown === 'object' &&
        shown !== null &&
        'debit_paise' in shown &&
        'lines' in shown
    );
}

/**
 * What a checked file would post: the vouchers, the totals for each branch
 * or company, the effect on Difference in opening balances, and the lines
 * that add to opening entries already there. Confirmed by the uploader,
 * with a tick for those lines.
 */
export function OpeningSummary({
    kind,
    importId,
    create,
    totals,
    addsToExisting,
    canConfirm,
    canSeeCost,
    expiresAt,
    uploadedBy,
    t,
    tc,
    locale,
}: {
    kind: OpeningKind;
    importId: string;
    create: number;
    totals: OpeningTotal[];
    addsToExisting: number;
    canConfirm: boolean;
    canSeeCost: boolean;
    expiresAt: string | null;
    uploadedBy: string | null;
    t: T;
    tc: TC;
    locale: string;
}) {
    const routes = imports[kind];
    const stock = kind === 'opening_stock';

    return (
        <>
            <ul className="grid list-disc gap-1 pl-5 text-sm">
                <li>
                    {stock
                        ? tc(
                              ':count opening stock voucher will be posted, dated the day the books begin.|:count opening stock vouchers will be posted, dated the day the books begin.',
                              create,
                          )
                        : tc(
                              ':count opening balance voucher will be posted, dated the day the books begin.|:count opening balance vouchers will be posted, dated the day the books begin.',
                              create,
                          )}
                </li>
                {addsToExisting > 0 && (
                    <li>
                        <strong>
                            {stock
                                ? tc(
                                      ':count line adds to opening stock already there for its item at that branch.|:count lines add to opening stock already there for their items at those branches.',
                                      addsToExisting,
                                  )
                                : tc(
                                      ':count party already has an opening balance in that company: this adds another.|:count parties already have opening balances in those companies: this adds more.',
                                      addsToExisting,
                                  )}
                        </strong>
                    </li>
                )}
            </ul>

            <div className="overflow-x-auto">
                <table className="w-full text-sm">
                    <caption className="sr-only">
                        {stock
                            ? t('Opening stock by branch')
                            : t('Opening balances by company')}
                    </caption>
                    <thead>
                        <tr className="border-b text-left">
                            <th scope="col" className="py-2 pr-4">
                                {stock ? t('Branch') : t('Company')}
                            </th>
                            <th scope="col" className="py-2 pr-4 text-right">
                                {t('Lines')}
                            </th>
                            {stock ? (
                                <>
                                    <th
                                        scope="col"
                                        className="py-2 pr-4 text-right"
                                    >
                                        {t('At the saved cost')}
                                    </th>
                                    {canSeeCost && (
                                        <th
                                            scope="col"
                                            className="py-2 text-right"
                                        >
                                            {t('Value')}
                                        </th>
                                    )}
                                </>
                            ) : (
                                <>
                                    <th
                                        scope="col"
                                        className="py-2 pr-4 text-right"
                                    >
                                        {t('Dr')}
                                    </th>
                                    <th
                                        scope="col"
                                        className="py-2 pr-4 text-right"
                                    >
                                        {t('Cr')}
                                    </th>
                                    <th scope="col" className="py-2">
                                        {t('Difference in opening balances')}
                                    </th>
                                </>
                            )}
                        </tr>
                    </thead>
                    <tbody>
                        {totals.map((total) => (
                            <tr
                                key={`${total.company}-${total.code ?? ''}`}
                                className="border-b align-top"
                            >
                                <th
                                    scope="row"
                                    className="py-2 pr-4 text-left font-normal"
                                >
                                    {stock
                                        ? t(':branch (:code), :company', {
                                              branch: total.branch ?? '',
                                              code: total.code ?? '',
                                              company: total.company,
                                          })
                                        : total.company}
                                </th>
                                <td className="py-2 pr-4 text-right tabular-nums">
                                    {total.lines}
                                </td>
                                {stock ? (
                                    <>
                                        <td className="py-2 pr-4 text-right tabular-nums">
                                            {total.saved_cost ?? 0}
                                        </td>
                                        {canSeeCost && (
                                            <td className="py-2 text-right tabular-nums">
                                                {total.value_paise === null ||
                                                total.value_paise === undefined
                                                    ? '—'
                                                    : rupees(total.value_paise)}
                                            </td>
                                        )}
                                    </>
                                ) : (
                                    <>
                                        <td className="py-2 pr-4 text-right tabular-nums">
                                            {rupees(total.debit_paise ?? 0)}
                                        </td>
                                        <td className="py-2 pr-4 text-right tabular-nums">
                                            {rupees(total.credit_paise ?? 0)}
                                        </td>
                                        <td className="py-2">
                                            {difference(
                                                (total.debit_paise ?? 0) -
                                                    (total.credit_paise ?? 0),
                                                t,
                                            )}
                                        </td>
                                    </>
                                )}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            {stock && (
                <p className="text-sm text-muted-foreground">
                    {canSeeCost
                        ? t(
                              'Each branch’s value is debited to Stock and credited to Difference in opening balances.',
                          )
                        : t(
                              'The stock’s value, at cost, is debited to Stock and credited to Difference in opening balances.',
                          )}
                </p>
            )}

            {canConfirm ? (
                <Form
                    noValidate
                    {...routes.confirm.form(importId)}
                    options={{ preserveScroll: true }}
                    className="grid gap-3"
                >
                    {({ processing, errors }) => (
                        <>
                            <FormErrors errors={errors} />
                            {addsToExisting > 0 && (
                                <div className="grid gap-1">
                                    <div className="flex items-center gap-2">
                                        <input
                                            id="import-acknowledge"
                                            type="checkbox"
                                            name="acknowledge"
                                            value="1"
                                            aria-describedby="import-acknowledge-error"
                                            className="size-4"
                                        />
                                        <label
                                            htmlFor="import-acknowledge"
                                            className="text-sm"
                                        >
                                            {stock
                                                ? t(
                                                      'I know: add this stock to the opening stock already there',
                                                  )
                                                : t(
                                                      'I know: add these balances to the opening balances already there',
                                                  )}
                                        </label>
                                    </div>
                                    <InputError
                                        id="import-acknowledge-error"
                                        message={errors.acknowledge}
                                    />
                                </div>
                            )}
                            <p className="text-sm text-muted-foreground">
                                {t(
                                    'Confirm by :when, or check the file again. Each voucher is checked again as it is posted, and posted whole or not at all.',
                                    {
                                        when: formatDateTime(expiresAt, locale),
                                    },
                                )}
                            </p>
                            <div>
                                <Button type="submit" disabled={processing}>
                                    {stock
                                        ? t('Post opening stock')
                                        : t('Post opening balances')}
                                </Button>
                            </div>
                        </>
                    )}
                </Form>
            ) : (
                <p className="text-sm">
                    {t('Only :name, who uploaded this file, can confirm it.', {
                        name: uploadedBy ?? '—',
                    })}
                </p>
            )}
        </>
    );
}

function difference(net: number, t: T): string {
    if (net === 0) {
        return t('Nil');
    }

    return net > 0
        ? t('Cr :amount', { amount: rupees(net) })
        : t('Dr :amount', { amount: rupees(-net) });
}

/**
 * The vouchers of a file, each with its lines: as checked, then posted.
 */
export function OpeningRows({
    kind,
    heading,
    rows,
    canSeeCost,
    t,
}: {
    kind: OpeningKind;
    heading: string;
    rows: OpeningRow[];
    canSeeCost: boolean;
    t: T;
}) {
    return (
        <section
            aria-labelledby="import-vouchers-heading"
            className="grid gap-4"
        >
            <h2
                id="import-vouchers-heading"
                className="text-base font-semibold"
            >
                {heading}
            </h2>
            {rows.map((row) => (
                <OpeningVoucher
                    key={row.position}
                    kind={kind}
                    row={row}
                    canSeeCost={canSeeCost}
                    t={t}
                />
            ))}
        </section>
    );
}

function OpeningVoucher({
    kind,
    row,
    canSeeCost,
    t,
}: {
    kind: OpeningKind;
    row: OpeningRow;
    canSeeCost: boolean;
    t: T;
}) {
    const shown = row.shown;
    const id = `import-voucher-${row.position}`;

    if (!isOpeningStock(shown) && !isOpeningBalances(shown)) {
        return null;
    }

    const title =
        kind === 'opening_stock' && isOpeningStock(shown)
            ? t(':branch (:code)', {
                  branch: shown.name ?? '—',
                  code: shown.code ?? '',
              })
            : (shown.name ?? '—');

    return (
        <section aria-labelledby={id} className="grid gap-2">
            <h3 id={id} className="text-sm font-semibold">
                {shown.parts > 1
                    ? t(':title, part :part of :parts', {
                          title,
                          part: shown.part,
                          parts: shown.parts,
                      })
                    : title}
            </h3>
            <p className="text-sm">
                <VoucherResult row={row} t={t} />
            </p>
            <div className="overflow-x-auto">
                {isOpeningStock(shown) ? (
                    <StockLines shown={shown} canSeeCost={canSeeCost} t={t} />
                ) : (
                    <BalanceLines shown={shown} t={t} />
                )}
            </div>
        </section>
    );
}

function VoucherResult({ row, t }: { row: OpeningRow; t: T }) {
    switch (row.status) {
        case 'created':
            return row.record_id === null ? (
                <>{t('Posted')}</>
            ) : (
                <Link
                    href={showVoucher.url(row.record_id)}
                    className="underline underline-offset-4"
                >
                    {t('Posted: see the voucher')}
                </Link>
            );
        case 'failed':
            return <>{row.message ?? t('Not posted')}</>;
        default:
            return row.message === null ? (
                <>{t('To be posted')}</>
            ) : (
                <>{t('Not posted yet: :reason', { reason: row.message })}</>
            );
    }
}

function StockLines({
    shown,
    canSeeCost,
    t,
}: {
    shown: OpeningStockShown;
    canSeeCost: boolean;
    t: T;
}) {
    return (
        <table className="w-full text-sm">
            <caption className="sr-only">{t('Lines')}</caption>
            <thead>
                <tr className="border-b text-left">
                    <th scope="col" className="py-2 pr-4">
                        {t('Line')}
                    </th>
                    <th scope="col" className="py-2 pr-4">
                        {t('Item')}
                    </th>
                    <th scope="col" className="py-2 pr-4 text-right">
                        {t('Quantity')}
                    </th>
                    <th scope="col" className="py-2 pr-4 text-right">
                        {t('In the base unit')}
                    </th>
                    {canSeeCost && (
                        <th scope="col" className="py-2 pr-4 text-right">
                            {t('Value')}
                        </th>
                    )}
                    <th scope="col" className="py-2">
                        {t('Notes')}
                    </th>
                </tr>
            </thead>
            <tbody>
                {shown.lines.map((line) => (
                    <tr key={line.line} className="border-b align-top">
                        <td className="py-2 pr-4 tabular-nums">{line.line}</td>
                        <td className="py-2 pr-4">
                            {[
                                line.item,
                                Object.entries(line.options)
                                    .map(([name, value]) => `${name}: ${value}`)
                                    .join(', '),
                            ]
                                .filter((part) => part !== '')
                                .join(' · ')}
                        </td>
                        <td className="py-2 pr-4 text-right tabular-nums">
                            {line.quantity}
                        </td>
                        <td className="py-2 pr-4 text-right tabular-nums">
                            {line.base_quantity}
                        </td>
                        {canSeeCost && (
                            <td className="py-2 pr-4 text-right tabular-nums">
                                {line.value_paise === null
                                    ? '—'
                                    : rupees(line.value_paise)}
                            </td>
                        )}
                        <td className="py-2">
                            {[
                                line.saved_cost ? t('At the saved cost') : null,
                                line.again
                                    ? t('Adds to opening stock already there')
                                    : null,
                            ]
                                .filter((part) => part !== null)
                                .join(' · ')}
                        </td>
                    </tr>
                ))}
            </tbody>
            {canSeeCost && shown.value_paise !== null && (
                <tfoot>
                    <tr>
                        <th
                            scope="row"
                            colSpan={4}
                            className="py-2 pr-4 text-right"
                        >
                            {t('Total')}
                        </th>
                        <td className="py-2 pr-4 text-right font-semibold tabular-nums">
                            {rupees(shown.value_paise)}
                        </td>
                        <td />
                    </tr>
                </tfoot>
            )}
        </table>
    );
}

function BalanceLines({ shown, t }: { shown: OpeningBalancesShown; t: T }) {
    return (
        <table className="w-full text-sm">
            <caption className="sr-only">{t('Lines')}</caption>
            <thead>
                <tr className="border-b text-left">
                    <th scope="col" className="py-2 pr-4">
                        {t('Line')}
                    </th>
                    <th scope="col" className="py-2 pr-4">
                        {t('Party')}
                    </th>
                    <th scope="col" className="py-2 pr-4">
                        {t('Account')}
                    </th>
                    <th scope="col" className="py-2 pr-4 text-right">
                        {t('Dr')}
                    </th>
                    <th scope="col" className="py-2 pr-4 text-right">
                        {t('Cr')}
                    </th>
                    <th scope="col" className="py-2">
                        {t('Notes')}
                    </th>
                </tr>
            </thead>
            <tbody>
                {shown.lines.map((line) => (
                    <tr key={line.line} className="border-b align-top">
                        <td className="py-2 pr-4 tabular-nums">{line.line}</td>
                        <td className="py-2 pr-4">
                            {[line.party, line.gstin]
                                .filter((part) => part !== null)
                                .join(' · ')}
                        </td>
                        <td className="py-2 pr-4">
                            {line.account === 'customers'
                                ? t('Customers')
                                : t('Suppliers')}
                        </td>
                        <td className="py-2 pr-4 text-right tabular-nums">
                            {line.side === 'dr' ? rupees(line.paise) : ''}
                        </td>
                        <td className="py-2 pr-4 text-right tabular-nums">
                            {line.side === 'cr' ? rupees(line.paise) : ''}
                        </td>
                        <td className="py-2">
                            {line.again
                                ? t('Already has an opening balance here')
                                : ''}
                        </td>
                    </tr>
                ))}
            </tbody>
            <tfoot>
                <tr>
                    <th
                        scope="row"
                        colSpan={3}
                        className="py-2 pr-4 text-right"
                    >
                        {t('Total')}
                    </th>
                    <td className="py-2 pr-4 text-right font-semibold tabular-nums">
                        {rupees(shown.debit_paise ?? 0)}
                    </td>
                    <td className="py-2 pr-4 text-right font-semibold tabular-nums">
                        {rupees(shown.credit_paise ?? 0)}
                    </td>
                    <td />
                </tr>
            </tfoot>
        </table>
    );
}
