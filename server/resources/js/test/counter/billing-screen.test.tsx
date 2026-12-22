import { BillingScreen } from '@local-pos/ui';
import type {
    CounterLookup,
    CounterMatch,
    PreviewAnswer,
    PreviewBill,
    PreviewRequest,
    Till,
} from '@local-pos/ui';
import {
    act,
    cleanup,
    fireEvent,
    render,
    screen,
    within,
} from '@testing-library/react';
import axe from 'axe-core';
import { afterEach, describe, expect, it, vi } from 'vitest';

/*
 * The web counter's billing screen (ADR 0035), from the keyboard and a
 * scanner only: a scanned line shows at once, the totals say "Updating…"
 * until the answer for the latest change arrives, and a late answer for an
 * older change is ignored.
 */

afterEach(() => {
    cleanup();
});

const till: Till = {
    id: 'c-1',
    name: 'Web 1',
    code: 'W1',
    branch: 'Pune',
    payment_modes: ['cash', 'upi'],
    max_discount_basis_points: 500,
    paper: '80mm',
    registered: true,
    receipt: {
        name: 'Asha Stores',
        legal_name: 'Asha Stores Private Limited',
        gstin: '27AAACA1234A1Z5',
        address: '12 MG Road, Pune 411001',
        state_code: '27',
        state_name: 'Maharashtra',
        intra_state_levy: 'SGST',
        signatory: '',
    },
    today: '2026-12-10',
};

const shampoo: CounterMatch = {
    variant_id: 'v-1',
    name: 'Herbal shampoo',
    sku: null,
    unit: 'pcs',
    per_unit: 'pc',
    decimals: 0,
    pack_id: null,
    packs: [],
};

const paste: CounterMatch = {
    ...shampoo,
    variant_id: 'v-2',
    name: 'Mint toothpaste',
    sku: 'PASTE-1',
};

function billFor(
    request: PreviewRequest,
    totalPaise: number,
    more: Partial<PreviewBill['totals']> = {},
): PreviewBill {
    return {
        date: '2026-12-10',
        document_kind: 'tax_invoice',
        place_of_supply: { code: '27', name: 'Maharashtra' },
        inter_state: false,
        prices_include_tax: true,
        lines: request.lines.map((line) => ({
            variant_id: line.variant_id,
            name:
                line.variant_id === 'v-1'
                    ? 'Herbal shampoo'
                    : 'Mint toothpaste',
            hsn: '3305',
            uqc: 'PCS',
            unit: 'pcs',
            per_unit: 'pc',
            quantity: line.quantity,
            tax_kind: 'taxable',
            price_paise: 10_000,
            gross_paise: totalPaise,
            discount_paise: 0,
            taxable_paise: totalPaise - 3_050,
            rate: '18',
            cess_rate: '0',
            tax_paise: 3_050,
            total_paise: totalPaise,
        })),
        tax_summary: [
            {
                rate: '18',
                cess_rate: '0',
                tax_kind: 'taxable',
                taxable_paise: totalPaise - 3_050,
                cgst_paise: 1_525,
                sgst_paise: 1_525,
                igst_paise: 0,
                cess_paise: 0,
            },
        ],
        totals: {
            gross_paise: totalPaise,
            discount_paise: 0,
            taxable_paise: totalPaise - 3_050,
            exempt_paise: 0,
            nil_rated_paise: 0,
            non_gst_paise: 0,
            cgst_paise: 1_525,
            sgst_paise: 1_525,
            igst_paise: 0,
            cess_paise: 0,
            round_off_paise: 0,
            total_paise: totalPaise,
            ...more,
        },
    };
}

/** A preview whose answers the test releases, one request at a time. */
function heldPreview() {
    const calls: {
        request: PreviewRequest;
        answer: (
            answer: Omit<PreviewAnswer, 'seq'> & { seq?: number },
        ) => Promise<void>;
    }[] = [];

    const preview = vi.fn(
        (request: PreviewRequest) =>
            new Promise<PreviewAnswer>((resolve) => {
                calls.push({
                    request,
                    answer: async (answer) => {
                        await act(async () => {
                            resolve({ seq: request.seq, ...answer });
                        });
                    },
                });
            }),
    );

    return { preview, calls };
}

