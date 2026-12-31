import {
    BillingScreen,
    englishText,
    CreditNotePage,
    CreditNoteReceipt,
    isKeptReturn,
    quantityRefusal,
    returnErrors,
    returnLines,
    ReprintRefusal,
    ReturnScreen,
} from '@local-pos/ui';
import type {
    CreditNote,
    KeptReturn,
    PreviewAnswer,
    ReturnBill,
    ReturnBillLine,
    ReturnKeeper,
    ReturnPreviewAnswer,
    ReturnPreviewRequest,
    ReturnSaveAnswer,
    ReceiptPrinter,
    RecordReprint,
    ReturnSaveRequest,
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
 * Returns at the web counter (W2b-1, ADR 0041): find the bill by number,
 * choose what comes back, see the note as the server works it out, refund
 * it within each mode's cap and the return limit, and print it only once
 * it is saved.
 */

afterEach(() => {
    cleanup();
});

const till: Till = {
    id: 'c-1',
    name: 'Web 1',
    code: 'WEB1',
    branch: 'Indore',
    payment_modes: ['cash', 'upi', 'card'],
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
const CAP = '01940000-0000-7000-8000-0000000000a2';
const NOTE_ID = '01940000-0000-7000-8000-0000000000f1';

/** WEB1/2627/00005, as the lookup finds it: one shirt line left at 1 pc. */
const shirtBill: ReturnBill = {
    id: '01940000-0000-7000-8000-0000000000b1',
    number: 'WEB1/2627/00005',
    date: '2026-12-12',
    document_kind: 'tax_invoice',
    total_paise: 152_000,
    customer: null,
    lines: [
        {
            id: SHIRT,
            name: 'Cotton shirt L',
            unit: 'pcs',
            per_unit: 'pc',
            decimals: 0,
            tax_kind: 'taxable',
            rate: '5',
            total_paise: 75_905,
            sold: '1',
            returned: '0',
            left: '1',
        },
        {
            id: CAP,
            name: 'Cap',
            unit: 'pcs',
            per_unit: 'pc',
            decimals: 0,
            tax_kind: 'taxable',
            rate: '5',
            total_paise: 76_095,
            sold: '1',
            returned: '1',
            left: '0',
        },
    ],
    refundable: { cash: 152_000, upi: 0 },
};

/** WEB1/R2627/0001 as staging step 1 expects it. */
function shirtNote(number: string | null = null): CreditNote {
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
                name: 'Cotton shirt L',
                hsn: '6205',
                quantity: '1',
                unit: 'pcs',
                per_unit: 'pc',
                uqc: 'PCS',
                price_paise: 79_900,
                gross_paise: 79_900,
                discount_paise: 3_995,
                tax_kind: 'taxable',
                rate: '5',
                taxable_paise: 72_291,
                tax_paise: 3_614,
                total_paise: 75_905,
            },
        ],
        tax_summary: [
            {
                rate: '5',
                cess_rate: '0',
                tax_kind: 'taxable',
                taxable_paise: 72_291,
                cgst_paise: 1_807,
                sgst_paise: 1_807,
                igst_paise: 0,
                cess_paise: 0,
            },
        ],
        totals: {
            taxable_paise: 72_291,
            exempt_paise: 0,
            nil_rated_paise: 0,
            non_gst_paise: 0,
            cgst_paise: 1_807,
            sgst_paise: 1_807,
            igst_paise: 0,
            cess_paise: 0,
            round_off_paise: -5,
            total_paise: 75_900,
        },
        refunds:
            number === null ? [] : [{ mode: 'cash', amount_paise: 75_900 }],
        exchanged_for: null,
        signatory: 'For QA Stores',
    };
}

type Pending = {
    request: ReturnPreviewRequest;
    answer: (answer: Omit<ReturnPreviewAnswer, 'seq'>) => Promise<void>;
};

