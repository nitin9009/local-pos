import { A5_COLUMNS, InvoicePage, invoiceColumns } from '@local-pos/ui';
import type { PreviewBill, PreviewLine } from '@local-pos/ui';
import { cleanup, render, screen, within } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vitest';

/*
 * The A4 and A5 copies (ADR 0035 §12). On A5 the lines table must fit the
 * page's printable width, 132 mm (148 mm less two 8 mm margins, about
 * 499 px). jsdom lays nothing out, so this checks what keeps it inside:
 * a fixed layout at the full width, column widths that leave the
 * description room, words that wrap anywhere, and amounts that break only
 * after a comma. Measured in Chrome at 132 mm for the PR: both tables
 * 498.9 px wide, no cell overflowing, with and without a discount.
 */

afterEach(() => {
    cleanup();
});

const header = {
    name: 'Gwalior POS',
    legal_name: 'Gwalior POS Private Limited',
    gstin: '23ZZZCQ9999Z1Z0',
    address: '12 Station Road, Gwalior 474001',
    state_code: '23',
    state_name: 'Madhya Pradesh',
    intra_state_levy: 'SGST',
    signatory: 'R. Sharma',
};

function line(
    name: string,
    hsn: string,
    quantity: string,
    pricePaise: number,
    discountPaise: number,
    rate: string,
): PreviewLine {
    const gross = pricePaise * Number(quantity);
    const total = gross - discountPaise;
    const taxable = Math.round((total * 100) / (100 + Number(rate)));

    return {
        variant_id: name,
        name,
        hsn,
        uqc: 'PCS',
        unit: 'pcs',
        per_unit: 'pc',
        quantity,
        tax_kind: 'taxable',
        price_paise: pricePaise,
        gross_paise: gross,
        discount_paise: discountPaise,
        taxable_paise: taxable,
        rate,
        cess_rate: '0',
        tax_paise: total - taxable,
        total_paise: total,
    };
}

/** Three lines; with a discount on the first two, or none. */
function bill(discounted: boolean): PreviewBill {
    const lines = [
        line(
            'Cotton shirt, size L, full sleeve, blue check',
            '62052000',
            '63',
            79_900,
            discounted ? 251_685 : 0,
            '5',
        ),
        line(
            'Herbal shampoo 650 ml with conditioner',
            '33051090',
            '24',
            35_000,
            discounted ? 42_000 : 0,
            '18',
        ),
        line(
            'Steel almirah, 4 door, with locker',
            '94032090',
            '7',
            1_850_000,
            0,
            '18',
        ),
    ];
    const sum = (pick: (one: PreviewLine) => number) =>
        lines.reduce((total, one) => total + pick(one), 0);

    return {
        date: '2026-12-23',
        buyer: {
            name: 'R. Kumar',
            gstin: null,
            address: '7 Station Road, Pune',
            delivery_address: 'Shop 4, Camp, Pune',
            state: { code: '27', name: 'Maharashtra' },
        },
        document_kind: 'tax_invoice',
        place_of_supply: { code: '27', name: 'Maharashtra' },
        inter_state: true,
        prices_include_tax: true,
        lines,
        tax_summary: [],
        totals: {
            gross_paise: sum((one) => one.gross_paise),
            discount_paise: sum((one) => one.discount_paise),
            taxable_paise: sum((one) => one.taxable_paise),
            exempt_paise: 0,
            nil_rated_paise: 0,
            non_gst_paise: 0,
            cgst_paise: 0,
            sgst_paise: 0,
            igst_paise: sum((one) => one.tax_paise),
            cess_paise: 0,
            round_off_paise: 0,
            total_paise: sum((one) => one.total_paise),
        },
    };
}

function copy(size: 'A4' | 'A5', discounted: boolean) {
    render(
        <InvoicePage
            header={header}
            bill={bill(discounted)}
            number="WEB1/2627/00005"
            counterName="Web counter 1"
            payments={[]}
            size={size}
            formatDate={() => '23 Dec 2026'}
        />,
    );

    return screen.getByRole('table', { name: 'Lines of the bill' });
}

