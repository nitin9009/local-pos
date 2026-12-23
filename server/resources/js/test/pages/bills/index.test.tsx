import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { InvoiceRow } from '@/components/bills/bill-types';
import { jsonCall } from '@/lib/json';
import BillsPage from '@/pages/bills/index';
import { router } from '@/test/inertia';
import { listOf, settle, violations } from './fixtures';

vi.mock('@inertiajs/react', () => import('@/test/inertia'));
vi.mock('@/lib/json', () => ({ jsonCall: vi.fn() }));

/*
 * The Bills list (S8, ADR 0043): a branch's bills with their filters,
 * badges and totals. A customer is looked up in a POST; the list's URL
 * carries only the customer's ID.
 */

afterEach(() => {
    cleanup();
    vi.mocked(jsonCall).mockReset();
    vi.restoreAllMocks();
});

const branches = [
    { id: 'b-1', name: 'Lashkar' },
    { id: 'b-2', name: 'City Centre' },
];

const rows: InvoiceRow[] = [
    {
        id: 'i-6',
        number: 'WEB1/2627/00006',
        document_date: '2026-12-23',
        issued_at: '2026-12-23T12:10:00+05:30',
        counter_id: 'c-1',
        cashier: 'Ravi Cashier',
        buyer_name: 'QA Traders',
        buyer_gstin: '23AABCQ1234B1Z2',
        total_paise: 99_800,
        kind: 'tax_invoice',
        modes: ['exchange', 'cash'],
        exchange: true,
        returned: 'none',
        flags: [],
    },
    {
        id: 'i-4',
        number: 'WEB1/2627/00004',
        document_date: '2026-12-23',
        issued_at: '2026-12-23T11:40:00+05:30',
        counter_id: 'c-1',
        cashier: null,
        buyer_name: 'QA Traders',
        buyer_gstin: '23AABCQ1234B1Z2',
        total_paise: 79_900,
        kind: 'tax_invoice',
        modes: ['cash', 'credit'],
        exchange: false,
        returned: 'part',
        flags: [
            { flag: 'reported_late', corrected_on: null },
            { flag: 'over_credit_limit', corrected_on: null },
        ],
    },
    {
        id: 'i-2',
        number: 'B2627/0001',
        document_date: '2026-12-23',
        issued_at: '2026-12-23T11:00:00+05:30',
        counter_id: 'c-1',
        cashier: null,
        buyer_name: null,
        buyer_gstin: null,
        total_paise: 14_000,
        kind: 'bill_of_supply',
        modes: ['upi'],
        exchange: false,
        returned: 'full',
        flags: [{ flag: 'sold_without_cost', corrected_on: '2026-12-24' }],
    },
];

