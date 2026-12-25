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
import VoucherPage from '@/pages/accounting/voucher';
import VoucherFormPage from '@/pages/accounting/voucher-form';
import VouchersPage from '@/pages/accounting/vouchers';
import { formState, router } from '@/test/inertia';

vi.mock('@inertiajs/react', () => import('@/test/inertia'));

/*
 * The voucher pages (ADR 0031 §5) with axe, as the other accounting
 * pages: every control labelled, ids unique, ARIA valid.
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
    vi.restoreAllMocks();
});

const companies = [
    { id: 'c-1', name: 'Asha Stores' },
    { id: 'c-2', name: 'Asha Wholesale' },
];

const listBook: NonNullable<ComponentProps<typeof VouchersPage>['book']> = {
    company_id: 'c-1',
    vouchers: [
        {
            id: 'v-2',
            number: 'JV/26-27/00002',
            kind: 'journal',
            document_date: '2026-11-15',
            posting_date: '2026-12-01',
            reported_late: true,
            narration: 'Bank charges',
            total_paise: 125050,
            reversed: false,
        },
        {
            id: 'v-1',
            number: 'OB/26-27/00001',
            kind: 'opening',
            document_date: '2026-04-01',
            posting_date: '2026-04-01',
            reported_late: false,
            narration: null,
            total_paise: 5000000,
            reversed: true,
        },
    ],
    next: 'v-1',
    first: true,
    canPost: true,
};

const list = { companies, book: listBook };

const voucher: ComponentProps<typeof VoucherPage> = {
    voucher: {
        id: 'v-2',
        company_id: 'c-1',
        company: 'Asha Stores',
        number: 'JV/26-27/00002',
        kind: 'journal',
        document_date: '2026-11-15',
        posting_date: '2026-12-01',
        reported_late: true,
        narration: 'Bank charges',
        total_paise: 125050,
        posted_by: 'Kiran Accountant',
        posted_by_device: null,
        posted_at: '2026-12-01T10:30:00+05:30',
        flags: [],
        reverses: null,
        reversal: null,
        document: null,
        lines: [
            {
                line_no: 1,
                account_id: 'a-1',
                account: 'Bank charges',
                party_id: null,
                party: null,
                split: null,
                debit_paise: 125050,
                credit_paise: 0,
            },
            {
                line_no: 2,
                account_id: 'a-2',
                account: 'Customers',
                party_id: 'p-1',
                party: 'Ravi Kumar',
                split: null,
                debit_paise: 0,
                credit_paise: 125050,
            },
        ],
        stock: [],
        write_down: null,
        adjustment: null,
    },
    canReverse: true,
    reverseDefaults: {
        date: '2026-12-01',
        first_open_day: false,
        locked_through: null,
    },
};

const book = {
    company_id: 'c-1',
    begin_on: '2026-04-01',
    locked_through: '2026-11-30',
    today: '2026-12-10',
    has_postings: true,
    accounts: [
        { id: 'a-cash', name: 'Cash', group: 'Cash-in-Hand', party: null },
        {
            id: 'a-customers',
            name: 'Customers',
            group: 'Sundry Debtors',
            party: 'customer' as const,
        },
        { id: 'a-sales', name: 'Sales', group: 'Sales Accounts', party: null },
    ],
};

describe('The vouchers list', () => {
    it('Shows both dates of a late voucher, what was reversed, and pages', async () => {
        expect(await violations(<VouchersPage {...list} />)).toEqual([]);

        expect(screen.getByText('15 Nov 2026')).toBeTruthy();
        expect(
            screen.getByText('Posted 1 Dec 2026, reported late'),
        ).toBeTruthy();
        expect(screen.getByText('Reversed')).toBeTruthy();
        expect(screen.getByText('1,250.50')).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Older' })).toBeTruthy();
        expect(screen.getByRole('link', { name: 'New journal' })).toBeTruthy();
    });

    it('Offers no posting without the permission, and says when nothing is posted', () => {
        render(
            <VouchersPage
                companies={companies}
                book={{
                    ...listBook,
                    vouchers: [],
                    next: null,
                    canPost: false,
                }}
            />,
        );

        expect(screen.queryByRole('link', { name: 'New journal' })).toBeNull();
        expect(screen.getByText('Nothing posted yet')).toBeTruthy();
    });
});

describe('One voucher', () => {
    it('Shows its lines, its two dates and a reversal with a reason', async () => {
        formState.errors = { reason: 'Say why, in up to 500 characters.' };

        expect(await violations(<VoucherPage {...voucher} />)).toEqual([]);

        expect(screen.getByText('Reported late')).toBeTruthy();
        expect(screen.getByText('Ravi Kumar')).toBeTruthy();
        expect(
            screen.getByLabelText<HTMLInputElement>('Reversal date').value,
        ).toBe('2026-12-01');
        expect(screen.getByRole<HTMLInputElement>('checkbox').checked).toBe(
            false,
        );
        expect(
            screen.getByText('Say why, in up to 500 characters.', {
                selector: '#reversal-reason-error',
            }),
        ).toBeTruthy();
        expect(
            screen.getByRole('button', { name: 'Reverse JV/26-27/00002' }),
        ).toBeTruthy();
    });

    it('Names a sale’s lines by their split, as GSTR-1 reads them', () => {
        render(
            <VoucherPage
                {...voucher}
                voucher={{
                    ...voucher.voucher,
                    kind: 'sale',
                    narration: 'Web counter 1 · Cash ₹439, UPI ₹500',
                    lines: [
                        {
                            line_no: 1,
                            account_id: 'a-3',
                            account: 'Sales',
                            party_id: null,
                            party: null,
                            split: 'Exempt · B2C · Madhya Pradesh (23)',
                            debit_paise: 0,
                            credit_paise: 14_000,
                        },
                        {
                            line_no: 2,
                            account_id: 'a-3',
                            account: 'Sales',
                            party_id: null,
                            party: null,
                            split: '5% · B2C · Madhya Pradesh (23)',
                            debit_paise: 0,
                            credit_paise: 76_096,
                        },
                    ],
                }}
                canReverse={false}
            />,
        );

        expect(
            screen.getByText('Exempt · B2C · Madhya Pradesh (23)', {
                exact: false,
            }),
        ).toBeTruthy();
        expect(
            screen.getByText('5% · B2C · Madhya Pradesh (23)', {
                exact: false,
            }),
        ).toBeTruthy();
        expect(
            screen.getByText('Web counter 1 · Cash ₹439, UPI ₹500'),
        ).toBeTruthy();
    });

    it('Is reversed on the first open day when its own day is locked', () => {
        render(
            <VoucherPage
                {...voucher}
                reverseDefaults={{
                    date: '2026-12-01',
                    first_open_day: true,
                    locked_through: '2026-11-30',
                }}
            />,
        );

        expect(
            screen.getByLabelText<HTMLInputElement>('Reversal date').value,
        ).toBe('2026-12-01');
        expect(screen.getByRole<HTMLInputElement>('checkbox').checked).toBe(
            true,
        );
        expect(
            screen.getByText(
                'The books are locked up to 30 Nov 2026, which includes the day this voucher was posted. The reversal keeps that date, and is entered in the books on the first open day, marked as reported late.',
            ),
        ).toBeTruthy();
    });

    it('Can’t be reversed again', () => {
        render(
            <VoucherPage
                {...voucher}
                voucher={{
                    ...voucher.voucher,
                    reversal: { id: 'v-3', number: 'RV/26-27/00001' },
                }}
                canReverse={false}
            />,
        );

        expect(
            screen.getByRole('link', { name: 'RV/26-27/00001' }),
        ).toBeTruthy();
        expect(screen.queryByText('Reverse this voucher')).toBeNull();
    });

    it('Links a reversal to what it reverses, and the original to its reversal', () => {
        const { rerender } = render(
            <VoucherPage
                {...voucher}
                voucher={{
                    ...voucher.voucher,
                    number: 'RV/26-27/00002',
                    kind: 'reversal',
                    reverses: { id: 'v-7', number: 'CP/26-27/00007' },
                }}
                canReverse={false}
            />,
        );

        const reverses = screen.getByText('Reverses')
            .nextElementSibling as HTMLElement;
        expect(
            within(reverses)
                .getByRole('link', { name: 'CP/26-27/00007' })
                .getAttribute('href'),
        ).toBe('/vouchers/v-7');

        rerender(
            <VoucherPage
                {...voucher}
                voucher={{
                    ...voucher.voucher,
                    number: 'CP/26-27/00007',
                    kind: 'cash_payment',
                    reversal: { id: 'v-8', number: 'RV/26-27/00002' },
                }}
                canReverse={false}
            />,
        );

        const reversed = screen.getByText('Reversed by')
            .nextElementSibling as HTMLElement;
        expect(
            within(reversed)
                .getByRole('link', { name: 'RV/26-27/00002' })
                .getAttribute('href'),
        ).toBe('/vouchers/v-8');
    });

    it('Lists its flags under “Posted by”, citing the Act of its date', async () => {
        const { rerender } = render(
            <VoucherPage
                {...voucher}
                voucher={{
                    ...voucher.voucher,
                    number: 'CR/26-27/00003',
                    kind: 'cash_receipt',
                    document_date: '2026-12-24',
                    flags: ['cash_loan_limit', 'without_right'],
                }}
                canReverse={false}
            />,
        );

        const flags = screen.getByText('Flags')
            .nextElementSibling as HTMLElement;
        expect(
            within(flags)
                .getAllByRole('listitem')
                .map((item) => item.textContent),
        ).toEqual([
            'Cash loan of ₹20,000 or more (s.185 of the Income-tax Act, 2025)',
            'Recorded without the right to',
        ]);
        const result = await axe.run(document.body, {
            rules: {
                region: { enabled: false },
                'color-contrast': { enabled: false },
            },
        });
        expect(result.violations.map((violation) => violation.id)).toEqual([]);

        rerender(
            <VoucherPage
                {...voucher}
                voucher={{
                    ...voucher.voucher,
                    document_date: '2026-03-31',
                    flags: [
                        'cash_repayment_limit',
                        'director_loan_debit',
                        'cash_receipt_limit',
                        'figures_differ',
                        'gst_not_reduced',
                    ],
                }}
            />,
        );
        expect(
            within(screen.getByText('Flags').nextElementSibling as HTMLElement)
                .getAllByRole('listitem')
                .map((item) => item.textContent),
        ).toEqual([
            'Loan of ₹20,000 or more repaid in cash (s.269T of the Income-tax Act, 1961)',
            'Director’s loan account left in debit (s.185 of the Companies Act, 2013; deemed dividend: s.2(22)(e) of the Income-tax Act, 1961)',
            'Cash of ₹2,00,000 or more (s.269ST of the Income-tax Act, 1961)',
            'Figures differ from the server’s',
            'Doesn’t reduce GST',
        ]);
    });

    it('Shows no flags row when nothing is flagged', () => {
        render(<VoucherPage {...voucher} />);

        expect(screen.queryByText('Flags')).toBeNull();
    });

    it('Names the device, its counter and the cashier when a counter app posted it', () => {
        const { rerender } = render(
            <VoucherPage
                {...voucher}
                voucher={{
                    ...voucher.voucher,
                    posted_by: null,
                    posted_by_device: {
                        device: 'Staging test device 2',
                        counter: 'DEV2',
                        cashier: 'Cashier',
                    },
                }}
            />,
        );

        expect(
            screen.getByText(
                /Staging test device 2 \(counter DEV2\), cashier Cashier/,
            ),
        ).toBeTruthy();

        rerender(
            <VoucherPage
                {...voucher}
                voucher={{
                    ...voucher.voucher,
                    posted_by: null,
                    posted_by_device: null,
                }}
            />,
        );

        expect(screen.getByText(/the system/)).toBeTruthy();
    });

    it('Labels a write-down’s value-only stock, links its run and the other voucher, and shows its reason', async () => {
        const writeDown = {
            ...voucher,
            canReverse: false,
            voucher: {
                ...voucher.voucher,
                kind: 'stock_write_down' as const,
                number: 'WD/26-27/00001',
                narration: 'Season over: selling below cost',
                stock: [
                    {
                        line_no: 1,
                        item: 'Old shampoo',
                        variant: null,
                        godown: 'Main godown',
                        quantity: '0',
                        unit: 'pcs',
                        per_unit: 'pc',
                        value_paise: -31_430,
                        value_only: 'down' as const,
                    },
                ],
                write_down: {
                    id: 'run-1',
                    kind: 'write_down' as const,
                    linked: [],
                    reason: 'Season over: selling below cost',
                    as_on: '2026-12-20',
                    is_correction: false,
                    voucher: { id: 'v-wd-1', number: 'WD/26-27/00001' },
                    correction: { id: 'v-wd-2', number: 'WD/26-27/00002' },
                },
            },
        };

        expect(await violations(<VoucherPage {...writeDown} />)).toEqual([]);
        const row = screen.getByText('Old shampoo').closest('tr');
        expect(row?.textContent).toContain('Value written down');
        expect(row?.textContent).not.toContain('0 pcs');
        expect(row?.textContent).toContain('314.30');
        expect(
            screen
                .getByRole('link', {
                    name: 'Written down to net realisable value on 20 Dec 2026',
                })
                .getAttribute('href'),
        ).toBe('/stock/write-downs/run-1');
        expect(
            screen.getByText('Reason: Season over: selling below cost'),
        ).toBeTruthy();
        expect(
            screen
                .getByRole('link', { name: 'WD/26-27/00002' })
                .getAttribute('href'),
        ).toBe('/vouchers/v-wd-2');
        expect(screen.queryByRole('button', { name: /Reverse/ })).toBeNull();
        cleanup();

        // The correction, dated today: the value comes back, and it names what it corrects.
        render(
            <VoucherPage
                {...writeDown}
                voucher={{
                    ...writeDown.voucher,
                    number: 'WD/26-27/00002',
                    stock: writeDown.voucher.stock.map((line) => ({
                        ...line,
                        value_paise: 12_572,
                        value_only: 'up' as const,
                    })),
                    write_down: {
                        ...writeDown.voucher.write_down,
                        is_correction: true,
                    },
                }}
            />,
        );
        expect(
            screen.getByText('Old shampoo').closest('tr')?.textContent,
        ).toContain('Value written back');
        expect(screen.getByText('Corrects')).toBeTruthy();
        expect(
            screen
                .getByRole('link', { name: 'WD/26-27/00001' })
                .getAttribute('href'),
        ).toBe('/vouchers/v-wd-1');
    });

    it('Heads a write-back and each correction by what it does, and links a write-back to the write-down it writes back', async () => {
        const writeBack = {
            ...voucher,
            canReverse: false,
            voucher: {
                ...voucher.voucher,
                kind: 'stock_write_back' as const,
                number: 'WB/26-27/00001',
                narration: 'Prices back up after the season',
                stock: [
                    {
                        line_no: 1,
                        item: 'Old shampoo',
                        variant: null,
                        godown: 'Main godown',
                        quantity: '0',
                        unit: 'pcs',
                        per_unit: 'pc',
                        value_paise: 11_430,
                        value_only: 'up' as const,
                    },
                ],
                write_down: {
                    id: 'run-2',
                    kind: 'write_back' as const,
                    linked: [{ id: 'v-wd-1', number: 'WD/26-27/00001' }],
                    reason: 'Prices back up after the season',
                    as_on: '2026-12-23',
                    is_correction: false,
                    voucher: { id: 'v-wb-1', number: 'WB/26-27/00001' },
                    correction: { id: 'v-wb-2', number: 'WB/26-27/00002' },
                },
            },
        };

        expect(await violations(<VoucherPage {...writeBack} />)).toEqual([]);
        expect(
            screen.getByRole('heading', {
                name: 'Stock written back WB/26-27/00001',
            }),
        ).toBeTruthy();
        expect(
            screen
                .getByRole('link', {
                    name: 'Written back to net realisable value on 23 Dec 2026',
                })
                .getAttribute('href'),
        ).toBe('/stock/write-downs/run-2');
        expect(screen.getByText('Writes back')).toBeTruthy();
        expect(
            screen
                .getByRole('link', { name: 'WD/26-27/00001' })
                .getAttribute('href'),
        ).toBe('/vouchers/v-wd-1');
        cleanup();

        // Its correction takes value out, and is headed as a correction.
        render(
            <VoucherPage
                {...writeBack}
                voucher={{
                    ...writeBack.voucher,
                    kind: 'stock_write_back_correction',
                    number: 'WB/26-27/00002',
                    stock: writeBack.voucher.stock.map((line) => ({
                        ...line,
                        value_paise: -4_572,
                        value_only: 'down' as const,
                    })),
                    write_down: {
                        ...writeBack.voucher.write_down,
                        is_correction: true,
                    },
                }}
            />,
        );
        expect(
            screen.getByRole('heading', {
                name: 'Write-back correction WB/26-27/00002',
            }),
        ).toBeTruthy();
        expect(
            screen.getByText(
                'The share of units that left after the write-back’s day, taken to cost of goods sold.',
            ),
        ).toBeTruthy();
        cleanup();

        // A write-down's correction writes value back, and says so.
        render(
            <VoucherPage
                {...writeBack}
                voucher={{
                    ...writeBack.voucher,
                    kind: 'stock_write_down_correction',
                    number: 'WD/26-27/00002',
                }}
            />,
        );
        expect(
            screen.getByRole('heading', {
                name: 'Write-down correction WD/26-27/00002',
            }),
        ).toBeTruthy();
    });
    it('Shows the stock an opening stock entry moved, with its value only when costs may be seen', async () => {
        const stockLine = {
            line_no: 1,
            item: 'Basmati rice',
            variant: '5 kg bag',
            godown: 'Main godown',
            quantity: '12.5',
            unit: 'kg',
            per_unit: 'kg',
            value_paise: 125000,
        };
        const opening = {
            ...voucher,
            voucher: {
                ...voucher.voucher,
                kind: 'opening_stock' as const,
                number: 'OB/26-27/00002',
                stock: [stockLine],
            },
        };

        expect(await violations(<VoucherPage {...opening} />)).toEqual([]);
        expect(
            screen.getByRole('heading', {
                name: 'Opening stock OB/26-27/00002',
            }),
        ).toBeTruthy();
        const row = screen.getByText('Basmati rice').closest('tr');
        expect(row?.textContent).toContain('12.5 kg in');
        expect(row?.textContent).toContain('1,250');
        cleanup();

        // A reversal takes it out: "out", never a minus sign.
        render(
            <VoucherPage
                {...opening}
                voucher={{
                    ...opening.voucher,
                    kind: 'reversal',
                    stock: [
                        { ...stockLine, quantity: '-50', value_paise: -240000 },
                    ],
                }}
            />,
        );
        const out = screen.getByText('Basmati rice').closest('tr');
        expect(out?.textContent).toContain('50 kg out');
        expect(out?.textContent).toContain('2,400');
        expect(out?.textContent).not.toContain('-');
        cleanup();

        // One piece: the singular.
        render(
            <VoucherPage
                {...opening}
                voucher={{
                    ...opening.voucher,
                    stock: [
                        {
                            ...stockLine,
                            quantity: '1',
                            unit: 'pcs',
                            per_unit: 'pc',
                        },
                    ],
                }}
            />,
        );
        expect(
            screen.getByText('Basmati rice').closest('tr')?.textContent,
        ).toContain('1 pc in');
        cleanup();

        render(
            <VoucherPage
                {...opening}
                voucher={{
                    ...opening.voucher,
                    stock: [{ ...stockLine, value_paise: null }],
                }}
            />,
        );
        expect(screen.queryByText('Value (₹)')).toBeNull();
    });
});

describe('A journal', () => {
    it('Adds up debits and credits as they are typed, with every error by its field', async () => {
        formState.errors = {
            'lines.0.debit': 'Enter an amount in rupees, such as 1250.50.',
            lines: 'Debits and credits must be equal. They differ by ₹10.',
        };

        expect(
            await violations(
                <VoucherFormPage
                    kind="journal"
                    companies={companies}
                    book={book}
                    entryId="e-1"
                />,
            ),
        ).toEqual([]);

        const debit = screen.getByLabelText<HTMLInputElement>('Debit (₹)', {
            selector: '#line-0-debit',
        });
        expect(debit.getAttribute('aria-describedby')).toBe(
            'line-0-debit-error',
        );
        expect(
            screen.getByText(
                'Debits and credits must be equal. They differ by ₹10.',
                { selector: '#lines-error' },
            ),
        ).toBeTruthy();

        fireEvent.change(debit, { target: { value: '1,250.50' } });
        fireEvent.change(
            screen.getByLabelText('Credit (₹)', { selector: '#line-1-credit' }),
            { target: { value: '1000' } },
        );
        expect(
            screen.getByText('Debits ₹1,250.50, credits ₹1,000'),
        ).toBeTruthy();
        expect(screen.getByText('They differ by ₹250.50.')).toBeTruthy();

        fireEvent.click(screen.getByRole('button', { name: 'Add a line' }));
        expect(screen.getAllByRole('group', { name: /^Line / })).toHaveLength(
            3,
        );
        expect(
            screen.getByRole('button', { name: 'Remove line 3' }),
        ).toBeTruthy();

        // The lock is offered to post on the first open day.
        expect(
            screen.getByLabelText(
                'The books are locked up to 30 Nov 2026. If the date falls in that period, post it on the first open day (marked as reported late)',
            ),
        ).toBeTruthy();
    });

    it('Asks for the customer on a Customers line, and finds them', () => {
        const reload = vi.spyOn(router, 'reload');
        const { rerender } = render(
            <VoucherFormPage
                kind="journal"
                companies={companies}
                book={book}
                entryId="e-1"
            />,
        );

        fireEvent.change(
            screen.getByLabelText('Account', { selector: '#line-1-account' }),
            { target: { value: 'a-customers' } },
        );
        const search = screen.getByLabelText<HTMLInputElement>('Customer');
        fireEvent.change(search, { target: { value: 'ravi' } });
        fireEvent.click(screen.getByRole('button', { name: 'Find' }));
        expect(reload).toHaveBeenCalledWith({
            only: ['partyLookup'],
            data: { party_search: 'ravi', party_kind: 'customer' },
        });

        rerender(
            <VoucherFormPage
                kind="journal"
                companies={companies}
                book={book}
                entryId="e-1"
                partyLookup={{
                    search: 'ravi',
                    kind: 'customer',
                    parties: [{ id: 'p-1', name: 'Ravi Kumar', gstin: null }],
                }}
            />,
        );
        fireEvent.click(screen.getByRole('button', { name: 'Ravi Kumar' }));

        expect(
            document.querySelector<HTMLInputElement>(
                'input[name="lines[1][party_id]"]',
            )?.value,
        ).toBe('p-1');
    });

    it('Opening balances show the day the books begin, and what goes to the opening difference', () => {
        render(
            <VoucherFormPage
                kind="opening"
                companies={companies}
                book={book}
                entryId="e-2"
            />,
        );

        expect(
            screen.getByText(
                'Dated 1 Apr 2026, the day the books begin. That day can’t change once something is posted.',
            ),
        ).toBeTruthy();
        expect(screen.queryByLabelText('Date')).toBeNull();

        fireEvent.change(screen.getByLabelText('Debit (₹)'), {
            target: { value: '5000' },
        });
        expect(
            screen.getByText(
                '₹5,000 doesn’t balance and will go to the opening difference account.',
            ),
        ).toBeTruthy();
    });

    it('Says why there is nothing to post to', () => {
        render(
            <VoucherFormPage
                kind="journal"
                companies={[]}
                book={null}
                entryId="e-3"
            />,
        );

        expect(screen.getByText('No books to post to')).toBeTruthy();
    });
});