function setUp({
    bill = shirtBill,
    returns = till.returns ?? undefined,
    kept = null,
    saveAnswer,
    receiptPrinter,
}: {
    bill?: ReturnBill | null;
    returns?: Till['returns'];
    kept?: KeptReturn | null;
    saveAnswer?: (request: ReturnSaveRequest) => ReturnSaveAnswer;
    receiptPrinter?: ReceiptPrinter;
} = {}) {
    const calls: Pending[] = [];
    const findBill = vi.fn(async () =>
        bill === null
            ? {
                  bill: null,
                  error: 'No bill WEB1/2627/09999 was found for this company.',
              }
            : { bill, error: null },
    );
    const preview = vi.fn(
        (request: ReturnPreviewRequest) =>
            new Promise<ReturnPreviewAnswer>((resolve) => {
                calls.push({
                    request,
                    answer: async (answer) => {
                        await act(async () => {
                            resolve({ seq: request.seq, ...answer });
                        });
                    },
                });
            }),
    );
    const save = vi.fn(
        async (request: ReturnSaveRequest): Promise<ReturnSaveAnswer> =>
            saveAnswer?.(request) ?? {
                note: {
                    ...shirtNote('WEB1/R2627/0001'),
                    id: request.id,
                    number: 'WEB1/R2627/0001',
                },
                errors: null,
            },
    );
    let stored: KeptReturn | null = kept;
    const keeper: ReturnKeeper = {
        load: () => stored,
        keep: vi.fn((next: KeptReturn) => {
            stored = next;
        }),
        clear: vi.fn(() => {
            stored = null;
        }),
    };
    const print = vi.fn();
    const onClose = vi.fn();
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
            findBill={findBill}
            preview={preview}
            save={save}
            keeper={keeper}
            print={print}
            recordReprint={recordReprint}
            receiptPrinter={receiptPrinter}
            formatDate={(date) => date}
            onClose={onClose}
        />,
    );

    return {
        calls,
        findBill,
        preview,
        save,
        keeper,
        stored: () => stored,
        print,
        recordReprint,
        onClose,
        number: screen.getByLabelText('Bill number'),
    };
}

async function find(box: HTMLElement, number: string) {
    fireEvent.change(box, { target: { value: number } });
    await act(async () => {
        fireEvent.submit(box.closest('form') as HTMLFormElement);
    });
    await act(async () => {
        await new Promise((resolve) => setTimeout(resolve, 0));
    });
}

function quantityBox(name: string): HTMLElement {
    return screen.getByLabelText(`How many ${name} come back, in pcs`);
}