function setUp(
    lookupAnswer: CounterLookup = { exact: true, matches: [shampoo] },
) {
    const lookup = vi.fn(async (): Promise<CounterLookup> => lookupAnswer);
    const held = heldPreview();

    render(
        <BillingScreen
            till={till}
            lookup={lookup}
            preview={held.preview}
            formatDate={(date) => `on ${date}`}
        />,
    );

    return { lookup, ...held, scan: screen.getByRole('combobox') };
}

async function scan(box: HTMLElement, text: string) {
    fireEvent.change(box, { target: { value: text } });
    await act(async () => {
        fireEvent.submit(box.closest('form') as HTMLFormElement);
    });
}

function total(): HTMLElement {
    return screen.getByRole('heading', { name: 'Bill total' })
        .nextElementSibling as HTMLElement;
}

describe('BillingScreen', () => {
    it('shows a scanned line at once, and the totals once the server answers', async () => {
        const { lookup, calls, scan: box } = setUp();

        expect(document.activeElement).toBe(box);
        await scan(box, '8901234567890');

        expect(lookup).toHaveBeenCalledWith('8901234567890');
        const lines = screen.getByRole('listbox', {
            name: 'Lines of the bill',
        });
        expect(within(lines).getByText('Herbal shampoo')).toBeTruthy();
        expect(total().textContent).toBe('Updating…');

        expect(calls).toHaveLength(1);
        expect(calls[0]?.request.lines[0]).toEqual({
            variant_id: 'v-1',
            quantity: '1',
            pack_id: null,
            discount_basis_points: null,
            discount_paise: null,
        });
        await calls[0]?.answer({
            bill: billFor(calls[0].request, 10_000),
            errors: null,
        });

        expect(total().textContent).toBe('₹100');
        expect(
            box.getAttribute('value') ?? (box as HTMLInputElement).value,
        ).toBe('');
    });

    it('adds the quantity typed before a scan, and adds a second scan to the same line', async () => {
        const { lookup, calls, scan: box } = setUp();

        await scan(box, '3*8901234567890');
        expect(lookup).toHaveBeenCalledWith('8901234567890');
        expect(calls[0]?.request.lines[0]?.quantity).toBe('3');

        await scan(box, '8901234567890');
        expect(calls[1]?.request.lines).toHaveLength(1);
        expect(calls[1]?.request.lines[0]?.quantity).toBe('4');
    });

    it('ignores an answer that arrives after a newer change', async () => {
        const { calls, scan: box } = setUp();

        await scan(box, '8901234567890');
        await scan(box, '8901234567890');
        expect(calls).toHaveLength(2);

        await calls[1]?.answer({
            bill: billFor(calls[1].request, 20_000),
            errors: null,
        });
        expect(total().textContent).toBe('₹200');

        // The first change's answer, late: the screen keeps the newer one.
        await calls[0]?.answer({
            bill: billFor(calls[0].request, 10_000),
            errors: null,
        });
        expect(total().textContent).toBe('₹200');
    });

    it('lists name matches to choose from with the arrow keys and Enter', async () => {
        const { calls, scan: box } = setUp({
            exact: false,
            matches: [shampoo, paste],
        });

        await scan(box, 'm');
        const options = within(
            screen.getByRole('listbox', { name: 'Matches' }),
        ).getAllByRole('option');
        expect(options).toHaveLength(2);
        expect(box.getAttribute('aria-expanded')).toBe('true');
        expect(screen.getByRole('status').textContent).toContain('2 matches');

        fireEvent.keyDown(box, { key: 'ArrowDown' });
        expect(box.getAttribute('aria-activedescendant')).toBe(options[1]?.id);
        await act(async () => {
            fireEvent.submit(box.closest('form') as HTMLFormElement);
        });

        expect(calls[0]?.request.lines[0]?.variant_id).toBe('v-2');
    });

    it('removes a line with Delete only in the list of lines, after asking', async () => {
        const { calls, scan: box } = setUp();
        await scan(box, '8901234567890');

        fireEvent.keyDown(box, { key: 'Delete' });
        expect(screen.queryByRole('heading', { name: /Remove/ })).toBeNull();

        const lines = screen.getByRole('listbox', {
            name: 'Lines of the bill',
        });
        lines.focus();
        fireEvent.keyDown(lines, { key: 'Delete' });
        expect(
            screen.getByRole('heading', {
                name: 'Remove Herbal shampoo from the bill?',
            }),
        ).toBeTruthy();

        await act(async () => {
            fireEvent.click(screen.getByRole('button', { name: 'Remove' }));
        });

        expect(
            screen.getByText('No items yet. Scan the first one.'),
        ).toBeTruthy();
        expect(calls).toHaveLength(1);
        expect(document.activeElement).toBe(box);
    });

    it('changes the quantity with F4 and closes a panel with Esc', async () => {
        const { calls, scan: box } = setUp();
        await scan(box, '8901234567890');

        fireEvent.keyDown(box, { key: 'F4' });
        const quantity = screen.getByLabelText('Quantity in pcs');
        expect(document.activeElement).toBe(quantity);
        fireEvent.change(quantity, { target: { value: '5' } });
        await act(async () => {
            fireEvent.submit(quantity.closest('form') as HTMLFormElement);
        });
        expect(calls.at(-1)?.request.lines[0]?.quantity).toBe('5');

        fireEvent.keyDown(box, { key: 'F8', shiftKey: true });
        expect(
            screen.getByRole('heading', { name: 'Discount on the bill' }),
        ).toBeTruthy();
        fireEvent.keyDown(screen.getByLabelText('Discount'), { key: 'Escape' });
        expect(
            screen.queryByRole('heading', { name: 'Discount on the bill' }),
        ).toBeNull();
        expect(document.activeElement).toBe(box);
    });

    it('shows a refusal by its line', async () => {
        const { calls, scan: box } = setUp();
        await scan(box, '8901234567890');

        await calls[0]?.answer({
            bill: null,
            errors: {
                'lines.0.discount':
                    'The discounts on this line come to 10%, above your limit of 5%.',
            },
        });

        const line = within(
            screen.getByRole('listbox', { name: 'Lines of the bill' }),
        ).getByRole('option');
        expect(line.textContent).toContain('above your limit of 5%');
        expect(
            screen.getByText('1 line needs attention: see it in the list.'),
        ).toBeTruthy();
    });

    it('takes the payment with F9 and shows the receipt with the Rule 46 particulars', async () => {
        const { calls, scan: box } = setUp();
        await scan(box, '8901234567890');
        await calls[0]?.answer({
            bill: billFor(calls[0].request, 10_000),
            errors: null,
        });

        fireEvent.keyDown(box, { key: 'F9' });
        expect(document.activeElement).toBe(
            screen.getByRole('radio', { name: 'Cash' }),
        );
        fireEvent.change(
            screen.getByLabelText('Cash received (₹), if not exact'),
            { target: { value: '500' } },
        );
        expect(screen.getByText('Change to give: ₹400')).toBeTruthy();
        fireEvent.click(
            screen.getByRole('button', { name: 'Show the receipt' }),
        );

        const receipt = screen.getByRole('article', {
            name: 'Receipt preview',
        });
        for (const particular of [
            'Tax invoice',
            'Asha Stores Private Limited',
            '12 MG Road, Pune 411001',
            'GSTIN: 27AAACA1234A1Z5',
            'Given when saved',
            'HSN 3305',
            'Authorised signatory',
            'Preview only: not saved, and no number yet.',
        ]) {
            expect(receipt.textContent).toContain(particular);
        }
    });

    it('keeps hold and recall for the counter app', async () => {
        const { scan: box } = setUp();

        fireEvent.keyDown(box, { key: 'F2', shiftKey: true });

        expect(screen.getByRole('status').textContent).toBe(
            'Holding and recalling bills come with the counter app.',
        );
    });

    it('says "1 pc" for one and "3 pcs" for more, on the line', async () => {
        const { scan: box } = setUp();
        const lines = () =>
            screen.getByRole('listbox', { name: 'Lines of the bill' });

        await scan(box, '8901234567890');
        expect(within(lines()).getByRole('option').textContent).toContain(
            '1 pc',
        );

        await scan(box, '2*8901234567890');
        expect(within(lines()).getByRole('option').textContent).toContain(
            '3 pcs',
        );
    });

    it('shows a round-off below zero as −₹0.30', async () => {
        const { calls, scan: box } = setUp();
        await scan(box, '8901234567890');
        await calls[0]?.answer({
            bill: billFor(calls[0].request, 10_000, { round_off_paise: -30 }),
            errors: null,
        });

        expect(
            screen.getByText('Round off').nextElementSibling?.textContent,
        ).toBe('−₹0.30');
    });

    it('keeps the last good figures, dimmed, and says so while a change is refused', async () => {
        const { calls, scan: box } = setUp();
        await scan(box, '8901234567890');
        await calls[0]?.answer({
            bill: billFor(calls[0].request, 10_000),
            errors: null,
        });

        await scan(box, '8901234567890');
        await calls[1]?.answer({
            bill: null,
            errors: { 'lines.0.quantity': 'Only 1 in stock.' },
        });

        const line = within(
            screen.getByRole('listbox', { name: 'Lines of the bill' }),
        ).getByRole('option');
        const figure = within(line).getByText('₹100');
        expect(figure.className).toContain('opacity-60');
        expect(line.textContent).toContain('GST 18%');
        expect(line.textContent).not.toContain('updating…');
        expect(line.textContent).toContain('Only 1 in stock.');
        expect(total().textContent).toBe('₹100');
        expect(total().className).toContain('opacity-60');
        // Nothing updates until the line is fixed, so it doesn't say so.
        expect(total().nextElementSibling?.textContent).toBe(
            'Last good total: fix the line to update',
        );
        expect(line.textContent).not.toContain('…₹');
    });

    it('refuses F9 at once while a line is refused, without opening the payment', async () => {
        const { calls, scan: box } = setUp();
        await scan(box, '8901234567890');
        await calls[0]?.answer({
            bill: null,
            errors: { 'lines.0.quantity': 'Only 0 in stock.' },
        });

        await act(async () => {
            fireEvent.keyDown(box, { key: 'F9' });
        });

        expect(
            screen.getByText(
                'Correct the bill first: see what needs attention.',
            ),
        ).toBeTruthy();
        expect(screen.queryByRole('heading', { name: 'Payment' })).toBeNull();
        expect(screen.queryByText('Total: updating…')).toBeNull();
    });

    it('shows exempt values apart from the taxable value', async () => {
        const { calls, scan: box } = setUp();
        await scan(box, '8901234567890');
        await calls[0]?.answer({
            bill: billFor(calls[0].request, 93_900, {
                taxable_paise: 76_096,
                exempt_paise: 14_000,
                cgst_paise: 1_902,
                sgst_paise: 1_902,
            }),
            errors: null,
        });

        expect(
            screen.getByText('Taxable value').nextElementSibling?.textContent,
        ).toBe('₹760.96');
        expect(screen.getByText('Exempt').nextElementSibling?.textContent).toBe(
            '₹140',
        );
        expect(screen.queryByText('Nil-rated')).toBeNull();
        expect(screen.getByText('GST').nextElementSibling?.textContent).toBe(
            '₹38.04',
        );
    });

    it('has no accessibility violations with a line and the payment open', async () => {
        const { calls, scan: box } = setUp();
        await scan(box, '8901234567890');
        await calls[0]?.answer({
            bill: billFor(calls[0].request, 10_000),
            errors: null,
        });
        fireEvent.keyDown(box, { key: 'F9' });

        const result = await axe.run(document.body, {
            rules: {
                region: { enabled: false },
                'color-contrast': { enabled: false },
            },
        });

        expect(result.violations.map((violation) => violation.id)).toEqual([]);
    });
});
