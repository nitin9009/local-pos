import { Fragment } from 'react';
import { cn } from '../cn';
import { formatRupees, signedRupees } from '../money';
import { formatQuantity } from '../quantity';
import { useUiText } from '../text';
import {
    BuyerBlock,
    DOCUMENT_TITLES,
    taxText,
    valueRows,
} from './receipt-preview';
import type { ReceiptPayment } from './receipt-preview';
import type { PreviewBill, ReceiptHeader } from './types';

/** The page sizes a copy prints at, with their margins. */
export const PAGE_STYLES = {
    A4: '@page { size: A4; margin: 12mm; }',
    A5: '@page { size: A5; margin: 8mm; }',
} as const;

export type PageSize = keyof typeof PAGE_STYLES;

/**
 * Half a rate, for CGST and SGST: "2.5" of "5", "0.125" of "0.25". Whole
 * numbers only: a rate has at most 4 decimals, so its half has 5.
 */
export function halfRate(rate: string): string {
    const [whole = '0', fraction = ''] = rate.split('.');
    const units =
        (Number(whole) * 10000 + Number(fraction.padEnd(4, '0').slice(0, 4))) *
        5;
    const integer = Math.floor(units / 100000);
    const rest = String(units % 100000)
        .padStart(5, '0')
        .replace(/0+$/, '');

    return rest === '' ? String(integer) : `${integer}.${rest}`;
}

/**
 * A saved bill on an A4 or A5 page (ADR 0035 §12, W2a-2), printed by the
 * browser or saved as PDF from its print dialog. It carries every CGST Rule
 * 46 particular: the supplier's name, address and GSTIN; the number and
 * date; the buyer's name, address and GSTIN when registered, and for Rule
 * 46(f) the delivery address and the state; each line's description, HSN
 * code, quantity and unit, value, discount and taxable value; each tax's
 * rate and amount; the place of supply with its state; reverse charge; and
 * the signatory. A bill of supply leaves out what concerns tax (Rule 49).
 * S8 reprints from the same page.
 */