/** Finds the shirt bill, returns the shirt, lets the note arrive. */
async function shirtBack(context: ReturnType<typeof setUp>) {
    await find(context.number, '2627/00005');
    fireEvent.change(quantityBox('Cotton shirt L'), { target: { value: '1' } });
    const last = context.calls.at(-1);
    await last?.answer({ note: shirtNote(), errors: null });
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

describe('ReturnScreen', () => {
    it('finds the bill and shows each line: sold, returned and left', async () => {
        const context = setUp();

        expect(document.activeElement).toBe(context.number);
        await find(context.number, '2627/00005');

        expect(context.findBill).toHaveBeenCalledWith('2627/00005');
        expect(
            screen.getByRole('heading', {
                name: 'Bill WEB1/2627/00005 of 2026-12-12',
            }),
        ).toBeTruthy();
        expect(
            screen.getByText('Walk-in customer', { exact: false }),
        ).toBeTruthy();
        expect(screen.getByText('All back already')).toBeTruthy();
        // The line that can still come back has the focus.
        expect(document.activeElement).toBe(quantityBox('Cotton shirt L'));
        expect(
            screen.queryByLabelText('How many Cap come back, in pcs'),
        ).toBeNull();
        expect(await violations()).toEqual([]);
    });

    it('shows the lookup’s refusal under the number', async () => {
        const context = setUp({ bill: null });
        await find(context.number, '2627/09999');

        const error = screen.getByText(
            'No bill WEB1/2627/09999 was found for this company.',
        );
        expect(context.number.getAttribute('aria-invalid')).toBe('true');
        expect(context.number.getAttribute('aria-describedby')).toContain(
            error.id,
        );
    });

    it('previews the note from the server, with its round-off', async () => {
        const context = setUp();
        await shirtBack(context);

        expect(context.calls.at(-1)?.request.lines).toEqual([
            { invoice_line_id: SHIRT, quantity: '1' },
        ]);
        expect(screen.getByText('₹759')).toBeTruthy();
        expect(screen.getByText('CGST on 5%')).toBeTruthy();
        expect(screen.getByText('SGST on 5%')).toBeTruthy();
        expect(screen.getByText('Taxable value')).toBeTruthy();
        expect(screen.getByText('Round off')).toBeTruthy();
        // The limit shows once, in the refund panel (fix 5 of W2b-2).
        expect(screen.queryByText('Your return limit: ₹5,000')).toBeNull();
        fireEvent.keyDown(window, { key: 'F9' });
        expect(screen.getAllByText('Your return limit: ₹5,000')).toHaveLength(
            1,
        );
    });

    it('refuses more than is left under the line, without asking the server', async () => {
        const context = setUp();
        await find(context.number, '2627/00005');
        const before = context.preview.mock.calls.length;
        fireEvent.change(quantityBox('Cotton shirt L'), {
            target: { value: '2' },
        });

        expect(
            screen.getByText('Only 1 pc of this line is left to return.'),
        ).toBeTruthy();
        expect(context.preview.mock.calls.length).toBe(before);
        expect(quantityBox('Cotton shirt L').getAttribute('aria-invalid')).toBe(
            'true',
        );
    });

    it('shows the server’s refusal of a line under that line', async () => {
        const context = setUp();
        await find(context.number, '2627/00005');
        fireEvent.change(quantityBox('Cotton shirt L'), {
            target: { value: '1' },
        });
        await context.calls.at(-1)?.answer({
            note: null,
            errors: {
                'lines.0.quantity': 'All of this line has come back already.',
            },
        });

        const reason = screen.getByText(
            'All of this line has come back already.',
        );
        expect(
            quantityBox('Cotton shirt L').getAttribute('aria-describedby'),
        ).toBe(reason.id);
    });

    it('shows the bill of supply banner when the note reduces no GST', async () => {
        const context = setUp();
        await find(context.number, '2627/00005');
        fireEvent.change(quantityBox('Cotton shirt L'), {
            target: { value: '1' },
        });
        await context.calls.at(-1)?.answer({
            note: {
                ...shirtNote(),
                gst_reduced: false,
                notes: ['No GST: against bill of supply WEB1/B2627/0001.'],
            },
            errors: null,
        });

        expect(screen.getByRole('note').textContent).toBe(
            'No GST: against bill of supply WEB1/B2627/0001.',
        );
        expect(screen.getByText('Value')).toBeTruthy();
        expect(screen.queryByText('CGST on 5%')).toBeNull();
    });

    it('refunds within each mode’s cap, and saves with the return’s UUID', async () => {
        const context = setUp({
            kept: { id: NOTE_ID, number: '', quantities: {} },
        });
        await shirtBack(context);
        fireEvent.keyDown(window, { key: 'F9' });

        expect(screen.getByText('Cash: up to ₹1,520')).toBeTruthy();
        expect(
            screen.getByText('UPI: the bill wasn’t paid this way'),
        ).toBeTruthy();
        expect(screen.getByText('Refund: ₹759')).toBeTruthy();
        // No customer on the bill: no refund to an account.
        expect(screen.queryByText(/customer’s account/)).toBeNull();

        await act(async () => {
            fireEvent.click(
                screen.getByRole('button', { name: 'Save and print' }),
            );
        });

        expect(context.save).toHaveBeenCalledWith({
            id: NOTE_ID,
            invoice_id: shirtBill.id,
            lines: [{ invoice_line_id: SHIRT, quantity: '1' }],
            refunds: [{ mode: 'cash', amount_paise: 75_900 }],
        });
        expect(
            screen.getByText('Saved: credit note WEB1/R2627/0001'),
        ).toBeTruthy();
        expect(context.print).toHaveBeenCalledTimes(1);
        expect(context.keeper.clear).toHaveBeenCalled();
        expect(await violations()).toEqual([]);

        // Focus waits on "New return"; "Print again" asks, then prints a
        // recorded copy of the note (A1b-1).
        expect(document.activeElement).toBe(
            screen.getByRole('button', { name: 'New return' }),
        );
        fireEvent.click(screen.getByRole('button', { name: 'Print again' }));
        expect(
            screen.getByRole('alertdialog', { name: 'Print again?' })
                .textContent,
        ).toContain('This credit note has printed 1 time.');
        await act(async () => {
            fireEvent.click(
                screen.getByRole('button', { name: 'Yes, print again' }),
            );
        });
        expect(context.recordReprint).toHaveBeenCalledWith({
            document: 'credit_note',
            id: NOTE_ID,
        });
        expect(context.print).toHaveBeenCalledTimes(2);
        expect(
            screen.getByText(
                'DUPLICATE / REPRINT · printed 25 Dec 2026, 7:07 pm',
            ),
        ).toBeTruthy();
    });
    it('prints the note on the counter app’s receipt printer, says why it didn’t, and reprints asked first (A7-1c)', async () => {
        const begin = vi.fn<ReceiptPrinter['begin']>(
            async (purpose, id) => `${purpose}-${id}`,
        );
        const printed = vi
            .fn<ReceiptPrinter['print']>()
            .mockRejectedValueOnce(
                new ReprintRefusal(
                    'The receipt printer is out of paper. Load a roll, then print again.',
                    'paper_out',
                ),
            )
            .mockResolvedValueOnce({
                prints: 1,
                printed: '30 Dec 2026, 6:05 pm',
                drawer: true,
            })
            .mockResolvedValueOnce({
                prints: 2,
                printed: '30 Dec 2026, 6:06 pm',
                drawer: false,
            });
        const context = setUp({
            kept: { id: NOTE_ID, number: '', quantities: {} },
            receiptPrinter: { begin, print: printed },
        });
        await shirtBack(context);
        fireEvent.keyDown(window, { key: 'F9' });
        await act(async () => {
            fireEvent.click(
                screen.getByRole('button', { name: 'Save and print' }),
            );
        });
        await act(async () => {
            await new Promise((resolve) => setTimeout(resolve, 0));
        });

        // Started with the Save click, for the note's UUID; never the dialog.
        expect(begin).toHaveBeenCalledWith('print', NOTE_ID);
        expect(printed).toHaveBeenCalledWith({
            token: `print-${NOTE_ID}`,
            purpose: 'print',
            billId: NOTE_ID,
            format: 'receipt',
            nothingCameOut: false,
        });
        expect(context.print).not.toHaveBeenCalled();
        // Out of paper: why, the drawer, and the way to try again.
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
            fireEvent.click(
                screen.getByRole('button', { name: 'Print the credit note' }),
            );
        });
        expect(printed).toHaveBeenCalledTimes(2);
        expect(screen.queryByText('The drawer didn’t open either.')).toBeNull();

        // Printed: "Print again" asks, starts its print as it opens, and
        // offers "Nothing came out".
        fireEvent.click(screen.getByRole('button', { name: 'Print again' }));
        expect(begin).toHaveBeenLastCalledWith('reprint', NOTE_ID);
        expect(
            screen.getByRole('alertdialog', { name: 'Print again?' })
                .textContent,
        ).toContain('This credit note has printed 1 time.');
        await act(async () => {
            fireEvent.click(
                screen.getByRole('button', {
                    name: 'Nothing came out: print again',
                }),
            );
        });
        expect(printed).toHaveBeenLastCalledWith({
            token: `reprint-${NOTE_ID}`,
            purpose: 'reprint',
            billId: NOTE_ID,
            format: 'receipt',
            nothingCameOut: true,
        });
        expect(context.recordReprint).not.toHaveBeenCalled();
        // It printed, and the screen says so.
        expect(screen.getByText('Printed again.')).toBeTruthy();

        // A page copy after the first print is a reprint too: asked first,
        // with no "Nothing came out" (a page can't come out unseen).
        fireEvent.click(
            screen.getByRole('button', { name: 'Print an A4 copy' }),
        );
        const page = screen.getByRole('alertdialog', { name: 'Print again?' });
        expect(
            within(page).queryByRole('button', {
                name: 'Nothing came out: print again',
            }),
        ).toBeNull();
        expect(context.print).not.toHaveBeenCalled();
    });

    it('refuses a mode above its cap under that mode', async () => {
        const context = setUp();
        await shirtBack(context);
        fireEvent.keyDown(window, { key: 'F9' });
        fireEvent.click(
            screen.getByRole('radio', {
                name: 'UPI: the bill wasn’t paid this way',
            }),
        );
        await act(async () => {
            fireEvent.click(
                screen.getByRole('button', { name: 'Save and print' }),
            );
        });

        const reason = screen.getByText(
            'This bill can be refunded ₹0 at most by UPI. Refund the rest another way, or ask someone who approves returns.',
        );
        expect(
            screen
                .getByRole('radio', {
                    name: 'UPI: the bill wasn’t paid this way',
                })
                .getAttribute('aria-describedby'),
        ).toBe(reason.id);
        expect(context.save).not.toHaveBeenCalled();
    });

    it('needs the tick before a UPI or card refund is saved', async () => {
        const context = setUp({
            bill: {
                ...shirtBill,
                refundable: { cash: 0, upi: 76_000, card: 76_000 },
            },
        });
        await shirtBack(context);
        fireEvent.keyDown(window, { key: 'F9' });

        // UPI is the first mode that can take the whole refund.
        expect(
            (
                screen.getByRole('radio', {
                    name: 'UPI: up to ₹760',
                }) as HTMLInputElement
            ).checked,
        ).toBe(true);
        await act(async () => {
            fireEvent.click(
                screen.getByRole('button', { name: 'Save and print' }),
            );
        });

        const tick = screen.getByRole('checkbox', {
            name: 'I have sent ₹759 back by UPI.',
        });
        const reason = screen.getByText(
            'Tick that the UPI refund has been sent.',
        );
        expect(tick.getAttribute('aria-describedby')).toBe(reason.id);
        expect(context.save).not.toHaveBeenCalled();

        fireEvent.click(
            screen.getByRole('radio', { name: 'Card: up to ₹760' }),
        );
        await act(async () => {
            fireEvent.click(
                screen.getByRole('button', { name: 'Save and print' }),
            );
        });
        expect(
            screen.getByText(
                'Tick that the refund was made on the card machine.',
            ),
        ).toBeTruthy();

        fireEvent.click(
            screen.getByRole('checkbox', {
                name: 'Refunded on the card machine.',
            }),
        );
        await act(async () => {
            fireEvent.click(
                screen.getByRole('button', { name: 'Save and print' }),
            );
        });
        expect(context.save).toHaveBeenCalledWith(
            expect.objectContaining({
                refunds: [{ mode: 'card', amount_paise: 75_900 }],
            }),
        );
    });

    it('clears what was said about the refunds once the cashier changes them (B1)', async () => {
        const context = setUp({
            bill: { ...shirtBill, refundable: { cash: 40_000, upi: 40_000 } },
            saveAnswer: () => ({
                note: null,
                errors: { refunds: 'The server says the refunds are wrong.' },
            }),
        });
        await shirtBack(context);
        fireEvent.keyDown(window, { key: 'F9' });
        fireEvent.click(
            screen.getByRole('checkbox', {
                name: 'Split between refund modes',
            }),
        );
        fireEvent.change(screen.getByLabelText('Cash: up to ₹400'), {
            target: { value: '300' },
        });
        fireEvent.change(screen.getByLabelText('UPI: up to ₹400'), {
            target: { value: '300' },
        });
        await act(async () => {
            fireEvent.click(
                screen.getByRole('button', { name: 'Save and print' }),
            );
        });
        const mismatch =
            'The refunds come to ₹600, but the credit note is ₹759. They must match exactly.';
        expect(screen.getByText(mismatch)).toBeTruthy();

        fireEvent.change(screen.getByLabelText('UPI: up to ₹400'), {
            target: { value: '400' },
        });
        expect(screen.queryByText(mismatch)).toBeNull();
        fireEvent.change(screen.getByLabelText('Cash: up to ₹400'), {
            target: { value: '359' },
        });

        fireEvent.click(
            screen.getByRole('checkbox', {
                name: 'I have sent ₹400 back by UPI.',
            }),
        );
        await act(async () => {
            fireEvent.click(
                screen.getByRole('button', { name: 'Save and print' }),
            );
        });
        expect(
            screen.getByText('The server says the refunds are wrong.'),
        ).toBeTruthy();

        fireEvent.change(screen.getByLabelText('Cash: up to ₹400'), {
            target: { value: '358' },
        });
        expect(
            screen.queryByText('The server says the refunds are wrong.'),
        ).toBeNull();
    });

    it('says a mode the bill wasn’t paid in may still refund, for someone who approves (B3)', async () => {
        const context = setUp({
            returns: { max_return_paise: 500_000, may_exceed_mode_caps: true },
        });
        await shirtBack(context);
        fireEvent.keyDown(window, { key: 'F9' });

        expect(
            screen.getByText(
                'UPI: the bill wasn’t paid this way (you may still refund by it)',
            ),
        ).toBeTruthy();
        expect(
            screen.getByText(
                'Cash: up to ₹1,520 from this bill (you may refund more)',
            ),
        ).toBeTruthy();
    });

    it('offers credit only with a customer, saying their balance goes down', async () => {
        const context = setUp({
            bill: {
                ...shirtBill,
                customer: { name: 'QA Traders' },
                refundable: { credit: 79_900 },
            },
        });
        await shirtBack(context);
        fireEvent.keyDown(window, { key: 'F9' });

        expect(
            (
                screen.getByRole('radio', {
                    name: 'To the customer’s account: up to ₹799',
                }) as HTMLInputElement
            ).checked,
        ).toBe(true);
        expect(
            screen.getByText('₹759 comes off the balance of QA Traders.'),
        ).toBeTruthy();
        expect(await violations()).toEqual([]);
    });

    it('shows the server’s refusal of the refund, and prints nothing', async () => {
        const context = setUp({
            saveAnswer: () => ({
                note: null,
                errors: {
                    refunds:
                        'This bill can be refunded ₹0 at most by Cash. Refund the rest another way, or ask someone who approves returns.',
                },
            }),
        });
        await shirtBack(context);
        fireEvent.keyDown(window, { key: 'F9' });
        await act(async () => {
            fireEvent.click(
                screen.getByRole('button', { name: 'Save and print' }),
            );
        });

        expect(
            screen.getByText(
                'This bill can be refunded ₹0 at most by Cash. Refund the rest another way, or ask someone who approves returns.',
            ),
        ).toBeTruthy();
        expect(context.print).not.toHaveBeenCalled();
    });

    it('shows a refusal of the return limit with the return, not the refund', async () => {
        const context = setUp({
            saveAnswer: () => ({
                note: null,
                errors: {
                    lines: 'This return is above your limit of ₹500. Ask someone with a higher return limit.',
                },
            }),
        });
        await shirtBack(context);
        fireEvent.keyDown(window, { key: 'F9' });
        await act(async () => {
            fireEvent.click(
                screen.getByRole('button', { name: 'Save and print' }),
            );
        });

        expect(
            screen.getByText(
                'This return is above your limit of ₹500. Ask someone with a higher return limit.',
            ),
        ).toBeTruthy();
        expect(
            screen.queryByRole('button', { name: 'Save and print' }),
        ).toBeNull();
        expect(context.print).not.toHaveBeenCalled();
    });

    it('never prints when the server can’t be reached', async () => {
        const context = setUp({
            saveAnswer: () => {
                throw new TypeError('Failed to fetch');
            },
        });
        await shirtBack(context);
        fireEvent.keyDown(window, { key: 'F9' });
        await act(async () => {
            fireEvent.click(
                screen.getByRole('button', { name: 'Save and print' }),
            );
        });

        expect(
            screen.getByText(
                /The return wasn’t saved: the server could not be reached/,
            ),
        ).toBeTruthy();
        expect(context.print).not.toHaveBeenCalled();
    });

    it('keeps the open return, and finds its bill again after a reload', async () => {
        const context = setUp({
            kept: {
                id: NOTE_ID,
                number: 'WEB1/2627/00005',
                quantities: { [SHIRT]: '1' },
            },
        });
        await act(async () => {
            await new Promise((resolve) => setTimeout(resolve, 0));
        });

        expect(context.findBill).toHaveBeenCalledWith('WEB1/2627/00005');
        expect((quantityBox('Cotton shirt L') as HTMLInputElement).value).toBe(
            '1',
        );
        expect(context.stored()).toEqual({
            id: NOTE_ID,
            number: 'WEB1/2627/00005',
            quantities: { [SHIRT]: '1' },
            exchanging: false,
            bill: null,
        });
    });

    it('asks for the bill before the refund, and goes back on its button', async () => {
        const context = setUp();
        fireEvent.keyDown(window, { key: 'F9' });

        expect(screen.getByText('Find the bill first.')).toBeTruthy();

        fireEvent.click(
            screen.getByRole('button', { name: 'Back to billing' }),
        );
        expect(context.onClose).toHaveBeenCalled();
    });
});

