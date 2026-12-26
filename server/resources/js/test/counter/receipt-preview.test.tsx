import { ReceiptPreview } from '@local-pos/ui';
import type { DocumentKind, PreviewBill, PreviewLine } from '@local-pos/ui';
import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vitest';

/*
 * The receipt's title and particulars by what the bill is (CGST Rules 46,
 * 46A and 49): the server names the kind (tests/Fixtures/document-kind.json),
 * the receipt prints it.
 */

afterEach(() => {
    cleanup();
});

const header = {
    name: 'Asha Stores',
    legal_name: 'Asha Stores Private Limited',
    gstin: '27AAACA1234A1Z5',
    address: '12 MG Road, Pune 411001',
    state_code: '27',
    state_name: 'Maharashtra',
    intra_state_levy: 'SGST',
    signatory: '',
};

const shirt: PreviewLine = {
    variant_id: 'v-1',
    name: 'Cotton shirt',
    hsn: '6205',
    uqc: 'PCS',
    unit: 'pcs',
    per_unit: 'pc',
    quantity: '1',
    tax_kind: 'taxable',
    price_paise: 79_900,
    gross_paise: 79_900,
    discount_paise: 0,
    taxable_paise: 76_096,
    rate: '5',
    cess_rate: '0',
    tax_paise: 3_804,
    total_paise: 79_900,
};

const rice: PreviewLine = {
    ...shirt,
    variant_id: 'v-2',
    name: 'Loose rice',
    hsn: '1006',
    uqc: 'KGS',
    unit: 'kg',
    per_unit: 'kg',
    quantity: '2',
    tax_kind: 'exempt',
    price_paise: 6_000,
    gross_paise: 12_000,
    taxable_paise: 12_000,
    rate: '0',
    tax_paise: 0,
    total_paise: 12_000,
};

function bill(kind: DocumentKind, lines: PreviewLine[]): PreviewBill {
    const taxed = lines.filter((line) => line.tax_kind === 'taxable');
    const tax = taxed.reduce((sum, line) => sum + line.tax_paise, 0);
    const total = lines.reduce((sum, line) => sum + line.total_paise, 0);
    const valueOf = (kind: string) =>
        lines
            .filter((line) => line.tax_kind === kind)
            .reduce((sum, line) => sum + line.taxable_paise, 0);

    return {
        date: '2026-12-10',
        buyer: null,
        document_kind: kind,
        place_of_supply: { code: '27', name: 'Maharashtra' },
        inter_state: false,
        prices_include_tax: true,
        lines,
        tax_summary: lines.map((line) => ({
            rate: line.rate,
            cess_rate: '0',
            tax_kind: line.tax_kind,
            taxable_paise: line.taxable_paise,
            cgst_paise: line.tax_paise / 2,
            sgst_paise: line.tax_paise / 2,
            igst_paise: 0,
            cess_paise: 0,
        })),
        totals: {
            gross_paise: total,
            discount_paise: 0,
            taxable_paise: valueOf('taxable'),
            exempt_paise: valueOf('exempt'),
            nil_rated_paise: valueOf('nil_rated'),
            non_gst_paise: valueOf('non_gst'),
            cgst_paise: tax / 2,
            sgst_paise: tax / 2,
            igst_paise: 0,
            cess_paise: 0,
            round_off_paise: -30,
            total_paise: total - 30,
        },
    };
}

function receipt(
    kind: DocumentKind,
    lines: PreviewLine[],
    address = header.address,
    signatory = header.signatory,
): HTMLElement {
    render(
        <ReceiptPreview
            header={{ ...header, address, signatory }}
            bill={bill(kind, lines)}
            counterName="Web 1"
            paper="80mm"
            number={null}
            payments={[]}
            formatDate={(date) => date}
        />,
    );

    return screen.getByRole('article', { name: 'Receipt preview' });
}

/** Each label of the receipt with what follows it. */
function totalRows(article: HTMLElement): [string, string][] {
    return Array.from(article.querySelectorAll('dl dt'), (dt) => [
        dt.textContent ?? '',
        dt.nextElementSibling?.textContent ?? '',
    ]);
}

function headerLines(article: HTMLElement): string[] {
    return Array.from(
        article.querySelectorAll('header p'),
        (one) => one.textContent ?? '',
    );
}