const headings = (table: HTMLElement) =>
    within(table)
        .getAllByRole('columnheader')
        .map((cell) => cell.textContent);

describe('the A5 copy', () => {
    it.each([
        ['without a discount', false],
        ['with a discount', true],
    ])('lays its lines out fixed at the page’s width, %s', (_, discounted) => {
        const table = copy('A5', discounted);

        expect(table.className).toContain('table-fixed');
        expect(table.className).toContain('w-full');

        // Every column but the description has its width; together
        // they leave the description at least a tenth of the page.
        const cols = [...table.querySelectorAll('col')];
        const widths = cols
            .filter((col) => col.dataset.column !== 'description')
            .map((col) => parseFloat(col.style.width));
        expect(cols).toHaveLength(headings(table).length);
        expect(widths.every((width) => width > 0)).toBe(true);
        expect(
            widths.reduce((sum, width) => sum + width, 0),
        ).toBeLessThanOrEqual(90);

        // Words wrap anywhere rather than widen a column; "No." stays on
        // one line (#200).
        const [no, ...others] = within(table).getAllByRole('columnheader');
        expect(no?.textContent).toBe('No.');
        expect(no?.className).toContain('whitespace-nowrap');
        expect(no?.className).not.toContain('[overflow-wrap:anywhere]');
        for (const cell of others) {
            expect(cell.className).toContain('[overflow-wrap:anywhere]');
        }
    });

    it('leaves out Value and Discount when no line has a discount, but always shows the taxable value', () => {
        expect(headings(copy('A5', false))).toEqual([
            'No.',
            'Description',
            'HSN/SAC',
            'Quantity',
            'Rate (₹)',
            'Taxable value (₹)',
            'GST',
            'Tax (₹)',
            'Total (₹)',
        ]);
        cleanup();
        expect(headings(copy('A5', true))).toEqual([
            'No.',
            'Description',
            'HSN/SAC',
            'Quantity',
            'Rate (₹)',
            'Value (₹)',
            'Discount (₹)',
            'Taxable value (₹)',
            'GST',
            'Tax (₹)',
            'Total (₹)',
        ]);
    });

    it('breaks an amount only after a comma, and prints the unit without the UQC', () => {
        const table = copy('A5', false);
        const almirah = within(table).getAllByRole('row')[3] as HTMLElement;
        const cells = within(almirah).getAllByRole('cell');

        // ₹1,29,500 including 18%: ₹1,09,745.76 taxable.
        const taxable = cells.find(
            (cell) => cell.textContent === '1,09,745.76',
        );
        expect(taxable?.querySelectorAll('wbr')).toHaveLength(2);
        expect(taxable?.className).not.toContain('overflow-wrap');
        expect(cells.map((cell) => cell.textContent)).toContain('7 pcs');
        expect(cells.map((cell) => cell.textContent)).toContain('18%');
    });

    it('names its columns for every bill', () => {
        expect(invoiceColumns('A5', false, false)).toEqual([
            'no',
            'description',
            'hsn',
            'quantity',
            'rate',
            'taxable',
        ]);
        // The widest A5 table leaves the description 12%, and "No." room
        // for its header on one line (#200).
        expect(
            Object.values(A5_COLUMNS).reduce((sum, width) => sum + width, 0),
        ).toBe(88);
        expect(A5_COLUMNS.no).toBe(6);
    });
});

describe('the A4 copy', () => {
    it('keeps every column, the UQC and the full tax text, with no fixed widths', () => {
        const table = copy('A4', false);

        expect(headings(table)).toContain('Value (₹)');
        expect(headings(table)).toContain('Discount (₹)');
        expect(table.querySelector('colgroup')).toBeNull();
        expect(table.className).not.toContain('table-fixed');
        expect(table.textContent).toContain('7 pcs (PCS)');
        expect(table.textContent).toContain('GST 18%');
        expect(table.querySelector('wbr')).toBeNull();
    });
});
