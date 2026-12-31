import {
    BillingScreen,
    CreditNoteReceipt,
    ExchangeRefusal,
    isKeptReturn,
    ReprintRefusal,
    ReturnScreen,
} from '@local-pos/ui';
import type {
    CounterCustomer,
    CounterMatch,
    CreditNote,
    ExchangeSaveAnswer,
    ExchangePrinter,
    ExchangeSaveRequest,
    ExchangeTools,
    KeptReturn,
    PreviewBill,
    PreviewRequest,
    RecordReprint,
    ReturnBill,
    ReturnKeeper,
    ReturnPreviewAnswer,
    ReturnPreviewRequest,
    SavedExchange,
    Till,
} from '@local-pos/ui';
import {
    act,
    cleanup,
    fireEvent,
    render,
    screen,
    within,
} from '@testing-library/react';
import axe from 'axe-core';
import { afterEach, describe, expect, it, vi } from 'vitest';

/*
 * An exchange at the web counter (W2b-2, ADR 0041): from the return, the
 * goods coming back go into a new sale with the returned bill's customer;
 * one panel settles the difference, paid or refunded by mode; the save
 * makes both documents, keyed by the note's UUID; and both print in one
 * job, the note first, with a page break between them.
 */

afterEach(() => {
    cleanup();
});

const till: Till = {
    id: 'c-1',
    name: 'Web 1',
    code: 'WEB1',
    branch: 'Indore',
    payment_modes: ['cash', 'upi', 'card', 'credit'],
    max_discount_basis_points: 500,
    paper: '80mm',
    registered: true,
    receipt: {
        name: 'QA Stores',
        legal_name: 'QA Stores Pvt Ltd',
        gstin: '23AAACQ1234A1Z5',
        address: 'MG Road, Indore',
        state_code: '23',
        state_name: 'Madhya Pradesh',
        intra_state_levy: 'SGST',
        signatory: 'For QA Stores',
    },
    upi_id: '',
    buyer_details_from_paise: 5_000_000,
    states: [{ code: '23', name: 'Madhya Pradesh' }],
    today: '2026-12-23',
    returns: { max_return_paise: 500_000, may_exceed_mode_caps: false },
    shift: {
        required: false,
        blind_count: true,
        may_own: false,
        may_approve: false,
        open: null,
        awaiting: [],
        today: '2026-12-10',
        pay: { reasons: [], accounts: [], warn_above_paise: 1_000_000 },
    },
};

const SHIRT = '01940000-0000-7000-8000-0000000000a1';
const NOTE_ID = '01940000-0000-7000-8000-0000000000f1';
const NEW_BILL_ID = '01940000-0000-7000-8000-0000000000f2';

/** WEB1/2627/00005: the plain shirt L at ₹799, paid in cash. */
const shirtBill: ReturnBill = {
    id: '01940000-0000-7000-8000-0000000000b1',
    number: 'WEB1/2627/00005',
    date: '2026-12-12',
    document_kind: 'tax_invoice',
    total_paise: 79_900,
    customer: null,
    lines: [
        {
            id: SHIRT,
            name: 'Plain shirt L',
            unit: 'pcs',
            per_unit: 'pc',
            decimals: 0,
            tax_kind: 'taxable',
            rate: '5',
            total_paise: 79_900,
            sold: '1',
            returned: '0',
            left: '1',
        },
    ],
    refundable: { cash: 79_900 },
};

/** QA Traders, as the exchange fetches them: no phone. */
const traders: CounterCustomer = {
    id: '01940000-0000-7000-8000-0000000000c1',
    name: 'QA Traders',
    gstin: '23AAAPQ1234C1Z5',
    phone: null,
    state: { code: '23', name: 'Madhya Pradesh' },
};

const dal: CounterMatch = {
    variant_id: 'v-dal',
    name: 'Toor dal',
    sku: 'DAL-1',
    unit: 'kg',
    per_unit: 'kg',
    decimals: 3,
    pack_id: null,
    packs: [],
};

