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
        const notice =
            'Input tax credit on these goods may need reversing in GSTR-3B; check with your CA.';

        expect(screen.getByLabelText('Note (optional)')).toBeTruthy();
        fireEvent.click(screen.getByLabelText(/^Other \(say why\)/));
        expect(
            screen.getByLabelText<HTMLTextAreaElement>('Note (say why)')
                .required,
        ).toBe(true);
        expect(screen.getByText(notice)).toBeTruthy();

        fireEvent.click(screen.getByLabelText(/^Found extra in a count/));
        expect(screen.queryByText(notice)).toBeNull();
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
                    quantity: '-1',
                    value_paise: -9_000,
                },
                {
                    id: 'm-2',
                    variant_id: 'var-2',
                    item: 'Neem soap',
                    variant: null,
                    unit: 'pcs',
                    quantity: '-2',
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
        expect(rows[2].textContent).toContain('−2 pcs');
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
