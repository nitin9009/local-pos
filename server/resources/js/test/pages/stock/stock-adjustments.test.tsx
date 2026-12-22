import {
    cleanup,
    fireEvent,
    render,
    screen,
    within,
} from '@testing-library/react';
import axe from 'axe-core';
import type { ComponentProps, ReactElement } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import AdjustmentFormPage from '@/pages/stock/adjustment-form';
import AdjustmentsPage from '@/pages/stock/adjustments';
import { formState } from '@/test/inertia';

vi.mock('@inertiajs/react', () => import('@/test/inertia'));

/*
 * Stock → Adjust stock and Stock adjustments (ADR 0032), with axe as the
 * other stock pages.
 */
async function violations(ui: ReactElement): Promise<string[]> {
    const { container } = render(ui);
    const result = await axe.run(container, {
        rules: {
            region: { enabled: false },
            'color-contrast': { enabled: false },
        },
    });

    return result.violations.map(
        (violation) =>
            `${violation.id}: ${violation.nodes.map((node) => node.target.join(' ')).join(', ')}`,
    );
}

afterEach(() => {
    cleanup();
    formState.errors = {};
});

const reasons = [
    { key: 'damage', label: 'Damaged', out: true, itc: true },
    { key: 'other', label: 'Other (say why)', out: true, itc: true },
    { key: 'found', label: 'Found extra in a count', out: false, itc: false },
];

const variant = {
    label: null,
    sku: null,
    cost_paise: 9_000,
    has_cost: true,
    on_hand: '12',
    average_paise: 8_500,
    valued_by: 'average' as const,
    valued_by_in: 'average' as 'average' | 'saved' | 'below_zero' | null,
    hole_paise: null as number | null,
};

const items = [
    {
        id: 'i-1',
        name: 'Basmati rice',
        unit: 'kg',
        per_unit: 'kg',
        decimals: 3,
        variants: [{ ...variant, id: 'v-1' }],
        packs: [],
    },
    {
        id: 'i-2',
        name: 'Loose sugar',
        unit: 'kg',
        per_unit: 'kg',
        decimals: 3,
        variants: [
            {
                ...variant,
                id: 'v-2',
                cost_paise: null,
                has_cost: false,
                on_hand: '0',
                average_paise: null,
                valued_by: null,
                valued_by_in: null,
            },
        ],
        packs: [],
    },
];

const form: ComponentProps<typeof AdjustmentFormPage> = {
    branches: [{ id: 'b-1', name: 'Gwalior' }],
    book: {
        branch_id: 'b-1',
        company: 'Asha Stores',
        godown: 'Main godown',
        begin_on: '2026-04-01',
        locked_through: '2026-11-30',
        today: '2026-12-19',
        can_view_stock: true,
    },
    reasons,
    canSeeCost: true,
    entryId: '0193b2c4-0000-7000-8000-000000000001',
    itemLookup: { search: 'rice', items },
};

function find(text: string) {
    fireEvent.change(screen.getByLabelText('Find an item'), {
        target: { value: text },
    });
    fireEvent.click(screen.getByRole('button', { name: 'Find' }));
}