export function InvoicePage({
    header,
    bill,
    number,
    counterName,
    payments,
    size,
    formatDate,
    className,
}: {
    header: ReceiptHeader;
    bill: PreviewBill;
    number: string;
    counterName: string;
    payments: ReceiptPayment[];
    size: PageSize;
    formatDate: (date: string) => string;
    className?: string;
}) {
    const { t } = useUiText();
    const totals = bill.totals;
    const levy = header.intra_state_levy;
    const taxed = bill.document_kind !== 'bill_of_supply';
    const cell = 'border border-border px-1.5 py-1';
    const number_ = 'text-right tabular-nums';

    return (
        <article
            aria-label={t(':size copy', { size })}
            className={cn(
                'bg-background text-foreground',
                size === 'A4' ? 'text-sm' : 'text-xs',
                className,
            )}
        >
            <header className="grid grid-cols-[1fr_auto] gap-4 border-b border-border pb-2">
                <div className="space-y-0.5">
                    <p className="text-lg font-semibold">{header.name}</p>
                    {header.legal_name !== header.name && (
                        <p>{header.legal_name}</p>
                    )}
                    {header.address !== '' && <p>{header.address}</p>}
                    {header.gstin !== null && (
                        <p>{t('GSTIN: :gstin', { gstin: header.gstin })}</p>
                    )}
                    <p>
                        {t('State: :name (:code)', {
                            name: header.state_name,
                            code: header.state_code,
                        })}
                    </p>
                </div>
                <div className="text-right">
                    <p className="text-lg font-semibold">
                        {t(DOCUMENT_TITLES[bill.document_kind])}
                    </p>
                    <dl className="mt-1 grid grid-cols-[auto_auto] justify-end gap-x-2">
                        <dt>{taxed ? t('Invoice no.') : t('Bill no.')}</dt>
                        <dd className="font-semibold">{number}</dd>
                        <dt>{t('Date')}</dt>
                        <dd>{formatDate(bill.date)}</dd>
                        <dt>{t('Counter')}</dt>
                        <dd>{counterName}</dd>
                    </dl>
                </div>
            </header>

            <div className="grid grid-cols-2 gap-4 border-b border-border py-2">
                {bill.buyer !== null ? (
                    <BuyerBlock buyer={bill.buyer} />
                ) : (
                    <p>{t('Buyer: :name', { name: t('Walk-in customer') })}</p>
                )}
                {taxed && (
                    <dl className="grid grid-cols-[auto_1fr] content-start gap-x-2">
                        <dt>{t('Place of supply')}</dt>
                        <dd>
                            {t(':name (:code)', {
                                name: bill.place_of_supply.name,
                                code: bill.place_of_supply.code,
                            })}
                        </dd>
                        <dt>{t('Reverse charge')}</dt>
                        <dd>{t('No')}</dd>
                    </dl>
                )}
            </div>

            <table className="mt-2 w-full border-collapse">
                <caption className="sr-only">{t('Lines of the bill')}</caption>
                <thead>
                    <tr>
                        <th scope="col" className={cell}>
                            {t('No.')}
                        </th>
                        <th scope="col" className={cn(cell, 'text-left')}>
                            {t('Description')}
                        </th>
                        <th scope="col" className={cell}>
                            {t('HSN/SAC')}
                        </th>
                        <th scope="col" className={cn(cell, number_)}>
                            {t('Quantity')}
                        </th>
                        <th scope="col" className={cn(cell, number_)}>
                            {t('Rate (₹)')}
                        </th>
                        <th scope="col" className={cn(cell, number_)}>
                            {t('Value (₹)')}
                        </th>
                        <th scope="col" className={cn(cell, number_)}>
                            {t('Discount (₹)')}
                        </th>
                        <th scope="col" className={cn(cell, number_)}>
                            {taxed ? t('Taxable value (₹)') : t('Amount (₹)')}
                        </th>
                        {taxed && (
                            <>
                                <th scope="col" className={cell}>
                                    {t('GST')}
                                </th>
                                <th scope="col" className={cn(cell, number_)}>
                                    {t('Tax (₹)')}
                                </th>
                                <th scope="col" className={cn(cell, number_)}>
                                    {t('Total (₹)')}
                                </th>
                            </>
                        )}
                    </tr>
                </thead>
                <tbody>
                    {bill.lines.map((line, index) => (
                        <tr key={index}>
                            <td className={cn(cell, 'text-center')}>
                                {index + 1}
                            </td>
                            <td className={cell}>{line.name}</td>
                            <td className={cn(cell, 'text-center')}>
                                {line.hsn ?? '—'}
                            </td>
                            <td className={cn(cell, number_)}>
                                {formatQuantity(
                                    line.quantity,
                                    line.unit,
                                    line.per_unit,
                                )}{' '}
                                ({line.uqc})
                            </td>
                            <td className={cn(cell, number_)}>
                                {formatRupees(line.price_paise)}
                            </td>
                            <td className={cn(cell, number_)}>
                                {formatRupees(line.gross_paise)}
                            </td>
                            <td className={cn(cell, number_)}>
                                {line.discount_paise > 0
                                    ? formatRupees(line.discount_paise)
                                    : '—'}
                            </td>
                            <td className={cn(cell, number_)}>
                                {formatRupees(line.taxable_paise)}
                            </td>
                            {taxed && (
                                <>
                                    <td className={cn(cell, 'text-center')}>
                                        {taxText(line, t)}
                                        {line.cess_rate !== '0' &&
                                            ` ${t('+ cess :rate%', { rate: line.cess_rate })}`}
                                    </td>
                                    <td className={cn(cell, number_)}>
                                        {formatRupees(line.tax_paise)}
                                    </td>
                                    <td className={cn(cell, number_)}>
                                        {formatRupees(line.total_paise)}
                                    </td>
                                </>
                            )}
                        </tr>
                    ))}
                </tbody>
            </table>

            <div className="mt-3 grid grid-cols-[1fr_auto] items-start gap-4">
                {taxed ? (
                    <table className="w-full border-collapse">
                        <caption className="text-left font-semibold">
                            {t('Tax by rate')}
                        </caption>
                        <thead>
                            <tr>
                                <th
                                    scope="col"
                                    className={cn(cell, 'text-left')}
                                >
                                    {t('GST')}
                                </th>
                                <th scope="col" className={cn(cell, number_)}>
                                    {t('Taxable value (₹)')}
                                </th>
                                {bill.inter_state ? (
                                    <th
                                        scope="col"
                                        className={cn(cell, number_)}
                                    >
                                        {t('IGST (₹)')}
                                    </th>
                                ) : (
                                    <>
                                        <th
                                            scope="col"
                                            className={cn(cell, number_)}
                                        >
                                            {t('CGST (₹)')}
                                        </th>
                                        <th
                                            scope="col"
                                            className={cn(cell, number_)}
                                        >
                                            {t(':levy (₹)', { levy })}
                                        </th>
                                    </>
                                )}
                                <th scope="col" className={cn(cell, number_)}>
                                    {t('Cess (₹)')}
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {bill.tax_summary.map((row) => (
                                <tr
                                    key={`${row.rate}|${row.cess_rate}|${row.tax_kind}`}
                                >
                                    <td className={cell}>
                                        {row.tax_kind === 'taxable'
                                            ? `${row.rate}%`
                                            : taxText(row, t)}
                                    </td>
                                    <td className={cn(cell, number_)}>
                                        {formatRupees(row.taxable_paise)}
                                    </td>
                                    {bill.inter_state ? (
                                        <td className={cn(cell, number_)}>
                                            {row.tax_kind === 'taxable' &&
                                                `${row.rate}%: `}
                                            {formatRupees(row.igst_paise)}
                                        </td>
                                    ) : (
                                        <>
                                            <td className={cn(cell, number_)}>
                                                {row.tax_kind === 'taxable' &&
                                                    `${halfRate(row.rate)}%: `}
                                                {formatRupees(row.cgst_paise)}
                                            </td>
                                            <td className={cn(cell, number_)}>
                                                {row.tax_kind === 'taxable' &&
                                                    `${halfRate(row.rate)}%: `}
                                                {formatRupees(row.sgst_paise)}
                                            </td>
                                        </>
                                    )}
                                    <td className={cn(cell, number_)}>
                                        {row.cess_rate !== '0' &&
                                            `${row.cess_rate}%: `}
                                        {formatRupees(row.cess_paise)}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                ) : (
                    <div />
                )}

                <dl className="grid min-w-56 grid-cols-[1fr_auto] gap-x-3 tabular-nums">
                    <dt>{t('Value')}</dt>
                    <dd className="text-right">
                        ₹{formatRupees(totals.gross_paise)}
                    </dd>
                    {totals.discount_paise > 0 && (
                        <>
                            <dt>{t('Discount')}</dt>
                            <dd className="text-right">
                                −₹{formatRupees(totals.discount_paise)}
                            </dd>
                        </>
                    )}
                    {valueRows(totals, t).map(([label, paise]) => (
                        <Fragment key={label}>
                            <dt>{label}</dt>
                            <dd className="text-right">
                                ₹{formatRupees(paise)}
                            </dd>
                        </Fragment>
                    ))}
                    {!taxed ? null : bill.inter_state ? (
                        <>
                            <dt>{t('IGST')}</dt>
                            <dd className="text-right">
                                ₹{formatRupees(totals.igst_paise)}
                            </dd>
                        </>
                    ) : (
                        <>
                            <dt>{t('CGST')}</dt>
                            <dd className="text-right">
                                ₹{formatRupees(totals.cgst_paise)}
                            </dd>
                            <dt>{levy}</dt>
                            <dd className="text-right">
                                ₹{formatRupees(totals.sgst_paise)}
                            </dd>
                        </>
                    )}
                    {totals.cess_paise > 0 && (
                        <>
                            <dt>{t('Cess')}</dt>
                            <dd className="text-right">
                                ₹{formatRupees(totals.cess_paise)}
                            </dd>
                        </>
                    )}
                    {totals.round_off_paise !== 0 && (
                        <>
                            <dt>{t('Round off')}</dt>
                            <dd className="text-right">
                                {signedRupees(totals.round_off_paise)}
                            </dd>
                        </>
                    )}
                    <dt className="font-semibold">{t('Total')}</dt>
                    <dd className="text-right font-semibold">
                        ₹{formatRupees(totals.total_paise)}
                    </dd>
                    {payments.map((payment, index) => (
                        <Fragment key={index}>
                            <dt>
                                {t('Paid by :mode', {
                                    mode: payment.modeLabel,
                                })}
                            </dt>
                            <dd className="text-right">
                                ₹{formatRupees(payment.amountPaise)}
                            </dd>
                        </Fragment>
                    ))}
                </dl>
            </div>

            <footer className="mt-10 grid grid-cols-2 items-end gap-4">
                <p className="text-xs text-muted-foreground">
                    {bill.prices_include_tax
                        ? t('Prices include tax.')
                        : t('Prices are before tax.')}
                </p>
                <div className="text-right">
                    <p>{t('For :name', { name: header.legal_name })}</p>
                    <p className="mt-10 border-t border-border pt-1">
                        {t('Authorised signatory')}
                    </p>
                    {header.signatory !== '' && <p>{header.signatory}</p>}
                </div>
            </footer>
        </article>
    );
}
