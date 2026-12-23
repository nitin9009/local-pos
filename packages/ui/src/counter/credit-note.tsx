import { Fragment } from 'react';
import { cn } from '../cn';
import { CopyMarking, TodaysDetails } from './copy-mark';
import type { CopyMark } from './copy-mark';
import { formatRupees, signedRupees } from '../money';
import { formatQuantity } from '../quantity';
import { tk, useUiText } from '../text';
import type { UiText } from '../text';
import type { PageSize } from './invoice-page';
import { halfRate } from './invoice-page';
import { taxText, valueRows } from './receipt-preview';
import type { CreditNote } from './types';

/** How a refund was made, as a credit note prints it. */
export const REFUND_LABELS: Record<string, string> = {
    cash: tk('Cash'),
    upi: tk('UPI'),
    card: tk('Card'),
    credit: tk('To the customer’s account'),
    exchange: tk('Exchange'),
};

function refundText(mode: string, t: UiText['t']): string {
    const label = REFUND_LABELS[mode];

    return label === undefined ? mode : t(label);
}

/**
 * How a refund line reads (W2b-2): credit names whose account it went to,
 * an exchange the bill it was set against, anything else its mode.
 */
export function refundLine(
    note: CreditNote,
    mode: string,
    t: UiText['t'],
): string {
    const name = note.recipient?.name ?? null;

    if (mode === 'credit') {
        return name === null || name === ''
            ? t('Credited to the customer’s account')
            : t('Credited to the account of :name', { name });
    }

    if (mode === 'exchange') {
        return note.exchanged_for === null
            ? t('Set against the new bill')
            : t('Set against bill :number', { number: note.exchanged_for });
    }

    return t('Refunded by :mode', { mode: refundText(mode, t) });
}

/** "· Discount ₹39.95" after a line's price, so the line adds up; else nothing. */
function discountText(
    line: CreditNote['lines'][number],
    t: UiText['t'],
): string {
    return line.discount_paise > 0
        ? ` · ${t('Discount ₹:amount', { amount: formatRupees(line.discount_paise) })}`
        : '';
}

/** The value rows a note's totals show, with the taxable value first. */
function noteValueRows(
    note: CreditNote,
    t: UiText['t'],
): [label: string, paise: number][] {
    const rows = valueRows(
        { ...note.totals, gross_paise: 0, discount_paise: 0 },
        t,
    );

    // A note that reduces no GST carries no taxable value: its tax is in
    // the value.
    return note.gst_reduced
        ? rows
        : rows.map(([label, paise]) => [
              label === t('Taxable value') ? t('Value') : label,
              paise,
          ]);
}

/** The recipient, as Rule 53(1A)(d) has it: the GSTIN only if registered. */
function Recipient({
    note,
    className,
}: {
    note: CreditNote;
    className?: string;
}) {
    const { t } = useUiText();
    const recipient = note.recipient;

    return (
        <section aria-label={t('Recipient')} className={className}>
            <p className="font-semibold">
                {t('Recipient: :name', {
                    name: recipient?.name ?? t('Walk-in customer'),
                })}
            </p>
            {recipient?.gstin !== null && recipient?.gstin !== undefined && (
                <p>{t('GSTIN: :gstin', { gstin: recipient.gstin })}</p>
            )}
            {recipient?.address !== null &&
                recipient?.address !== undefined && <p>{recipient.address}</p>}
            {recipient?.state !== null && recipient?.state !== undefined && (
                <p>
                    {t('State: :name (:code)', {
                        name: recipient.state.name,
                        code: recipient.state.code,
                    })}
                </p>
            )}
        </section>
    );
}

/**
 * A credit note on the thermal roll, at 80 mm or 58 mm (W2b-1, CGST Rule
 * 53(1A)): the supplier's name, address and GSTIN; "Credit note" with its
 * number and date; the recipient's name, address and GSTIN if registered;
 * the original bill's number and date; each line's taxable value, rate
 * and tax; the tax by rate; the refunds; and the signatory. A note that
 * reduces no GST says why. Before it is saved (`number` null) it is a
 * preview, marked so.
 */