describe('Adjust stock', () => {
    it('Takes a reason, a date and items, each valued at the average or its saved cost, with a rate only where there is neither', async () => {
        formState.errors = {
            reason: 'Choose a reason.',
            'lines.0.quantity':
                'Enter a quantity above zero, with up to three decimal places.',
        };

        const { container } = render(<AdjustmentFormPage {...form} />);
        expect(
            screen.getByText('Choose a reason.', { selector: '#reason-error' }),
        ).toBeTruthy();
        expect(screen.getByLabelText(/^Damaged/).getAttribute('type')).toBe(
            'radio',
        );
        // The lock is named beside the date.
        expect(container.textContent).toContain(
            'The books are locked up to 30 Nov 2026.',
        );

        find('rice');
        // What is on hand shows in the search, for those who can see stock.
        expect(container.textContent).toContain('On hand 12 kg');
        expect(container.textContent).toContain('On hand 0 kg');
        fireEvent.click(
            screen.getByRole('button', { name: 'Add Basmati rice' }),
        );
        fireEvent.click(
            screen.getByRole('button', { name: 'Add Loose sugar' }),
        );

        const rice = screen.getByRole('group', { name: 'Line 1' });
        expect(rice.textContent).toContain(
            'At the average cost of what is on hand, ₹85 / kg.',
        );
        // No rate field where the stock values it.
        expect(within(rice).queryByLabelText('Rate (₹ / kg)')).toBeNull();
        fireEvent.change(within(rice).getByLabelText('Quantity'), {
            target: { value: '2' },
        });
        expect(rice.textContent).toContain('Value about ₹170');
        expect(
            within(rice).getByText(
                'Enter a quantity above zero, with up to three decimal places.',
            ),
        ).toBeTruthy();

        const sugar = screen.getByRole('group', { name: 'Line 2' });
        expect(sugar.textContent).toContain(
            'None on hand and no saved cost: enter a rate.',
        );
        expect(within(sugar).getByLabelText('Rate (₹ / kg)')).toBeTruthy();
        cleanup();

        expect(await violations(<AdjustmentFormPage {...form} />)).toEqual([]);
    });

    it('Asks for a note for “other”, and warns about input tax credit on goods written off', () => {
        render(<AdjustmentFormPage {...form} />);
        const notice = () =>
            screen.getByText(
                'Input tax credit on these goods may need reversing in GSTR-3B; check with your CA.',
            );
        // Its room is kept, hidden, so choosing a reason never moves Find.
        expect(notice().className).toContain('invisible');
        expect(notice().getAttribute('aria-hidden')).toBe('true');

        expect(screen.getByLabelText('Note (optional)')).toBeTruthy();
        fireEvent.click(screen.getByLabelText(/^Other \(say why\)/));
        expect(
            screen.getByLabelText<HTMLTextAreaElement>('Note (say why)')
                .required,
        ).toBe(true);
        expect(notice().className).not.toContain('invisible');
        expect(notice().getAttribute('aria-hidden')).toBe('false');

        fireEvent.click(screen.getByLabelText(/^Found extra in a count/));
        expect(notice().className).toContain('invisible');
    });

    it('Hides quantities and costs from those who may not see them', () => {
        render(
            <AdjustmentFormPage
                {...form}
                canSeeCost={false}
                itemLookup={{
                    search: 'rice',
                    items: items.map((item) => ({
                        ...item,
                        variants: item.variants.map((one) => ({
                            ...one,
                            on_hand: null,
                            average_paise: null,
                            cost_paise: null,
                        })),
                    })),
                }}
            />,
        );
        find('rice');
        fireEvent.click(
            screen.getByRole('button', { name: 'Add Basmati rice' }),
        );
        fireEvent.click(
            screen.getByRole('button', { name: 'Add Loose sugar' }),
        );

        const rice = screen.getByRole('group', { name: 'Line 1' });
        expect(rice.textContent).toContain(
            'At the average cost of what is on hand.',
        );
        expect(rice.textContent).not.toContain('On hand');
        expect(rice.textContent).not.toContain('Value about');
        const sugar = screen.getByRole('group', { name: 'Line 2' });
        expect(sugar.textContent).toContain(
            'None on hand and no saved cost: ask someone who can see costs to enter its rate.',
        );
        expect(within(sugar).queryByLabelText('Rate (₹ / kg)')).toBeNull();
    });

    it('Says before saving when a write-off takes stock below zero, and asks to confirm it', () => {
        render(<AdjustmentFormPage {...form} />);
        find('rice');
        for (const name of [
            'Add Basmati rice',
            'Add Basmati rice',
            'Add Loose sugar',
        ]) {
            fireEvent.click(screen.getByRole('button', { name }));
        }
        const quantity = (line: number, value: string) =>
            fireEvent.change(
                within(
                    screen.getByRole('group', { name: `Line ${line}` }),
                ).getByLabelText('Quantity'),
                { target: { value } },
            );
        const confirm = () =>
            screen.queryByLabelText('I know, write it off anyway');

        quantity(1, '10');
        quantity(2, '3');
        quantity(3, '1');
        // No reason yet: nothing said.
        expect(screen.queryAllByRole('status')).toHaveLength(0);
        expect(confirm()).toBeNull();

        fireEvent.click(screen.getByLabelText(/^Damaged/));
        // 12 kg on hand: the first line leaves 2 kg for the second.
        expect(
            screen.getByRole('group', { name: 'Line 1' }).textContent,
        ).not.toContain('below zero');
        expect(
            within(screen.getByRole('group', { name: 'Line 2' })).getByRole(
                'status',
            ).textContent,
        ).toBe('Only 2 kg on hand: stock will go 1 kg below zero.');
        expect(
            within(screen.getByRole('group', { name: 'Line 3' })).getByRole(
                'status',
            ).textContent,
        ).toBe('None on hand: stock will go 1 kg below zero.');
        expect(confirm()?.getAttribute('name')).toBe('below_zero');

        quantity(2, '2');
        quantity(3, '');
        expect(screen.queryAllByRole('status')).toHaveLength(0);
        expect(confirm()).toBeNull();

        // Found stock never goes below zero.
        quantity(2, '30');
        fireEvent.click(screen.getByLabelText(/^Found extra in a count/));
        expect(screen.queryAllByRole('status')).toHaveLength(0);
        expect(confirm()).toBeNull();
    });

    it('Shows the box with its refusal when the stock changed before saving', () => {
        formState.errors = {
            below_zero:
                'If these quantities are right, tick “I know, write it off anyway”.',
        };
        render(<AdjustmentFormPage {...form} />);

        expect(
            screen.getByLabelText('I know, write it off anyway'),
        ).toBeTruthy();
        expect(
            screen.getByText(
                'If these quantities are right, tick “I know, write it off anyway”.',
                { selector: 'p' },
            ),
        ).toBeTruthy();
    });

    it('Values stock found below zero at its saved cost or a typed rate, else the hole’s own average', () => {
        const hole = {
            ...variant,
            id: 'v-3',
            on_hand: '-2',
            average_paise: null,
            cost_paise: 12_000 as number | null,
            valued_by: 'saved' as const,
            valued_by_in: 'below_zero' as const,
            // 2 kg written off at ₹90.
            hole_paise: 18_000,
        };
        const shown = (one: typeof hole) => ({
            search: 'rice',
            items: [{ ...items[0], variants: [one] }],
        });

        render(<AdjustmentFormPage {...form} itemLookup={shown(hole)} />);
        find('rice');
        fireEvent.click(
            screen.getByRole('button', { name: 'Add Basmati rice' }),
        );
        fireEvent.click(screen.getByLabelText(/^Found extra in a count/));
        const line = screen.getByRole('group', { name: 'Line 1' });
        expect(line.textContent).toContain('On hand −2 kg');
        expect(line.textContent).toContain(
            'Stock is below zero: it comes in at its saved cost, ₹120 / kg, and what went out below zero is corrected to that cost in Cost of goods sold.',
        );
        const quantity = within(line).getByLabelText('Quantity');
        fireEvent.change(quantity, { target: { value: '2' } });
        expect(line.textContent).toContain('Value about ₹240');
        fireEvent.change(quantity, { target: { value: '3' } });
        expect(line.textContent).toContain('Value about ₹360');
        cleanup();

        // No saved cost: a rate for what comes in; without one, only what
        // fills the hole has a value, at the hole's own average.
        render(
            <AdjustmentFormPage
                {...form}
                itemLookup={shown({
                    ...hole,
                    cost_paise: null,
                    has_cost: false,
                })}
            />,
        );
        find('rice');
        fireEvent.click(
            screen.getByRole('button', { name: 'Add Basmati rice' }),
        );
        fireEvent.click(screen.getByLabelText(/^Found extra in a count/));
        const typed = screen.getByRole('group', { name: 'Line 1' });
        expect(typed.textContent).toContain(
            'Stock is below zero. Enter a rate to correct what went out below zero to that cost in Cost of goods sold; it is needed for any more than brings stock up to zero.',
        );
        fireEvent.change(within(typed).getByLabelText('Quantity'), {
            target: { value: '1' },
        });
        expect(typed.textContent).toContain('Value about ₹90');
        fireEvent.change(within(typed).getByLabelText('Quantity'), {
            target: { value: '3' },
        });
        fireEvent.change(within(typed).getByLabelText('Rate (₹ / kg)'), {
            target: { value: '100' },
        });
        expect(typed.textContent).toContain('Value about ₹300');
    });
});