/** The shirt's note: ₹799, taxable 760.96, CGST and SGST 19.02 each. */
function shirtNote(
    number: string | null = null,
    more: Partial<CreditNote> = {},
): CreditNote {
    return {
        number,
        date: '2026-12-23',
        supplier: {
            name: 'QA Stores',
            legal_name: 'QA Stores Pvt Ltd',
            address: 'MG Road, Indore',
            gstin: '23AAACQ1234A1Z5',
            state: { code: '23', name: 'Madhya Pradesh' },
        },
        recipient: null,
        original: {
            number: 'WEB1/2627/00005',
            date: '2026-12-12',
            bill_of_supply: false,
        },
        place_of_supply: { code: '23', name: 'Madhya Pradesh' },
        inter_state: false,
        gst_reduced: true,
        notes: [],
        lines: [
            {
                name: 'Plain shirt L',
                hsn: '6205',
                quantity: '1',
                unit: 'pcs',
                per_unit: 'pc',
                uqc: 'PCS',
                price_paise: 79_900,
                gross_paise: 79_900,
                discount_paise: 0,
                tax_kind: 'taxable',
                rate: '5',
                taxable_paise: 76_096,
                tax_paise: 3_804,
                total_paise: 79_900,
            },
        ],
        tax_summary: [
            {
                rate: '5',
                cess_rate: '0',
                tax_kind: 'taxable',
                taxable_paise: 76_096,
                cgst_paise: 1_902,
                sgst_paise: 1_902,
                igst_paise: 0,
                cess_paise: 0,
            },
        ],
        totals: {
            taxable_paise: 76_096,
            exempt_paise: 0,
            nil_rated_paise: 0,
            non_gst_paise: 0,
            cgst_paise: 1_902,
            sgst_paise: 1_902,
            igst_paise: 0,
            cess_paise: 0,
            round_off_paise: 0,
            total_paise: 79_900,
        },
        refunds: [],
        exchanged_for: null,
        signatory: 'For QA Stores',
        ...more,
    };
}

/** The new bill as the server works it out: one line, of the total given. */
function newBill(request: PreviewRequest, totalPaise: number): PreviewBill {
    return {
        date: '2026-12-23',
        buyer: null,
        document_kind: 'bill_of_supply',
        place_of_supply: { code: '23', name: 'Madhya Pradesh' },
        inter_state: false,
        prices_include_tax: true,
        lines: request.lines.map((line) => ({
            variant_id: line.variant_id,
            name: 'Toor dal',
            hsn: '0713',
            uqc: 'KGS',
            unit: 'kg',
            per_unit: 'kg',
            quantity: line.quantity,
            tax_kind: 'exempt',
            price_paise: 14_000,
            gross_paise: totalPaise,
            discount_paise: 0,
            taxable_paise: 0,
            rate: '0',
            cess_rate: '0',
            tax_paise: 0,
            total_paise: totalPaise,
        })),
        tax_summary: [],
        totals: {
            gross_paise: totalPaise,
            discount_paise: 0,
            taxable_paise: 0,
            exempt_paise: totalPaise,
            nil_rated_paise: 0,
            non_gst_paise: 0,
            cgst_paise: 0,
            sgst_paise: 0,
            igst_paise: 0,
            cess_paise: 0,
            round_off_paise: 0,
            total_paise: totalPaise,
        },
    };
}

/** What the server saves: the note (refunds as asked), then the new bill. */
function savedFor(
    request: ExchangeSaveRequest,
    billPaise: number,
): SavedExchange {
    const set = Math.min(79_900, billPaise);

    return {
        note: {
            ...shirtNote('WEB1/R2627/0004', {
                refunds: [
                    { mode: 'exchange', amount_paise: set },
                    ...request.refunds,
                ],
                exchanged_for: 'WEB1/B2627/0002',
            }),
            id: request.id,
            number: 'WEB1/R2627/0004',
        },
        invoice: {
            id: request.bill_id,
            number: 'WEB1/B2627/0002',
            bill: newBill(
                { seq: 0, party_id: null, ...request.sale },
                billPaise,
            ),
            payments: [
                {
                    mode: 'exchange',
                    amount_paise: set,
                    tendered_paise: null,
                    credit_note_number: 'WEB1/R2627/0004',
                },
                ...request.payments,
            ],
        },
    };
}