describe('the credit note copies', () => {
    it('print every Rule 53(1A) particular on the receipt', () => {
        render(
            <CreditNoteReceipt
                note={{
                    ...shirtNote('WEB1/R2627/0001'),
                    recipient: {
                        name: 'QA Traders',
                        address: 'Rajwada, Indore',
                        gstin: '23AAAPQ1234C1Z5',
                        state: { code: '23', name: 'Madhya Pradesh' },
                    },
                }}
                levy="SGST"
                counterName="Web 1"
                paper="58mm"
                formatDate={(date) => date}
            />,
        );
        const text = document.body.textContent ?? '';

        for (const particular of [
            'Credit note',
            'QA Stores Pvt Ltd',
            '23AAACQ1234A1Z5',
            'WEB1/R2627/0001',
            '2026-12-23',
            'WEB1/2627/00005',
            '2026-12-12',
            'QA Traders',
            '23AAAPQ1234C1Z5',
            '6205',
            'Madhya Pradesh (23)',
            'For QA Stores',
        ]) {
            expect(text).toContain(particular);
        }
    });

    it('marks a preview as unsaved, and has an A4 copy without violations', async () => {
        render(
            <CreditNotePage
                note={shirtNote('WEB1/R2627/0001')}
                levy="SGST"
                counterName="Web 1"
                size="A4"
                formatDate={(date) => date}
            />,
        );

        expect(document.body.textContent).toContain('WEB1/R2627/0001');
        expect(document.body.textContent).toContain('WEB1/2627/00005');
        expect(await violations()).toEqual([]);
        cleanup();

        render(
            <CreditNoteReceipt
                note={shirtNote()}
                levy="SGST"
                counterName="Web 1"
                paper="80mm"
                formatDate={(date) => date}
            />,
        );
        expect(document.body.textContent).toContain('Given when saved');
    });
});

