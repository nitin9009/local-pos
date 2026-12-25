import { cleanup, render, screen, within } from '@testing-library/react';
import axe from 'axe-core';
import type { ComponentProps, ReactElement } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import StockLedgerPage from '@/pages/stock/ledger';
import StockSummaryPage from '@/pages/stock/summary';
import { formState } from '@/test/inertia';

vi.mock('@inertiajs/react', () => import('@/test/inertia'));

/*
 * The stock summary and a variant's stock ledger (ADR 0032) with axe, as
 * the other pages: every control labelled, ids unique, ARIA valid.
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

const branches = [
    { id: 'b-1', name: 'Gwalior' },
    { id: 'b-2', name: 'Indore' },
];

const book = {
    branch_id: 'b-1',
    company: 'Asha Stores',
    as_on: '2026-12-19',
    today: '2026-12-19',
    search: '',
    search_limited: null,
    below_zero: false,
    below_zero_count: 1,
    rows: [
        {
            variant_id: 'v-1',
            item: 'Basmati rice',
            variant: null,
            sku: 'RICE-1',
            unit: 'kg',
            per_unit: 'kg',
            quantity: '12.5',
            below_zero: false,
            archived: false,
            value_paise: 112_500,
        },
        {
            variant_id: 'v-2',
            item: 'Cotton T-shirt',
            variant: 'L',
            sku: null,
            unit: 'pcs',
            per_unit: 'pc',
            quantity: '-1',
            below_zero: true,
            archived: true,
            value_paise: -90_000,
        },
    ],
    next: 'v-2',
    later_page: false,
};

const summary: ComponentProps<typeof StockSummaryPage> = {
    branches,
    canSeeCost: true,
    summary: book,
};

const statement = {
    branch_id: 'b-1',
    from: '2026-04-01',
    to: '2026-12-19',
    today: '2026-12-19',
    opening: '0',
    opening_value_paise: 0,
    brought_forward: null,
    brought_forward_value_paise: null,
    in: '50',
    out: '50',
    closing: '0',
    closing_value_paise: 0,
    lines: [
        {
            id: 'm-1',
            posting_date: '2026-04-01',
            document_date: '2026-04-01',
            reported_late: false,
            voucher_id: 'vo-1',
            number: 'OB/26-27/00002',
            kind: 'opening_stock' as const,
            link: true,
            godown: 'Main godown',
            value_only: null,
            quantity: '50',
            balance: '50',
            value_paise: 240_000,
            value_balance_paise: 240_000,
        },
        {
            // Dated 1 Apr, entered on 2 Apr.
            id: 'm-2',
            posting_date: '2026-04-02',
            document_date: '2026-04-01',
            reported_late: true,
            voucher_id: 'vo-2',
            number: 'RV/26-27/00003',
            kind: 'reversal' as const,
            link: false,
            godown: 'Main godown',
            value_only: null,
            quantity: '-50',
            balance: '0',
            value_paise: -240_000,
            value_balance_paise: 0,
        },
    ],
    next: null,
};

const ledger: ComponentProps<typeof StockLedgerPage> = {
    branches,
    canSeeCost: true,
    subject: {
        variant_id: 'v-1',
        item_id: 'i-1',
        item: 'QA Loose Rice',
        variant: null,
        sku: null,
        unit: 'kg',
        per_unit: 'kg',
        archived: false,
    },
    statement,
};

describe('Stock summary', () => {
    it('Lists what is on hand, with values, links to each ledger, and the below-zero filter', async () => {
        expect(await violations(<StockSummaryPage {...summary} />)).toEqual([]);

        const table = screen.getByRole('table', { name: 'Stock on hand' });
        const rows = within(table).getAllByRole('row');
        expect(rows[1].textContent).toContain('Basmati rice');
        expect(rows[1].textContent).toContain('SKU RICE-1');
        expect(rows[1].textContent).toContain('12.5 kg');
        expect(rows[1].textContent).toContain('1,125');
        expect(rows[2].textContent).toContain('Archived');
        // A minus sign, as values have, and the singular for one.
        expect(rows[2].textContent).toContain('−1 pcBelow zero');
        // A value below zero shows with its sign, not blank.
        expect(rows[2].textContent).toContain('−900');
        expect(screen.queryByRole('status')).toBeNull();
        expect(
            screen
                .getByRole('link', { name: 'Cotton T-shirt (L)' })
                .getAttribute('href'),
        ).toBe('/stock/variants/v-2?branch=b-1');

        const filter = screen.getByRole('navigation', { name: 'Which stock' });
        expect(
            within(filter)
                .getByRole('link', { name: 'Everything with stock moves' })
                .getAttribute('aria-current'),
        ).toBe('page');
        expect(
            within(filter)
                .getByRole('link', { name: 'Below zero (1)' })
                .getAttribute('href'),
        ).toBe('/stock?branch=b-1&below_zero=1');

        // A branch picker, and the next page.
        expect(screen.getByRole('link', { name: 'Indore' })).toBeTruthy();
        expect(
            screen
                .getByRole('link', { name: 'Next page' })
                .getAttribute('href'),
        ).toBe('/stock?branch=b-1&after=v-2');
    });

    it('Hides values without the right to see costs', () => {
        render(
            <StockSummaryPage
                {...summary}
                canSeeCost={false}
                summary={{
                    ...book,
                    rows: book.rows.map((row) => ({
                        ...row,
                        value_paise: null,
                    })),
                }}
            />,
        );

        expect(screen.queryByText('Value (₹)')).toBeNull();
    });

    it('Says when a search found more items than it shows stock for', () => {
        render(
            <StockSummaryPage
                {...summary}
                summary={{ ...book, search: 'rice', search_limited: 50 }}
            />,
        );

        expect(screen.getByRole('status').textContent).toBe(
            'Showing stock for the first 50 items the search found. Search for something more exact to see the rest.',
        );
    });

    it('Says why nothing shows', () => {
        const base = book;
        render(
            <StockSummaryPage
                {...summary}
                summary={{ ...base, rows: [], below_zero: true, next: null }}
            />,
        );
        expect(screen.getByText('Nothing below zero')).toBeTruthy();
        cleanup();

        render(
            <StockSummaryPage
                {...summary}
                summary={{ ...base, rows: [], search: 'soap', next: null }}
            />,
        );
        expect(screen.getByText('No stock found')).toBeTruthy();
        cleanup();

        render(
            <StockSummaryPage
                {...summary}
                summary={{ ...base, rows: [], next: null }}
            />,
        );
        expect(screen.getByText('No stock yet')).toBeTruthy();
        cleanup();

        render(<StockSummaryPage branches={[]} summary={null} canSeeCost />);
        expect(
            screen.getByText('No branch whose stock you can see'),
        ).toBeTruthy();
    });
});

describe('Stock ledger', () => {
    it('Shows each move in or out with a running balance and the totals', async () => {
        expect(await violations(<StockLedgerPage {...ledger} />)).toEqual([]);

        const table = screen.getByRole('table', {
            name: 'Stock moves in the order they were posted',
        });
        const rows = within(table).getAllByRole('row');
        // Header, on hand before, two moves, on hand at the end.
        expect(rows).toHaveLength(5);
        expect(rows[1].textContent).toContain('On hand before');
        expect(
            within(rows[2])
                .getAllByRole('cell')
                .map((cell) => cell.textContent),
        ).toEqual([
            '1 Apr 2026OB/26-27/00002Opening stock · Main godown',
            'OB/26-27/00002Opening stock · Main godown',
            '50',
            '',
            '50',
            '2,400',
            '2,400',
        ]);
        // The unit is in the headings, as ₹ is, not in every cell.
        expect(
            within(table)
                .getAllByRole('columnheader')
                .map((cell) => cell.textContent),
        ).toEqual([
            'Date',
            'Voucher',
            'In (kg)',
            'Out (kg)',
            'Balance (kg)',
            'Value (₹)',
            'Value on hand (₹)',
        ]);
        // A move out shows its value with a minus sign, and the value on
        // hand falls with it; a voucher reported late shows its own date.
        expect(
            within(rows[3])
                .getAllByRole('cell')
                .map((cell) => cell.textContent)
                .slice(2),
        ).toEqual(['', '50', '0', '−2,400', '0']);
        // No godown column: the godown goes under the voucher.
        expect(
            within(table).queryByRole('columnheader', { name: 'Godown' }),
        ).toBeNull();
        expect(rows[3].textContent).toContain(
            '2 Apr 2026Dated 1 Apr 2026, reported late',
        );
        expect(rows[2].textContent).not.toContain('reported late');
        expect(rows[4].textContent).toContain('On hand at the end');
        expect(screen.getByText('Value at the end (₹)')).toBeTruthy();

        // A voucher the user can't open is named, not linked.
        expect(
            screen.getAllByRole('link', { name: 'OB/26-27/00002' }),
        ).toHaveLength(2);
        expect(
            screen.queryByRole('link', { name: 'RV/26-27/00003' }),
        ).toBeNull();
    });

    it('Labels a value written down or back, neither in nor out, with the balance unchanged', () => {
        const move = statement.lines[0] as (typeof statement.lines)[0];
        render(
            <StockLedgerPage
                {...ledger}
                statement={{
                    ...statement,
                    in: '0',
                    out: '0',
                    lines: [
                        {
                            ...move,
                            id: 'm-3',
                            posting_date: '2026-12-20',
                            document_date: '2026-12-20',
                            number: 'WD/26-27/00001',
                            kind: 'stock_write_down',
                            value_only: 'down',
                            quantity: '0',
                            balance: '50',
                            value_paise: -31_430,
                            value_balance_paise: 208_570,
                        },
                        {
                            ...move,
                            id: 'm-4',
                            posting_date: '2026-12-25',
                            document_date: '2026-12-25',
                            number: 'WD/26-27/00002',
                            kind: 'stock_write_down',
                            value_only: 'up',
                            quantity: '0',
                            balance: '50',
                            value_paise: 12_572,
                            value_balance_paise: 221_142,
                        },
                    ],
                }}
            />,
        );

        const rows = within(
            screen.getByRole('table', {
                name: 'Stock moves in the order they were posted',
            }),
        ).getAllByRole('row');
        expect(
            within(rows[2] as HTMLElement)
                .getAllByRole('cell')
                .map((cell) => cell.textContent)
                .slice(2),
        ).toEqual(['Value written down', '50', '−314.30', '2,085.70']);
        expect(rows[2]?.textContent).toContain('Stock written down');
        expect(
            within(rows[3] as HTMLElement)
                .getAllByRole('cell')
                .map((cell) => cell.textContent)
                .slice(2),
        ).toEqual(['Value written back', '50', '125.72', '2,211.42']);
    });

    it('Marks a balance below zero, carries a later page forward, and hides values', () => {
        render(
            <StockLedgerPage
                {...ledger}
                canSeeCost={false}
                statement={{
                    ...statement,
                    brought_forward: '-5',
                    closing: '-5',
                    lines: [
                        {
                            ...statement.lines[1],
                            quantity: '-5',
                            balance: '-10',
                            value_paise: null,
                            value_balance_paise: null,
                        },
                    ],
                    opening_value_paise: null,
                    closing_value_paise: null,
                    next: { date: '2026-04-02', id: 'm-9' },
                }}
            />,
        );

        expect(
            screen.getAllByText('Brought forward from the page before'),
        ).not.toHaveLength(0);
        expect(screen.queryByText('Value (₹)')).toBeNull();
        expect(screen.queryByText('Value on hand (₹)')).toBeNull();
        expect(screen.queryByText('Value at the end (₹)')).toBeNull();
        expect(screen.getByText('−10').className).toContain('text-destructive');
        expect(
            screen
                .getByRole('link', { name: 'Next page' })
                .getAttribute('href'),
        ).toBe(
            '/stock/variants/v-1?branch=b-1&from=2026-04-01&to=2026-12-19&after_date=2026-04-02&after=m-9',
        );
        expect(screen.getByRole('link', { name: 'First page' })).toBeTruthy();
    });

    // jsdom has no layout. Measured in Edge with 9,999.999 kg and
    // ₹99,99,999 on each line: 694px wide, in the 694px a 1024px window
    // leaves beside the sidebar. These keep what made that so.
    it('Fits a 1024px window: the kind and godown and a late badge wrap, and cells are narrow', () => {
        render(<StockLedgerPage {...ledger} />);

        const table = screen.getByRole('table', {
            name: 'Stock moves in the order they were posted',
        });
        const late = within(table).getByText('Dated 1 Apr 2026, reported late');
        expect(late.className).toContain('whitespace-normal');

        const kind = within(table).getAllByText(
            'Opening stock · Main godown',
        )[1];
        const voucherCell = kind.closest('td');
        expect(voucherCell?.className).not.toContain('whitespace-nowrap');
        expect(
            screen
                .getAllByRole('link', { name: 'OB/26-27/00002' })[1]
                .className.split(' '),
        ).toContain('whitespace-nowrap');

        for (const cell of within(table).getAllByRole('cell')) {
            expect(cell.className).not.toContain('px-3');
            expect(cell.textContent).not.toContain(' kg');
        }

        for (const name of ['Value (₹)', 'Value on hand (₹)']) {
            expect(
                within(table).getByRole('columnheader', { name }).className,
            ).not.toContain('whitespace-nowrap');
        }
    });

    it('Says when nothing moved, and when no branch can be seen', () => {
        render(
            <StockLedgerPage
                {...ledger}
                statement={{ ...statement, lines: [] }}
            />,
        );
        expect(screen.getByText('No stock moves in these days')).toBeTruthy();
        cleanup();

        render(<StockLedgerPage {...ledger} branches={[]} statement={null} />);
        expect(
            screen.getByText('No branch whose stock you can see'),
        ).toBeTruthy();
    });
});