function setUp({
    customer = null,
    billPaise = 28_000,
    kept = null,
    answer,
    returns = till.returns ?? undefined,
    exchangePrinter,
    customerOf,
}: {
    customer?: CounterCustomer | null;
    billPaise?: number;
    kept?: KeptReturn | null;
    answer?: (request: ExchangeSaveRequest) => ExchangeSaveAnswer;
    returns?: Till['returns'];
    exchangePrinter?: ExchangePrinter;
    customerOf?: ExchangeTools['customerOf'];
} = {}) {
    const notes: ((
        answer: Omit<ReturnPreviewAnswer, 'seq'>,
    ) => Promise<void>)[] = [];
    const previewReturn = vi.fn(
        (request: ReturnPreviewRequest) =>
            new Promise<ReturnPreviewAnswer>((resolve) => {
                notes.push(async (answer) => {
                    await act(async () => {
                        resolve({ seq: request.seq, ...answer });
                    });
                });
            }),
    );
    const tools = {
        lookup: vi.fn(async () => ({ exact: true, matches: [dal] })),
        preview: vi.fn(async (request: PreviewRequest) => ({
            seq: request.seq,
            bill: newBill(request, billPaise),
            errors: null,
        })),
        upiQr: vi.fn(async () => null),
        customerOf: vi.fn(customerOf ?? (async () => customer)),
        save: vi.fn(
            async (request: ExchangeSaveRequest): Promise<ExchangeSaveAnswer> =>
                answer?.(request) ?? {
                    exchange: savedFor(request, billPaise),
                    errors: null,
                },
        ),
    } satisfies ExchangeTools;
    let stored: KeptReturn | null = kept;
    const keeper: ReturnKeeper = {
        load: () => stored,
        keep: (next) => {
            stored = next;
        },
        clear: () => {
            stored = null;
        },
    };
    const print = vi.fn();
    // Each reprint is the document's second print, at the server's time.
    const recordReprint = vi.fn<RecordReprint>(async () => ({
        printed: '25 Dec 2026, 7:07 pm',
        prints: 2,
    }));

    render(
        <ReturnScreen
            till={till}
            returns={
                returns ?? { max_return_paise: 0, may_exceed_mode_caps: false }
            }
            findBill={async () => ({ bill: shirtBill, error: null })}
            preview={previewReturn}
            save={() => Promise.reject(new Error('Not in these tests.'))}
            keeper={keeper}
            print={print}
            recordReprint={recordReprint}
            formatDate={(date) => date}
            onClose={() => undefined}
            exchange={tools}
            exchangePrinter={exchangePrinter}
        />,
    );

    return { tools, notes, print, recordReprint, stored: () => stored };
}

/** Lets chained answers arrive: the customer, then the lookup, then the preview. */
async function settle() {
    for (let round = 0; round < 3; round++) {
        await act(async () => {
            await new Promise((resolve) => setTimeout(resolve, 0));
        });
    }
}

/** Finds WEB1/2627/00005, returns the shirt, lets the note arrive. */
async function shirtBack(context: ReturnType<typeof setUp>) {
    const number = screen.getByLabelText('Bill number');
    fireEvent.change(number, { target: { value: '2627/00005' } });
    await act(async () => {
        fireEvent.submit(number.closest('form') as HTMLFormElement);
    });
    await settle();
    fireEvent.change(
        screen.getByLabelText('How many Plain shirt L come back, in pcs'),
        { target: { value: '1' } },
    );
    await context.notes.at(-1)?.({ note: shirtNote(), errors: null });
}

/** From the return to the new bill, with 2 kg of dal on it. */
async function exchangeForDal(context: ReturnType<typeof setUp>) {
    await shirtBack(context);
    await act(async () => {
        fireEvent.click(
            screen.getByRole('button', { name: 'Exchange for other items' }),
        );
    });
    await settle();
    const scan = screen.getByLabelText('Scan a barcode, or type a name or SKU');
    fireEvent.change(scan, { target: { value: '2*DAL-1' } });
    await act(async () => {
        fireEvent.submit(scan.closest('form') as HTMLFormElement);
    });
    await settle();
}

function settlePanel(): HTMLElement {
    return screen
        .getByRole('heading', { name: 'Settle the exchange' })
        .closest('section') as HTMLElement;
}

async function violations(): Promise<string[]> {
    const result = await axe.run(document.body, {
        rules: {
            region: { enabled: false },
            'color-contrast': { enabled: false },
        },
    });

    return result.violations.map((violation) => violation.id);
}