export function CreditNoteReceipt({
    note,
    levy,
    counterName,
    paper,
    formatDate,
    copy,
}: {
    note: CreditNote;
    /** SGST, or UTGST in a union territory. */
    levy: string;
    counterName: string;
    /** 58mm or 80mm; anything else shows at 80 mm. */
    paper: string;
    formatDate: (date: string) => string;
    /** A copy printed later (ADR 0043); a credit note has no original marking. */
    copy?: CopyMark;
}) {
    const { t } = useUiText();
    const totals = note.totals;
    const supplier = note.supplier;

    return (
        <article
            aria-label={
                note.number === null
                    ? t('Credit note preview')
                    : t('Credit note')
            }
            className={cn(
                'mx-auto bg-background p-3 font-mono text-xs leading-snug text-foreground',
                paper === '58mm' ? 'w-[58mm]' : 'w-[80mm]',
            )}
        >
            <header className="space-y-0.5 text-center">
                <p className="text-sm font-semibold">{t('Credit note')}</p>
                {copy !== undefined && <CopyMarking copy={copy} />}
                <p className="font-semibold">{supplier.name}</p>
                {supplier.gstin !== null && (
                    <p>{t('GSTIN: :gstin', { gstin: supplier.gstin })}</p>
                )}
                {supplier.legal_name !== supplier.name && (
                    <p>{supplier.legal_name}</p>
                )}
                {supplier.address !== '' && <p>{supplier.address}</p>}
                <p>
                    {t('State: :name (:code)', {
                        name: supplier.state.name,
                        code: supplier.state.code,
                    })}
                </p>
                {supplier.as_of_today === true && <TodaysDetails />}
            </header>

            <dl className="mt-2 grid grid-cols-[auto_1fr] gap-x-2 border-t border-dashed border-border pt-1">
                <dt>{t('Credit note no.')}</dt>
                <dd>{note.number ?? t('Given when saved')}</dd>
                <dt>{t('Date')}</dt>
                <dd>{formatDate(note.date)}</dd>
                <dt>{t('Counter')}</dt>
                <dd>{counterName}</dd>
                <dt>
                    {note.original.bill_of_supply
                        ? t('Against bill of supply')
                        : t('Against invoice')}
                </dt>
                <dd>{note.original.number}</dd>
                <dt>{t('Bill date')}</dt>
                <dd>{formatDate(note.original.date)}</dd>
                {note.gst_reduced && (
                    <>
                        <dt>{t('Place of supply')}</dt>
                        <dd>
                            {t(':name (:code)', {
                                name: note.place_of_supply.name,
                                code: note.place_of_supply.code,
                            })}
                        </dd>
                    </>
                )}
            </dl>

            <Recipient
                note={note}
                className="mt-2 border-t border-dashed border-border pt-1"
            />

            {note.notes.length > 0 && (
                <div className="mt-2 border-t border-dashed border-border pt-1 font-semibold">
                    {note.notes.map((line) => (
                        <p key={line}>{line}</p>
                    ))}
                </div>
            )}

            <ol className="mt-2 space-y-1.5 border-t border-dashed border-border pt-1">
                {note.lines.map((line, index) => (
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
                            {discountText(line, t)}
                        </p>
                        <p className="flex justify-between">
                            <span>
                                {line.tax_kind === 'taxable' && note.gst_reduced
                                    ? t('Taxable value, :tax', {
                                          tax: taxText(line, t),
                                      })
                                    : t('Value, :tax', {
                                          tax: note.gst_reduced
                                              ? taxText(line, t)
                                              : t('no GST'),
                                      })}
                            </span>
                            <span>₹{formatRupees(line.taxable_paise)}</span>
                        </p>
                        {line.tax_paise > 0 && (
                            <p className="flex justify-between">
                                <span>{t('GST')}</span>
                                <span>₹{formatRupees(line.tax_paise)}</span>
                            </p>
                        )}
                    </li>
                ))}
            </ol>

            <dl className="mt-2 grid grid-cols-[1fr_auto] gap-x-2 border-t border-dashed border-border pt-1">
                {noteValueRows(note, t).map(([label, paise]) => (
                    <Fragment key={label}>
                        <dt>{label}</dt>
                        <dd>₹{formatRupees(paise)}</dd>
                    </Fragment>
                ))}
                {!note.gst_reduced ||
                totals.taxable_paise === 0 ? null : note.inter_state ? (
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
                <dt className="text-sm font-semibold">{t('Refund')}</dt>
                <dd className="text-sm font-semibold">
                    ₹{formatRupees(totals.total_paise)}
                </dd>
            </dl>

            {note.gst_reduced &&
                totals.taxable_paise > 0 &&
                note.tax_summary.length > 0 && (
                    <table className="mt-2 w-full border-t border-dashed border-border pt-1 text-right">
                        <caption className="text-left">
                            {t('Tax by rate')}
                        </caption>
                        <thead>
                            <tr>
                                <th
                                    scope="col"
                                    className="text-left font-normal"
                                >
                                    {t('GST')}
                                </th>
                                <th scope="col" className="font-normal">
                                    {t('Taxable')}
                                </th>
                                {note.inter_state ? (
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
                            {note.tax_summary.map((row) => (
                                <tr
                                    key={`${row.rate}|${row.cess_rate}|${row.tax_kind}`}
                                >
                                    <td className="text-left">
                                        {row.tax_kind === 'taxable'
                                            ? `${row.rate}%`
                                            : taxText(row, t)}
                                    </td>
                                    <td>{formatRupees(row.taxable_paise)}</td>
                                    {note.inter_state ? (
                                        <td>{formatRupees(row.igst_paise)}</td>
                                    ) : (
                                        <>
                                            <td>
                                                {formatRupees(row.cgst_paise)}
                                            </td>
                                            <td>
                                                {formatRupees(row.sgst_paise)}
                                            </td>
                                        </>
                                    )}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                )}

            {note.refunds.length > 0 && (
                <dl className="mt-2 grid grid-cols-[1fr_auto] gap-x-2 border-t border-dashed border-border pt-1">
                    {note.refunds.map((refund, index) => (
                        <Fragment key={index}>
                            <dt>{refundLine(note, refund.mode, t)}</dt>
                            <dd>₹{formatRupees(refund.amount_paise)}</dd>
                        </Fragment>
                    ))}
                </dl>
            )}

            <footer className="mt-3 space-y-0.5 border-t border-dashed border-border pt-1 text-center">
                <p>{t('For :name', { name: supplier.legal_name })}</p>
                <p>{t('Authorised signatory')}</p>
                {note.signatory !== '' && <p>{note.signatory}</p>}
                {note.number === null && (
                    <p className="mt-1 font-semibold">
                        {t('Preview only: not saved, and no number yet.')}
                    </p>
                )}
            </footer>
        </article>
    );
}

/**
 * A saved credit note on an A4 or A5 page (W2b-1), printed by the browser
 * or saved as PDF: every Rule 53(1A) particular, as on the receipt, with
 * the lines in a table.
 */
export function CreditNotePage({
    note,
    levy,
    counterName,
    size,
    formatDate,
    className,
    copy,
}: {
    note: CreditNote;
    levy: string;
    counterName: string;
    size: PageSize;
    formatDate: (date: string) => string;
    className?: string;
    /** A copy printed later (ADR 0043). */
    copy?: CopyMark;
}) {
    const { t } = useUiText();
    const totals = note.totals;
    const supplier = note.supplier;
    const taxed = note.gst_reduced;
    // Nothing taxable (S5-2): no zero tax lines and no table of zero tax.
    const showTax = taxed && totals.taxable_paise > 0;
    const compact = size === 'A5';
    const cell = compact
        ? 'border border-border px-0.5 py-0.5 align-top [overflow-wrap:anywhere]'
        : 'border border-border px-1.5 py-1';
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
                    <p className="text-lg font-semibold">{supplier.name}</p>
                    {supplier.legal_name !== supplier.name && (
                        <p>{supplier.legal_name}</p>
                    )}
                    {supplier.address !== '' && <p>{supplier.address}</p>}
                    {supplier.gstin !== null && (
                        <p>{t('GSTIN: :gstin', { gstin: supplier.gstin })}</p>
                    )}
                    <p>
                        {t('State: :name (:code)', {
                            name: supplier.state.name,
                            code: supplier.state.code,
                        })}
                    </p>
                    {supplier.as_of_today === true && <TodaysDetails />}
                </div>
                <div className="text-right">
                    <p className="text-lg font-semibold">{t('Credit note')}</p>
                    {copy !== undefined && <CopyMarking copy={copy} />}
                    <dl className="mt-1 grid grid-cols-[auto_auto] justify-end gap-x-2">
                        <dt>{t('Credit note no.')}</dt>
                        <dd className="font-semibold">
                            {note.number ?? t('Given when saved')}
                        </dd>
                        <dt>{t('Date')}</dt>
                        <dd>{formatDate(note.date)}</dd>
                        <dt>{t('Counter')}</dt>
                        <dd>{counterName}</dd>
                        <dt>
                            {note.original.bill_of_supply
                                ? t('Against bill of supply')
                                : t('Against invoice')}
                        </dt>
                        <dd>{note.original.number}</dd>
                        <dt>{t('Bill date')}</dt>
                        <dd>{formatDate(note.original.date)}</dd>
                    </dl>
                </div>
            </header>

            <div className="grid grid-cols-2 gap-4 border-b border-border py-2">
                <Recipient note={note} />
                {taxed && (
                    <dl className="grid grid-cols-[auto_1fr] content-start gap-x-2">
                        <dt>{t('Place of supply')}</dt>
                        <dd>
                            {t(':name (:code)', {
                                name: note.place_of_supply.name,
                                code: note.place_of_supply.code,
                            })}
                        </dd>
                    </dl>
                )}
            </div>

            {note.notes.length > 0 && (
                <div className="border-b border-border py-2 font-semibold">
                    {note.notes.map((line) => (
                        <p key={line}>{line}</p>
                    ))}
                </div>
            )}

            <table
                className={cn(
                    'mt-2 w-full border-collapse',
                    compact && 'table-fixed text-[9px] leading-tight',
                )}
            >
                <caption className="sr-only">
                    {t('Lines of the credit note')}
                </caption>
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
                    {note.lines.map((line, index) => (
                        <tr key={index}>
                            <td className={cn(cell, 'text-center')}>
                                {index + 1}
                            </td>
                            <td className={cell}>
                                {line.name}
                                {line.discount_paise > 0 && (
                                    <span className="block">
                                        {t(':quantity × ₹:price', {
                                            quantity: formatQuantity(
                                                line.quantity,
                                                line.unit,
                                                line.per_unit,
                                            ),
                                            price: formatRupees(
                                                line.price_paise,
                                            ),
                                        })}
                                        {discountText(line, t)}
                                    </span>
                                )}
                            </td>
                            <td className={cn(cell, 'text-center')}>
                                {line.hsn ?? '—'}
                            </td>
                            <td className={cn(cell, number_)}>
                                {formatQuantity(
                                    line.quantity,
                                    line.unit,
                                    line.per_unit,
                                )}
                                {!compact && ` (${line.uqc})`}
                            </td>
                            <td className={cn(cell, number_)}>
                                {formatRupees(line.taxable_paise)}
                            </td>
                            {taxed && (
                                <>
                                    <td className={cn(cell, 'text-center')}>
                                        {taxText(line, t)}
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

            <div
                className={cn(
                    'mt-3 grid items-start gap-4',
                    compact ? 'grid-cols-1' : 'grid-cols-[1fr_auto]',
                )}
            >
                {showTax && note.tax_summary.length > 0 ? (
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
                                {note.inter_state ? (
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
                            </tr>
                        </thead>
                        <tbody>
                            {note.tax_summary.map((row) => (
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
                                    {note.inter_state ? (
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
                    {noteValueRows(note, t).map(([label, paise]) => (
                        <Fragment key={label}>
                            <dt>{label}</dt>
                            <dd className="text-right">
                                ₹{formatRupees(paise)}
                            </dd>
                        </Fragment>
                    ))}
                    {!showTax ? null : note.inter_state ? (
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
                    <dt className="font-semibold">{t('Refund')}</dt>
                    <dd className="text-right font-semibold">
                        ₹{formatRupees(totals.total_paise)}
                    </dd>
                    {note.refunds.map((refund, index) => (
                        <Fragment key={index}>
                            <dt>{refundLine(note, refund.mode, t)}</dt>
                            <dd className="text-right">
                                ₹{formatRupees(refund.amount_paise)}
                            </dd>
                        </Fragment>
                    ))}
                </dl>
            </div>

            <footer className="mt-10 grid grid-cols-2 items-end gap-4">
                <div />
                <div className="text-right">
                    <p>{t('For :name', { name: supplier.legal_name })}</p>
                    <p className="mt-10 border-t border-border pt-1">
                        {t('Authorised signatory')}
                    </p>
                    {note.signatory !== '' && <p>{note.signatory}</p>}
                </div>
            </footer>
        </article>
    );
}
