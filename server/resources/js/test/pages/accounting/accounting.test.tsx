import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import axe from 'axe-core';
import type { ComponentProps, ReactElement } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import AccountsPage from '@/pages/accounting/accounts';
import FinancialYearsPage from '@/pages/accounting/financial-years';
import { formState } from '@/test/inertia';

vi.mock('@inertiajs/react', () => import('@/test/inertia'));

/*
 * The accounting pages (ADR 0031) with axe, as the masters pages: every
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
    cleanup();
    formState.errors = {};
});

const companies = [
    { id: 'c-1', name: 'Asha Stores' },
    { id: 'c-2', name: 'Asha Wholesale' },
];

const group = {
    plainly: null,
    depth: 0,
    built_in: true,
    takes_accounts: true,
    accounts: [],
};

const chart: ComponentProps<typeof AccountsPage> = {
    companies,
    company: 'c-1',
    natures: [
        {
            key: 'asset',
            groups: [
                {
                    ...group,
                    id: 'g-debtors',
                    name: 'Sundry Debtors',
                    plainly: 'Customers who owe you',
                    takes_accounts: false,
                    accounts: [
                        {
                            id: 'a-customers',
                            name: 'Customers',
                            stored_name: 'Customers',
                            required: true,
                        },
                    ],
                },
            ],
        },
        { key: 'liability', groups: [] },
        {
            key: 'income',
            groups: [{ ...group, id: 'g-sales', name: 'Sales Accounts' }],
        },
        {
            key: 'expense',
            groups: [
                {
                    ...group,
                    id: 'g-indirect',
                    name: 'Indirect Expenses',
                    accounts: [
                        {
                            id: 'a-rent',
                            name: 'किराया',
                            stored_name: 'Rent',
                            required: false,
                        },
                    ],
                },
                {
                    ...group,
                    id: 'g-staff',
                    name: 'Staff costs',
                    depth: 1,
                    built_in: false,
                },
            ],
        },
    ],
    archivedAccounts: [{ id: 'a-old', name: 'Old bank' }],
    archivedGroups: [],
    canManage: true,
};

const books = {
    company_id: 'c-1',
    begin_on: '2026-04-01',
    locked_through: null as string | null,
    years: [
        {
            id: 'y-1',
            label: '2026-27',
            starts_on: '2026-04-01',
            ends_on: '2027-03-31',
            current: true,
            ended: false,
            annual_return_filed_on: null as string | null,
            credit_notes_until: '2027-11-30',
        },
    ],
    next: '2027-28',
    earliest: '2017-04-01',
    latest: '2027-03-31',
    today: '2026-12-10',
    yesterday: '2026-12-09',
    last_month_end: '2026-11-30',
    has_postings: false,
    canManage: true,
    canLock: true,
};

describe('The chart of accounts', () => {
    it('A page to add to, with every error by its field', async () => {
        formState.errors = {
            name: 'This company already has one with that name.',
            account_group_id: 'Choose a group from the list.',
        };

        expect(await violations(<AccountsPage {...chart} />)).toEqual([]);
        expect(
            screen
                .getByRole('link', { name: 'Asha Stores' })
                .getAttribute('aria-current'),
        ).toBe('page');
        expect(screen.getByText('Customers who owe you')).toBeTruthy();

        // Customers are parties: no account is added to their group.
        const offered = Array.from(
            screen.getAllByLabelText<HTMLSelectElement>('Group')[0].options,
        ).map((option) => option.text);
        expect(offered).toEqual([
            'Choose a group',
            'Sales Accounts',
            'Indirect Expenses',
            'Staff costs',
        ]);
    });

    it('Changes an account among groups of its own nature, from its stored name', () => {
        render(<AccountsPage {...chart} />);
        const change = screen
            .getAllByRole('button', { name: 'Change' })
            .find(
                (button) =>
                    button.getAttribute('aria-describedby') ===
                    'account-a-rent',
            );
        fireEvent.click(change as HTMLElement);

        const name = document.getElementById(
            'account-a-rent-name',
        ) as HTMLInputElement;
        const groups = document.getElementById(
            'account-a-rent-group',
        ) as HTMLSelectElement;
        expect(name.value).toBe('Rent');
        expect(Array.from(groups.options).map((option) => option.text)).toEqual(
            ['Indirect Expenses', 'Staff costs'],
        );
    });

    it('A built-in account is renamed only', () => {
        render(<AccountsPage {...chart} />);
        fireEvent.click(screen.getAllByRole('button', { name: 'Change' })[0]);

        expect(screen.getByText(/stays in its group/)).toBeTruthy();
        // The expense account and the business's own group; not the built-in.
        expect(screen.getAllByRole('button', { name: 'Archive' })).toHaveLength(
            2,
        );
    });

    it('A viewer changes nothing, and a business without a company sees why', async () => {
        expect(
            await violations(<AccountsPage {...chart} canManage={false} />),
        ).toEqual([]);
        expect(screen.queryByRole('button')).toBeNull();
        cleanup();

        render(
            <AccountsPage
                {...chart}
                companies={[]}
                company={null}
                natures={[]}
            />,
        );
        expect(screen.getByText('No accounts yet')).toBeTruthy();
    });
});

describe('Financial years', () => {
    it('An Admin locks up to the end of last month', async () => {
        expect(
            await violations(
                <FinancialYearsPage companies={companies} books={books} />,
            ),
        ).toEqual([]);

        expect(
            screen.getByText('1 Apr 2026 to 31 Mar 2027', { exact: false }),
        ).toBeTruthy();
        expect(
            screen.getByLabelText<HTMLInputElement>('Lock up to').value,
        ).toBe('2026-11-30');
        expect(
            screen.getByText('Up to and including 30 Nov 2026'),
        ).toBeTruthy();
        expect(
            screen.getByRole('button', { name: 'Open 2027-28 now' }),
        ).toBeTruthy();
        expect(screen.queryByText('Unlock the books')).toBeNull();
    });

    it('Locked books can be unlocked with a reason, and keep their first day', async () => {
        formState.errors = { reason: 'Say why, in up to 500 characters.' };

        expect(
            await violations(
                <FinancialYearsPage
                    companies={companies}
                    books={{ ...books, locked_through: '2026-11-30' }}
                />,
            ),
        ).toEqual([]);
        expect(
            screen.getByText(/books are locked up to 30 Nov 2026/),
        ).toBeTruthy();
        expect(screen.getByText('Partly locked')).toBeTruthy();
        expect(screen.getByLabelText('Reason')).toBeTruthy();
        expect(screen.queryByLabelText('Books begin on')).toBeNull();
        // Already locked: nothing to suggest.
        expect(
            screen.getByLabelText<HTMLInputElement>('Lock up to').value,
        ).toBe('');
    });

    it('An Accountant sees the lock but can’t change it', async () => {
        expect(
            await violations(
                <FinancialYearsPage
                    companies={companies.slice(0, 1)}
                    books={{ ...books, canManage: false, canLock: false }}
                />,
            ),
        ).toEqual([]);
        expect(
            screen.getByText('Only an Admin can lock or unlock the books.'),
        ).toBeTruthy();
        expect(screen.queryByRole('button')).toBeNull();
        expect(screen.queryByRole('navigation')).toBeNull();
    });

    it('Once something is posted, the day the books begin is fixed', () => {
        render(
            <FinancialYearsPage
                companies={companies}
                books={{
                    ...books,
                    has_postings: true,
                    locked_through: '2026-11-30',
                }}
            />,
        );

        expect(
            screen.getByText('Fixed: entries have been posted.'),
        ).toBeTruthy();
        expect(screen.queryByLabelText('Books begin on')).toBeNull();
        expect(
            screen.queryByText('To change the day, unlock the books first.'),
        ).toBeNull();
    });

    it('An ended year shows how long its credit notes reduce GST, and takes its annual return date', async () => {
        const ended = {
            id: 'y-0',
            label: '2025-26',
            starts_on: '2025-04-01',
            ends_on: '2026-03-31',
            current: false,
            ended: true,
            annual_return_filed_on: '2026-09-15',
            credit_notes_until: '2026-09-15',
        };

        expect(
            await violations(
                <FinancialYearsPage
                    companies={companies}
                    books={{ ...books, years: [ended, ...books.years] }}
                />,
            ),
        ).toEqual([]);
        expect(
            screen.getByRole('heading', { name: 'Annual returns' }),
        ).toBeTruthy();
        expect(
            screen.getByText(
                'Credit notes reduce GST on this year’s bills up to 15 Sep 2026.',
            ),
        ).toBeTruthy();
        const filed = screen.getByLabelText<HTMLInputElement>(
            'Annual return for 2025-26 filed on (leave empty if not filed)',
        );
        expect(filed.value).toBe('2026-09-15');
        expect(filed.max).toBe('2026-12-10');
        expect(
            screen.getByRole('button', { name: 'Save the date' }),
        ).toBeTruthy();
        cleanup();

        render(
            <FinancialYearsPage
                companies={companies}
                books={{
                    ...books,
                    years: [ended, ...books.years],
                    canManage: false,
                    canLock: false,
                }}
            />,
        );
        expect(screen.getByRole('heading', { name: '2025-26' })).toBeTruthy();
        expect(
            screen.queryByRole('button', { name: 'Save the date' }),
        ).toBeNull();
    });

    it('A year still running has no annual return to record', () => {
        render(<FinancialYearsPage companies={companies} books={books} />);

        expect(screen.queryByText('Annual returns')).toBeNull();
    });
});
