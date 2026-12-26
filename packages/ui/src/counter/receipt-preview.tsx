import { Fragment } from 'react';
import { cn } from '../cn';
import { CopyMarking, TodaysDetails } from './copy-mark';
import type { CopyMark } from './copy-mark';
import { formatRupees, signedRupees } from '../money';
import { formatQuantity } from '../quantity';
import { tk, useUiText } from '../text';
import type { UiText } from '../text';
import type {
    BillBuyer,
    DocumentKind,
    PreviewBill,
    PreviewLine,
    ReceiptHeader,
} from './types';

/** The document's title (CGST Rules 46, 46A and 49). */
export const DOCUMENT_TITLES: Record<DocumentKind, string> = {
    tax_invoice: tk('Tax invoice'),
    bill_of_supply: tk('Bill of supply'),
    invoice_cum_bill_of_supply: tk('Invoice-cum-bill of supply'),
};

const NOT_TAXED: Record<string, string> = {
    exempt: tk('Exempt'),
    nil_rated: tk('Nil-rated'),
    non_gst: tk('Non-GST'),
};

/** "GST 5%", or "Exempt", "Nil-rated" or "Non-GST" for a line without GST. */
export function taxText(
    line: Pick<PreviewLine, 'tax_kind' | 'rate'>,
    t: UiText['t'],
): string {
    const notTaxed = NOT_TAXED[line.tax_kind];

    return notTaxed !== undefined
        ? t(notTaxed)
        : t('GST :rate%', { rate: line.rate });
}

/**
 * The bill's values by how they are taxed: the taxable value (only what
 * GST is charged on), then exempt, nil-rated and non-GST values, each
 * where there is one (ADR 0035 §10). A bill with nothing taxable shows no
 * taxable value.
 */
export function valueRows(
    totals: PreviewBill['totals'],
    t: UiText['t'],
): [label: string, paise: number][] {
    const untaxed: [string, number][] = [
        [t('Exempt'), totals.exempt_paise],
        [t('Nil-rated'), totals.nil_rated_paise],
        [t('Non-GST'), totals.non_gst_paise],
    ];
    const shown = untaxed.filter(([, paise]) => paise > 0);

    return totals.taxable_paise > 0 || shown.length === 0
        ? [[t('Taxable value'), totals.taxable_paise], ...shown]
        : shown;
}

/**
 * The buyer, as a bill prints it (W2a-2): a registered buyer's name, GSTIN
 * and address; for Rule 46(f), the delivery address and the state.
 */
export function BuyerBlock({
    buyer,
    className,
}: {
    buyer: BillBuyer;
    className?: string;
}) {
    const { t } = useUiText();

    return (
        <section aria-label={t('Buyer')} className={className}>
            <p className="font-semibold">
                {t('Buyer: :name', { name: buyer.name ?? '—' })}
            </p>
            {buyer.gstin !== null && (
                <p>{t('GSTIN: :gstin', { gstin: buyer.gstin })}</p>
            )}
            {buyer.address !== null && <p>{buyer.address}</p>}
            {buyer.delivery_address !== null && (
                <p>
                    {t('Delivery address: :address', {
                        address: buyer.delivery_address,
                    })}
                </p>
            )}
            {buyer.state !== null && (
                <p>
                    {t('State: :name (:code)', {
                        name: buyer.state.name,
                        code: buyer.state.code,
                    })}
                </p>
            )}
        </section>
    );
}

export type ReceiptPayment = {
    modeLabel: string;
    amountPaise: number;
    /** Cash handed over, in paise; null for an exact or non-cash payment. */
    tenderedPaise: number | null;
};

/**
 * A receipt as the thermal printer will print it, titled by what the bill
 * is: a tax invoice (CGST Rule 46), a bill of supply when no line carries
 * GST (Rule 49), or an invoice-cum-bill of supply when some do (Rule 46A).
 * It carries the supplier's name, GSTIN and address; the number and date;
 * each line's description, HSN code, quantity and unit, value, discount
 * and taxable value; the rate and amount of each tax; the place of supply
 * with its state; whether tax is on reverse charge; and the supplier's
 * signatory, and the buyer where the bill names one (a registered buyer, or
 * Rule 46(f)'s details). A bill of supply leaves out what concerns tax. Before it is
 * saved (`number` null) it is a preview, marked so; once saved, it carries
 * its number and is what prints.
 */