describe('an exchange at the counter', () => {
    it('takes the return into a new sale, and refunds the difference once', async () => {
        const context = setUp();
        await exchangeForDal(context);

        expect(context.tools.customerOf).toHaveBeenCalledWith(shirtBill.id);
        expect(
            screen.getByText('Return from bill WEB1/2627/00005: ₹799'),
        ).toBeTruthy();
        // A walk-in original stays walk-in, and the screen says why.
        expect(screen.getByText('Walk-in customer')).toBeTruthy();
        expect(
            screen.getByText(
                'To bill a GST-registered buyer, take a return, then a new sale.',
            ),
        ).toBeTruthy();
        expect(
            screen.queryByRole('button', { name: 'Choose a customer' }),
        ).toBeNull();
        expect(context.tools.preview.mock.calls.at(-1)?.[0].lines).toEqual([
            expect.objectContaining({ variant_id: 'v-dal', quantity: '2' }),
        ]);

        fireEvent.keyDown(window, { key: 'F9' });
        const panel = settlePanel();
        expect(
            within(panel).getByText('Return ₹799, new bill ₹280'),
        ).toBeTruthy();
        expect(within(panel).getByText('We refund ₹519')).toBeTruthy();
        expect(
            within(panel).getByText('Your return limit: ₹5,000'),
        ).toBeTruthy();
        // A refund, by the returned bill's modes: no payment is taken.
        expect(within(panel).queryByText('Paid by')).toBeNull();
        expect(within(panel).getByText('Refund by')).toBeTruthy();
        expect(await violations()).toEqual([]);

        await act(async () => {
            fireEvent.click(
                within(panel).getByRole('button', { name: 'Save and print' }),
            );
        });

        const request = context.tools.save.mock.calls[0]?.[0];
        expect(request?.id).toMatch(/^[0-9a-f-]{36}$/);
        expect(request).toMatchObject({
            invoice_id: shirtBill.id,
            lines: [{ invoice_line_id: SHIRT, quantity: '1' }],
            refunds: [{ mode: 'cash', amount_paise: 51_900 }],
            payments: [],
        });
        expect(request?.bill_id).not.toBe(request?.id);
        expect(request?.sale.lines).toEqual([
            expect.objectContaining({ variant_id: 'v-dal', quantity: '2' }),
        ]);
        // Saved: the open return is gone from the tab.
        expect(context.stored()).toBeNull();
    });

    it('prints the note, a page break, then the new bill, in one job', async () => {
        const context = setUp();
        await exchangeForDal(context);
        fireEvent.keyDown(window, { key: 'F9' });
        await act(async () => {
            fireEvent.click(
                within(settlePanel()).getByRole('button', {
                    name: 'Save and print',
                }),
            );
        });

        expect(
            screen.getByRole('heading', {
                name: 'Saved: credit note WEB1/R2627/0004 and bill WEB1/B2627/0002',
            }),
        ).toBeTruthy();
        expect(context.print).toHaveBeenCalledTimes(1);

        const note = document.querySelector(
            '[data-document="note"]',
        ) as HTMLElement;
        const bill = document.querySelector(
            '[data-document="bill"]',
        ) as HTMLElement;
        // The note comes first, and breaks the page after it.
        expect(
            note.compareDocumentPosition(bill) &
                Node.DOCUMENT_POSITION_FOLLOWING,
        ).toBeTruthy();
        expect(note.style.breakAfter).toBe('page');
        expect(note.className).not.toContain('print:hidden');
        expect(bill.className).not.toContain('print:hidden');
        // The note says what it was set against; the bill, the note.
        expect(
            within(note).getByText('Set against bill WEB1/B2627/0002'),
        ).toBeTruthy();
        expect(within(note).getByText('Refunded by Cash')).toBeTruthy();
        // A credit note and a bill of supply carry no Rule 48 marking.
        expect(note.textContent).not.toContain('Original for recipient');
        expect(bill.textContent).not.toContain('Original for recipient');
        expect(
            within(bill).getByText('Credit note WEB1/R2627/0004', {
                exact: false,
            }),
        ).toBeTruthy();
        expect(await violations()).toEqual([]);

        // Focus waits on "New return" (A1b-1).
        expect(document.activeElement).toBe(
            screen.getByRole('button', { name: 'New return' }),
        );

        // The fallback if the break doesn't cut: the new bill on its own,
        // asked first and recorded as a copy of the bill only.
        fireEvent.click(
            screen.getByRole('button', { name: 'Print the new bill' }),
        );
        const ask = screen.getByRole('alertdialog', { name: 'Print again?' });
        expect(ask.textContent).toContain('This bill has printed 1 time.');
        expect(ask.textContent).not.toContain('credit note');
        await act(async () => {
            fireEvent.click(
                within(ask).getByRole('button', { name: 'Yes, print again' }),
            );
        });
        expect(context.recordReprint.mock.calls).toEqual([
            [{ document: 'invoice', id: expect.any(String) }],
        ]);
        expect(context.print).toHaveBeenCalledTimes(2);
        expect(note.className).toContain('print:hidden');
        expect(note.style.breakAfter).toBe('');
        expect(bill.className).not.toContain('print:hidden');
        expect(bill.textContent).toContain(
            'DUPLICATE / REPRINT · printed 25 Dec 2026, 7:07 pm',
        );

        // Both again: each asked about and recorded, the note then the bill.
        fireEvent.click(
            screen.getByRole('button', { name: 'Print both again' }),
        );
        expect(screen.getByRole('alertdialog').textContent).toContain(
            'This credit note has printed 1 time.',
        );
        expect(screen.getByRole('alertdialog').textContent).toContain(
            'This bill has printed 2 times.',
        );
        await act(async () => {
            fireEvent.click(
                screen.getByRole('button', { name: 'Yes, print again' }),
            );
        });
        expect(
            context.recordReprint.mock.calls.map((call) => call[0].document),
        ).toEqual(['invoice', 'credit_note', 'invoice']);
        expect(context.print).toHaveBeenCalledTimes(3);
        expect(note.textContent).toContain(
            'DUPLICATE / REPRINT · printed 25 Dec 2026, 7:07 pm',
        );
    });

    it('prints both on the counter app’s receipt printer in one job, and each again on its own (A7-2b)', async () => {
        const begin = vi.fn<ExchangePrinter['begin']>(
            async (purpose, id) => `${purpose}-${id}`,
        );
        const printed = (prints: number, drawer = false) => ({
            prints,
            printed: '30 Dec 2026, 6:05 pm',
            drawer,
        });
        const printer = vi
            .fn<ExchangePrinter['print']>()
            .mockRejectedValueOnce(
                new ReprintRefusal(
                    'The receipt printer is out of paper. Load a roll, then print again.',
                    'paper_out',
                ),
            )
            .mockResolvedValueOnce({
                note: printed(1),
                bill: printed(1, true),
            })
            .mockResolvedValueOnce({ note: null, bill: printed(2) })
            .mockResolvedValueOnce({ note: printed(2), bill: printed(3) });
        const context = setUp({
            exchangePrinter: { begin, print: printer },
        });
        await exchangeForDal(context);
        fireEvent.keyDown(window, { key: 'F9' });
        await act(async () => {
            fireEvent.click(
                within(settlePanel()).getByRole('button', {
                    name: 'Save and print',
                }),
            );
        });
        await settle();

        // Started with the Save click, for the note; both in one job.
        const request = context.tools.save.mock.calls[0]?.[0];
        const noteId = request?.id ?? '';
        const billId = request?.bill_id ?? '';
        expect(begin).toHaveBeenCalledWith('print', noteId);
        expect(printer).toHaveBeenCalledWith({
            token: `print-${noteId}`,
            purpose: 'print',
            documents: 'both',
            noteId,
            billId,
            format: 'receipt',
            nothingCameOut: false,
        });
        expect(context.print).not.toHaveBeenCalled();
        // Out of paper: why, the drawer (cash refunded), and the way to try again.
        expect(
            screen.getByText(
                'The receipt printer is out of paper. Load a roll, then print again.',
            ),
        ).toBeTruthy();
        expect(screen.getByText('The drawer didn’t open either.')).toBeTruthy();
        expect(
            screen.queryByText(/the counter wasn’t the window in front/),
        ).toBeNull();

        await act(async () => {
            fireEvent.click(screen.getByRole('button', { name: 'Print both' }));
        });
        await settle();
        expect(printer).toHaveBeenCalledTimes(2);
        expect(screen.queryByText('The drawer didn’t open either.')).toBeNull();

        // The new bill on its own: asked first, started for the bill as the
        // question opens, with "Nothing came out".
        fireEvent.click(
            screen.getByRole('button', { name: 'Print the new bill' }),
        );
        expect(begin).toHaveBeenLastCalledWith('reprint', billId);
        const ask = screen.getByRole('alertdialog', { name: 'Print again?' });
        expect(ask.textContent).toContain('This bill has printed 1 time.');
        await act(async () => {
            fireEvent.click(
                within(ask).getByRole('button', {
                    name: 'Nothing came out: print again',
                }),
            );
        });
        expect(printer).toHaveBeenLastCalledWith({
            token: `reprint-${billId}`,
            purpose: 'reprint',
            documents: 'bill',
            noteId,
            billId,
            format: 'receipt',
            nothingCameOut: true,
        });
        expect(screen.getByText('Printed again.')).toBeTruthy();

        // Both again, for the note's token: each count from the printer.
        fireEvent.click(
            screen.getByRole('button', { name: 'Print both again' }),
        );
        expect(begin).toHaveBeenLastCalledWith('reprint', noteId);
        expect(screen.queryByText('Printed again.')).toBeNull();
        expect(screen.getByRole('alertdialog').textContent).toContain(
            'This bill has printed 2 times.',
        );
        await act(async () => {
            fireEvent.click(
                screen.getByRole('button', { name: 'Yes, print again' }),
            );
        });
        expect(printer).toHaveBeenLastCalledWith(
            expect.objectContaining({ documents: 'both', purpose: 'reprint' }),
        );
        expect(context.recordReprint).not.toHaveBeenCalled();

        // A page copy once printed is a reprint of both: asked first, with
        // no "Nothing came out" (a page can't come out unseen).
        fireEvent.click(
            screen.getByRole('button', { name: 'Print A4 copies' }),
        );
        const page = screen.getByRole('alertdialog', { name: 'Print again?' });
        expect(page.textContent).toContain(
            'This credit note has printed 2 times.',
        );
        expect(page.textContent).toContain('This bill has printed 3 times.');
        expect(
            within(page).queryByRole('button', {
                name: 'Nothing came out: print again',
            }),
        ).toBeNull();
        expect(context.print).not.toHaveBeenCalled();
    });

    it('says why the new bill can’t open when the customer isn’t there', async () => {
        const context = setUp({
            customerOf: async () => {
                throw new ExchangeRefusal(
                    'This bill’s customer isn’t on this PC yet, so the exchange can’t bill them. Connect to the internet and wait for the items to update, or take a return, then a new sale.',
                );
            },
        });
        await shirtBack(context);
        await act(async () => {
            fireEvent.click(
                screen.getByRole('button', {
                    name: 'Exchange for other items',
                }),
            );
        });
        await settle();

        expect(
            screen.getByText(/This bill’s customer isn’t on this PC yet/),
        ).toBeTruthy();
        expect(
            screen.queryByLabelText('Scan a barcode, or type a name or SKU'),
        ).toBeNull();
    });

    it('takes the payment when the new bill is more, with the UPI tick', async () => {
        const context = setUp({ customer: traders, billPaise: 159_800 });
        await exchangeForDal(context);

        // The returned bill's customer comes along, and can't be changed.
        expect(screen.getByText('QA Traders')).toBeTruthy();
        expect(screen.getByText('GSTIN: 23AAAPQ1234C1Z5')).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'Change' })).toBeNull();
        expect(
            screen.queryByText(
                'To bill a GST-registered buyer, take a return, then a new sale.',
            ),
        ).toBeNull();
        expect(context.tools.preview.mock.calls.at(-1)?.[0].party_id).toBe(
            traders.id,
        );

        fireEvent.keyDown(window, { key: 'F9' });
        const panel = settlePanel();
        expect(within(panel).getByText('Customer pays ₹799')).toBeTruthy();
        expect(within(panel).queryByText('Refund by')).toBeNull();

        fireEvent.click(within(panel).getByLabelText('UPI'));
        await act(async () => {
            fireEvent.click(
                within(panel).getByRole('button', { name: 'Save and print' }),
            );
        });
        expect(
            within(panel).getByText('Tick that the UPI payment has arrived.'),
        ).toBeTruthy();
        expect(context.tools.save).not.toHaveBeenCalled();

        fireEvent.click(within(panel).getByLabelText('UPI payment received'));
        await act(async () => {
            fireEvent.click(
                within(panel).getByRole('button', { name: 'Save and print' }),
            );
        });
        expect(context.tools.save.mock.calls[0]?.[0]).toMatchObject({
            refunds: [],
            payments: [
                { mode: 'upi', amount_paise: 79_900, tendered_paise: null },
            ],
        });
    });

    it('chooses no mode when the customer pays ₹2,00,000 or more, and refuses Cash at once', async () => {
        // The return is ₹799; the new bill ₹2,00,799 leaves ₹2,00,000 to pay.
        const context = setUp({ billPaise: 20_079_900 });
        await exchangeForDal(context);
        fireEvent.keyDown(window, { key: 'F9' });
        const panel = settlePanel();

        expect(within(panel).getByText('Customer pays ₹2,00,000')).toBeTruthy();
        expect(
            within(panel)
                .getAllByRole<HTMLInputElement>('radio')
                .some((radio) => radio.checked),
        ).toBe(false);
        expect(within(panel).queryByRole('alert')).toBeNull();

        fireEvent.click(within(panel).getByLabelText('Cash'));
        expect(within(panel).getByRole('alert').textContent).toBe(
            'Cash of ₹2,00,000 or more can’t be taken from one person. Take the rest by UPI or card.',
        );
        await act(async () => {
            fireEvent.click(
                within(panel).getByRole('button', { name: 'Save and print' }),
            );
        });
        expect(context.tools.save).not.toHaveBeenCalled();
    });

    it('chooses Cash as usual when the customer pays ₹1,99,999.99', async () => {
        const context = setUp({ billPaise: 20_079_899 });
        await exchangeForDal(context);
        fireEvent.keyDown(window, { key: 'F9' });
        const panel = settlePanel();

        expect(
            within(panel).getByLabelText<HTMLInputElement>('Cash').checked,
        ).toBe(true);
        expect(within(panel).queryByRole('alert')).toBeNull();
    });

    it('saves an even exchange with nothing to pay or refund', async () => {
        const context = setUp({ billPaise: 79_900 });
        await exchangeForDal(context);
        fireEvent.keyDown(window, { key: 'F9' });
        const panel = settlePanel();

        expect(
            within(panel).getByText('Nothing to pay or refund'),
        ).toBeTruthy();
        expect(within(panel).queryByText('Paid by')).toBeNull();
        expect(within(panel).queryByText('Refund by')).toBeNull();
        expect(document.activeElement).toBe(
            within(panel).getByRole('button', { name: 'Save and print' }),
        );

        await act(async () => {
            fireEvent.click(
                within(panel).getByRole('button', { name: 'Save and print' }),
            );
        });
        expect(context.tools.save.mock.calls[0]?.[0]).toMatchObject({
            refunds: [],
            payments: [],
        });
    });

    it('takes the cashier back to the return when the return is refused', async () => {
        const context = setUp({
            answer: () => ({
                exchange: null,
                errors: {
                    'return.lines.0.quantity':
                        'Only 0 pcs of this line is left to return.',
                },
            }),
        });
        await exchangeForDal(context);
        fireEvent.keyDown(window, { key: 'F9' });
        await act(async () => {
            fireEvent.click(
                within(settlePanel()).getByRole('button', {
                    name: 'Save and print',
                }),
            );
        });

        expect(
            screen.getByText(
                'The exchange wasn’t saved: see what needs attention on the return.',
            ),
        ).toBeTruthy();
        expect(
            screen.getByText('Only 0 pcs of this line is left to return.'),
        ).toBeTruthy();
        expect(
            screen.getByRole('button', { name: 'Exchange for other items' }),
        ).toBeTruthy();
    });

    it('keeps the new bill’s refusals on the billing screen', async () => {
        const context = setUp({
            answer: () => ({
                exchange: null,
                errors: {
                    party_id:
                        'An exchange bills the customer of the bill returned. To bill anyone else, take a return, then a new sale.',
                },
            }),
        });
        await exchangeForDal(context);
        fireEvent.keyDown(window, { key: 'F9' });
        await act(async () => {
            fireEvent.click(
                within(settlePanel()).getByRole('button', {
                    name: 'Save and print',
                }),
            );
        });

        expect(
            screen.getByText(
                'The exchange wasn’t saved: see what needs attention.',
            ),
        ).toBeTruthy();
        expect(
            screen.getByText(
                'An exchange bills the customer of the bill returned. To bill anyone else, take a return, then a new sale.',
            ),
        ).toBeTruthy();
    });

    it('goes back to the return and keeps the new bill’s lines', async () => {
        const context = setUp();
        await exchangeForDal(context);
        expect(context.stored()).toMatchObject({
            id: expect.any(String),
            exchanging: true,
            bill: { lines: [expect.objectContaining({ quantity: '2' })] },
        });

        fireEvent.click(
            screen.getByRole('button', { name: 'Back to the return' }),
        );
        expect(
            screen.getByRole('heading', { name: 'Take a return' }),
        ).toBeTruthy();
        expect(context.stored()).toMatchObject({ exchanging: false });

        await act(async () => {
            fireEvent.click(
                screen.getByRole('button', {
                    name: 'Exchange for other items',
                }),
            );
        });
        await settle();
        expect(screen.getByText('Toor dal')).toBeTruthy();
    });

    it('opens the exchange again after a reload, with its lines', async () => {
        const context = setUp({
            kept: {
                id: NOTE_ID,
                number: 'WEB1/2627/00005',
                quantities: { [SHIRT]: '1' },
                exchanging: true,
                bill: {
                    id: NEW_BILL_ID,
                    lines: [
                        {
                            key: 1,
                            match: dal,
                            quantity: '2',
                            packId: null,
                            discount: null,
                        },
                    ],
                    billDiscount: null,
                },
            },
        });
        await settle();
        await context.notes.at(-1)?.({ note: shirtNote(), errors: null });
        await settle();

        expect(
            screen.getByText('Return from bill WEB1/2627/00005: ₹799'),
        ).toBeTruthy();
        expect(screen.getByText('Toor dal')).toBeTruthy();

        fireEvent.keyDown(window, { key: 'F9' });
        await act(async () => {
            fireEvent.click(
                within(settlePanel()).getByRole('button', {
                    name: 'Save and print',
                }),
            );
        });
        // The same keys as before the reload: a resend finds the same pair.
        expect(context.tools.save.mock.calls[0]?.[0]).toMatchObject({
            id: NOTE_ID,
            bill_id: NEW_BILL_ID,
        });
    });

    it('is offered only with the exchange tools', () => {
        render(
            <ReturnScreen
                till={till}
                returns={{
                    max_return_paise: 500_000,
                    may_exceed_mode_caps: false,
                }}
                findBill={async () => ({ bill: shirtBill, error: null })}
                preview={() => new Promise(() => undefined)}
                save={() => Promise.reject(new Error('Not here.'))}
                formatDate={(date) => date}
                onClose={() => undefined}
            />,
        );

        expect(
            screen.queryByRole('button', { name: 'Exchange for other items' }),
        ).toBeNull();
    });

    it('accepts a kept exchange and drops one that was tampered with', () => {
        const kept = {
            id: NOTE_ID,
            number: 'WEB1/2627/00005',
            quantities: { [SHIRT]: '1' },
            exchanging: true,
            bill: { id: NEW_BILL_ID, lines: [], billDiscount: null },
        };

        expect(isKeptReturn(kept)).toBe(true);
        expect(isKeptReturn({ ...kept, exchanging: 'yes' })).toBe(false);
        expect(isKeptReturn({ ...kept, bill: { id: 'not-a-uuid' } })).toBe(
            false,
        );
    });
});

