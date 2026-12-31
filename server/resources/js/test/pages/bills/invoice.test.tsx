import {
    cleanup,
    fireEvent,
    render,
    screen,
    within,
} from '@testing-library/react';
import type { ComponentProps } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { jsonCall } from '@/lib/json';
import InvoiceView from '@/pages/bills/invoice';
import { around, header, settle, shirtBill, violations } from './fixtures';

vi.mock('@inertiajs/react', () => import('@/test/inertia'));
vi.mock('@/lib/json', () => ({ jsonCall: vi.fn() }));

/*
 * One bill (S8, ADR 0043): as it printed, its place, shift, voucher and
 * returns, and copies that are marked and recorded before they print.
 */

afterEach(() => {
    cleanup();
    vi.mocked(jsonCall).mockReset();
    vi.restoreAllMocks();
});

type Document = ComponentProps<typeof InvoiceView>['document'];

function bill(more: Partial<Document> = {}): Document {
    return {
        ...around(),
        kind: 'tax_invoice',
        // Saved before the marking shipped.
        printed_original: false,
        device_figures: null,
        header,
        bill: shirtBill,
        payments: [
            {
                mode: 'cash',
                amount_paise: 79_900,
                tendered_paise: 80_000,
                credit_note_number: null,
            },
        ],
        credit_notes: [
            {
                id: 'n-1',
                number: 'WEB1/R2627/0001',
                document_date: '2026-12-23',
                total_paise: 75_900,
            },
        ],
        exchange_notes: [],
        copies: ['duplicate_transporter', 'triplicate_supplier', 'copy'],
        ...more,
    };
}