const listed = {
    branch_id: 'b-1',
    from: '2026-04-01',
    to: '2026-12-19',
    today: '2026-12-19',
    reason: null,
    totals: { written_off_paise: 17_000, found_paise: 4_000 },
    next: { date: '2026-12-01', id: 'a-1' },
    later_page: false,
    rows: [
        {
            id: 'a-1',
            voucher_id: 'v-1',
            number: 'SA/26-27/00001',
            posting_date: '2026-12-01',
            document_date: '2026-12-01',
            reported_late: false,
            reason: 'damage',
            reason_label: 'Damaged',
            note: 'Wet sack',
            itc: true,
            reversed: false,
            who: 'Ravi Keeper',
            link: true,
            value_paise: 17_000,
            lines: [
                {
                    id: 'm-1',
                    variant_id: 'var-1',
                    item: 'Basmati rice',
                    variant: null,
                    unit: 'kg',
                    per_unit: 'kg',
                    quantity: '-1',
                    value_paise: -9_000,
                },
                {
                    id: 'm-2',
                    variant_id: 'var-2',
                    item: 'Neem soap',
                    variant: null,
                    unit: 'pcs',
                    per_unit: 'pc',
                    quantity: '-1',
                    value_paise: -8_000,
                },
            ],
        },
    ],
};