describe('ReceiptPreview', () => {
    it('titles an all-taxable bill a tax invoice, with the GSTIN under the name', () => {
        const article = receipt('tax_invoice', [shirt]);

        expect(headerLines(article).slice(0, 3)).toEqual([
            'Tax invoice',
            'Asha Stores',
            'GSTIN: 27AAACA1234A1Z5',
        ]);
        expect(article.textContent).toContain('Taxable value, GST 5%');
        expect(article.textContent).toContain('CGST');
        expect(article.textContent).toContain('Reverse charge');
        expect(article.textContent).toContain('1 pc (PCS) × ₹799');
        expect(article.textContent).toContain('−₹0.30');
        expect(article.textContent).toContain('12 MG Road, Pune 411001');
    });

    it("prints a saved bill's number and each payment, with the change, and no preview note", () => {
        render(
            <ReceiptPreview
                header={header}
                bill={bill('tax_invoice', [shirt])}
                counterName="Web 1"
                paper="58mm"
                number="W1/2627/0007"
                payments={[
                    {
                        modeLabel: 'UPI',
                        amountPaise: 30_000,
                        tenderedPaise: null,
                    },
                    {
                        modeLabel: 'Cash',
                        amountPaise: 49_870,
                        tenderedPaise: 50_000,
                    },
                ]}
                formatDate={(date) => date}
            />,
        );
        const article = screen.getByRole('article', { name: 'Receipt' });

        expect(totalRows(article)).toEqual(
            expect.arrayContaining([
                ['Invoice no.', 'W1/2627/0007'],
                ['Paid by UPI', '₹300'],
                ['Paid by Cash', '₹498.70'],
                ['Received', '₹500'],
                ['Change given', '₹1.30'],
            ]),
        );
        expect(article.textContent).not.toContain('Preview only');
    });

    it('says where an Admin adds a missing address: Settings → Business profile', () => {
        const article = receipt('tax_invoice', [shirt], '');

        expect(headerLines(article)).toContain(
            'No address set. An Admin adds it in Settings → Business profile.',
        );
    });

    it('prints the signatory name under “Authorised signatory”, and leaves the line out when there is none', () => {
        const footer = (article: HTMLElement): string[] =>
            Array.from(
                article.querySelectorAll('footer p'),
                (one) => one.textContent ?? '',
            );

        expect(
            footer(
                receipt('tax_invoice', [shirt], header.address, 'Asha Verma'),
            ).slice(0, 3),
        ).toEqual([
            'For Asha Stores Private Limited',
            'Authorised signatory',
            'Asha Verma',
        ]);
        cleanup();
        // Without one: "For …", "Authorised signatory", then the preview note.
        expect(footer(receipt('tax_invoice', [shirt]))).toEqual([
            'For Asha Stores Private Limited',
            'Authorised signatory',
            'Preview only: not saved, and no number yet.',
        ]);
    });

    it('titles an all-exempt bill a bill of supply, without tax', () => {
        const article = receipt('bill_of_supply', [rice]);

        expect(headerLines(article)[0]).toBe('Bill of supply');
        expect(headerLines(article)[2]).toBe('GSTIN: 27AAACA1234A1Z5');
        expect(article.textContent).toContain('Bill no.');
        expect(article.textContent).toContain('Value, Exempt');
        expect(article.textContent).toContain('2 kg (KGS) × ₹60');
        expect(totalRows(article)).toContainEqual(['Exempt', '₹120']);
        for (const absent of [
            'CGST',
            'Taxable value',
            'Tax by rate',
            'Reverse charge',
        ]) {
            expect(article.textContent).not.toContain(absent);
        }
    });

    it('titles a taxable and exempt bill an invoice-cum-bill of supply', () => {
        const article = receipt('invoice_cum_bill_of_supply', [shirt, rice]);

        expect(headerLines(article)[0]).toBe('Invoice-cum-bill of supply');
        expect(article.textContent).toContain('Taxable value, GST 5%');
        expect(article.textContent).toContain('Value, Exempt');
        expect(article.textContent).toContain('Tax by rate');
        const rows = Array.from(
            article.querySelectorAll('tbody tr td:first-child'),
            (cell) => cell.textContent,
        );
        expect(rows).toEqual(['5%', 'Exempt']);
        // The taxable value is only the shirt's; the rice is exempt, apart.
        const totals = totalRows(article);
        expect(totals).toContainEqual(['Taxable value', '₹760.96']);
        expect(totals).toContainEqual(['Exempt', '₹120']);
        expect(totals.map(([label]) => label)).not.toContain('Nil-rated');
    });
});