export function ReceiptPreview({
    header,
    bill,
    counterName,
    paper,
    number,
    payments,
    formatDate,
    copy,
}: {
    header: ReceiptHeader;
    bill: PreviewBill;
    counterName: string;
    /** 58mm or 80mm; anything else shows at 80 mm. */
    paper: string;
    /** The saved invoice's number; null for a preview. */
    number: string | null;
    payments: ReceiptPayment[];
    formatDate: (date: string) => string;
    /** Which copy this print is (Rule 48; ADR 0043); none for a preview. */
    copy?: CopyMark;
}) {
    const { t } = useUiText();
    const totals = bill.totals;
    const levy = header.intra_state_levy;
    const taxed = bill.document_kind !== 'bill_of_supply';
    // Nothing taxable (S5-2): no zero tax lines and no table of zero tax.
    const showTax = taxed && totals.taxable_paise > 0;
    const tendered = payments.reduce(
        (sum, payment) => sum + (payment.tenderedPaise ?? payment.amountPaise),
        0,
    );
    const change = payments.some((payment) => payment.tenderedPaise !== null)
        ? tendered - totals.total_paise
        : null;

    return (
        <article
            aria-label={number === null ? t('Receipt preview') : t('Receipt')}
            className={cn(
                'mx-auto bg-background p-3 font-mono text-xs leading-snug text-foreground',
                paper === '58mm' ? 'w-[58mm]' : 'w-[80mm]',
            )}
        >
            <header className="space-y-0.5 text-center">
                <p className="text-sm font-semibold">
                    {t(DOCUMENT_TITLES[bill.document_kind])}
                </p>
                {copy !== undefined && <CopyMarking copy={copy} />}
                <p className="font-semibold">{header.name}</p>
                {header.gstin !== null && (
                    <p>{t('GSTIN: :gstin', { gstin: header.gstin })}</p>
                )}
                {header.legal_name !== header.name && (
                    <p>{header.legal_name}</p>
                )}
                {header.address !== '' ? (
                    <p>{header.address}</p>
                ) : (
                    <p className="text-destructive">
                        {t(
                            'No address set. An Admin adds it in Settings → Business profile.',
                        )}
                    </p>
                )}
                <p>
                    {t('State: :name (:code)', {
                        name: header.state_name,
                        code: header.state_code,
                    })}
                </p>
                {header.as_of_today === true && <TodaysDetails />}
            </header>

            <dl className="mt-2 grid grid-cols-[auto_1fr] gap-x-2 border-t border-dashed border-border pt-1">
                <dt>{taxed ? t('Invoice no.') : t('Bill no.')}</dt>
                <dd>{number ?? t('Given when saved')}</dd>
                <dt>{t('Date')}</dt>
                <dd>{formatDate(bill.date)}</dd>
                <dt>{t('Counter')}</dt>
                <dd>{counterName}</dd>
                {taxed && (
                    <>
                        <dt>{t('Place of supply')}</dt>
                        <dd>
                            {t(':name (:code)', {
                                name: bill.place_of_supply.name,
                                code: bill.place_of_supply.code,
                            })}
                        </dd>
                        <dt>{t('Reverse charge')}</dt>
                        <dd>{t('No')}</dd>
                    </>
                )}
            </dl>

            {bill.buyer !== null && (
                <BuyerBlock
                    buyer={bill.buyer}
                    className="mt-2 border-t border-dashed border-border pt-1"
                />
            )}

            <ol className="mt-2 space-y-1.5 border-t border-dashed border-border pt-1">
                {bill.lines.map((line, index) => (
                    <li key={index}>
                        <p className="font-semibold">{line.name}</p>
                        <p>
                            {t('HSN :hsn', { hsn: line.hsn ?? '—' })} ·{' '}
                            {t(':quantity (:uqc) × ₹:price', {
                                quantity: formatQuantity(
                                    line.quantity,
                                    line.unit,
                                    line.per_unit,
                                ),
                                uqc: line.uqc,
                                price: formatRupees(line.price_paise),
                            })}
                        </p>
                        <p className="flex justify-between">
                            <span>{t('Value')}</span>
                            <span>₹{formatRupees(line.gross_paise)}</span>
                        </p>
                        {line.discount_paise > 0 && (
                            <p className="flex justify-between">
                                <span>{t('Discount')}</span>
                                <span>
                                    −₹{formatRupees(line.discount_paise)}
                                </span>
                            </p>
                        )}
                        <p className="flex justify-between">
                            <span>
                                {line.tax_kind === 'taxable'
                                    ? t('Taxable value, :tax', {
                                          tax: taxText(line, t),
                                      })
                                    : t('Value, :tax', {
                                          tax: taxText(line, t),
                                      })}
                                {line.cess_rate !== '0' &&
                                    ` ${t('+ cess :rate%', { rate: line.cess_rate })}`}
                            </span>
                            <span>₹{formatRupees(line.taxable_paise)}</span>
                        </p>
                    </li>
                ))}
            </ol>

            <dl className="mt-2 grid grid-cols-[1fr_auto] gap-x-2 border-t border-dashed border-border pt-1">
                <dt>{t('Value')}</dt>
                <dd>₹{formatRupees(totals.gross_paise)}</dd>
                {totals.discount_paise > 0 && (
                    <>
                        <dt>{t('Discount')}</dt>
                        <dd>−₹{formatRupees(totals.discount_paise)}</dd>
                    </>
                )}
                {valueRows(totals, t).map(([label, paise]) => (
                    <Fragment key={label}>
                        <dt>{label}</dt>
                        <dd>₹{formatRupees(paise)}</dd>
                    </Fragment>
                ))}
                {!showTax ? null : bill.inter_state ? (
                    <>
                        <dt>{t('IGST')}</dt>
                        <dd>₹{formatRupees(totals.igst_paise)}</dd>
                    </>
                ) : (
                    <>
                        <dt>{t('CGST')}</dt>
                        <dd>₹{formatRupees(totals.cgst_paise)}</dd>
                        <dt>{levy}</dt>
                        <dd>₹{formatRupees(totals.sgst_paise)}</dd>
                    </>
                )}
                {totals.cess_paise > 0 && (
                    <>
                        <dt>{t('Cess')}</dt>
                        <dd>₹{formatRupees(totals.cess_paise)}</dd>
                    </>
                )}
                {totals.round_off_paise !== 0 && (
                    <>
                        <dt>{t('Round off')}</dt>
                        <dd>{signedRupees(totals.round_off_paise)}</dd>
                    </>
                )}
                <dt className="text-sm font-semibold">{t('Total')}</dt>
                <dd className="text-sm font-semibold">
                    ₹{formatRupees(totals.total_paise)}
                </dd>
            </dl>

            {showTax && (
                <table className="mt-2 w-full border-t border-dashed border-border pt-1 text-right">
                    <caption className="text-left">{t('Tax by rate')}</caption>
                    <thead>
                        <tr>
                            <th scope="col" className="text-left font-normal">
                                {t('GST')}
                            </th>
                            <th scope="col" className="font-normal">
                                {t('Taxable')}
                            </th>
                            {bill.inter_state ? (
                                <th scope="col" className="font-normal">
                                    {t('IGST')}
                                </th>
                            ) : (
                                <>
                                    <th scope="col" className="font-normal">
                                        {t('CGST')}
                                    </th>
                                    <th scope="col" className="font-normal">
                                        {levy}
                                    </th>
                                </>
                            )}
                        </tr>
                    </thead>
                    <tbody>
                        {bill.tax_summary.map((row) => (
                            <tr
                                key={`${row.rate}|${row.cess_rate}|${row.tax_kind}`}
                            >
                                <td className="text-left">
                                    {row.tax_kind === 'taxable'
                                        ? `${row.rate}%`
                                        : taxText(row, t)}
                                </td>
                                <td>{formatRupees(row.taxable_paise)}</td>
                                {bill.inter_state ? (
                                    <td>{formatRupees(row.igst_paise)}</td>
                                ) : (
                                    <>
                                        <td>{formatRupees(row.cgst_paise)}</td>
                                        <td>{formatRupees(row.sgst_paise)}</td>
                                    </>
                                )}
                            </tr>
                        ))}
                    </tbody>
                </table>
            )}

            {payments.length > 0 && (
                <dl className="mt-2 grid grid-cols-[1fr_auto] gap-x-2 border-t border-dashed border-border pt-1">
                    {payments.map((payment, index) => (
                        <Fragment key={index}>
                            <dt>
                                {t('Paid by :mode', {
                                    mode: payment.modeLabel,
                                })}
                            </dt>
                            <dd>₹{formatRupees(payment.amountPaise)}</dd>
                            {payment.tenderedPaise !== null && (
                                <>
                                    <dt>{t('Received')}</dt>
                                    <dd>
                                        ₹{formatRupees(payment.tenderedPaise)}
                                    </dd>
                                </>
                            )}
                        </Fragment>
                    ))}
                    {change !== null && change > 0 && (
                        <>
                            <dt>{t('Change given')}</dt>
                            <dd>₹{formatRupees(change)}</dd>
                        </>
                    )}
                </dl>
            )}

            <footer className="mt-3 space-y-0.5 border-t border-dashed border-border pt-1 text-center">
                <p>{t('For :name', { name: header.legal_name })}</p>
                <p>{t('Authorised signatory')}</p>
                {header.signatory !== '' && <p>{header.signatory}</p>}
                {number === null && (
                    <p className="mt-1 font-semibold">
                        {t('Preview only: not saved, and no number yet.')}
                    </p>
                )}
            </footer>
        </article>
    );
}
