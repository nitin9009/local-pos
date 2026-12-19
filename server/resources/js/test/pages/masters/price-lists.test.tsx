import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import axe from 'axe-core';
import type { ComponentProps, ReactElement } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { rowLabel, rupees, sourceText } from '@/lib/price-lists';
import type { PriceRow, PriceSource } from '@/lib/price-lists';
import PriceListPage from '@/pages/masters/price-list';
import PriceLists from '@/pages/masters/price-lists';
import { formState, page } from '@/test/inertia';

vi.mock('@inertiajs/react', () => import('@/test/inertia'));

/*
 * Price lists (ADR 0030) with axe, as the other masters pages: every
 * control labelled, ids unique, ARIA valid. "region" and "color-contrast"
 * are left out (no layout, no colours in jsdom).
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
    formState.errors = {};
    page.flash = {};
});

/** English, with its placeholders filled in. */
const t = (key: string, values: Record<string, string | number> = {}) =>
    Object.entries(values).reduce(
        (text, [name, value]) => text.replace(`:${name}`, String(value)),
        key,
    );

const shirt: PriceRow = {
    variant_id: 'v-1',
    pack_id: null,
    is_default: true,
    options: [],
    sku: null,
    pack: null,
    normal_paise: 50_000,
    mrp_paise: 60_000,
    fixed: '410',
    price_paise: 41_000,
    source: 'list_item_price',
    from_list: true,
    with_tax_paise: 41_000,
    without_tax_paise: 39_048,
    above_mrp: false,
    cost_paise: 40_000,
    margin_paise: -952,
};

const box: PriceRow = {
    ...shirt,
    pack_id: 'p-1',
    pack: { unit: 'Box', factor: '10' },
    normal_paise: 480_000,
    mrp_paise: 400_000,
    fixed: '',
    price_paise: 410_000,
    source: 'list_item_price_times_pack',
    with_tax_paise: 410_000,
    without_tax_paise: null,
    above_mrp: true,
    cost_paise: null,
    margin_paise: null,
};

const props: ComponentProps<typeof PriceListPage> = {
    list: {
        id: 'l-1',
        name: 'Wholesale',
        discount: '10',
        round_to_rupee: true,
        archived: false,
        groups: [
            { id: 'g-1', name: 'Shops', archived: false },
            { id: 'g-2', name: 'Old dealers', archived: true },
        ],
    },
    otherGroups: [
        { id: 'g-3', name: 'Staff', list: null },
        { id: 'g-4', name: 'Dealers', list: 'Dealer prices' },
    ],
    items: [
        {
            id: 'i-1',
            name: 'Cotton shirt',
            unit: 'pcs',
            prices_include_tax: true,
            rows: [shirt, box],
        },
        {
            id: 'i-2',
            name: 'Cap',
            unit: 'pcs',
            prices_include_tax: false,
            rows: [{ ...shirt, variant_id: 'v-2', fixed: '' }],
        },
    ],
    next: 'i-2',
    filters: { q: '', fixed: false, item: null, after: null },
    nameMax: 60,
    canManage: true,
};