describe('W2b-1 fixes', () => {
    it('shows a line’s discount share, so the line adds up', () => {
        const base = shirtNote('WEB1/R2627/0001');
        render(
            <CreditNoteReceipt
                note={{
                    ...base,
                    lines: base.lines.map((line) => ({
                        ...line,
                        gross_paise: 79_900,
                        discount_paise: 3_995,
                        total_paise: 75_905,
                    })),
                }}
                levy="SGST"
                counterName="Web 1"
                paper="80mm"
                formatDate={(date) => date}
            />,
        );

        expect(
            screen.getByText('1 pc (PCS) × ₹799 · Discount ₹39.95', {
                exact: false,
            }),
        ).toBeTruthy();
    });

    it('says whose account a credit refund went to, whatever the name ends in', () => {
        render(
            <CreditNoteReceipt
                note={shirtNote('WEB1/R2627/0002', {
                    recipient: {
                        name: 'QA Traders',
                        address: null,
                        gstin: '23AAAPQ1234C1Z5',
                        state: { code: '23', name: 'Madhya Pradesh' },
                    },
                    refunds: [{ mode: 'credit', amount_paise: 79_900 }],
                })}
                levy="SGST"
                counterName="Web 1"
                paper="80mm"
                formatDate={(date) => date}
            />,
        );

        expect(
            screen.getByText('Credited to the account of QA Traders'),
        ).toBeTruthy();
        expect(screen.queryByText(/Refunded by To the/)).toBeNull();
    });

    it('shows a role without a return limit as "No limit", once', async () => {
        const context = setUp({
            returns: {
                max_return_paise: 9_000_000_000_000,
                may_exceed_mode_caps: false,
            },
        });
        await shirtBack(context);
        fireEvent.keyDown(window, { key: 'F9' });

        expect(screen.getAllByText('Your return limit: No limit')).toHaveLength(
            1,
        );
        expect(screen.queryByText(/90,00,00,00,000/)).toBeNull();
    });

    it('shows a role without a discount limit as having none', () => {
        render(
            <BillingScreen
                till={{ ...till, max_discount_basis_points: 10_000 }}
                lookup={async () => ({ exact: false, matches: [] })}
                preview={() => new Promise(() => undefined)}
                save={() => Promise.reject(new Error('Not here.'))}
                upiQr={async () => null}
                findCustomers={async () => ({ customers: [], error: null })}
                formatDate={(date) => date}
            />,
        );
        fireEvent.keyDown(window, { key: 'F8', shiftKey: true });

        expect(
            screen.getByText('You have no limit.', { exact: false }),
        ).toBeTruthy();
    });
});
