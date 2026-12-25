import { calculateInvoice } from '@local-pos/ui';
import type {
    InvoiceLineInput,
    PreviewAnswer,
    PreviewBill,
    PreviewRequest,
    TaxKind,
} from '@local-pos/ui';

/** An item's price and tax, as the local database holds them. */
export type ItemTerms = {
    variant_id: string;
    name: string;
    hsn: string | null;
    unit: string;
    per_unit: string;
    price_paise: number;
    rate: string;
};

/**
 * The bill worked out on the counter with packages/ui's InvoiceMath port,
 * offline, as the counter app (A4) will: prices include tax, intra-state,
 * no packs, no customers. A spike's stand-in for the server's preview.
 */
export function previewFrom(
    request: PreviewRequest,
    terms: Map<string, ItemTerms>,
    today: string,
): PreviewAnswer {
    const items = request.lines.map((line) => terms.get(line.variant_id));

    if (request.lines.length === 0) {
        return { seq: request.seq, bill: null, errors: null };
    }

    const errors: Record<string, string> = {};
    const inputs: InvoiceLineInput[] = [];

    request.lines.forEach((line, i) => {
        const item = items[i];

        if (item === undefined) {
            errors[`lines.${i}.variant_id`] = 'Not in the local database.';

            return;
        }

        inputs.push({
            quantity: line.quantity,
            unitPricePaise: item.price_paise,
            pricesIncludeTax: true,
            terms: {
                rate: item.rate,
                cessRate: '0',
                slabThresholdPaise: null,
                rateAbove: null,
            },
            factor: '1',
            discount:
                line.discount_basis_points !== null
                    ? { basisPoints: line.discount_basis_points }
                    : line.discount_paise !== null
                      ? { paise: line.discount_paise }
                      : null,
            taxKind: kindOf(item.rate),
        });
    });

    if (Object.keys(errors).length > 0) {
        return { seq: request.seq, bill: null, errors };
    }

    const billDiscount =
        request.bill_discount_basis_points !== null
            ? { basisPoints: request.bill_discount_basis_points }
            : request.bill_discount_paise !== null
              ? { paise: request.bill_discount_paise }
              : null;

    try {
        const tax = calculateInvoice(inputs, false, billDiscount, '1.00');
        const summary = new Map<string, PreviewBill['tax_summary'][number]>();

        const lines = tax.lines.map((line, i) => {
            const item = items[i] as ItemTerms;
            const key = `${line.taxKind}:${line.rate}`;
            const row = summary.get(key) ?? {
                rate: line.rate,
                cess_rate: line.cessRate,
                tax_kind: line.taxKind,
                taxable_paise: 0,
                cgst_paise: 0,
                sgst_paise: 0,
                igst_paise: 0,
                cess_paise: 0,
            };
            row.taxable_paise += line.taxablePaise;
            row.cgst_paise += line.cgstPaise;
            row.sgst_paise += line.sgstPaise;
            summary.set(key, row);

            return {
                variant_id: item.variant_id,
                name: item.name,
                hsn: item.hsn,
                uqc:
                    item.unit === 'kg'
                        ? 'KGS'
                        : item.unit === 'l'
                          ? 'LTR'
                          : 'PCS',
                unit: item.unit,
                per_unit: item.per_unit,
                quantity: request.lines[i]?.quantity ?? '1',
                tax_kind: line.taxKind,
                price_paise: item.price_paise,
                gross_paise: line.grossPaise,
                discount_paise: line.lineDiscountPaise + line.billDiscountPaise,
                taxable_paise: line.taxablePaise,
                rate: line.rate,
                cess_rate: line.cessRate,
                tax_paise:
                    line.cgstPaise +
                    line.sgstPaise +
                    line.igstPaise +
                    line.cessPaise,
                total_paise: line.totalPaise,
            };
        });

        const bill: PreviewBill = {
            date: today,
            buyer: null,
            document_kind: lines.every((l) => l.tax_kind === 'taxable')
                ? 'tax_invoice'
                : lines.some((l) => l.tax_kind === 'taxable')
                  ? 'invoice_cum_bill_of_supply'
                  : 'bill_of_supply',
            place_of_supply: { code: '27', name: 'Maharashtra' },
            inter_state: false,
            prices_include_tax: true,
            lines,
            tax_summary: [...summary.values()],
            totals: {
                gross_paise: tax.grossPaise,
                discount_paise: tax.discountPaise,
                taxable_paise: tax.taxablePaise,
                exempt_paise: tax.exemptPaise,
                nil_rated_paise: tax.nilRatedPaise,
                non_gst_paise: tax.nonGstPaise,
                cgst_paise: tax.cgstPaise,
                sgst_paise: tax.sgstPaise,
                igst_paise: tax.igstPaise,
                cess_paise: tax.cessPaise,
                round_off_paise: tax.roundOffPaise,
                total_paise: tax.totalPaise,
            },
        };

        return { seq: request.seq, bill, errors: null };
    } catch (error) {
        return {
            seq: request.seq,
            bill: null,
            errors: {
                lines: error instanceof Error ? error.message : 'Refused.',
            },
        };
    }
}

function kindOf(rate: string): TaxKind {
    return Number(rate) === 0 ? 'nil_rated' : 'taxable';
}
