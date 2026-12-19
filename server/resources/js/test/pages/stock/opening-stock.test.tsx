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
    can_unlock: false,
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
    per_unit: 'kg',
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
    packs: [{ id: 'p-1', unit: 'Bag', per_unit: 'bag', factor: '25' }],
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
            screen.getByLabelText<HTMLInputElement>('Rate (₹ / kg)')
                .placeholder,
        ).toBe('90');
        fireEvent.change(screen.getByLabelText('Unit'), {
            target: { value: 'p-1' },
        });
        // ...and per pack: 25 kg at ₹90.
        expect(
            screen.getByLabelText<HTMLInputElement>('Rate (₹ / bag)')
                .placeholder,
        ).toBe('2,250');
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

    it('Tells similar items apart, and shows each line’s value and the total as it will be saved', () => {
        render(
            <OpeningStockPage
                {...page}
                itemLookup={{
                    search: 'rice',
                    items: [
                        rice,
                        {
                            ...rice,
                            id: 'i-2',
                            name: 'Sona rice',
                            variants: [
                                {
                                    id: 'var-2',
                                    label: null,
                                    sku: null,
                                    cost_paise: null,
                                    has_cost: false,
                                },
                            ],
                            packs: [],
                        },
                    ],
                }}
            />,
        );
        fireEvent.change(screen.getByLabelText('Find an item'), {
            target: { value: 'rice' },
        });
        fireEvent.click(screen.getByRole('button', { name: 'Find' }));

        const basmati = screen.getByRole('button', {
            name: 'Add Basmati rice',
        });
        expect(
            document.getElementById(
                basmati.getAttribute('aria-describedby') ?? '',
            )?.textContent,
        ).toBe('Counted in kg · SKU RICE-1 · Saved cost ₹90 / kg');
        expect(screen.getByText('Counted in kg · No saved cost')).toBeTruthy();

        fireEvent.click(basmati);
        fireEvent.click(screen.getByRole('button', { name: 'Add Sona rice' }));

        // 2 bags of 25 kg at the saved ₹90 a kg.
        fireEvent.change(screen.getAllByLabelText('Quantity')[0], {
            target: { value: '2' },
        });
        fireEvent.change(screen.getAllByLabelText('Unit')[0], {
            target: { value: 'p-1' },
        });
        const first = screen.getByRole('group', { name: 'Line 1' });
        expect(first.textContent).toContain('Value ₹4,500');

        // No saved cost: marked until a rate is typed.
        const second = screen.getByRole('group', { name: 'Line 2' });
        expect(second.textContent).toContain('No saved cost: enter a rate');
        fireEvent.change(screen.getAllByLabelText('Quantity')[1], {
            target: { value: '12.5' },
        });
        expect(screen.getByRole('status').textContent).toContain(
            'Total ₹4,500',
        );
        expect(screen.getByRole('status').textContent).toContain(
            '1 line(s) not counted yet',
        );
        fireEvent.change(screen.getByLabelText('Rate (₹ / kg)'), {
            target: { value: '42.50' },
        });
        expect(second.textContent).not.toContain('No saved cost: enter a rate');
        expect(second.textContent).toContain('Value ₹531.25');
        expect(screen.getByRole('status').textContent).toBe('Total ₹5,031.25');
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

    it('Lists an item’s variants under its name, each with its SKU and cost', async () => {
        const shirt = {
            id: 'i-3',
            name: 'Cotton T-shirt',
            unit: 'pcs',
            per_unit: 'pc',
            decimals: 0,
            variants: [
                {
                    id: 'var-m',
                    label: 'M',
                    sku: 'TS-M',
                    cost_paise: 30_000,
                    has_cost: true,
                },
                {
                    id: 'var-l',
                    label: 'L',
                    sku: null,
                    cost_paise: null,
                    has_cost: false,
                },
            ],
            packs: [],
        };
        const ui = (
            <OpeningStockPage
                {...page}
                itemLookup={{ search: 'shirt', items: [shirt] }}
            />
        );
        expect(await violations(ui)).toEqual([]);
        cleanup();
        render(ui);
        fireEvent.change(screen.getByLabelText('Find an item'), {
            target: { value: 'shirt' },
        });
        fireEvent.click(screen.getByRole('button', { name: 'Find' }));

        const variants = screen.getByRole('list', {
            name: 'Variants of Cotton T-shirt',
        });
        expect(variants.parentElement?.textContent).toContain(
            'Cotton T-shirt Counted in pcs',
        );
        const medium = screen.getByRole('button', {
            name: 'Add Cotton T-shirt (M)',
        });
        expect(
            document.getElementById(
                medium.getAttribute('aria-describedby') ?? '',
            )?.textContent,
        ).toBe('SKU TS-M · Saved cost ₹300 / pc');
        expect(
            screen
                .getByRole('button', { name: 'Add Cotton T-shirt (L)' })
                .getAttribute('aria-describedby'),
        ).not.toBeNull();
        expect(screen.getByText('No saved cost')).toBeTruthy();
    });

    it('Refuses when the day the books begin is locked, and when there is no branch', () => {
        render(<OpeningStockPage {...page} book={{ ...book, locked: true }} />);

        expect(screen.getByRole('status').textContent).toBe(
            'The books are locked on 1 Apr 2026, the day they begin. Ask an Admin to unlock them to enter opening stock.',
        );
        expect(screen.queryByLabelText('Find an item')).toBeNull();
        cleanup();

        // Someone who can unlock is sent to Financial years.
        render(
            <OpeningStockPage
                {...page}
                book={{ ...book, locked: true, can_unlock: true }}
            />,
        );
        expect(screen.getByRole('status').textContent).toContain(
            'Unlock them to enter opening stock.',
        );
        expect(
            screen.getByRole('link', { name: 'Go to Financial years' }),
        ).toBeTruthy();
        cleanup();

        render(<OpeningStockPage {...page} branches={[]} book={null} />);
        expect(screen.getByText('No branch to enter stock for')).toBeTruthy();
    });
});