describe('the return helpers', () => {
    const [line, allBack] = shirtBill.lines as [ReturnBillLine, ReturnBillLine];

    it('refuse quantities the line can’t take', () => {
        expect(quantityRefusal('', line, englishText)).toBeNull();
        expect(quantityRefusal('1', line, englishText)).toBeNull();
        expect(quantityRefusal('abc', line, englishText)).toBe(
            'Enter a quantity, such as 1 or 0.5.',
        );
        expect(quantityRefusal('0.5', line, englishText)).toBe(
            'Enter whole pcs.',
        );
        expect(
            quantityRefusal(
                '1.2345',
                {
                    ...line,
                    unit: 'kg',
                    per_unit: 'kg',
                    decimals: 3,
                    left: '2.5',
                },
                englishText,
            ),
        ).toBe('Enter at most 3 decimals.');
        expect(
            quantityRefusal(
                '1.5',
                {
                    ...line,
                    unit: 'kg',
                    per_unit: 'kg',
                    decimals: 3,
                    left: '2.5',
                },
                englishText,
            ),
        ).toBeNull();
        expect(quantityRefusal('1', allBack, englishText)).toBe(
            'All of this line has come back already.',
        );
    });

    it('send only lines with a quantity, and sort the server’s refusals', () => {
        const asked = returnLines(shirtBill, { [SHIRT]: ' 1 ', [CAP]: '0' });

        expect(asked).toEqual([{ invoice_line_id: SHIRT, quantity: '1' }]);
        expect(
            returnErrors(
                { 'lines.0.quantity': 'Too many.', lines: 'Above your limit.' },
                asked,
            ),
        ).toEqual({
            byLine: new Map([[SHIRT, ['Too many.']]]),
            general: ['Above your limit.'],
        });
    });

    it('accept only a return this screen kept', () => {
        expect(isKeptReturn({ id: NOTE_ID, number: 'X', quantities: {} })).toBe(
            true,
        );
        expect(isKeptReturn({ id: 'nope', number: 'X', quantities: {} })).toBe(
            false,
        );
        expect(
            isKeptReturn({
                id: NOTE_ID,
                number: 'X',
                quantities: { [SHIRT]: 3 },
            }),
        ).toBe(false);
        expect(isKeptReturn(null)).toBe(false);
    });
});

