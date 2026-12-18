import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import axe from 'axe-core';
import type { ComponentProps, ReactElement } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import OpeningStockPage from '@/pages/stock/opening-stock';
import { formState, router } from '@/test/inertia';

vi.mock('@inertiajs/react', () => import('@/test/inertia'));

/*
 * The opening stock page (ADR 0032) with axe, as the other pages: every
 * control labelled, ids unique, ARIA valid.
 */
async function violations(ui: ReactElement): Promise<string[]> {
    const { container } = render(ui);
    const result = await axe.run(container, {
        rules: {
            region: { enabled: false },
            'color-contrast': { enabled: false },
        },
    });

    return result.violations.map((violation) => violation.id);
}

afterEach(() => {
    cleanup();
    formState.errors = {};
    vi.restoreAllMocks();
});

const book = {
    branch_id: 'b-1',
    company: 'Asha Stores',
    godown: 'Main godown',
    begin_on: '2026-04-01',
    locked: false,
    today: '2026-12-18',
    posted: [
        {
            id: 'v-1',
            number: 'OB/26-27/00002',
            posting_date: '2026-04-01',
            items: 3,
            value_paise: 1_250_000,
            reversed: true,
            link: true,
        },
    ],
};

const rice = {
    id: 'i-1',
    name: 'Basmati rice',
    unit: 'kg',
    decimals: 3,
    variants: [
        {
            id: 'var-1',
            label: null,
            sku: 'RICE-1',
            cost_paise: 9_000,
            has_cost: true,
        },
    ],
    packs: [{ id: 'p-1', unit: 'Bag', factor: '25' }],
};

const page: ComponentProps<typeof OpeningStockPage> = {
    branches: [
        { id: 'b-1', name: 'Gwalior' },
        { id: 'b-2', name: 'Indore' },
    ],
    book,
    canSeeCost: true,
    entryId: '0193b2c4-0000-7000-8000-000000000001',
    itemLookup: { search: 'rice', items: [rice] },
};

function findAndAdd() {
    fireEvent.change(screen.getByLabelText('Find an item'), {
        target: { value: 'rice' },
    });
    fireEvent.click(screen.getByRole('button', { name: 'Find' }));
    fireEvent.click(screen.getByRole('button', { name: 'Add Basmati rice' }));
}

describe('Opening stock', () => {
    it('Finds an item, adds it with its quantity, unit and rate, and shows each error by its field', async () => {
        formState.errors = {
            'lines.0.quantity': 'Use at most 3 decimal places of kg.',
            'lines.0.rate': 'Enter a rate above zero.',
        };

        const reload = vi.spyOn(router, 'reload');
        const { container } = render(<OpeningStockPage {...page} />);
        findAndAdd();

        expect(reload).toHaveBeenCalledWith({
            only: ['itemLookup'],
            data: { branch: 'b-1', item_search: 'rice' },
        });
        const line = screen.getByRole('group', { name: 'Line 1' });
        expect(line.textContent).toContain('Basmati rice');
        expect(
            container.querySelector<HTMLInputElement>(
                'input[name="lines[0][variant_id]"]',
            )?.value,
        ).toBe('var-1');

        // The saved cost is offered for the base unit.
        expect(
            screen.getByLabelText<HTMLInputElement>('Rate (₹ per kg)')
                .placeholder,
        ).toBe('90');
        fireEvent.change(screen.getByLabelText('Unit'), {
            target: { value: 'p-1' },
        });
        expect(screen.getByLabelText('Rate (₹ per Bag)')).toBeTruthy();
        expect(
            screen.getByRole('option', { name: 'Bag of 25 kg' }),
        ).toBeTruthy();

        expect(
            screen.getByText('Use at most 3 decimal places of kg.', {
                selector: '[id$="-quantity-error"]',
            }),
        ).toBeTruthy();
        expect(
            screen.getByText('Enter a rate above zero.', {
                selector: '[id$="-rate-error"]',
            }),
        ).toBeTruthy();

        fireEvent.click(screen.getByRole('button', { name: 'Remove line 1' }));
        expect(screen.queryByRole('group', { name: 'Line 1' })).toBeNull();
        cleanup();

        expect(await violations(<OpeningStockPage {...page} />)).toEqual([]);
    });

    it('Lists what was entered, with a link and its value', () => {
        render(<OpeningStockPage {...page} />);

        const row = screen
            .getByRole('link', { name: 'OB/26-27/00002' })
            .closest('tr');
        expect(row?.textContent).toContain('Reversed');
        expect(row?.textContent).toContain('12,500');
        expect(
            screen
                .getByRole('link', { name: 'Gwalior' })
                .getAttribute('aria-current'),
        ).toBe('page');
    });

    it('Asks for no rate without the right to see costs, and says when an item has no cost', () => {
        render(
            <OpeningStockPage
                {...page}
                canSeeCost={false}
                book={{
                    ...book,
                    posted: [{ ...book.posted[0], value_paise: null }],
                }}
                itemLookup={{
                    search: 'rice',
                    items: [
                        {
                            ...rice,
                            variants: [
                                {
                                    ...rice.variants[0],
                                    cost_paise: null,
                                    has_cost: false,
                                },
                            ],
                        },
                    ],
                }}
            />,
        );
        findAndAdd();

        expect(screen.queryByLabelText(/Rate/)).toBeNull();
        expect(
            screen.getByText(
                'No saved cost: ask someone who can see costs to enter its rate.',
            ),
        ).toBeTruthy();
        expect(screen.queryByText('Value (₹)')).toBeNull();
    });

    it('Refuses when the day the books begin is locked, and when there is no branch', () => {
        render(<OpeningStockPage {...page} book={{ ...book, locked: true }} />);

        expect(screen.getByRole('status').textContent).toBe(
            'The books are locked on 1 Apr 2026, the day they begin. Ask an Admin to unlock them to enter opening stock.',
        );
        expect(screen.queryByLabelText('Find an item')).toBeNull();
        cleanup();

        render(<OpeningStockPage {...page} branches={[]} book={null} />);
        expect(screen.getByText('No branch to enter stock for')).toBeTruthy();
    });
});