describe('BillsPage', () => {
    it('lists the bills with their badges and totals, with no accessibility violations', async () => {
        render(
            <BillsPage
                branches={branches}
                list={listOf(rows, {
                    count: 3,
                    total_paise: 1_93_700,
                    see_cost: true,
                })}
            />,
        );

        const table = screen.getByRole('table', {
            name: 'Bills, newest first',
        });
        expect(table.textContent).toContain('WEB1/2627/00006');
        expect(table.textContent).toContain('Exchange');
        expect(table.textContent).toContain('Partly returned');
        expect(table.textContent).toContain('Returned');
        expect(table.textContent).toContain('Reported late');
        expect(table.textContent).toContain('Over the credit limit');
        expect(table.textContent).toContain(
            'Sold at ₹0 cost, cost corrected 24 Dec 2026',
        );
        expect(table.textContent).toContain('Walk-in customer');
        expect(table.textContent).toContain('Exchange, Cash');
        // Who billed, under the counter (ADR 0044).
        expect(table.textContent).toContain('Ravi Cashier');
        expect(table.textContent).toContain('Cash, Credit');
        expect(
            screen
                .getByRole('link', { name: 'WEB1/2627/00004' })
                .getAttribute('href'),
        ).toBe('/bills/invoices/i-4');
        expect(document.body.textContent).toContain('1,937');
        expect(
            screen
                .getByRole('link', { name: 'City Centre' })
                .getAttribute('href'),
        ).toBe('/bills?branch=b-2');
        expect(await violations()).toEqual([]);
    });

    it('offers the ₹0 cost filter only to those who may see costs', () => {
        render(<BillsPage branches={branches} list={listOf(rows)} />);

        const review = screen.getByLabelText('Review');
        expect(review.textContent).toContain('Over the credit limit');
        expect(review.textContent).toContain(
            'Figures differ from the server’s',
        );
        expect(review.textContent).toContain('Cash of ₹2,00,000 or more');
        expect(review.textContent).not.toContain('Sold at ₹0 cost');
    });

    it('looks a customer up in a POST, then filters by the ID alone', async () => {
        const get = vi.spyOn(router, 'get');
        vi.mocked(jsonCall).mockResolvedValue({
            status: 200,
            data: {
                customers: [
                    {
                        id: 'p-1',
                        name: 'QA Traders',
                        gstin: '23AABCQ1234B1Z2',
                        phone: '+91 98•••••210',
                        archived: false,
                    },
                ],
            },
        });
        render(<BillsPage branches={branches} list={listOf(rows)} />);

        fireEvent.change(screen.getByLabelText('Customer’s phone or GSTIN'), {
            target: { value: '9876543210' },
        });
        fireEvent.click(screen.getByRole('button', { name: 'Find' }));
        await settle();

        expect(jsonCall).toHaveBeenCalledWith('/bills/customers', {
            method: 'POST',
            body: { q: '9876543210' },
            accept: [422],
        });
        // The lookup's field has no name: the number never joins the list's query.
        expect(
            screen
                .getByLabelText('Customer’s phone or GSTIN')
                .getAttribute('name'),
        ).toBeNull();

        fireEvent.click(screen.getByRole('button', { name: /QA Traders/ }));

        expect(get).toHaveBeenCalledTimes(1);
        const url = JSON.stringify(get.mock.calls);
        expect(url).toContain('customer=p-1');
        expect(url).not.toContain('9876543210');
    });

    it('shows a refused lookup by its field', async () => {
        vi.mocked(jsonCall).mockResolvedValue({
            status: 422,
            data: {
                errors: {
                    q: 'Type a 10-digit phone number or a 15-character GSTIN.',
                },
            },
        });
        render(<BillsPage branches={branches} list={listOf(rows)} />);

        fireEvent.change(screen.getByLabelText('Customer’s phone or GSTIN'), {
            target: { value: 'Meena' },
        });
        fireEvent.click(screen.getByRole('button', { name: 'Find' }));
        await settle();

        expect(document.body.textContent).toContain(
            'Type a 10-digit phone number or a 15-character GSTIN.',
        );
    });

    it('shows a filter the list refused under its field, listing without it', async () => {
        render(
            <BillsPage
                branches={branches}
                list={listOf(rows, {
                    refused: { kind: 'Choose the kind from the list.' },
                })}
            />,
        );

        expect(document.getElementById('bills-kind-error')?.textContent).toBe(
            'Choose the kind from the list.',
        );
        expect(
            screen.getByLabelText('Document').getAttribute('aria-describedby'),
        ).toBe('bills-kind-error');
        // Every kind is listed: the refused value was left out.
        expect(
            (screen.getByLabelText('Document') as HTMLSelectElement).value,
        ).toBe('');
        expect(await violations()).toEqual([]);
    });

    it('names the chosen customer and clears the filter', () => {
        const get = vi.spyOn(router, 'get');
        render(
            <BillsPage
                branches={branches}
                list={listOf(rows, {
                    customer: {
                        id: 'p-1',
                        name: 'QA Traders',
                        gstin: '23AABCQ1234B1Z2',
                    },
                    filters: {
                        ...listOf([]).filters,
                        customer: 'p-1',
                    },
                })}
            />,
        );

        expect(document.body.textContent).toContain(
            'Customer: QA Traders (23AABCQ1234B1Z2)',
        );
        fireEvent.click(screen.getByRole('button', { name: 'Every customer' }));
        expect(get).toHaveBeenCalledTimes(1);
        expect(JSON.stringify(get.mock.calls)).not.toContain('customer');
    });

    it('pages on with the cursor and keeps the filters', () => {
        render(
            <BillsPage
                branches={branches}
                list={listOf(rows, {
                    next: '2026-12-23|i-2',
                    first: false,
                    filters: { ...listOf([]).filters, mode: 'cash' },
                })}
            />,
        );

        const next = screen
            .getByRole('link', { name: 'Next page' })
            .getAttribute('href');
        expect(next).toContain('mode=cash');
        expect(next).toContain('after=2026-12-23%7Ci-2');
        expect(
            screen
                .getByRole('link', { name: 'First page' })
                .getAttribute('href'),
        ).not.toContain('after');
    });

    it('says when nothing is found, and when no branch may be shown', () => {
        render(<BillsPage branches={branches} list={listOf([])} />);
        expect(document.body.textContent).toContain('No bills found');
        cleanup();

        render(<BillsPage branches={[]} list={null} />);
        expect(document.body.textContent).toContain('No branch to show');
    });

    it('warns when counter bills wait to post', () => {
        render(
            <BillsPage
                branches={branches}
                list={listOf(rows, {
                    counter_bills: { waiting: 2, held: 0, held_link: false },
                })}
            />,
        );

        expect(
            screen
                .getAllByRole('status')
                .some((one) =>
                    (one.textContent ?? '').includes(
                        '2 counter bills received, not yet posted.',
                    ),
                ),
        ).toBe(true);
    });
});