describe('the billing screen’s way into returns', () => {
    it('shows "Take a return" with its key, and opens it by key or button', () => {
        const onTakeReturn = vi.fn();
        render(
            <BillingScreen
                till={till}
                lookup={vi.fn()}
                preview={vi.fn(() => new Promise<PreviewAnswer>(() => {}))}
                save={vi.fn()}
                upiQr={vi.fn()}
                findCustomers={vi.fn()}
                formatDate={(date) => date}
                onTakeReturn={onTakeReturn}
            />,
        );

        const button = screen.getByRole('button', {
            name: 'Take a return',
        });
        expect(button.getAttribute('aria-keyshortcuts')).toBe('Shift+F12');
        fireEvent.click(button);
        fireEvent.keyDown(window, { key: 'F12', shiftKey: true });
        // F12 alone stays the browser's.
        fireEvent.keyDown(window, { key: 'F12' });

        expect(onTakeReturn).toHaveBeenCalledTimes(2);
    });

    it('has no way into returns without the right, and no keys while hidden', () => {
        const onTakeReturn = vi.fn();
        const { rerender } = render(
            <BillingScreen
                till={{ ...till, returns: null }}
                lookup={vi.fn()}
                preview={vi.fn(() => new Promise<PreviewAnswer>(() => {}))}
                save={vi.fn()}
                upiQr={vi.fn()}
                findCustomers={vi.fn()}
                formatDate={(date) => date}
                onTakeReturn={onTakeReturn}
            />,
        );

        expect(
            screen.queryByRole('button', { name: /Take a return/ }),
        ).toBeNull();
        fireEvent.keyDown(window, { key: 'F12', shiftKey: true });
        expect(onTakeReturn).not.toHaveBeenCalled();

        rerender(
            <BillingScreen
                till={till}
                lookup={vi.fn()}
                preview={vi.fn(() => new Promise<PreviewAnswer>(() => {}))}
                save={vi.fn()}
                upiQr={vi.fn()}
                findCustomers={vi.fn()}
                formatDate={(date) => date}
                onTakeReturn={onTakeReturn}
                active={false}
            />,
        );
        fireEvent.keyDown(window, { key: 'F12', shiftKey: true });
        expect(onTakeReturn).not.toHaveBeenCalled();
    });
});
