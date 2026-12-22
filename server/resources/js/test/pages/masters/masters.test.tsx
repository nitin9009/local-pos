import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import axe from 'axe-core';
import type { ComponentProps, ReactElement } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import ItemCategories from '@/pages/masters/item-categories';
import ItemPage, { rateOption } from '@/pages/masters/item';
import ItemsIndex from '@/pages/masters/items';
import TaxRates from '@/pages/masters/tax-rates';
import Units from '@/pages/masters/units';
import { formState, page } from '@/test/inertia';

vi.mock('@inertiajs/react', () => import('@/test/inertia'));

/*
 * The masters pages with axe (ADR 0008, ADR 0019): every control labelled,
 * ids unique, ARIA valid. Landmarks come from the layout, which isn't
 * rendered here, and jsdom has no colours (DesignTokensContrastTest checks
 * those), so "region" and "color-contrast" are left out.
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

const pcs = {
    id: 'u-pcs',
    name: 'Pieces',
    symbol: 'pcs',
    per_symbol: 'pc',
    decimals: 0,
    kind: 'count' as const,
};
const kg = {
    id: 'u-kg',
    name: 'Kilogram',
    symbol: 'kg',
    per_symbol: 'kg',
    decimals: 3,
    kind: 'weight' as const,
};
const box = {
    id: 'u-box',
    name: 'Box',
    symbol: 'box',
    per_symbol: 'box',
    decimals: 0,
    kind: 'count' as const,
};

const gram = {
    id: 'u-g',
    name: 'Gram',
    symbol: 'g',
    per_symbol: 'g',
    decimals: 0,
    kind: 'weight' as const,
};
const litre = {
    id: 'u-l',
    name: 'Litre',
    symbol: 'l',
    per_symbol: 'l',
    decimals: 3,
    kind: 'volume' as const,
};

const itemProps: ComponentProps<typeof ItemPage> = {
    item: null,
    pricesIncludeTax: true,
    categories: [{ id: 'c-1', name: 'Clothing' }],
    brands: [{ id: 'b-1', name: 'Acme' }],
    taxRates: [
        { id: 't-5', name: 'GST 5%', rate_today: '5%' },
        {
            id: 't-app',
            name: 'Apparel (5% up to ₹2,500 a piece, 18% above)',
            rate_today: '5% / 18%',
        },
    ],
    units: [pcs, kg, box, gram, litre],
    hsnLibraryLoaded: false,
    canManage: true,
    canManageWholeBusiness: true,
    canSeeCost: true,
};

const shirt = {
    id: 'i-1',
    name: 'Cotton shirt',
    kind: 'goods' as const,
    category_id: 'c-1',
    brand_id: 'b-1',
    category: 'Clothing',
    brand: 'Acme',
    tax_rate: 'GST 5%',
    hsn_code: null,
    hsn: null,
    tax_rate_id: 't-5',
    base_unit: { ...pcs, plural: 'Pieces' },
    prices_include_tax: true,
    archived: false,
    main_needs_options: true,
    archived_variants: [{ id: 'v-old', sku: 'CS-XL', options: { Size: 'XL' } }],
    archived_packs: [{ id: 'p-old', symbol: 'box', factor: '6' }],
    variants: [
        {
            id: 'v-1',
            is_default: true,
            sku: 'CS-01',
            options: [] as [],
            mrp: '799',
            sale_price: '699',
            cost: '400',
            barcodes: [
                {
                    id: 'bc-1',
                    barcode: '8901030865275',
                    symbology: 'ean13',
                    pack_id: null,
                },
            ],
        },
    ],
    packs: [
        {
            id: 'p-1',
            unit: 'Box',
            symbol: 'box',
            factor: '10',
            purpose: 'both' as const,
            price: '6500',
        },
    ],
};

describe('masters pages', () => {
    it('Items: a list with a barcode match, and the empty states', async () => {
        const props: ComponentProps<typeof ItemsIndex> = {
            items: [
                {
                    id: 'i-1',
                    match: {
                        is_default: false,
                        options: { Size: 'L' },
                        sku: 'CS-L',
                        sale_price_paise: 74_900,
                        mrp_paise: null,
                        cost_paise: 40_000,
                        pack: {
                            unit: 'Box',
                            factor: '10',
                            base_unit: 'pcs',
                            price_paise: 650_000,
                        },
                    },
                    name: 'Cotton shirt',
                    kind: 'goods',
                    category: 'Clothing',
                    brand: 'Acme',
                    hsn_code: '6205',
                    hsn_retired: false,
                    tax_rate: 'GST 5%',
                    rate_today: '5%',
                    unit: 'pcs',
                    sku: 'CS-01',
                    sale_price_paise: 69_900,
                    mrp_paise: 79_900,
                    cost_paise: 40_000,
                    variants: 2,
                    archived: false,
                },
            ],
            next: null,
            hasArchived: false,
            filters: {
                q: '8901030865275',
                category: null,
                brand: null,
                archived: false,
                after: null,
            },
            categories: [{ id: 'c-1', name: 'Clothing' }],
            brands: [{ id: 'b-1', name: 'Acme' }],
            canManage: true,
            canSeeCost: true,
        };

        expect(await violations(<ItemsIndex {...props} />)).toEqual([]);

        cleanup();
        render(
            <ItemsIndex
                {...props}
                items={[]}
                hasArchived
                filters={{ ...props.filters, q: '' }}
            />,
        );
        expect(screen.getByText('No active items')).toBeTruthy();
        expect(
            screen
                .getByRole('link', { name: 'Show archived items' })
                .getAttribute('href'),
        ).toContain('archived=1');
        // The filter checkbox has a name, not "on".
        expect(
            screen.getByRole('checkbox', { name: 'Show archived items' }),
        ).toBeTruthy();
    });

    it('Add an item, with every error shown by its field', async () => {
        formState.errors = {
            name: 'Give the item a name.',
            sale_price: 'Enter a price in rupees and paise.',
        };

        expect(await violations(<ItemPage {...itemProps} />)).toEqual([]);
        expect(
            screen.getByRole('checkbox', { name: 'Prices include tax' }),
        ).toBeTruthy();
        // The library isn't loaded yet: say so, don't look codes up.
        expect(
            screen.getByText(
                'The HSN library hasn’t been loaded yet, so leave this blank for now.',
            ),
        ).toBeTruthy();

        // The cost says per what once the unit is chosen.
        expect(screen.getByLabelText('Cost (₹, optional)')).toBeTruthy();
        fireEvent.change(
            screen.getByRole('combobox', {
                name: 'Unit the item is counted in',
            }),
            { target: { value: kg.id } },
        );
        expect(screen.getByLabelText('Cost per kg (₹, optional)')).toBeTruthy();
    });

    it('An item, with variants, packs, archived ones to restore, and the main variant’s options asked for', async () => {
        expect(
            await violations(<ItemPage {...itemProps} item={shirt} />),
        ).toEqual([]);
        expect(screen.getByText('Archived variants')).toBeTruthy();
        expect(screen.getByText('Archived packs')).toBeTruthy();
        // Cost is per the unit the item is counted in.
        expect(
            screen.getAllByLabelText('Cost per pc (₹, optional)'),
        ).not.toHaveLength(0);
        // Pack units: an item counted in pieces offers counted units only.
        const packUnit = screen.getByRole('combobox', { name: 'Pack unit' });
        const offered = Array.from(
            packUnit.querySelectorAll('option'),
            (option) => option.textContent,
        );
        expect(offered.some((text) => text?.includes('Box'))).toBe(true);
        expect(offered.some((text) => text?.includes('Kilogram'))).toBe(false);
    });

    it('An item’s stock on hand at each branch, with a link to each stock ledger', async () => {
        const stock = {
            unit: 'pcs',
            per_unit: 'pc',
            rows: [
                {
                    branch_id: 'br-1',
                    branch: 'Gwalior',
                    variant_id: 'v-1',
                    variant: null,
                    quantity: '1',
                    below_zero: false,
                    value_paise: 480_000,
                },
                {
                    branch_id: 'br-2',
                    branch: 'Indore',
                    variant_id: 'v-old',
                    variant: 'XL',
                    quantity: '-2',
                    below_zero: true,
                    value_paise: -80_000,
                },
            ],
        };
        expect(
            await violations(
                <ItemPage {...itemProps} item={shirt} stock={stock} />,
            ),
        ).toEqual([]);

        const table = screen.getByRole('table', {
            name: 'On hand today at each branch',
        });
        expect(table.textContent).toContain('1 pc');
        expect(table.textContent).toContain('4,800');
        expect(table.textContent).toContain('−2 pcsBelow zero');
        expect(table.textContent).toContain('−800');
        expect(
            screen
                .getByRole('link', {
                    name: 'Stock ledger of Cotton shirt, XL at Indore',
                })
                .getAttribute('href'),
        ).toBe('/stock/variants/v-old?branch=br-2');
        cleanup();

        // Nothing moved yet; and no section without the right to see stock.
        render(
            <ItemPage
                {...itemProps}
                item={shirt}
                stock={{ unit: 'pcs', per_unit: 'pc', rows: [] }}
            />,
        );
        expect(
            screen.getByText(
                'No stock has come in or gone out at the branches you can see.',
            ),
        ).toBeTruthy();
        cleanup();
        render(<ItemPage {...itemProps} item={shirt} stock={null} />);
        expect(screen.queryByText('Stock on hand')).toBeNull();
    });

    it('An item on price lists, and the lists a lower MRP left above it', async () => {
        const row = {
            variant_id: 'v-1',
            pack_id: null,
            is_default: true,
            options: [] as [],
            sku: null,
            pack: null,
            normal_paise: 69_900,
            mrp_paise: 60_000,
            fixed: '650',
            price_paise: 65_000,
            source: 'list_item_price' as const,
            from_list: true,
            with_tax_paise: 65_000,
            without_tax_paise: 61_905,
            above_mrp: true,
        };
        page.flash = {
            aboveMrp: [
                {
                    list_id: 'l-1',
                    list: 'Wholesale',
                    is_default: true,
                    options: [],
                    pack: null,
                    price_paise: 65_000,
                    mrp_paise: 60_000,
                },
            ],
        };

        expect(
            await violations(
                <ItemPage
                    {...itemProps}
                    item={shirt}
                    priceLists={[
                        {
                            id: 'l-1',
                            name: 'Wholesale',
                            discount: '',
                            rows: [row],
                        },
                    ]}
                />,
            ),
        ).toEqual([]);
        const warning = screen.getByRole('status');
        expect(warning.textContent).toContain(
            'Wholesale: Main variant, ₹650 (MRP ₹600)',
        );
        expect(warning.querySelector('a')?.getAttribute('href')).toContain(
            'item=i-1',
        );
        expect(
            screen.getByRole('heading', { name: 'Price lists' }),
        ).toBeTruthy();
    });

    it("A price in the band above its tax rate's slab, and the prices either side", async () => {
        page.flash = {
            inBand: [
                {
                    is_default: false,
                    options: { Size: 'L' },
                    pack: null,
                    price_paise: 280_000,
                    rate: '18',
                    lower_rate: '5',
                    lower_up_to_paise: 262_500,
                    clear_from_paise: 295_001,
                },
            ],
        };

        expect(
            await violations(<ItemPage {...itemProps} item={shirt} />),
        ).toEqual([]);
        const warning = screen.getByRole('status');
        expect(warning.textContent).toContain(
            'Saved. Check the tax on these prices, which include tax:',
        );
        expect(warning.textContent).toContain(
            'Size: L, ₹2,800. At this price the 18% rate applies. ₹2,625 or less is taxed at 5%; ₹2,950.01 or more is clear of the band.',
        );
    });

    it('A measured item packs in counts or its own kind of measure', () => {
        render(
            <ItemPage
                {...itemProps}
                item={{ ...shirt, base_unit: { ...kg, plural: 'Kilograms' } }}
            />,
        );

        // Symbols after numbers; the plural in sentences.
        expect(screen.getByText('1 box = 10 kg')).toBeTruthy();
        expect(screen.getByText('1 box = 6 kg')).toBeTruthy();
        expect(screen.getByLabelText('Kilograms in one pack')).toBeTruthy();
        expect(screen.getByText(/how many kilograms it holds/)).toBeTruthy();

        const packUnit = screen.getByRole('combobox', { name: 'Pack unit' });
        const offered = Array.from(
            packUnit.querySelectorAll('option'),
            (option) => option.textContent ?? '',
        );
        // A 25 kg bag or a box, and grams by the fixed conversion; never a
        // litre for an item sold by the kg.
        expect(offered.some((text) => text.includes('Box'))).toBe(true);
        expect(offered.some((text) => text.includes('Gram'))).toBe(true);
        expect(offered.some((text) => text.includes('Litre'))).toBe(false);
        expect(offered.some((text) => text.includes('Kilogram'))).toBe(false);
    });

    it('An archived item, read-only with Restore', async () => {
        expect(
            await violations(
                <ItemPage {...itemProps} item={{ ...shirt, archived: true }} />,
            ),
        ).toEqual([]);
        expect(screen.getByText('This item is archived.')).toBeTruthy();
        expect(
            screen.getByRole('button', { name: 'Restore this item' }),
        ).toBeTruthy();
        expect(screen.queryByRole('textbox')).toBeNull();
        expect(screen.queryByRole('combobox')).toBeNull();
    });

    it('Categories and brands, with archived ones to restore', async () => {
        expect(
            await violations(
                <ItemCategories
                    categories={[
                        {
                            id: 'c-1',
                            name: 'Clothing',
                            parent_id: null,
                            items: 3,
                        },
                        {
                            id: 'c-2',
                            name: 'Shirts',
                            parent_id: 'c-1',
                            items: 1,
                        },
                    ]}
                    archivedCategories={[{ id: 'c-3', name: 'Shoes' }]}
                    brands={[{ id: 'b-1', name: 'Acme', items: 2 }]}
                    archivedBrands={[{ id: 'b-2', name: 'Old brand' }]}
                    nameMax={60}
                    canManage
                    canManageWholeBusiness
                />,
            ),
        ).toEqual([]);
    });

    it('Units, with archived ones to restore', async () => {
        expect(
            await violations(
                <Units
                    units={[
                        {
                            id: 'u-kg',
                            name: 'Kilogram',
                            symbol: 'kg',
                            uqc_code: 'KGS',
                            uqc_name: 'Kilograms',
                            decimals: 3,
                            is_default: true,
                        },
                        {
                            id: 'u-g',
                            name: 'Gram',
                            symbol: 'g',
                            uqc_code: 'GMS',
                            uqc_name: 'Grammes',
                            decimals: 0,
                            is_default: true,
                        },
                    ]}
                    archivedUnits={[
                        { id: 'u-tin', name: 'Tin', symbol: 'tin' },
                    ]}
                    conversions={[
                        {
                            id: 'x-1',
                            from: {
                                id: 'u-kg',
                                name: 'Kilogram',
                                symbol: 'kg',
                            },
                            to: { id: 'u-g', name: 'Gram', symbol: 'g' },
                            factor: '1000',
                        },
                    ]}
                    uqcCodes={[
                        { code: 'KGS', name: 'Kilograms' },
                        { code: 'GMS', name: 'Grammes' },
                    ]}
                    canManage
                />,
            ),
        ).toEqual([]);
    });

    it('Tax rates, with each version’s end date and an archived rate to restore', async () => {
        const version = (
            id: string,
            rate: string,
            from: string,
            until: string | null,
        ) => ({
            id,
            rate,
            slab_threshold_paise: null,
            rate_above: null,
            effective_from: from,
            until,
            in_effect: true,
        });

        expect(
            await violations(
                <TaxRates
                    rates={[
                        {
                            id: 't-gar',
                            name: 'Garments',
                            kind: 'taxable',
                            slab_unit: 'piece',
                            is_default: false,
                            archived: false,
                            current: version('v-2', '5', '2025-09-22', null),
                            versions: [
                                version(
                                    'v-1',
                                    '12',
                                    '2017-07-01',
                                    '2025-09-21',
                                ),
                                version('v-2', '5', '2025-09-22', null),
                            ],
                        },
                        {
                            id: 't-non',
                            name: 'Non-GST',
                            kind: 'non_gst',
                            slab_unit: 'piece',
                            is_default: true,
                            archived: true,
                            current: version('v-3', '0', '2017-07-01', null),
                            versions: [version('v-3', '0', '2017-07-01', null)],
                        },
                    ]}
                    today="2026-12-09"
                    nameMax={60}
                    canManage
                />,
            ),
        ).toEqual([]);
        expect(
            screen.getByText('12%, 1 Jul 2017 – 21 Sep 2025', { exact: false }),
        ).toBeTruthy();
        expect(screen.getAllByRole('button', { name: /Restore/ })).toHaveLength(
            1,
        );
    });
});

describe('rateOption', () => {
    it('leaves out a rate the name already says', () => {
        expect(rateOption('GST 5%', '5%')).toBe('GST 5%');
        expect(rateOption('GST 0.25%', '0.25%')).toBe('GST 0.25%');
        expect(
            rateOption(
                'Apparel (5% up to ₹2,500 a piece, 18% above)',
                '5% / 18%',
            ),
        ).toBe('Apparel (5% up to ₹2,500 a piece, 18% above)');
    });

    it('adds the rate when the name doesn’t say it', () => {
        expect(rateOption('Garments', '5%')).toBe('Garments (5%)');
        expect(rateOption('GST 25%', '5%')).toBe('GST 25% (5%)');
        expect(rateOption('Exempt', null)).toBe('Exempt');
    });
});