describe('price lists pages', () => {
    it('The lists, with their groups, a form to add one, and archived ones to restore', async () => {
        const lists: ComponentProps<typeof PriceLists> = {
            lists: [
                {
                    id: 'l-1',
                    name: 'Wholesale',
                    discount: '7.5',
                    round_to_rupee: false,
                    fixed: 12,
                    groups: ['Shops', 'Dealers'],
                },
            ],
            archivedLists: [{ id: 'l-2', name: 'Old' }],
            nameMax: 60,
            canManage: true,
        };

        expect(await violations(<PriceLists {...lists} />)).toEqual([]);
        expect(screen.getByText('7.5%')).toBeTruthy();
        expect(screen.getByText('Shops, Dealers')).toBeTruthy();
        expect(screen.getByRole('button', { name: 'Restore' })).toBeTruthy();

        cleanup();
        render(<PriceLists {...lists} lists={[]} canManage={false} />);
        expect(screen.getByText('No price lists yet')).toBeTruthy();
        expect(screen.queryByRole('button')).toBeNull();
    });

    it('A list: each price both with and without tax, where it came from, and the warnings', async () => {
        expect(await violations(<PriceListPage {...props} />)).toEqual([]);

        expect(screen.getAllByText('Without tax').length).toBe(3);
        expect(screen.getAllByText('₹390.48').length).toBe(2);
        expect(screen.getByText('Fixed price × 10')).toBeTruthy();
        expect(screen.getByText('Main variant · Box of 10 pcs')).toBeTruthy();
        // ₹390.48 without tax, against a cost of ₹400.
        expect(screen.getAllByText('−₹9.52').length).toBe(2);
        expect(screen.getAllByText('Below cost').length).toBe(2);
        expect(screen.getAllByText('Above the MRP').length).toBe(1);
        expect(
            screen.getByRole('option', {
                name: 'Dealers (now on Dealer prices)',
            }),
        ).toBeTruthy();
    });

    it('Shows a refused price under its own field', () => {
        formState.errors = {
            'prices.1.price': 'This can’t be more than the MRP, ₹4000.',
        };
        render(<PriceListPage {...props} />);

        const field = document.getElementById('price-v-1-p-1');
        expect(field?.getAttribute('aria-describedby')).toContain(
            'price-v-1-p-1-error',
        );
        expect(
            document.getElementById('price-v-1-p-1-error')?.textContent,
        ).toContain('more than the MRP');
    });

    it('Sends the rounding choice, and says what taking a group off does', () => {
        const { container } = render(<PriceListPage {...props} />);
        const hidden = container.querySelector(
            'input[type="hidden"][name="round_to_rupee"]',
        ) as HTMLInputElement;

        expect(hidden.value).toBe('1');
        fireEvent.click(
            screen.getByRole('checkbox', {
                name: 'Round worked-out prices to the nearest ₹1',
            }),
        );
        expect(hidden.value).toBe('0');

        fireEvent.click(
            screen.getAllByRole('button', { name: 'Take off this list' })[0],
        );
        expect(
            screen.getByText('Its customers will pay the normal price.'),
        ).toBeTruthy();
    });

    it('Read-only for a viewer, or when archived', async () => {
        const viewer: PriceRow = { ...shirt };
        delete viewer.cost_paise;
        delete viewer.margin_paise;

        expect(
            await violations(
                <PriceListPage
                    {...props}
                    items={[{ ...props.items[0], rows: [viewer] }]}
                    canManage={false}
                />,
            ),
        ).toEqual([]);
        expect(screen.queryByLabelText('Fixed price (₹)')).toBeNull();
        expect(screen.queryByText('Cost')).toBeNull();
        expect(
            screen.queryByRole('button', { name: 'Archive this price list' }),
        ).toBeNull();

        cleanup();
        render(
            <PriceListPage
                {...props}
                list={{ ...props.list, archived: true }}
            />,
        );
        expect(
            screen.getByRole('button', { name: 'Restore this price list' }),
        ).toBeTruthy();
        expect(screen.queryByLabelText('Fixed price (₹)')).toBeNull();
    });

    it('Names every source and row', () => {
        const sources: Record<PriceSource, string> = {
            item_price: 'Normal price',
            pack_price: 'Normal pack price',
            item_price_times_pack: 'Normal price × 10',
            list_item_price: 'Fixed price',
            list_pack_price: 'Fixed pack price',
            list_item_price_times_pack: 'Fixed price × 10',
            list_percentage: '7.5% off',
        };

        for (const [source, text] of Object.entries(sources)) {
            expect(
                sourceText(
                    { source: source as PriceSource, pack: box.pack },
                    '7.5',
                    t,
                ),
            ).toBe(text);
        }

        expect(
            rowLabel(
                { is_default: false, options: { Size: 'M' }, pack: null },
                'pcs',
                t,
            ),
        ).toBe('Size: M');
        expect([rupees(123_450), rupees(-2_000), rupees(null)]).toEqual([
            '₹1,234.50',
            '−₹20',
            '—',
        ]);
    });
});
