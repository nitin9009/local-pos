import { Fragment } from 'react';
import { cn } from '../cn';
import { CopyMarking, TodaysDetails } from './copy-mark';
import type { CopyMark } from './copy-mark';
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
 * The counter app's page styles (ADR 0047 §14): no page margin, so its
 * web view prints none of Chromium's own headers and footers (the date,
 * the title, the address and the page count), which it adds wherever the
 * sheet leaves room. No paper size either: the web view ignores it and
 * prints on the paper chosen in its dialog (the printer's default), where
 * a smaller page would sit mid-sheet with room for those headers. So the
 * copy fills whatever paper it prints on, and the margin becomes its
 * padding (`EDGE_PADDING`), repeated on every page it runs onto.
 */
export const EDGE_PAGE_STYLES = {
    A4: '@page { margin: 0; }',
    A5: '@page { margin: 0; }',
} as const satisfies Record<PageSize, string>;

/** The copy's margin as padding, with `EDGE_PAGE_STYLES`. */
export const EDGE_PADDING = {
    A4: 'print:p-[12mm] print:box-decoration-clone',
    A5: 'print:p-[8mm] print:box-decoration-clone',
} as const satisfies Record<PageSize, string>;

/**
 * The A5 lines table's column widths, in percent of the page's printable
 * width (148 mm less two 8 mm margins: 132 mm, about 499 px). The table is
 * laid out fixed at the full width, so it never grows past the page, and
 * the description takes what is left. Value and Discount show only when a
 * line has a discount: otherwise the taxable value is the value. "No." has
 * room for its header on one line, in English and Hindi (#200).
 */
export const A5_COLUMNS = {
    no: 6,
    hsn: 10,
    quantity: 9,
    rate: 8,
    value: 10,
    discount: 8,
    taxable: 11,
    gst: 6,
    tax: 9,
    total: 11,
} as const;

export type InvoiceColumn = keyof typeof A5_COLUMNS | 'description';

/** The lines table's columns for a page, in order. */
export function invoiceColumns(
    size: PageSize,
    taxed: boolean,
    discounted: boolean,
): InvoiceColumn[] {
    const valued = size === 'A4' || discounted;

    return [
        'no',
        'description',
        'hsn',
        'quantity',
        'rate',
        ...(valued ? (['value', 'discount'] as const) : []),
        'taxable',
        ...(taxed ? (['gst', 'tax', 'total'] as const) : []),
    ];
}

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
    copy,
}: {
    header: ReceiptHeader;
    bill: PreviewBill;
    number: string;
    counterName: string;
    payments: ReceiptPayment[];
    size: PageSize;
    formatDate: (date: string) => string;
    className?: string;
    /** Which copy this print is (Rule 48; ADR 0043). */
    copy?: CopyMark;
}) {
    const { t } = useUiText();
    const totals = bill.totals;
    const levy = header.intra_state_levy;
    const taxed = bill.document_kind !== 'bill_of_supply';
    // Nothing taxable (S5-2): no zero tax lines and no table of zero tax.
    const showTax = taxed && totals.taxable_paise > 0;
    const compact = size === 'A5';
    const columns = invoiceColumns(
        size,
        taxed,
        bill.lines.some((line) => line.discount_paise > 0),
    );
    const shows = (column: InvoiceColumn) => columns.includes(column);
    const cell = compact
        ? 'border border-border px-0.5 py-0.5 align-top'
        : 'border border-border px-1.5 py-1';
    // On A5 words wrap anywhere rather than push the table past the page,
    // and an amount wraps only after a comma (money()).
    const wraps = compact ? '[overflow-wrap:anywhere]' : undefined;
    const head = cn(cell, wraps);
    const number_ = 'text-right tabular-nums';
    const money = (paise: number) => {
        const shown = formatRupees(paise);

        return compact
            ? shown.split(',').map((part, index) => (
                  <Fragment key={index}>
                      {index > 0 && (
                          <>
                              ,<wbr />
                          </>
                      )}
                      {part}
                  </Fragment>
              ))
            : shown;
    };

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
                    {header.as_of_today === true && <TodaysDetails />}
                </div>
                <div className="text-right">
                    <p className="text-lg font-semibold">
                        {t(DOCUMENT_TITLES[bill.document_kind])}
                    </p>
                    {copy !== undefined && <CopyMarking copy={copy} />}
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

            <table
                className={cn(
                    'mt-2 w-full border-collapse',
                    compact && 'table-fixed text-[9px] leading-tight',
                )}
            >
                <caption className="sr-only">{t('Lines of the bill')}</caption>
                {compact && (
                    <colgroup>
                        {columns.map((column) => (
                            <col
                                key={column}
                                data-column={column}
                                style={
                                    column === 'description'
                                        ? undefined
                                        : { width: `${A5_COLUMNS[column]}%` }
                                }
                            />
                        ))}
                    </colgroup>
                )}
                <thead>
                    <tr>
                        <th
                            scope="col"
                            className={cn(cell, 'whitespace-nowrap')}
                        >
                            {t('No.')}
                        </th>
                        <th scope="col" className={cn(head, 'text-left')}>
                            {t('Description')}
                        </th>
                        <th scope="col" className={head}>
                            {t('HSN/SAC')}
                        </th>
                        <th scope="col" className={cn(head, number_)}>
                            {t('Quantity')}
                        </th>
                        <th scope="col" className={cn(head, number_)}>
                            {t('Rate (₹)')}
                        </th>
                        {shows('value') && (
                            <>
                                <th scope="col" className={cn(head, number_)}>
                                    {t('Value (₹)')}
                                </th>
                                <th scope="col" className={cn(head, number_)}>
                                    {t('Discount (₹)')}
                                </th>
                            </>
                        )}
                        <th scope="col" className={cn(head, number_)}>
                            {taxed ? t('Taxable value (₹)') : t('Amount (₹)')}
                        </th>
                        {taxed && (
                            <>
                                <th scope="col" className={head}>
                                    {t('GST')}
                                </th>
                                <th scope="col" className={cn(head, number_)}>
                                    {t('Tax (₹)')}
                                </th>
                                <th scope="col" className={cn(head, number_)}>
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
                            <td className={cn(cell, wraps)}>{line.name}</td>
                            <td className={cn(cell, 'text-center')}>
                                {line.hsn ?? '—'}
                            </td>
                            <td className={cn(cell, number_)}>
                                {formatQuantity(
                                    line.quantity,
                                    line.unit,
                                    line.per_unit,
                                )}
                                {/* Rule 46(g): the unit or the UQC; A5 has room for one. */}
                                {!compact && ` (${line.uqc})`}
                            </td>
                            <td className={cn(cell, number_)}>
                                {money(line.price_paise)}
                            </td>
                            {shows('value') && (
                                <>
                                    <td className={cn(cell, number_)}>
                                        {money(line.gross_paise)}
                                    </td>
                                    <td className={cn(cell, number_)}>
                                        {line.discount_paise > 0
                                            ? money(line.discount_paise)
                                            : '—'}
                                    </td>
                                </>
                            )}
                            <td className={cn(cell, number_)}>
                                {money(line.taxable_paise)}
                            </td>
                            {taxed && (
                                <>
                                    <td className={cn(cell, 'text-center')}>
                                        {compact && line.tax_kind === 'taxable'
                                            ? `${line.rate}%`
                                            : taxText(line, t)}
                                        {line.cess_rate !== '0' &&
                                            ` ${t('+ cess :rate%', { rate: line.cess_rate })}`}
                                    </td>
                                    <td className={cn(cell, number_)}>
                                        {money(line.tax_paise)}
                                    </td>
                                    <td className={cn(cell, number_)}>
                                        {money(line.total_paise)}
                                    </td>
                                </>
                            )}
                        </tr>
                    ))}
                </tbody>
            </table>

            <div
                className={cn(
                    'mt-3 grid items-start gap-4',
                    // On A5 the tax by rate goes above the totals, not beside.
                    compact ? 'grid-cols-1' : 'grid-cols-[1fr_auto]',
                )}
            >
                {showTax ? (
                    <table
                        className={cn(
                            'w-full border-collapse',
                            compact && 'table-fixed text-[10px] leading-tight',
                        )}
                    >
                        <caption className="text-left font-semibold">
                            {t('Tax by rate')}
                        </caption>
                        <thead>
                            <tr>
                                <th
                                    scope="col"
                                    className={cn(head, 'text-left')}
                                >
                                    {t('GST')}
                                </th>
                                <th scope="col" className={cn(head, number_)}>
                                    {t('Taxable value (₹)')}
                                </th>
                                {bill.inter_state ? (
                                    <th
                                        scope="col"
                                        className={cn(head, number_)}
                                    >
                                        {t('IGST (₹)')}
                                    </th>
                                ) : (
                                    <>
                                        <th
                                            scope="col"
                                            className={cn(head, number_)}
                                        >
                                            {t('CGST (₹)')}
                                        </th>
                                        <th
                                            scope="col"
                                            className={cn(head, number_)}
                                        >
                                            {t(':levy (₹)', { levy })}
                                        </th>
                                    </>
                                )}
                                <th scope="col" className={cn(head, number_)}>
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
                                        {money(row.taxable_paise)}
                                    </td>
                                    {bill.inter_state ? (
                                        <td className={cn(cell, number_)}>
                                            {row.tax_kind === 'taxable' &&
                                                `${row.rate}%: `}
                                            {money(row.igst_paise)}
                                        </td>
                                    ) : (
                                        <>
                                            <td className={cn(cell, number_)}>
                                                {row.tax_kind === 'taxable' &&
                                                    `${halfRate(row.rate)}%: `}
                                                {money(row.cgst_paise)}
                                            </td>
                                            <td className={cn(cell, number_)}>
                                                {row.tax_kind === 'taxable' &&
                                                    `${halfRate(row.rate)}%: `}
                                                {money(row.sgst_paise)}
                                            </td>
                                        </>
                                    )}
                                    <td className={cn(cell, number_)}>
                                        {row.cess_rate !== '0' &&
                                            `${row.cess_rate}%: `}
                                        {money(row.cess_paise)}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                ) : (
                    <div />
                )}

                <dl
                    className={cn(
                        'grid min-w-56 grid-cols-[1fr_auto] gap-x-3 tabular-nums',
                        compact && 'justify-self-end',
                    )}
                >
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
                    {!showTax ? null : bill.inter_state ? (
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