const list: ComponentProps<typeof AdjustmentsPage> = {
    branches: [{ id: 'b-1', name: 'Gwalior' }],
    reasons,
    canSeeCost: true,
    canAdjust: true,
    list: listed,
};

describe('Stock adjustments', () => {
    it('Lists each adjustment’s items with the quantity out, its value, reason and who posted it', async () => {
        expect(await violations(<AdjustmentsPage {...list} />)).toEqual([]);

        const table = screen.getByRole('table', {
            name: 'Stock adjustments, latest first',
        });
        const rows = within(table).getAllByRole('row');
        // Header, then one row per item.
        expect(rows).toHaveLength(3);
        expect(rows[1].textContent).toContain('SA/26-27/00001');
        expect(rows[1].textContent).toContain('−1 kg');
        expect(rows[1].textContent).toContain('−90');
        expect(rows[1].textContent).toContain('Wet sack');
        expect(rows[1].textContent).toContain('Ravi Keeper');
        // The singular for one.
        expect(rows[2].textContent).toContain('−1 pc');
        expect(rows[2].textContent).not.toContain('pcs');
        expect(rows[2].textContent).toContain('−80');

        expect(
            screen.getByText('Written off (₹)').nextSibling?.textContent,
        ).toBe('170');
        expect(screen.getByText('Found (₹)').nextSibling?.textContent).toBe(
            '40',
        );
        expect(screen.getByRole('link', { name: 'Adjust stock' })).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Next page' })).toBeTruthy();
    });

    it('Leaves values out for those who can’t see costs', () => {
        render(
            <AdjustmentsPage
                {...list}
                canSeeCost={false}
                canAdjust={false}
                list={{
                    ...listed,
                    totals: null,
                    rows: listed.rows.map((row) => ({
                        ...row,
                        value_paise: null,
                        lines: row.lines.map((line) => ({
                            ...line,
                            value_paise: null,
                        })),
                    })),
                }}
            />,
        );

        expect(screen.queryByText('Value (₹)')).toBeNull();
        expect(screen.queryByText('Written off (₹)')).toBeNull();
        expect(screen.queryByRole('link', { name: 'Adjust stock' })).toBeNull();
    });
});