describe('InvoiceView', () => {
    it('shows the bill as it printed and around it, with no accessibility violations', async () => {
        render(<InvoiceView document={bill()} />);

        expect(
            screen.getByRole('heading', { name: 'Bill WEB1/2627/00001' }),
        ).toBeTruthy();
        expect(document.body.textContent).toContain('Web counter 1, Lashkar');
        expect(document.body.textContent).toContain('Saved by');
        expect(document.body.textContent).toContain('Ravi Cashier');
        expect(
            screen
                .getByRole('link', { name: 'Bills in this shift' })
                .getAttribute('href'),
        ).toBe('/bills?branch=b-1&shift=s-1');
        expect(
            screen
                .getByRole('link', { name: 'WEB1/R2627/0001' })
                .getAttribute('href'),
        ).toBe('/bills/credit-notes/n-1');

        // The voucher opens for those who may read the books.
        const printed = screen.getByRole('region', { name: 'As it printed' });
        expect(printed.textContent).toContain('Cotton shirt');
        // Saved before the marking shipped, it printed none.
        expect(printed.textContent).not.toContain('Original for recipient');
        expect(document.body.textContent).toContain('No copies printed yet.');
        expect(await violations()).toEqual([]);
    });

    it('links the voucher only for those who may read the books', () => {
        render(
            <InvoiceView
                document={bill({
                    ...around({
                        voucher: {
                            id: 'v-1',
                            number: 'WEB1/2627/00001',
                            posting_date: '2026-12-23',
                            reported_late: false,
                            link: false,
                        },
                    }),
                })}
            />,
        );

        expect(
            screen
                .getAllByRole('link')
                .some((one) => one.getAttribute('href') === '/vouchers/v-1'),
        ).toBe(false);
    });

    it('records a duplicate for the transporter, then prints it marked, on A4 or A5 only', async () => {
        const print = vi.spyOn(window, 'print').mockImplementation(() => {});
        vi.mocked(jsonCall).mockResolvedValue({
            status: 200,
            data: {
                printed_at: '2026-12-24T10:15:00+05:30',
                printed: { count: 1, last: '2026-12-24T10:15:00+05:30' },
            },
        });
        render(<InvoiceView document={bill()} />);

        fireEvent.click(
            screen.getByRole('radio', { name: 'Duplicate for transporter' }),
        );
        const paper = screen.getByLabelText('Paper') as HTMLSelectElement;
        expect(paper.value).toBe('a4');
        expect(
            within(paper)
                .getAllByRole('option')
                .map((one) => one.textContent),
        ).toEqual(['A4', 'A5']);

        fireEvent.click(screen.getByRole('button', { name: 'Print' }));
        await settle();

        expect(jsonCall).toHaveBeenCalledWith('/bills/invoices/i-1/copies', {
            method: 'POST',
            body: { copy: 'duplicate_transporter', paper: 'a4' },
            accept: [422],
        });
        expect(print).toHaveBeenCalledTimes(1);
        const area = document.querySelector('[data-print-area]');
        expect(area?.textContent).toContain('Duplicate for transporter');
        // In the browser's own time zone: 10:15 am in India, 4:45 am in CI's UTC.
        expect(area?.textContent).toMatch(
            /DUPLICATE \/ REPRINT · printed 24 Dec 2026, \d{1,2}:\d{2} [ap]m/,
        );
        expect(area?.textContent).not.toContain('Original for recipient');
        expect(document.body.textContent).toMatch(
            /1 copy printed, the last on 24 Dec 2026, \d{1,2}:\d{2} [ap]m\./,
        );
        // On screen too, under its own heading, not only for the printer.
        const shown = screen.getByRole('region', {
            name: 'The copy as printed',
        });
        expect(shown.contains(area)).toBe(true);
        expect(area?.closest('.hidden')).toBeNull();
        expect(
            within(shown).getByRole('article', { name: 'A4 copy' }),
        ).toBeTruthy();
    });

    it('prints nothing when the copy is refused, and shows why by its field', async () => {
        const print = vi.spyOn(window, 'print').mockImplementation(() => {});
        vi.mocked(jsonCall).mockResolvedValue({
            status: 422,
            data: {
                errors: {
                    paper: 'Print the duplicate for the transporter on A4 or A5.',
                },
            },
        });
        render(<InvoiceView document={bill()} />);

        fireEvent.click(screen.getByRole('button', { name: 'Print' }));
        await settle();

        expect(print).not.toHaveBeenCalled();
        expect(document.querySelector('[data-print-area]')).toBeNull();
        expect(
            document.getElementById(
                (screen.getByLabelText('Paper') as HTMLElement).id + '-error',
            )?.textContent,
        ).toContain('Print the duplicate for the transporter on A4 or A5.');
    });

    it('offers no printing without the right to reprint', () => {
        render(
            <InvoiceView
                document={bill({ ...around({ may_reprint: false }) })}
            />,
        );

        expect(screen.queryByRole('button', { name: 'Print' })).toBeNull();
    });

    it('offers a bill of supply a plain copy only', () => {
        render(
            <InvoiceView
                document={bill({
                    kind: 'bill_of_supply',
                    bill: { ...shirtBill, document_kind: 'bill_of_supply' },
                    copies: ['copy'],
                })}
            />,
        );

        expect(screen.queryAllByRole('radio')).toHaveLength(0);
        expect(document.body.textContent).toContain('Marked: Copy');
    });

    it('names an exchange’s credit note among its payments', () => {
        render(
            <InvoiceView
                document={bill({
                    payments: [
                        {
                            mode: 'exchange',
                            amount_paise: 19_900,
                            tendered_paise: null,
                            credit_note_number: 'WEB1/R2627/0005',
                        },
                        {
                            mode: 'cash',
                            amount_paise: 60_000,
                            tendered_paise: null,
                            credit_note_number: null,
                        },
                    ],
                    exchange_notes: [{ id: 'n-5', number: 'WEB1/R2627/0005' }],
                })}
            />,
        );

        expect(
            screen.getByRole('region', { name: 'As it printed' }).textContent,
        ).toContain('Credit note WEB1/R2627/0005');
        expect(document.body.textContent).toContain('Part paid by');
        expect(document.body.textContent).not.toContain('Paid in full by');
        expect(document.body.textContent).toContain('Exchange');
    });

    it('says an exchange’s credit note paid it in full when it did', () => {
        render(
            <InvoiceView
                document={bill({
                    payments: [
                        {
                            mode: 'exchange',
                            amount_paise: 79_900,
                            tendered_paise: null,
                            credit_note_number: 'DEV1/R2627/0019',
                        },
                    ],
                    exchange_notes: [{ id: 'n-19', number: 'DEV1/R2627/0019' }],
                })}
            />,
        );

        expect(document.body.textContent).toContain('Paid in full by');
        expect(document.body.textContent).not.toContain('Part paid by');
        expect(
            screen.getByRole('link', { name: 'DEV1/R2627/0019' }),
        ).toBeTruthy();
    });

    it('shows the original marking as it printed, for a bill saved since the marking', () => {
        render(<InvoiceView document={bill({ printed_original: true })} />);

        const printed = screen.getByRole('region', { name: 'As it printed' });
        expect(printed.textContent).toContain('Original for recipient');
        expect(printed.textContent).not.toContain('Reprint');
    });

    it('shows where a counter app’s figures differ from the server’s (ADR 0044)', async () => {
        render(
            <InvoiceView
                document={bill({
                    device_figures: {
                        printed_total_paise: 1_05_000,
                        server_total_paise: 1_12_000,
                        difference_paise: 7_000,
                        reason: 'recomputed',
                        lines: [
                            {
                                line_no: 1,
                                field: 'tax_rate',
                                printed: '5',
                                server: '12',
                            },
                            {
                                line_no: 1,
                                field: 'cgst_paise',
                                printed: 2_500,
                                server: 6_000,
                            },
                            {
                                line_no: 0,
                                field: 'total_paise',
                                printed: 1_05_000,
                                server: 1_12_000,
                            },
                        ],
                    },
                })}
            />,
        );

        const section = screen.getByRole('region', {
            name: 'The server’s figures differ',
        });
        expect(section.textContent).toContain('it differs by ₹70');
        const table = within(section).getByRole('table', {
            name: 'Printed figures and the server’s',
        });
        expect(table.textContent).toContain('Tax rate (%)512');
        expect(table.textContent).toContain('CGST (₹)2560');
        expect(table.textContent).toContain('BillTotal (₹)1,0501,120');
        expect(await violations()).toEqual([]);
    });

    it('says when an Admin accepted printed figures, with the gap to Round-off', () => {
        render(
            <InvoiceView
                document={bill({
                    device_figures: {
                        printed_total_paise: 9_900,
                        server_total_paise: null,
                        difference_paise: 100,
                        reason: 'accepted',
                        lines: [],
                    },
                })}
            />,
        );

        expect(
            screen.getByRole('region', { name: 'Figures accepted as printed' })
                .textContent,
        ).toContain('₹1 went to Round-off');
    });

    it('says an older bill’s shop details are today’s', () => {
        render(
            <InvoiceView
                document={bill({ header: { ...header, as_of_today: true } })}
            />,
        );

        expect(
            screen.getByRole('region', { name: 'As it printed' }).textContent,
        ).toContain('Shop details as they are today');
    });
});
