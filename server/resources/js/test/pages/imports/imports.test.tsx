import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import axe from 'axe-core';
import type { ComponentProps, ReactElement } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { templateCsv } from '@/lib/imports';
import ImportIndex from '@/pages/imports/index';
import ImportShow from '@/pages/imports/show';
import { formState, page } from '@/test/inertia';

vi.mock('@inertiajs/react', () => import('@/test/inertia'));

/*
 * The import pages (ADR 0033) with axe, as the masters pages: every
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
    vi.restoreAllMocks();
});

const itemColumns = [
    'name',
    'kind',
    'unit',
    'tax_rate',
    'sale_price',
    'cost',
    'option1_name',
    'option1_value',
    'option3_name',
    'option3_value',
].map((key) => ({
    key,
    required: ['name', 'unit', 'tax_rate', 'sale_price'].includes(key),
}));

const index: ComponentProps<typeof ImportIndex> = {
    kind: 'items',
    columns: itemColumns,
    canImport: true,
    canSeeCost: false,
    canSetCredit: false,
    taxRateNames: ['GST 5%', 'GST 18%', 'Exempt (0%)'],
    unitNames: [
        { name: 'Kilogram', symbol: 'kg' },
        { name: 'Pieces', symbol: 'pcs' },
    ],
    recent: [
        {
            id: 'i-1',
            status: 'done',
            file_name: 'items.csv',
            uploaded_at: '2026-12-19T10:30:00+05:30',
            uploaded_by: 'Asha',
            records: 12,
            created: 10,
            skipped: 2,
            failed: 0,
            errors: 0,
        },
        {
            id: 'i-2',
            status: 'invalid',
            file_name: 'broken.csv',
            uploaded_at: '2026-12-19T11:00:00+05:30',
            uploaded_by: 'Asha',
            records: 0,
            created: 0,
            skipped: 0,
            failed: 0,
            errors: 4,
        },
    ],
};

type ShowProps = ComponentProps<typeof ImportShow>;

const ready: ShowProps['import'] = {
    id: 'i-3',
    status: 'ready',
    file_name: 'items.csv',
    file_bytes: 2048,
    uploaded_at: '2026-12-19T10:30:00+05:30',
    uploaded_by: 'Asha',
    expires_at: '2026-12-20T10:30:00+05:30',
    confirmed_at: null,
    finished_at: null,
    lines: 3,
    records: 2,
    created: 0,
    skipped: 0,
    failed: 0,
    error_count: 0,
    errors: [],
    summary: {
        create: 1,
        skip: 1,
        differ: 1,
        new: { categories: ['Shirts'], brands: ['Acme'] },
    },
    stopped_because: null,
    details_cleared: false,
    can_confirm: true,
    can_carry_on: false,
    earlier: null,
};

const rows: ShowProps['rows'] = [
    {
        position: 0,
        first_line: 2,
        last_line: 3,
        status: 'pending',
        existing_id: null,
        record_id: null,
        differs: [],
        message: null,
        shown: {
            name: 'Cotton shirt',
            unit: 'pcs',
            tax_rate: 'GST 5%',
            category: 'Shirts',
            brand: 'Acme',
            variants: [
                {
                    options: { Size: 'M' },
                    sku: 'SH-M',
                    barcode: '8901234567890',
                    sale_price_paise: 69_900,
                    mrp_paise: 79_900,
                    cost_paise: null,
                },
            ],
        },
    },
    {
        position: 1,
        first_line: 4,
        last_line: 4,
        status: 'skip',
        existing_id: 'item-1',
        record_id: null,
        differs: ['sale_price'],
        message: null,
        shown: {
            name: 'Toor dal',
            unit: 'kg',
            tax_rate: 'GST 5%',
            category: null,
            brand: null,
            variants: [
                {
                    options: {},
                    sku: null,
                    barcode: null,
                    sale_price_paise: 12_500,
                    mrp_paise: null,
                    cost_paise: null,
                },
            ],
        },
    },
];

describe('import pages', () => {
    it('Upload: the file field, the column guide, and recent imports', async () => {
        expect(await violations(<ImportIndex {...index} />)).toEqual([]);

        expect(screen.getByLabelText('CSV file')).toBeTruthy();
        expect(screen.getByRole('button', { name: 'Check file' })).toBeTruthy();
        // The option columns share one row of the guide.
        expect(
            screen.getByRole('rowheader', {
                name: 'option1_name … option3_value',
            }),
        ).toBeTruthy();
        expect(
            screen.getByText(
                'Leave this column out: your role doesn’t show costs.',
            ),
        ).toBeTruthy();
        expect(
            screen.getByText('Added 10, skipped 2, not added 0'),
        ).toBeTruthy();
        expect(screen.getByText('4 problems')).toBeTruthy();
        // What this business has, to copy into the file.
        expect(screen.getByText('Exempt (0%)').tagName).toBe('CODE');
        expect(screen.getByText('kg (Kilogram)')).toBeTruthy();
        expect(screen.getByText('Has problems')).toBeTruthy();
        expect(screen.getByRole('link', { name: 'broken.csv' })).toBeTruthy();

        cleanup();
        render(<ImportIndex {...index} canImport={false} recent={[]} />);
        expect(screen.getByRole('status').textContent).toBe(
            'Support access never imports files.',
        );
        expect(screen.queryByLabelText('CSV file')).toBeNull();
        expect(screen.getByText('No imports yet')).toBeTruthy();
    });

    it('Upload: a refusal shows by the file field', async () => {
        formState.errors = {
            file: 'The columns in this file are separated by semicolons, not commas.',
        };

        expect(await violations(<ImportIndex {...index} />)).toEqual([]);
        expect(
            screen.getAllByText(
                'The columns in this file are separated by semicolons, not commas.',
            ).length,
        ).toBe(2);
    });

    it('Upload: the empty template is the header row as CSV UTF-8', () => {
        expect(templateCsv(['name', 'unit'])).toBe('\u{FEFF}name,unit\r\n');

        const created = vi.fn((blob: Blob) => {
            expect(blob.type).toBe('text/csv;charset=utf-8');

            return 'blob:template';
        });
        URL.createObjectURL = created;
        URL.revokeObjectURL = vi.fn();
        const click = vi
            .spyOn(HTMLAnchorElement.prototype, 'click')
            .mockImplementation(() => {});

        render(<ImportIndex {...index} />);
        fireEvent.click(
            screen.getByRole('button', { name: 'Download empty template' }),
        );

        expect(created).toHaveBeenCalledOnce();
        expect(click).toHaveBeenCalledOnce();
    });

    it('A checked file: what it adds and skips, what differs, and Import for the uploader only', async () => {
        expect(
            await violations(
                <ImportShow
                    kind="items"
                    import={ready}
                    rows={rows}
                    failedRows={[]}
                    canSeeCost={false}
                />,
            ),
        ).toEqual([]);

        expect(screen.getByText('1 item will be added.')).toBeTruthy();
        expect(
            screen.getByText(
                '1 is already there and will be skipped. It has different values in the file, which are not saved.',
            ),
        ).toBeTruthy();
        expect(screen.getByText('New categories: Shirts')).toBeTruthy();
        expect(screen.getByText('New brands: Acme')).toBeTruthy();
        expect(screen.getByRole('button', { name: 'Import' })).toBeTruthy();
        expect(screen.getByText('2–3')).toBeTruthy();
        expect(screen.getByText('To be added')).toBeTruthy();
        expect(
            screen.getByRole('link', { name: 'Already there: skipped' }),
        ).toBeTruthy();
        expect(
            screen.getByText('Different in the file: sale_price'),
        ).toBeTruthy();
        expect(
            screen.getByText(
                'Size: M · Price ₹699 · MRP ₹799 · SKU SH-M · 8901234567890',
            ),
        ).toBeTruthy();

        cleanup();
        render(
            <ImportShow
                kind="items"
                import={{ ...ready, can_confirm: false }}
                rows={rows}
                failedRows={[]}
                canSeeCost={false}
            />,
        );
        expect(screen.queryByRole('button', { name: 'Import' })).toBeNull();
        expect(
            screen.getByText(
                'Only Asha, who uploaded this file, can confirm it.',
            ),
        ).toBeTruthy();

        cleanup();
        render(
            <ImportShow
                kind="items"
                import={{
                    ...ready,
                    summary: { create: 3, skip: 4, differ: 2, new: {} },
                }}
                rows={rows}
                failedRows={[]}
                canSeeCost={false}
            />,
        );
        expect(screen.getByText('3 items will be added.')).toBeTruthy();
        expect(
            screen.getByText(
                '4 are already there and will be skipped. 2 of them have different values in the file, which are not saved.',
            ),
        ).toBeTruthy();
    });

    it('A checked file with nothing to add: no Import button', () => {
        render(
            <ImportShow
                kind="items"
                import={{
                    ...ready,
                    summary: { create: 0, skip: 2, differ: 0, new: {} },
                }}
                rows={[]}
                failedRows={[]}
                canSeeCost={false}
            />,
        );

        expect(
            screen.getByText(
                'Nothing to add: everything in the file is already there.',
            ),
        ).toBeTruthy();
        expect(
            screen.getByText('2 are already there and will be skipped.'),
        ).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'Import' })).toBeNull();
        expect(screen.queryByText(/can confirm it/)).toBeNull();
    });

    it('Parties: one with the same name as an existing party and another phone is added, and says so', async () => {
        expect(
            await violations(
                <ImportShow
                    kind="parties"
                    import={{
                        ...ready,
                        summary: {
                            create: 1,
                            skip: 0,
                            differ: 0,
                            new: {},
                            notes: { same_name: 1 },
                        },
                    }}
                    rows={[
                        {
                            position: 0,
                            first_line: 2,
                            last_line: 2,
                            status: 'pending',
                            existing_id: null,
                            record_id: null,
                            differs: [],
                            message: null,
                            shown: {
                                name: 'Ramesh Traders',
                                customer: true,
                                supplier: false,
                                gstin: null,
                                phone: '+919812345621',
                                city: null,
                                state: 'Madhya Pradesh',
                                customer_group: null,
                                same_name: true,
                            },
                        },
                    ]}
                    failedRows={[]}
                    canSeeCost={false}
                />,
            ),
        ).toEqual([]);

        expect(
            screen.getByText('1 customer or supplier will be added.'),
        ).toBeTruthy();
        expect(
            screen.getByText(
                '1 has the same name as an existing party but a different phone, so it will be added as a new party.',
            ),
        ).toBeTruthy();
        expect(
            screen.getByText(
                'Same name as an existing party, different phone: added as a new party.',
            ),
        ).toBeTruthy();
    });

    it('A file with problems: each by line and column, and nothing to confirm', async () => {
        const invalid: ShowProps['import'] = {
            ...ready,
            status: 'invalid',
            records: 0,
            summary: null,
            can_confirm: false,
            error_count: 2,
            errors: [
                {
                    line: null,
                    column: 'cost',
                    message: 'Leave the cost column empty.',
                },
                {
                    line: 4,
                    column: 'unit',
                    message: 'There is no unit “box-ish”.',
                },
            ],
        };

        expect(
            await violations(
                <ImportShow
                    kind="items"
                    import={invalid}
                    rows={[]}
                    failedRows={[]}
                    canSeeCost={false}
                />,
            ),
        ).toEqual([]);

        expect(
            screen.getByText(
                'The file has 2 problems, listed below. Nothing was saved. Correct the file and check it again.',
            ),
        ).toBeTruthy();
        expect(screen.getByText('Whole file')).toBeTruthy();
        expect(screen.getByText('There is no unit “box-ish”.')).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'Import' })).toBeNull();
        expect(
            screen.getByRole('link', { name: 'Check a corrected file' }),
        ).toBeTruthy();
    });

    it('A running, then stopped, then finished import: its progress, carrying on, and what was not added', async () => {
        const running: ShowProps['import'] = {
            ...ready,
            status: 'running',
            can_confirm: false,
            records: 150,
            created: 100,
        };

        expect(
            await violations(
                <ImportShow
                    kind="parties"
                    import={running}
                    rows={[]}
                    failedRows={[]}
                    canSeeCost={false}
                />,
            ),
        ).toEqual([]);
        expect(screen.getByRole('status').textContent).toContain(
            '100 of 150 done: added 100, skipped 0, not added 0.',
        );
        expect(
            screen.getByRole('progressbar', { name: 'Import progress' }),
        ).toBeTruthy();

        cleanup();
        render(
            <ImportShow
                kind="parties"
                import={{
                    ...running,
                    status: 'stopped',
                    can_carry_on: true,
                    stopped_because: 'Something went wrong part way through.',
                }}
                rows={[]}
                failedRows={[]}
                canSeeCost={false}
            />,
        );
        expect(
            screen.getByText('Stopped: Something went wrong part way through.'),
        ).toBeTruthy();
        expect(screen.getByRole('button', { name: 'Carry on' })).toBeTruthy();

        cleanup();
        const done: ShowProps['import'] = {
            ...running,
            status: 'done',
            created: 148,
            failed: 2,
            finished_at: '2026-12-19T10:40:00+05:30',
            details_cleared: true,
        };
        expect(
            await violations(
                <ImportShow
                    kind="parties"
                    import={done}
                    rows={[]}
                    failedRows={[
                        {
                            position: 7,
                            first_line: 9,
                            last_line: 9,
                            status: 'failed',
                            existing_id: null,
                            record_id: null,
                            differs: [],
                            message:
                                'A party with this GSTIN was added meanwhile.',
                            shown: null,
                        },
                    ]}
                    canSeeCost={false}
                />,
            ),
        ).toEqual([]);
        expect(screen.getByRole('heading', { name: 'Not added' })).toBeTruthy();
        expect(
            screen.getByText('A party with this GSTIN was added meanwhile.'),
        ).toBeTruthy();
        expect(
            screen.getByText(
                'The details of each line have been cleared, as they are a week after an import finishes.',
            ),
        ).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'Carry on' })).toBeNull();
    });
});
