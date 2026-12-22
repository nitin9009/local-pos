import { cleanup, render, screen, within } from '@testing-library/react';
import axe from 'axe-core';
import type { ComponentProps, ReactElement } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { balanceText } from '@/lib/money';
import LedgerPage from '@/pages/accounting/ledger';
import TrialBalancePage from '@/pages/accounting/trial-balance';
import { formState } from '@/test/inertia';

vi.mock('@inertiajs/react', () => import('@/test/inertia'));

/*
 * The ledger and the trial balance (ADR 0031) with axe, as the other
 * accounting pages: every control labelled, ids unique, ARIA valid.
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

const t = (text: string) => text;

const ledger: ComponentProps<typeof LedgerPage> = {
    subject: {
        kind: 'account',
        id: 'a-1',
        name: 'Cash',
        group: 'Cash-in-hand',
        company_id: 'c-1',
        company: 'Asha Stores',
        resets_yearly: false,
    },
    statement: {
        from: '2026-04-01',
        to: '2026-12-10',
        today: '2026-12-10',
        opening_paise: 4_800_000,
        brought_forward_paise: null,
        debits_paise: 300_000,
        credits_paise: 100_000,
        closing_paise: 5_000_000,
        lines: [
            {
                id: 'l-1',
                posting_date: '2026-05-10',
                document_date: '2026-05-02',
                reported_late: true,
                voucher_id: 'v-1',
                number: 'JV/26-27/00001',
                kind: 'journal',
                narration: 'Ravi paid in cash',
                own: null,
                particulars: { name: 'Ravi Kumar', several: false },
                debit_paise: 300_000,
                credit_paise: 0,
                balance_paise: 5_100_000,
            },
            {
                id: 'l-2',
                posting_date: '2026-12-01',
                document_date: '2026-12-01',
                reported_late: false,
                voucher_id: 'v-2',
                number: 'JV/26-27/00002',
                kind: 'journal',
                narration: null,
                own: null,
                particulars: { name: null, several: true },
                debit_paise: 0,
                credit_paise: 100_000,
                balance_paise: 5_000_000,
            },
        ],
        next: null,
    },
};

describe('A ledger', () => {
    it('Shows the opening balance, a running balance with Dr and Cr, and the closing balance', async () => {
        expect(await violations(<LedgerPage {...ledger} />)).toEqual([]);

        expect(
            screen.getByRole('heading', { name: 'Ledger: Cash' }),
        ).toBeTruthy();
        expect(screen.getByText('Cash-in-hand, Asha Stores')).toBeTruthy();

        const table = screen.getByRole('table');
        const rows = within(table).getAllByRole('row');
        // Every row has the same cells, so the amounts stay under their
        // headings whichever columns a narrow screen hides.
        const cells = (row: HTMLElement) =>
            row.querySelectorAll('td, th').length;
        expect(rows.map(cells)).toEqual([6, 6, 6, 6, 6]);
        expect(within(rows[1]).getByRole('rowheader').textContent).toBe(
            'Opening balance',
        );
        expect(rows[1].textContent).toContain('1 Apr 2026');
        expect(rows[1].textContent).toContain('48,000 Dr');
        expect(rows[2].textContent).toContain('Ravi Kumar');
        expect(rows[2].textContent).toContain('Dated 2 May 2026');
        expect(rows[2].textContent).toContain('51,000 Dr');
        expect(rows[3].textContent).toContain('Several accounts');
        expect(within(rows[4]).getByRole('rowheader').textContent).toBe(
            'Closing balance',
        );
        expect(rows[4].textContent).toContain('10 Dec 2026');
        expect(rows[4].textContent).toContain('50,000 Dr');
        // Under the date below xl, and in its own column from xl.
        expect(
            screen.getAllByRole('link', { name: 'JV/26-27/00001' }),
        ).toHaveLength(2);
        expect(screen.queryByRole('navigation')).toBeNull();
    });

    it('Brings the balance forward on a later page, and links the pages', async () => {
        const later: ComponentProps<typeof LedgerPage> = {
            ...ledger,
            statement: {
                ...ledger.statement,
                brought_forward_paise: 5_100_000,
                lines: [ledger.statement.lines[1]],
                next: { date: '2026-12-01', id: 'l-2' },
            },
        };

        expect(await violations(<LedgerPage {...later} />)).toEqual([]);

        expect(
            screen.getByRole('rowheader', {
                name: 'Brought forward from the page before',
            }),
        ).toBeTruthy();
        // The closing row waits for the last page.
        expect(
            within(screen.getByRole('table')).queryByText('Closing balance'),
        ).toBeNull();
        const pages = screen.getByRole('navigation', {
            name: 'Pages of the ledger',
        });
        expect(
            within(pages)
                .getByRole('link', { name: 'Next page' })
                .getAttribute('href'),
        ).toContain('after=l-2');
        expect(
            within(pages).getByRole('link', { name: 'First page' }),
        ).toBeTruthy();
    });

    it('Shows a party’s ledger by company, with each error by its field', async () => {
        formState.errors = {
            to: 'Choose an end date on or after the start date.',
        };
        const party: ComponentProps<typeof LedgerPage> = {
            ...ledger,
            subject: {
                ...ledger.subject,
                kind: 'party',
                id: 'p-1',
                name: 'Ravi Kumar',
                group: null,
            },
            companies: [
                { id: 'c-1', name: 'Asha Stores' },
                { id: 'c-2', name: 'Asha Wholesale' },
            ],
            statement: { ...ledger.statement, lines: [] },
        };

        expect(await violations(<LedgerPage {...party} />)).toEqual([]);

        expect(
            screen
                .getByRole('link', { name: 'Asha Wholesale' })
                .getAttribute('href'),
        ).toContain('company=c-2');
        expect(
            screen.getAllByText(
                'Choose an end date on or after the start date.',
            ).length,
        ).toBeGreaterThan(0);
        expect(screen.getByText('Nothing posted in these days')).toBeTruthy();
    });

    it('Writes a balance with Dr or Cr, and nil as 0', () => {
        expect(balanceText(125_050, t)).toBe('1,250.50 Dr');
        expect(balanceText(-30_000, t)).toBe('300 Cr');
        expect(balanceText(0, t)).toBe('0');
    });
});

const trial: NonNullable<ComponentProps<typeof TrialBalancePage>['book']> = {
    company_id: 'c-1',
    as_on: '2026-12-10',
    year_start: '2026-04-01',
    today: '2026-12-10',
    natures: [
        {
            key: 'asset',
            groups: [
                {
                    id: 'g-1',
                    name: 'Current Assets',
                    depth: 0,
                    balance: 6_100_000,
                    accounts: [],
                },
                {
                    id: 'g-2',
                    name: 'Cash-in-hand',
                    depth: 1,
                    balance: 5_000_000,
                    accounts: [{ id: 'a-1', name: 'Cash', balance: 5_000_000 }],
                },
            ],
        },
        { key: 'liability', groups: [] },
        {
            key: 'income',
            groups: [
                {
                    id: 'g-3',
                    name: 'Sales Accounts',
                    depth: 0,
                    balance: -400_000,
                    accounts: [{ id: 'a-2', name: 'Sales', balance: -400_000 }],
                },
            ],
        },
        { key: 'expense', groups: [] },
    ],
    earlier_profit: -800_000,
    debits: 6_200_000,
    credits: 6_200_000,
    balanced: true,
    opening_difference: 0,
    opening_closed: false,
};

describe('The trial balance', () => {
    it('Shows each group and account on its side, last year’s profit, and the check', async () => {
        expect(
            await violations(
                <TrialBalancePage
                    companies={[{ id: 'c-1', name: 'Asha Stores' }]}
                    counterBills={{ waiting: 0, held: 0, held_link: true }}
                    book={trial}
                />,
            ),
        ).toEqual([]);

        expect(screen.getByRole('status').textContent).toBe(
            'The debits equal the credits.',
        );
        const sales = screen.getByRole('link', { name: 'Sales' });
        // Income and expenses: the year's ledger.
        expect(sales.getAttribute('href')).toContain('from=2026-04-01');
        expect(sales.closest('tr')?.textContent).toContain('4,000');
        expect(
            screen.getByRole('link', { name: 'Cash' }).getAttribute('href'),
        ).not.toContain('from=');
        expect(
            screen.getByText('Profit and loss from earlier years').closest('tr')
                ?.textContent,
        ).toContain('8,000');
        expect(screen.queryByText('Liabilities')).toBeNull();
    });

    it('Says how many counter bills the totals don’t include yet, and links the held ones', async () => {
        expect(
            await violations(
                <TrialBalancePage
                    companies={[]}
                    counterBills={{ waiting: 2, held: 1, held_link: true }}
                    book={trial}
                />,
            ),
        ).toEqual([]);

        const notice = screen.getAllByRole('status')[0];
        expect(notice.textContent).toContain(
            '2 counter bills received, not yet posted. These totals don’t include them yet.',
        );
        expect(notice.textContent).toContain('1 counter bill held for review.');
        expect(
            within(notice)
                .getByRole('link', {
                    name: 'Review them on Counters and devices',
                })
                .getAttribute('href'),
        ).toContain('/devices');
        cleanup();

        // Without the right to see them: the count, no link.
        render(
            <TrialBalancePage
                companies={[]}
                counterBills={{ waiting: 0, held: 1, held_link: false }}
                book={trial}
            />,
        );
        expect(screen.queryByRole('link', { name: /Review them/ })).toBeNull();
        expect(screen.queryByText(/not yet posted/)).toBeNull();
    });

    it('Says when the debits and credits differ, and when nothing is posted', () => {
        render(
            <TrialBalancePage
                companies={[]}
                counterBills={null}
                book={{ ...trial, credits: 6_100_000, balanced: false }}
            />,
        );
        expect(screen.getByRole('status').textContent).toContain(
            'differ by ₹1,000',
        );
        cleanup();

        render(
            <TrialBalancePage companies={[]} counterBills={null} book={null} />,
        );
        expect(screen.getByText('Nothing posted yet')).toBeTruthy();
    });

    it('Flags a difference in opening balances, more strongly once opening entry is finished', () => {
        render(
            <TrialBalancePage
                companies={[]}
                counterBills={null}
                book={{ ...trial, opening_difference: -150_000 }}
            />,
        );
        expect(
            screen.getByText(
                'Difference in opening balances is ₹1,500 Cr. It should be nil once all opening balances and opening stock are entered.',
            ),
        ).toBeTruthy();
        cleanup();

        render(
            <TrialBalancePage
                companies={[]}
                counterBills={null}
                book={{
                    ...trial,
                    opening_difference: -150_000,
                    opening_closed: true,
                }}
            />,
        );
        expect(
            screen.getByText(/but opening entry is finished/).textContent,
        ).toContain('₹1,500 Cr');
    });
});
