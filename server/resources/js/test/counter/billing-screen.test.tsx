import { BillingScreen, PAGE_STYLES, ReprintRefusal } from '@local-pos/ui';
import type {
    BillKeeper,
    CounterCustomer,
    CreditStanding,
    CounterLookup,
    CounterMatch,
    CustomerLookup,
    NewCustomer,
    NewCustomerAnswer,
    KeptBill,
    PreviewAnswer,
    PreviewBill,
    PreviewRequest,
    ReceiptPrinter,
    RecordReprint,
    SaveAnswer,
    SaveRequest,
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
 * The web counter's billing screen (ADR 0035), from the keyboard and a
 * scanner only: a scanned line shows at once, the totals say "Updating…"
 * until the answer for the latest change arrives, and a late answer for an
 * older change is ignored.
 */

afterEach(() => {
    cleanup();
});

const till: Till = {
    id: 'c-1',
    name: 'Web 1',
    code: 'W1',
    branch: 'Pune',
    payment_modes: ['cash', 'upi'],
    max_discount_basis_points: 500,
    paper: '80mm',
    registered: true,
    receipt: {
        name: 'Asha Stores',
        legal_name: 'Asha Stores Private Limited',
        gstin: '27AAACA1234A1Z5',
        address: '12 MG Road, Pune 411001',
        state_code: '27',
        state_name: 'Maharashtra',
        intra_state_levy: 'SGST',
        signatory: '',
    },
    upi_id: '',
    buyer_details_from_paise: 5_000_000,
    states: [
        { code: '24', name: 'Gujarat' },
        { code: '27', name: 'Maharashtra' },
    ],
    today: '2026-12-10',
    returns: null,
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

/** A registered customer, as the picker finds them. */
const trader: CounterCustomer = {
    id: '01940000-0000-7000-8000-0000000000c1',
    name: 'Patel Traders',
    gstin: '27AAAPP1234C1Z5',
    phone: '98xxxxxx21',
    state: { code: '27', name: 'Maharashtra' },
};

const shampoo: CounterMatch = {
    variant_id: 'v-1',
    name: 'Herbal shampoo',
    sku: null,
    unit: 'pcs',
    per_unit: 'pc',
    decimals: 0,
    pack_id: null,
    packs: [],
};

const paste: CounterMatch = {
    ...shampoo,
    variant_id: 'v-2',
    name: 'Mint toothpaste',
    sku: 'PASTE-1',
};

function billFor(
    request: PreviewRequest,
    totalPaise: number,
    more: Partial<PreviewBill['totals']> = {},
    buyer: PreviewBill['buyer'] = null,
): PreviewBill {
    return {
        date: '2026-12-10',
        buyer,
        document_kind: 'tax_invoice',
        place_of_supply: { code: '27', name: 'Maharashtra' },
        inter_state: false,
        prices_include_tax: true,
        lines: request.lines.map((line) => ({
            variant_id: line.variant_id,
            name:
                line.variant_id === 'v-1'
                    ? 'Herbal shampoo'
                    : 'Mint toothpaste',
            hsn: '3305',
            uqc: 'PCS',
            unit: 'pcs',
            per_unit: 'pc',
            quantity: line.quantity,
            tax_kind: 'taxable',
            price_paise: 10_000,
            gross_paise: totalPaise,
            discount_paise: 0,
            taxable_paise: totalPaise - 3_050,
            rate: '18',
            cess_rate: '0',
            tax_paise: 3_050,
            total_paise: totalPaise,
        })),
        tax_summary: [
            {
                rate: '18',
                cess_rate: '0',
                tax_kind: 'taxable',
                taxable_paise: totalPaise - 3_050,
                cgst_paise: 1_525,
                sgst_paise: 1_525,
                igst_paise: 0,
                cess_paise: 0,
            },
        ],
        totals: {
            gross_paise: totalPaise,
            discount_paise: 0,
            taxable_paise: totalPaise - 3_050,
            exempt_paise: 0,
            nil_rated_paise: 0,
            non_gst_paise: 0,
            cgst_paise: 1_525,
            sgst_paise: 1_525,
            igst_paise: 0,
            cess_paise: 0,
            round_off_paise: 0,
            total_paise: totalPaise,
            ...more,
        },
    };
}

/** A preview whose answers the test releases, one request at a time. */
function heldPreview() {
    const calls: {
        request: PreviewRequest;
        answer: (
            answer: Omit<PreviewAnswer, 'seq'> & { seq?: number },
        ) => Promise<void>;
    }[] = [];

    const preview = vi.fn(
        (request: PreviewRequest) =>
            new Promise<PreviewAnswer>((resolve) => {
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

    return { preview, calls };
}

/** A saved invoice for the bill asked for, numbered W1/2627/0001. */
function savedFor(request: SaveRequest, totalPaise: number): SaveAnswer {
    return {
        invoice: {
            id: request.id,
            number: 'W1/2627/0001',
            bill: billFor({ seq: 0, ...request }, totalPaise),
            payments: request.payments,
        },
        errors: null,
    };
}

/** A keeper in memory, standing in for the tab's session storage. */
function memoryKeeper(start: KeptBill | null = null) {
    const box: { bill: KeptBill | null } = { bill: start };
    const keeper: BillKeeper = {
        load: () => box.bill,
        keep: (bill) => {
            box.bill = bill;
        },
        clear: () => {
            box.bill = null;
        },
    };

    return { box, keeper };
}

function setUp(
    lookupAnswer: CounterLookup = { exact: true, matches: [shampoo] },
    options: {
        till?: Till;
        save?: (request: SaveRequest) => Promise<SaveAnswer>;
        keeper?: BillKeeper;
        customers?: CustomerLookup;
        recordReprint?: RecordReprint;
        printing?: boolean;
        /** What the QR maker answers; 'none' passes no QR maker at all. */
        qr?: string | null | 'none';
        /** What a customer may have on credit (the counter app, A8-2). */
        creditOf?: (partyId: string) => Promise<CreditStanding | null>;
        receiptPrinter?: ReceiptPrinter;
        /** Adding customers at billing (the counter app, A8-1). */
        addCustomer?: (customer: NewCustomer) => Promise<NewCustomerAnswer>;
    } = {},
) {
    const lookup = vi.fn(async (): Promise<CounterLookup> => lookupAnswer);
    const held = heldPreview();
    const save = vi.fn(
        options.save ??
            (async (request: SaveRequest) => savedFor(request, 10_000)),
    );
    const upiQr = vi.fn(async (): Promise<string | null> =>
        options.qr === undefined || options.qr === 'none'
            ? 'data:image/svg+xml;base64,PHN2Zy8+'
            : options.qr,
    );
    const print = vi.fn();
    const findCustomers = vi.fn(
        async (): Promise<CustomerLookup> =>
            options.customers ?? { customers: [trader], error: null },
    );
    // Each reprint is the next print, at the server's time.
    let prints = 1;
    const recordReprint = vi.fn<RecordReprint>(
        options.recordReprint ??
            (async () => {
                prints += 1;

                return { printed: '25 Dec 2026, 7:07 pm', prints };
            }),
    );

    render(
        <BillingScreen
            till={options.till ?? till}
            lookup={lookup}
            preview={held.preview}
            save={save}
            upiQr={options.qr === 'none' ? undefined : upiQr}
            findCustomers={findCustomers}
            keeper={options.keeper}
            print={print}
            recordReprint={recordReprint}
            formatDate={(date) => `on ${date}`}
            printing={options.printing}
            creditOf={options.creditOf}
            receiptPrinter={options.receiptPrinter}
            addCustomer={options.addCustomer}
        />,
    );

    return {
        lookup,
        save,
        upiQr,
        findCustomers,
        print,
        recordReprint,
        ...held,
        scan: screen.getByRole('combobox'),
    };
}

/**
 * The counter app's receipt printer (A5-2): each start is numbered, and
 * each print answers in turn from `answers`, a refusal thrown, anything
 * else printing as the next print.
 */
function pcPrinter(answers: (ReprintRefusal | undefined)[] = []) {
    let started = 0;
    let prints = 0;
    const begin = vi.fn<ReceiptPrinter['begin']>(async (purpose) => {
        started += 1;

        return `t-${purpose}-${started}`;
    });
    const print = vi.fn<ReceiptPrinter['print']>(async () => {
        const answer = answers.shift();

        if (answer !== undefined) {
            throw answer;
        }
        prints += 1;

        return {
            prints,
            printed: '29 Dec 2026, 10:01 am',
            drawer: prints === 1,
        };
    });

    return { begin, print };
}

/** The page styles the screen has put in the document. */
function pageStyles(): string {
    return Array.from(document.querySelectorAll('style'))
        .map((style) => style.textContent ?? '')
        .join('\n');
}

/** Scans one shampoo, lets its ₹100 bill arrive, and opens the payment. */
async function readyToPay(context: ReturnType<typeof setUp>) {
    await scan(context.scan, '8901234567890');
    await context.calls[0]?.answer({
        bill: billFor(context.calls[0].request, 10_000),
        errors: null,
    });
    fireEvent.keyDown(context.scan, { key: 'F9' });
}

/** Scans a line, chooses Patel Traders and opens the payment panel. */
async function chooseTraderAndPay(context: ReturnType<typeof setUp>) {
    await scan(context.scan, '8901234567890');
    fireEvent.click(screen.getByRole('button', { name: 'Choose a customer' }));
    fireEvent.change(screen.getByLabelText('Phone number or GSTIN'), {
        target: { value: '98123 45621' },
    });
    await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Find' }));
    });
    fireEvent.click(screen.getByRole('button', { name: /Patel Traders/ }));
    const latest = context.calls.at(-1);
    await latest?.answer({
        bill: billFor(latest.request, 10_000),
        errors: null,
    });
    await act(async () => {
        fireEvent.keyDown(context.scan, { key: 'F9' });
    });
}

async function saveAndPrint() {
    await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Save and print' }));
    });
}

async function scan(box: HTMLElement, text: string) {
    fireEvent.change(box, { target: { value: text } });
    await act(async () => {
        fireEvent.submit(box.closest('form') as HTMLFormElement);
    });
}

function total(): HTMLElement {
    return screen.getByRole('heading', { name: 'Bill total' })
        .nextElementSibling as HTMLElement;
}

describe('BillingScreen', () => {
    it('shows a scanned line at once, and the totals once the server answers', async () => {
        const { lookup, calls, scan: box } = setUp();

        expect(document.activeElement).toBe(box);
        await scan(box, '8901234567890');

        expect(lookup).toHaveBeenCalledWith('8901234567890');
        const lines = screen.getByRole('listbox', {
            name: 'Lines of the bill',
        });
        expect(within(lines).getByText('Herbal shampoo')).toBeTruthy();
        expect(total().textContent).toBe('Updating…');

        expect(calls).toHaveLength(1);
        expect(calls[0]?.request.lines[0]).toEqual({
            variant_id: 'v-1',
            quantity: '1',
            pack_id: null,
            discount_basis_points: null,
            discount_paise: null,
        });
        await calls[0]?.answer({
            bill: billFor(calls[0].request, 10_000),
            errors: null,
        });

        expect(total().textContent).toBe('₹100');
        expect(
            box.getAttribute('value') ?? (box as HTMLInputElement).value,
        ).toBe('');
    });

    it('adds the quantity typed before a scan, and adds a second scan to the same line', async () => {
        const { lookup, calls, scan: box } = setUp();

        await scan(box, '3*8901234567890');
        expect(lookup).toHaveBeenCalledWith('8901234567890');
        expect(calls[0]?.request.lines[0]?.quantity).toBe('3');

        await scan(box, '8901234567890');
        expect(calls[1]?.request.lines).toHaveLength(1);
        expect(calls[1]?.request.lines[0]?.quantity).toBe('4');
    });

    it('ignores an answer that arrives after a newer change', async () => {
        const { calls, scan: box } = setUp();

        await scan(box, '8901234567890');
        await scan(box, '8901234567890');
        expect(calls).toHaveLength(2);

        await calls[1]?.answer({
            bill: billFor(calls[1].request, 20_000),
            errors: null,
        });
        expect(total().textContent).toBe('₹200');

        // The first change's answer, late: the screen keeps the newer one.
        await calls[0]?.answer({
            bill: billFor(calls[0].request, 10_000),
            errors: null,
        });
        expect(total().textContent).toBe('₹200');
    });

    it('lists name matches to choose from with the arrow keys and Enter', async () => {
        const { calls, scan: box } = setUp({
            exact: false,
            matches: [shampoo, paste],
        });

        await scan(box, 'm');
        const options = within(
            screen.getByRole('listbox', { name: 'Matches' }),
        ).getAllByRole('option');
        expect(options).toHaveLength(2);
        expect(box.getAttribute('aria-expanded')).toBe('true');
        expect(screen.getByRole('status').textContent).toContain('2 matches');

        fireEvent.keyDown(box, { key: 'ArrowDown' });
        expect(box.getAttribute('aria-activedescendant')).toBe(options[1]?.id);
        await act(async () => {
            fireEvent.submit(box.closest('form') as HTMLFormElement);
        });

        expect(calls[0]?.request.lines[0]?.variant_id).toBe('v-2');
    });

    it('removes a line with Delete only in the list of lines, after asking', async () => {
        const { calls, scan: box } = setUp();
        await scan(box, '8901234567890');

        fireEvent.keyDown(box, { key: 'Delete' });
        expect(screen.queryByRole('heading', { name: /Remove/ })).toBeNull();

        const lines = screen.getByRole('listbox', {
            name: 'Lines of the bill',
        });
        lines.focus();
        fireEvent.keyDown(lines, { key: 'Delete' });
        expect(
            screen.getByRole('heading', {
                name: 'Remove Herbal shampoo from the bill?',
            }),
        ).toBeTruthy();

        await act(async () => {
            fireEvent.click(screen.getByRole('button', { name: 'Remove' }));
        });

        expect(
            screen.getByText('No items yet. Scan the first one.'),
        ).toBeTruthy();
        expect(calls).toHaveLength(1);
        expect(document.activeElement).toBe(box);
    });

    it('clears an open bill with its customer after asking, by its button or Shift+Delete in the list or an empty scan box', async () => {
        const context = setUp();
        await scan(context.scan, '8901234567890');
        await context.calls[0]?.answer({
            bill: billFor(context.calls[0].request, 10_000),
            errors: null,
        });
        fireEvent.click(
            screen.getByRole('button', { name: 'Choose a customer' }),
        );
        fireEvent.change(screen.getByLabelText('Phone number or GSTIN'), {
            target: { value: '98123 45621' },
        });
        await act(async () => {
            fireEvent.click(screen.getByRole('button', { name: 'Find' }));
        });
        fireEvent.click(screen.getByRole('button', { name: /Patel Traders/ }));
        // Its own name, apart from a line's "Remove".
        expect(
            screen.getByRole('button', { name: 'Remove the customer' }),
        ).toBeTruthy();

        // With text in the scan box, Shift+Delete is the browser's (cut).
        fireEvent.change(context.scan, { target: { value: 'sham' } });
        fireEvent.keyDown(context.scan, { key: 'Delete', shiftKey: true });
        expect(
            screen.queryByRole('heading', { name: 'Clear this bill?' }),
        ).toBeNull();
        // Empty, as right after a scan, it asks to clear the bill.
        fireEvent.change(context.scan, { target: { value: '' } });
        fireEvent.keyDown(context.scan, { key: 'Delete', shiftKey: true });
        expect(
            screen.getByRole('heading', { name: 'Clear this bill?' }),
        ).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: 'Keep it' }));
        expect(screen.getByText('Herbal shampoo')).toBeTruthy();

        const lines = screen.getByRole('listbox', {
            name: 'Lines of the bill',
        });
        lines.focus();
        fireEvent.keyDown(lines, { key: 'Delete', shiftKey: true });
        expect(
            screen.getByRole('heading', { name: 'Clear this bill?' }),
        ).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: 'Keep it' }));
        expect(screen.getByText('Herbal shampoo')).toBeTruthy();

        fireEvent.click(screen.getByRole('button', { name: 'Clear the bill' }));
        // The confirm button has its own name, apart from the one that opened it.
        expect(
            screen.getAllByRole('button', { name: 'Clear the bill' }),
        ).toHaveLength(1);
        await act(async () => {
            fireEvent.click(
                within(
                    screen
                        .getByRole('heading', { name: 'Clear this bill?' })
                        .closest('section') as HTMLElement,
                ).getByRole('button', { name: 'Yes, clear the bill' }),
            );
        });

        expect(
            screen.getByText('No items yet. Scan the first one.'),
        ).toBeTruthy();
        expect(screen.getByText('Walk-in customer')).toBeTruthy();
        expect(screen.getByText('The bill was cleared.')).toBeTruthy();
        expect(
            screen.queryByRole('button', { name: 'Clear the bill' }),
        ).toBeNull();
        expect(document.activeElement).toBe(context.scan);

        // The next bill is a new one, with a new UUID.
        await scan(context.scan, '8901234567890');
        const latest = context.calls.at(-1);
        await latest?.answer({
            bill: billFor(latest.request, 10_000),
            errors: null,
        });
        fireEvent.keyDown(context.scan, { key: 'F9' });
        await saveAndPrint();
        expect(context.save).toHaveBeenCalledTimes(1);
        expect(context.save.mock.calls[0]?.[0].party_id).toBeNull();
    });

    it('says customers are added in the back office when the search finds no one at the web counter', async () => {
        setUp(undefined, { customers: { customers: [], error: null } });
        fireEvent.click(
            screen.getByRole('button', { name: 'Choose a customer' }),
        );
        fireEvent.change(screen.getByLabelText('Phone number or GSTIN'), {
            target: { value: '98220 12345' },
        });
        await act(async () => {
            fireEvent.click(screen.getByRole('button', { name: 'Find' }));
        });

        expect(
            screen.getByText(
                'No customer has this phone number or GSTIN. Customers are added in the back office.',
            ),
        ).toBeTruthy();
        expect(
            screen.queryByRole('button', { name: 'Add a new customer' }),
        ).toBeNull();
    });

    it('adds a customer the search found no one by in the counter app, under one UUID however often it is tried, and bills them', async () => {
        const sunita: CounterCustomer = {
            id: '01940000-0000-7000-8000-0000000000d1',
            name: 'Sunita Rao',
            gstin: null,
            phone: '98xxxxxx45',
            state: { code: '27', name: 'Maharashtra' },
            has_address: false,
        };
        const addCustomer = vi
            .fn<(customer: NewCustomer) => Promise<NewCustomerAnswer>>()
            .mockResolvedValueOnce({
                customer: null,
                errors: { customer: 'Could not be saved here.' },
            })
            .mockResolvedValueOnce({ customer: sunita, errors: {} });
        const context = setUp(undefined, {
            customers: { customers: [], error: null },
            addCustomer,
        });
        await scan(context.scan, '8901234567890');
        await context.calls[0]?.answer({
            bill: billFor(context.calls[0].request, 10_000),
            errors: null,
        });
        fireEvent.click(
            screen.getByRole('button', { name: 'Choose a customer' }),
        );
        fireEvent.change(screen.getByLabelText('Phone number or GSTIN'), {
            target: { value: '98220 12345' },
        });
        await act(async () => {
            fireEvent.click(screen.getByRole('button', { name: 'Find' }));
        });

        expect(
            screen.getByText('No customer has this phone number or GSTIN.'),
        ).toBeTruthy();
        const offer = screen.getByRole('button', {
            name: 'Add a new customer',
        });
        expect(document.activeElement).toBe(offer);
        fireEvent.click(offer);

        expect(
            screen.getByRole('heading', { name: 'Add a new customer' }),
        ).toBeTruthy();
        expect(screen.getByText('Phone: 98220 12345')).toBeTruthy();
        const name = screen.getByLabelText('Customer’s name');
        expect(document.activeElement).toBe(name);

        // A name is needed, said under the field, before anything is asked.
        await act(async () => {
            fireEvent.click(
                screen.getByRole('button', { name: 'Add and choose' }),
            );
        });
        expect(screen.getByText('Type the customer’s name.')).toBeTruthy();
        expect(addCustomer).not.toHaveBeenCalled();

        fireEvent.change(name, { target: { value: ' Sunita Rao ' } });
        await act(async () => {
            fireEvent.click(
                screen.getByRole('button', { name: 'Add and choose' }),
            );
        });
        expect(screen.getByText('Could not be saved here.')).toBeTruthy();
        await act(async () => {
            fireEvent.click(
                screen.getByRole('button', { name: 'Add and choose' }),
            );
        });

        expect(addCustomer).toHaveBeenCalledTimes(2);
        const [first, second] = addCustomer.mock.calls.map((call) => call[0]);
        expect(first).toEqual({
            id: first?.id,
            name: 'Sunita Rao',
            text: '98220 12345',
        });
        expect(second?.id).toBe(first?.id);

        // Chosen at once: the bill is worked out again for them, and the
        // card shows the phone as the picker does (masked).
        expect(screen.getByText('Sunita Rao')).toBeTruthy();
        expect(screen.getByText('Phone: 98xxxxxx45')).toBeTruthy();
        expect(context.calls.at(-1)?.request.party_id).toBe(sunita.id);
        expect(document.activeElement).toBe(context.scan);
    });

    it('says Credit isn’t turned on when a customer is chosen at a counter without it', async () => {
        const context = setUp();
        await scan(context.scan, '8901234567890');
        fireEvent.click(
            screen.getByRole('button', { name: 'Choose a customer' }),
        );
        fireEvent.change(screen.getByLabelText('Phone number or GSTIN'), {
            target: { value: '98123 45621' },
        });
        await act(async () => {
            fireEvent.click(screen.getByRole('button', { name: 'Find' }));
        });
        fireEvent.click(screen.getByRole('button', { name: /Patel Traders/ }));
        const latest = context.calls.at(-1);
        await latest?.answer({
            bill: billFor(latest.request, 10_000),
            errors: null,
        });
        fireEvent.keyDown(context.scan, { key: 'F9' });

        expect(
            screen.queryByRole('radio', { name: 'Credit (pay later)' }),
        ).toBeNull();
        expect(
            screen.getByText('Credit isn’t turned on for this counter.'),
        ).toBeTruthy();
    });

    it('offers credit within what is left, refuses above it, and takes a split (the counter app)', async () => {
        const creditOf = vi.fn(async (): Promise<CreditStanding | null> => ({
            kind: 'limited',
            limit_paise: 100_000,
            left_paise: 9_900,
            as_of_shown: '31 Dec 2026, 1:47 pm',
        }));
        const context = setUp(undefined, {
            till: { ...till, payment_modes: ['cash', 'upi', 'credit'] },
            creditOf,
        });
        await chooseTraderAndPay(context);

        expect(creditOf).toHaveBeenCalledWith(trader.id);
        expect(
            screen.getByText(
                'Credit left: ₹99 of ₹1,000 (as of 31 Dec 2026, 1:47 pm).',
            ),
        ).toBeTruthy();
        fireEvent.click(
            screen.getByRole('radio', { name: 'Credit (pay later)' }),
        );
        await saveAndPrint();
        expect(
            screen.getByText(
                'This bill takes Patel Traders over their credit limit of ₹1,000: ₹99 is left. Take the rest by another mode.',
            ),
        ).toBeTruthy();
        expect(context.save).not.toHaveBeenCalled();

        // What is left on credit, the rest in cash.
        fireEvent.click(
            screen.getByRole('checkbox', {
                name: 'Split between payment modes',
            }),
        );
        fireEvent.change(screen.getByLabelText('Credit (pay later) (₹)'), {
            target: { value: '99' },
        });
        fireEvent.change(screen.getByLabelText('Cash (₹)'), {
            target: { value: '1' },
        });
        await saveAndPrint();
        expect(context.save.mock.calls[0]?.[0].payments).toEqual([
            { mode: 'cash', amount_paise: 100, tendered_paise: null },
            { mode: 'credit', amount_paise: 9_900, tendered_paise: null },
        ]);
    });

    it('says why a customer gets no credit: no limit set yet, or no balance on the PC yet (the counter app)', async () => {
        let standing: CreditStanding | null = { kind: 'needs_limit' };
        const context = setUp(undefined, {
            till: { ...till, payment_modes: ['cash', 'upi', 'credit'] },
            creditOf: async () => standing,
        });
        await chooseTraderAndPay(context);

        expect(
            screen.queryByRole('radio', { name: 'Credit (pay later)' }),
        ).toBeNull();
        expect(
            screen.getByText(
                'Credit needs a credit limit set in the back office. Take cash, UPI or card.',
            ),
        ).toBeTruthy();

        fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));
        standing = { kind: 'unknown' };
        await act(async () => {
            fireEvent.keyDown(context.scan, { key: 'F9' });
        });
        expect(
            screen.getByText(
                'This customer’s credit hasn’t reached this PC yet. Connect to the internet and wait for the items to update, or take cash, UPI or card.',
            ),
        ).toBeTruthy();

        // No limit: credit with no check, nothing about what is left.
        fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));
        standing = { kind: 'open' };
        await act(async () => {
            fireEvent.keyDown(context.scan, { key: 'F9' });
        });
        expect(
            screen.getByRole('radio', { name: 'Credit (pay later)' }),
        ).toBeTruthy();
        expect(screen.queryByText(/^Credit left/)).toBeNull();
    });

    it('changes the quantity with F4 and closes a panel with Esc', async () => {
        const { calls, scan: box } = setUp();
        await scan(box, '8901234567890');

        fireEvent.keyDown(box, { key: 'F4' });
        const quantity = screen.getByLabelText('Quantity in pcs');
        expect(document.activeElement).toBe(quantity);
        fireEvent.change(quantity, { target: { value: '5' } });
        await act(async () => {
            fireEvent.submit(quantity.closest('form') as HTMLFormElement);
        });
        expect(calls.at(-1)?.request.lines[0]?.quantity).toBe('5');

        fireEvent.keyDown(box, { key: 'F8', shiftKey: true });
        expect(
            screen.getByRole('heading', { name: 'Discount on the bill' }),
        ).toBeTruthy();
        fireEvent.keyDown(screen.getByLabelText('Discount'), { key: 'Escape' });
        expect(
            screen.queryByRole('heading', { name: 'Discount on the bill' }),
        ).toBeNull();
        expect(document.activeElement).toBe(box);
    });

    it('shows a refusal by its line', async () => {
        const { calls, scan: box } = setUp();
        await scan(box, '8901234567890');

        await calls[0]?.answer({
            bill: null,
            errors: {
                'lines.0.discount':
                    'The discounts on this line come to 10%, above your limit of 5%.',
            },
        });

        const line = within(
            screen.getByRole('listbox', { name: 'Lines of the bill' }),
        ).getByRole('option');
        expect(line.textContent).toContain('above your limit of 5%');
        // A line never worked out shows its reason, not "updating…".
        expect(line.textContent).not.toContain('updating…');
        expect(
            screen.getByText('1 line needs attention: see it in the list.'),
        ).toBeTruthy();
    });

    it('takes the payment with F9, saves the bill and prints its receipt with the Rule 46 particulars', async () => {
        const context = setUp();
        await readyToPay(context);

        expect(document.activeElement).toBe(
            screen.getByRole('radio', { name: 'Cash' }),
        );
        fireEvent.change(
            screen.getByLabelText('Cash received (₹), if not exact'),
            { target: { value: '500' } },
        );
        expect(screen.getByText('Change to give: ₹400')).toBeTruthy();
        await saveAndPrint();

        const asked = context.save.mock.calls[0]?.[0];
        expect(asked?.id).toMatch(
            /^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/,
        );
        expect(asked?.lines).toEqual([
            {
                variant_id: 'v-1',
                quantity: '1',
                pack_id: null,
                discount_basis_points: null,
                discount_paise: null,
            },
        ]);
        expect(asked?.payments).toEqual([
            { mode: 'cash', amount_paise: 10_000, tendered_paise: 50_000 },
        ]);

        const receipt = screen.getByRole('article', { name: 'Receipt' });
        for (const particular of [
            'Tax invoice',
            'Asha Stores Private Limited',
            '12 MG Road, Pune 411001',
            'GSTIN: 27AAACA1234A1Z5',
            'W1/2627/0001',
            'HSN 3305',
            'Paid by Cash',
            'Received',
            'Authorised signatory',
            // Printed when saved, a tax invoice is the original (Rule 48, ADR 0043).
            'Original for recipient',
        ]) {
            expect(receipt.textContent).toContain(particular);
        }
        expect(receipt.textContent).not.toContain('Preview only');
        expect(receipt.textContent).not.toContain('Reprint');
        expect(screen.getByText('Saved: W1/2627/0001')).toBeTruthy();
        expect(context.print).toHaveBeenCalledTimes(1);

        // The bill is cleared for the next customer, and focus waits on
        // "New bill" (A1b-1).
        expect(
            screen.queryByRole('button', { name: /Herbal shampoo/ }),
        ).toBeNull();
        expect(document.activeElement).toBe(
            screen.getByRole('button', { name: 'New bill' }),
        );
        fireEvent.click(screen.getByRole('button', { name: 'New bill' }));
        expect(screen.queryByRole('article')).toBeNull();
        expect(document.activeElement).toBe(context.scan);
    });

    it('saves without printing where printing hasn’t come yet (the counter app, A5-1)', async () => {
        const context = setUp(undefined, { printing: false });
        await readyToPay(context);

        expect(
            screen.queryByRole('button', { name: 'Save and print' }),
        ).toBeNull();
        await act(async () => {
            fireEvent.click(screen.getByRole('button', { name: 'Save' }));
        });

        expect(context.save).toHaveBeenCalledTimes(1);
        expect(context.print).not.toHaveBeenCalled();
        expect(screen.getByText('Saved: W1/2627/0001')).toBeTruthy();
        expect(
            screen.getByText(
                'Saved on this PC. Printing comes with the next update of the counter app.',
            ),
        ).toBeTruthy();
        for (const name of [
            'Print the bill',
            'Print again',
            'Print an A4 copy',
            'Print an A5 copy',
        ]) {
            expect(screen.queryByRole('button', { name })).toBeNull();
        }
        expect(document.activeElement).toBe(
            screen.getByRole('button', { name: 'New bill' }),
        );
    });

    it('asks a registered customer’s address on the bill when none is on file (Rule 46)', async () => {
        const context = setUp(undefined, {
            printing: false,
            customers: {
                customers: [{ ...trader, has_address: false }],
                error: null,
            },
        });
        await scan(context.scan, '8901234567890');
        await context.calls[0]?.answer({
            bill: billFor(context.calls[0].request, 10_000),
            errors: null,
        });
        fireEvent.click(
            screen.getByRole('button', { name: 'Choose a customer' }),
        );
        fireEvent.change(screen.getByLabelText('Phone number or GSTIN'), {
            target: { value: '98123 45621' },
        });
        await act(async () => {
            fireEvent.click(screen.getByRole('button', { name: 'Find' }));
        });
        fireEvent.click(screen.getByRole('button', { name: /Patel Traders/ }));
        const again = context.calls.at(-1);
        await again?.answer({
            bill: billFor(again.request, 10_000),
            errors: null,
        });
        fireEvent.keyDown(context.scan, { key: 'F9' });

        expect(
            screen.getByRole('group', { name: 'Buyer’s details' }).textContent,
        ).toContain('no address in Customers');
        // The state comes from the GSTIN: none is chosen.
        expect(screen.queryByLabelText('Buyer’s state')).toBeNull();
        expect(screen.queryByLabelText('Buyer’s name')).toBeNull();
        fireEvent.change(screen.getByLabelText('Buyer’s address'), {
            target: { value: '5 Ring Road, Pune' },
        });
        await act(async () => {
            fireEvent.click(screen.getByRole('button', { name: 'Save' }));
        });

        expect(context.save.mock.calls[0]?.[0].buyer).toEqual({
            name: '',
            address: '5 Ring Road, Pune',
            delivery_address: '',
            state_code: '',
        });
    });

    it('asks no address of a registered customer with one on file', async () => {
        const context = setUp(undefined, {
            customers: {
                customers: [{ ...trader, has_address: true }],
                error: null,
            },
        });
        await scan(context.scan, '8901234567890');
        await context.calls[0]?.answer({
            bill: billFor(context.calls[0].request, 10_000),
            errors: null,
        });
        fireEvent.click(
            screen.getByRole('button', { name: 'Choose a customer' }),
        );
        fireEvent.change(screen.getByLabelText('Phone number or GSTIN'), {
            target: { value: '98123 45621' },
        });
        await act(async () => {
            fireEvent.click(screen.getByRole('button', { name: 'Find' }));
        });
        fireEvent.click(screen.getByRole('button', { name: /Patel Traders/ }));
        const again = context.calls.at(-1);
        await again?.answer({
            bill: billFor(again.request, 10_000),
            errors: null,
        });
        fireEvent.keyDown(context.scan, { key: 'F9' });

        expect(
            screen.queryByRole('group', { name: 'Buyer’s details' }),
        ).toBeNull();
    });

    it('asks before printing again, with the print count, and prints a recorded copy marked DUPLICATE / REPRINT', async () => {
        const context = setUp();
        await readyToPay(context);
        await saveAndPrint();
        expect(context.print).toHaveBeenCalledTimes(1);

        const again = screen.getByRole('button', { name: 'Print again' });
        fireEvent.click(again);
        const ask = screen.getByRole('alertdialog', { name: 'Print again?' });
        expect(ask.textContent).toContain('This bill has printed 1 time.');
        // A stray Enter prints nothing: focus starts on Cancel.
        expect(document.activeElement).toBe(
            within(ask).getByRole('button', { name: 'Cancel' }),
        );
        // "Nothing came out" is the counter app's alone (A5-2).
        expect(
            within(ask).queryByRole('button', {
                name: 'Nothing came out: print again',
            }),
        ).toBeNull();

        // Escape asks nothing more and records nothing.
        fireEvent.keyDown(ask, { key: 'Escape' });
        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(context.recordReprint).not.toHaveBeenCalled();
        expect(context.print).toHaveBeenCalledTimes(1);

        fireEvent.click(again);
        await act(async () => {
            fireEvent.click(
                screen.getByRole('button', { name: 'Yes, print again' }),
            );
        });

        expect(context.recordReprint).toHaveBeenCalledWith({
            document: 'invoice',
            id: context.save.mock.calls[0]?.[0].id,
        });
        expect(context.print).toHaveBeenCalledTimes(2);
        const receipt = screen.getByRole('article', { name: 'Receipt' });
        expect(receipt.textContent).toContain('Copy');
        expect(receipt.textContent).toContain(
            'DUPLICATE / REPRINT · printed 25 Dec 2026, 7:07 pm',
        );
        expect(receipt.textContent).not.toContain('Original for recipient');
        expect(screen.queryByRole('alertdialog')).toBeNull();

        // The next ask counts the reprint too.
        fireEvent.click(again);
        expect(screen.getByRole('alertdialog').textContent).toContain(
            'This bill has printed 2 times.',
        );
        const result = await axe.run(document.body, {
            rules: {
                region: { enabled: false },
                'color-contrast': { enabled: false },
            },
        });
        expect(result.violations.map((violation) => violation.id)).toEqual([]);
    });

    it('prints on the counter app’s receipt printer once saved, never through the browser (A5-2)', async () => {
        const printer = pcPrinter();
        const context = setUp(undefined, { receiptPrinter: printer });
        await readyToPay(context);
        await saveAndPrint();

        const id = context.save.mock.calls[0]?.[0].id;
        // Started with the Save click, before the bill was saved.
        expect(printer.begin).toHaveBeenCalledWith('print', id);
        expect(printer.begin.mock.invocationCallOrder[0]).toBeLessThan(
            context.save.mock.invocationCallOrder[0] ?? 0,
        );
        expect(printer.print).toHaveBeenCalledWith({
            token: 't-print-1',
            purpose: 'print',
            billId: id,
            format: 'receipt',
            nothingCameOut: false,
        });
        expect(context.print).not.toHaveBeenCalled();
        expect(screen.queryByText('Printing…')).toBeNull();
        expect(
            screen.getByRole('button', { name: 'Print again' }),
        ).toBeTruthy();
        expect(document.activeElement).toBe(
            screen.getByRole('button', { name: 'New bill' }),
        );
    });

    it('says why the receipt didn’t print, and that the drawer didn’t open, then prints it when asked', async () => {
        const printer = pcPrinter([
            new ReprintRefusal(
                'The receipt printer is out of paper. Load a roll, then print again.',
                'paper_out',
            ),
        ]);
        const context = setUp(undefined, { receiptPrinter: printer });
        await readyToPay(context);
        await saveAndPrint();

        expect(
            screen.getByText(
                'The receipt printer is out of paper. Load a roll, then print again.',
            ),
        ).toBeTruthy();
        expect(screen.getByText('The drawer didn’t open either.')).toBeTruthy();
        expect(
            screen.queryByRole('button', { name: 'Print again' }),
        ).toBeNull();

        await act(async () => {
            fireEvent.click(
                screen.getByRole('button', { name: 'Print the bill' }),
            );
        });
        expect(printer.print).toHaveBeenCalledTimes(2);
        expect(printer.print.mock.calls[1]?.[0]).toMatchObject({
            token: 't-print-2',
            purpose: 'print',
            format: 'receipt',
        });
        expect(screen.queryByText('The drawer didn’t open either.')).toBeNull();
        expect(
            screen.getByRole('button', { name: 'Print again' }),
        ).toBeTruthy();
        expect(context.print).not.toHaveBeenCalled();
    });

    it('reprints on the PC after asking, recording that nothing came out, and asks before a later A4 copy', async () => {
        const printer = pcPrinter();
        const context = setUp(undefined, { receiptPrinter: printer });
        await readyToPay(context);
        await saveAndPrint();
        const id = context.save.mock.calls[0]?.[0].id;

        fireEvent.click(screen.getByRole('button', { name: 'Print again' }));
        // The reprint starts as its question opens.
        expect(printer.begin).toHaveBeenLastCalledWith('reprint', id);
        const ask = screen.getByRole('alertdialog', { name: 'Print again?' });
        expect(ask.textContent).toContain('This bill has printed 1 time.');
        await act(async () => {
            fireEvent.click(
                within(ask).getByRole('button', {
                    name: 'Nothing came out: print again',
                }),
            );
        });
        expect(printer.print).toHaveBeenLastCalledWith({
            token: 't-reprint-2',
            purpose: 'reprint',
            billId: id,
            format: 'receipt',
            nothingCameOut: true,
        });
        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(context.print).not.toHaveBeenCalled();
        // It printed, and the screen says so.
        expect(screen.getByText('Printed again.')).toBeTruthy();

        // After the first print, a page copy is a reprint: asked first,
        // then its dialog opens marked as a copy. A page can't come out
        // unseen, so the question doesn't ask.
        fireEvent.click(
            screen.getByRole('button', { name: 'Print an A4 copy' }),
        );
        const copy = screen.getByRole('alertdialog', { name: 'Print again?' });
        expect(copy.textContent).toContain('This bill has printed 2 times.');
        expect(screen.queryByText('Printed again.')).toBeNull();
        expect(
            within(copy).queryByRole('button', {
                name: 'Nothing came out: print again',
            }),
        ).toBeNull();
        await act(async () => {
            fireEvent.click(
                within(copy).getByRole('button', { name: 'Yes, print again' }),
            );
        });
        expect(printer.print).toHaveBeenLastCalledWith({
            token: 't-reprint-3',
            purpose: 'reprint',
            billId: id,
            format: 'A4',
            nothingCameOut: false,
        });
        expect(context.print).toHaveBeenCalledTimes(1);
        // No page margin and no paper size, so no browser header or footer
        // prints, whatever paper the dialog has; the margin is the copy's
        // padding instead, on every page.
        expect(pageStyles()).toContain('@page { margin: 0; }');
        expect(pageStyles()).not.toContain('size:');
        const page = screen.getByRole('article', { name: 'A4 copy' });
        expect(page.className).toContain('print:p-[12mm]');
        expect(page.className).toContain('print:box-decoration-clone');
        expect(page.textContent).toContain('DUPLICATE / REPRINT');

        // The A5 copy the same, with its own padding.
        fireEvent.click(
            screen.getByRole('button', { name: 'Print an A5 copy' }),
        );
        await act(async () => {
            fireEvent.click(
                within(
                    screen.getByRole('alertdialog', { name: 'Print again?' }),
                ).getByRole('button', { name: 'Yes, print again' }),
            );
        });
        expect(printer.print).toHaveBeenLastCalledWith(
            expect.objectContaining({ purpose: 'reprint', format: 'A5' }),
        );
        expect(context.print).toHaveBeenCalledTimes(2);
        expect(pageStyles()).toContain('@page { margin: 0; }');
        expect(pageStyles()).not.toContain('size:');
        const a5 = screen.getByRole('article', { name: 'A5 copy' });
        expect(a5.className).toContain('print:p-[8mm]');
        expect(a5.className).toContain('print:box-decoration-clone');
    });

    it('keeps the reprint question open with the reason when the printer refuses, and tries again with a new start', async () => {
        const printer = pcPrinter([
            undefined,
            new ReprintRefusal(
                'The receipt printer is off or not connected. Switch it on and check its cable, then print again.',
                'printer_offline',
            ),
        ]);
        const context = setUp(undefined, { receiptPrinter: printer });
        await readyToPay(context);
        await saveAndPrint();

        fireEvent.click(screen.getByRole('button', { name: 'Print again' }));
        await act(async () => {
            fireEvent.click(
                screen.getByRole('button', { name: 'Yes, print again' }),
            );
        });
        const ask = screen.getByRole('alertdialog', { name: 'Print again?' });
        expect(ask.textContent).toContain(
            'The receipt printer is off or not connected.',
        );
        // The failed print spent its start: another begins at once.
        expect(printer.begin).toHaveBeenCalledTimes(3);
        await act(async () => {
            fireEvent.click(
                within(ask).getByRole('button', { name: 'Yes, print again' }),
            );
        });
        expect(printer.print).toHaveBeenLastCalledWith(
            expect.objectContaining({
                token: 't-reprint-3',
                purpose: 'reprint',
            }),
        );
        expect(screen.queryByRole('alertdialog')).toBeNull();
    });

    it('prints nothing again when the reprint can’t be recorded', async () => {
        const context = setUp(undefined, {
            recordReprint: async () => {
                throw new Error('offline');
            },
        });
        await readyToPay(context);
        await saveAndPrint();

        fireEvent.click(screen.getByRole('button', { name: 'Print again' }));
        await act(async () => {
            fireEvent.click(
                screen.getByRole('button', { name: 'Yes, print again' }),
            );
        });

        expect(context.print).toHaveBeenCalledTimes(1);
        expect(
            screen.getByText(
                'The reprint couldn’t be recorded, so nothing was printed. Try again.',
            ),
        ).toBeTruthy();
        expect(
            screen.getByRole('article', { name: 'Receipt' }).textContent,
        ).not.toContain('DUPLICATE / REPRINT');
    });

    it('prints a bill saved while the window isn’t in front only when asked, as the original', async () => {
        const focused = vi.spyOn(document, 'hasFocus').mockReturnValue(false);

        try {
            const context = setUp();
            await readyToPay(context);
            await saveAndPrint();

            expect(context.print).not.toHaveBeenCalled();
            expect(
                screen.getByText(
                    'Not printed: the counter wasn’t the window in front when the bill was saved.',
                ),
            ).toBeTruthy();
            expect(
                screen.queryByRole('button', { name: 'Print again' }),
            ).toBeNull();

            fireEvent.click(
                screen.getByRole('button', { name: 'Print the bill' }),
            );
            expect(context.print).toHaveBeenCalledTimes(1);
            expect(context.recordReprint).not.toHaveBeenCalled();
            expect(
                screen.getByRole('article', { name: 'Receipt' }).textContent,
            ).toContain('Original for recipient');
            expect(
                screen.getByRole('button', { name: 'Print again' }),
            ).toBeTruthy();
        } finally {
            focused.mockRestore();
        }
    });

    it('keeps the bill and prints nothing when the server can’t be reached, and saves it again under the same UUID', async () => {
        let fail = true;
        const context = setUp(undefined, {
            save: async (request) => {
                if (fail) {
                    throw new Error('offline');
                }

                return savedFor(request, 10_000);
            },
        });
        await readyToPay(context);
        await saveAndPrint();

        expect(
            screen.getByText(
                'The bill wasn’t saved: the server could not be reached, and nothing was printed. Check the internet connection and save again.',
            ),
        ).toBeTruthy();
        expect(context.print).not.toHaveBeenCalled();
        expect(screen.queryByRole('article')).toBeNull();

        fail = false;
        await saveAndPrint();

        const [first, second] = context.save.mock.calls.map((call) => call[0]);
        expect(second?.id).toBe(first?.id);
        expect(context.print).toHaveBeenCalledTimes(1);
    });

    it('shows a refused payment in the panel, and a refused line by its line', async () => {
        const answers: SaveAnswer[] = [
            {
                invoice: null,
                errors: {
                    payments:
                        'The payments come to ₹90, but the bill is ₹100. They must match exactly.',
                },
            },
            {
                invoice: null,
                errors: { 'lines.0.variant_id': 'This item is archived.' },
            },
        ];
        const context = setUp(undefined, {
            save: async () => answers.shift() as SaveAnswer,
        });
        await readyToPay(context);
        await saveAndPrint();

        expect(
            screen.getByText(
                'The payments come to ₹90, but the bill is ₹100. They must match exactly.',
            ),
        ).toBeTruthy();
        expect(
            screen.getByRole('button', { name: 'Save and print' }),
        ).toBeTruthy();

        await saveAndPrint();
        expect(
            screen.queryByRole('button', { name: 'Save and print' }),
        ).toBeNull();
        expect(screen.getByText('This item is archived.')).toBeTruthy();
        expect(screen.getByRole('status').textContent).toBe(
            'The bill wasn’t saved: see what needs attention.',
        );
        expect(context.print).not.toHaveBeenCalled();
    });

    it('clears a refused payment once the payment is changed', async () => {
        const refused = 'Take the rest by another mode.';
        const context = setUp(undefined, {
            save: async () => ({
                invoice: null,
                errors: { payments: refused },
            }),
        });
        await readyToPay(context);
        await saveAndPrint();
        expect(screen.getByText(refused)).toBeTruthy();

        fireEvent.change(
            screen.getByLabelText('Cash received (₹), if not exact'),
            { target: { value: '200' } },
        );
        expect(screen.queryByText(refused)).toBeNull();

        await saveAndPrint();
        expect(screen.getByText(refused)).toBeTruthy();
        fireEvent.click(screen.getByLabelText('Split between payment modes'));
        expect(screen.queryByText(refused)).toBeNull();
    });

    it('shows the UPI QR for the amount, and saves only once the money is ticked as arrived', async () => {
        const context = setUp(undefined, {
            till: { ...till, upi_id: 'asha@okbank' },
        });
        await readyToPay(context);
        fireEvent.click(screen.getByRole('radio', { name: 'UPI' }));
        await act(async () => {});

        expect(context.upiQr).toHaveBeenCalledWith(10_000);
        expect(
            screen
                .getByRole('img', { name: 'UPI QR code to pay ₹100' })
                .getAttribute('src'),
        ).toBe('data:image/svg+xml;base64,PHN2Zy8+');
        expect(screen.getByText('Pay ₹100 to asha@okbank')).toBeTruthy();
        expect(
            screen.getByText(
                'Check the money has arrived in your UPI app. Never accept a screenshot.',
            ),
        ).toBeTruthy();

        await saveAndPrint();
        expect(
            screen.getByText('Tick that the UPI payment has arrived.'),
        ).toBeTruthy();
        expect(context.save).not.toHaveBeenCalled();

        fireEvent.click(
            screen.getByRole('checkbox', { name: 'UPI payment received' }),
        );
        await saveAndPrint();
        expect(context.save.mock.calls[0]?.[0].payments).toEqual([
            { mode: 'upi', amount_paise: 10_000, tendered_paise: null },
        ]);
    });

    it('names the UPI ID and amount, with no QR, where no QR is offered (the counter app)', async () => {
        const context = setUp(undefined, {
            till: { ...till, upi_id: 'asha@okbank' },
            qr: 'none',
        });
        await readyToPay(context);
        fireEvent.click(screen.getByRole('radio', { name: 'UPI' }));
        await act(async () => {});

        expect(context.upiQr).not.toHaveBeenCalled();
        expect(
            screen.getByText('The customer can pay ₹100 to asha@okbank.'),
        ).toBeTruthy();
        expect(screen.queryByRole('img')).toBeNull();
        expect(document.body.textContent).not.toContain('QR code');

        fireEvent.click(
            screen.getByRole('checkbox', { name: 'UPI payment received' }),
        );
        await saveAndPrint();
        expect(context.save.mock.calls[0]?.[0].payments).toEqual([
            { mode: 'upi', amount_paise: 10_000, tendered_paise: null },
        ]);
    });

    it('keeps the web counter’s QR wording and credit setting when neither new prop is passed', async () => {
        const context = setUp(undefined, {
            till: { ...till, upi_id: 'asha@okbank' },
            qr: null,
        });
        await scan(context.scan, '8901234567890');
        fireEvent.click(
            screen.getByRole('button', { name: 'Choose a customer' }),
        );
        fireEvent.change(screen.getByLabelText('Phone number or GSTIN'), {
            target: { value: '98123 45621' },
        });
        await act(async () => {
            fireEvent.click(screen.getByRole('button', { name: 'Find' }));
        });
        fireEvent.click(screen.getByRole('button', { name: /Patel Traders/ }));
        const latest = context.calls.at(-1);
        await latest?.answer({
            bill: billFor(latest.request, 10_000),
            errors: null,
        });
        fireEvent.keyDown(context.scan, { key: 'F9' });

        expect(
            screen.getByText('Credit isn’t turned on for this counter.'),
        ).toBeTruthy();

        fireEvent.click(screen.getByRole('radio', { name: 'UPI' }));
        await act(async () => {});

        expect(context.upiQr).toHaveBeenCalledWith(10_000);
        expect(
            screen.getByText(
                'The QR code could not be made. The customer can pay to asha@okbank.',
            ),
        ).toBeTruthy();
        expect(
            screen.queryByText('The customer can pay ₹100 to asha@okbank.'),
        ).toBeNull();
        expect(
            screen.getByRole('button', { name: 'Save and print' }),
        ).toBeTruthy();
    });

    it('splits a payment between modes, which must come to the total', async () => {
        const context = setUp();
        await readyToPay(context);
        fireEvent.click(
            screen.getByRole('checkbox', {
                name: 'Split between payment modes',
            }),
        );
        fireEvent.change(screen.getByLabelText('Cash (₹)'), {
            target: { value: '60' },
        });
        expect(screen.getByText('Left to pay: ₹40')).toBeTruthy();
        fireEvent.change(screen.getByLabelText('UPI (₹)'), {
            target: { value: '30' },
        });
        await saveAndPrint();
        expect(
            screen.getByText(
                'The payments come to ₹90, but the bill is ₹100. They must match exactly.',
            ),
        ).toBeTruthy();

        fireEvent.change(screen.getByLabelText('UPI (₹)'), {
            target: { value: '40' },
        });
        fireEvent.click(
            screen.getByRole('checkbox', { name: 'UPI payment received' }),
        );
        await saveAndPrint();
        expect(context.save.mock.calls[0]?.[0].payments).toEqual([
            { mode: 'cash', amount_paise: 6_000, tendered_paise: null },
            { mode: 'upi', amount_paise: 4_000, tendered_paise: null },
        ]);
    });

    it('refuses cash of ₹2,00,000 or more in the panel, alone or in a split, and takes the rest by UPI', async () => {
        // The old Income-tax Act's s.269ST; the server refuses it on save too.
        const refusal =
            'Cash of ₹2,00,000 or more can’t be taken from one person. Take the rest by UPI or card.';
        const context = setUp();
        await scan(context.scan, '8901234567890');
        await context.calls[0]?.answer({
            bill: billFor(context.calls[0].request, 20_000_000),
            errors: null,
        });
        fireEvent.keyDown(context.scan, { key: 'F9' });

        // At ₹2,00,000 the panel opens with no mode chosen, and no refusal yet.
        const radios = screen.getAllByRole<HTMLInputElement>('radio');
        expect(radios.some((radio) => radio.checked)).toBe(false);
        expect(screen.queryByText(refusal)).toBeNull();
        await saveAndPrint();
        expect(screen.getByText('Choose how the customer pays.')).toBeTruthy();
        expect(context.save).not.toHaveBeenCalled();

        // Choosing Cash refuses at once, announced, before any save.
        fireEvent.click(screen.getByRole('radio', { name: 'Cash' }));
        expect(screen.getByRole('alert').textContent).toBe(refusal);
        await saveAndPrint();
        expect(context.save).not.toHaveBeenCalled();

        fireEvent.click(
            screen.getByRole('checkbox', {
                name: 'Split between payment modes',
            }),
        );
        fireEvent.change(screen.getByLabelText('Cash (₹)'), {
            target: { value: '2,00,000' },
        });
        expect(screen.getByRole('alert').textContent).toBe(refusal);

        fireEvent.change(screen.getByLabelText('Cash (₹)'), {
            target: { value: '1,99,999' },
        });
        fireEvent.change(screen.getByLabelText('UPI (₹)'), {
            target: { value: '1' },
        });
        expect(screen.queryByText(refusal)).toBeNull();
    });

    it('chooses Cash as usual for a bill of ₹1,99,999', async () => {
        const context = setUp();
        await scan(context.scan, '8901234567890');
        await context.calls[0]?.answer({
            bill: billFor(context.calls[0].request, 19_999_900),
            errors: null,
        });
        fireEvent.keyDown(context.scan, { key: 'F9' });

        expect(
            screen.getByRole<HTMLInputElement>('radio', { name: 'Cash' })
                .checked,
        ).toBe(true);
        expect(screen.queryByRole('alert')).toBeNull();
        await saveAndPrint();
        expect(context.save.mock.calls[0]?.[0].payments).toEqual([
            { mode: 'cash', amount_paise: 19_999_900, tendered_paise: null },
        ]);
    });

    it('brings back a bill kept before a reload, and forgets it once saved', async () => {
        const id = '01940000-0000-7000-8000-000000000001';
        const { box, keeper } = memoryKeeper({
            id,
            lines: [
                {
                    key: 4,
                    match: paste,
                    quantity: '2',
                    packId: null,
                    discount: null,
                },
            ],
            billDiscount: null,
        });
        const context = setUp(undefined, { keeper });

        expect(screen.getByText('Mint toothpaste')).toBeTruthy();
        await context.calls[0]?.answer({
            bill: billFor(context.calls[0].request, 10_000),
            errors: null,
        });

        // A new scan joins the kept bill, under its UUID.
        await scan(context.scan, '8901234567890');
        expect(box.bill?.id).toBe(id);
        expect(box.bill?.lines.map((line) => line.match.name)).toEqual([
            'Mint toothpaste',
            'Herbal shampoo',
        ]);
        await context.calls[1]?.answer({
            bill: billFor(context.calls[1].request, 10_000),
            errors: null,
        });

        fireEvent.keyDown(context.scan, { key: 'F9' });
        await saveAndPrint();
        expect(context.save.mock.calls[0]?.[0].id).toBe(id);
        expect(box.bill).toBeNull();
    });

    it('keeps hold and recall for the counter app', async () => {
        const { scan: box } = setUp();

        fireEvent.keyDown(box, { key: 'F2', shiftKey: true });

        expect(screen.getByRole('status').textContent).toBe(
            'Holding and recalling bills come with the counter app.',
        );
    });

    it('says "1 pc" for one and "3 pcs" for more, on the line', async () => {
        const { scan: box } = setUp();
        const lines = () =>
            screen.getByRole('listbox', { name: 'Lines of the bill' });

        await scan(box, '8901234567890');
        expect(within(lines()).getByRole('option').textContent).toContain(
            '1 pc',
        );

        await scan(box, '2*8901234567890');
        expect(within(lines()).getByRole('option').textContent).toContain(
            '3 pcs',
        );
    });

    it('shows a round-off below zero as −₹0.30', async () => {
        const { calls, scan: box } = setUp();
        await scan(box, '8901234567890');
        await calls[0]?.answer({
            bill: billFor(calls[0].request, 10_000, { round_off_paise: -30 }),
            errors: null,
        });

        expect(
            screen.getByText('Round off').nextElementSibling?.textContent,
        ).toBe('−₹0.30');
    });

    it('keeps the last good figures, dimmed, and says so while a change is refused', async () => {
        const { calls, scan: box } = setUp();
        await scan(box, '8901234567890');
        await calls[0]?.answer({
            bill: billFor(calls[0].request, 10_000),
            errors: null,
        });

        await scan(box, '8901234567890');
        await calls[1]?.answer({
            bill: null,
            errors: { 'lines.0.quantity': 'Only 1 in stock.' },
        });

        const line = within(
            screen.getByRole('listbox', { name: 'Lines of the bill' }),
        ).getByRole('option');
        const figure = within(line).getByText('₹100');
        expect(figure.className).toContain('opacity-60');
        expect(line.textContent).toContain('GST 18%');
        expect(line.textContent).not.toContain('updating…');
        expect(line.textContent).toContain('Only 1 in stock.');
        expect(total().textContent).toBe('₹100');
        expect(total().className).toContain('opacity-60');
        // Nothing updates until the line is fixed, so it doesn't say so.
        expect(total().nextElementSibling?.textContent).toBe(
            'Last good total: fix the line to update',
        );
        expect(line.textContent).not.toContain('…₹');
    });

    it('refuses F9 at once while a line is refused, without opening the payment', async () => {
        const { calls, scan: box } = setUp();
        await scan(box, '8901234567890');
        await calls[0]?.answer({
            bill: null,
            errors: { 'lines.0.quantity': 'Only 0 in stock.' },
        });

        await act(async () => {
            fireEvent.keyDown(box, { key: 'F9' });
        });

        expect(
            screen.getByText(
                'Correct the bill first: see what needs attention.',
            ),
        ).toBeTruthy();
        expect(screen.queryByRole('heading', { name: 'Payment' })).toBeNull();
        expect(screen.queryByText('Total: updating…')).toBeNull();
    });

    it('shows exempt values apart from the taxable value', async () => {
        const { calls, scan: box } = setUp();
        await scan(box, '8901234567890');
        await calls[0]?.answer({
            bill: billFor(calls[0].request, 93_900, {
                taxable_paise: 76_096,
                exempt_paise: 14_000,
                cgst_paise: 1_902,
                sgst_paise: 1_902,
            }),
            errors: null,
        });

        expect(
            screen.getByText('Taxable value').nextElementSibling?.textContent,
        ).toBe('₹760.96');
        expect(screen.getByText('Exempt').nextElementSibling?.textContent).toBe(
            '₹140',
        );
        expect(screen.queryByText('Nil-rated')).toBeNull();
        expect(screen.getByText('GST').nextElementSibling?.textContent).toBe(
            '₹38.04',
        );
    });

    it('chooses the last line when Tab comes into the list with none chosen, so Delete acts at once', async () => {
        const { keeper } = memoryKeeper({
            id: '01940000-0000-7000-8000-000000000002',
            lines: [
                {
                    key: 1,
                    match: shampoo,
                    quantity: '1',
                    packId: null,
                    discount: null,
                },
                {
                    key: 2,
                    match: paste,
                    quantity: '1',
                    packId: null,
                    discount: null,
                },
            ],
            billDiscount: null,
        });
        setUp(undefined, { keeper });
        const list = screen.getByRole('listbox', { name: 'Lines of the bill' });

        act(() => list.focus());
        expect(list.getAttribute('aria-activedescendant')).toMatch(/-line-2$/);
        fireEvent.keyDown(list, { key: 'Delete' });
        expect(
            screen.getByText('Remove Mint toothpaste from the bill?'),
        ).toBeTruthy();
    });

    it('chooses a customer by phone or GSTIN, bills them on credit, and offers an A4 copy of a registered buyer’s bill', async () => {
        const context = setUp(undefined, {
            till: { ...till, payment_modes: ['cash', 'upi', 'credit'] },
            save: async (request) => ({
                invoice: {
                    id: request.id,
                    number: 'W1/2627/0002',
                    bill: billFor(
                        { seq: 0, ...request },
                        10_000,
                        {},
                        {
                            name: 'Patel Traders',
                            gstin: '27AAAPP1234C1Z5',
                            address: '5 Ring Road, Pune',
                            delivery_address: null,
                            state: { code: '27', name: 'Maharashtra' },
                        },
                    ),
                    payments: request.payments,
                },
                errors: null,
            }),
        });

        // Credit needs a customer.
        await readyToPay(context);
        expect(
            screen.queryByRole('radio', { name: 'Credit (pay later)' }),
        ).toBeNull();
        fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));

        fireEvent.click(
            screen.getByRole('button', { name: 'Choose a customer' }),
        );
        fireEvent.change(screen.getByLabelText('Phone number or GSTIN'), {
            target: { value: '98123 45621' },
        });
        await act(async () => {
            fireEvent.click(screen.getByRole('button', { name: 'Find' }));
        });
        expect(context.findCustomers).toHaveBeenCalledWith('98123 45621');
        expect(screen.getByText('1 customer found.')).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: /Patel Traders/ }));
        expect(screen.getByText('GSTIN: 27AAAPP1234C1Z5')).toBeTruthy();

        // The bill is worked out again for the customer.
        const again = context.calls.at(-1);
        expect(again?.request.party_id).toBe(trader.id);
        await again?.answer({
            bill: billFor(again.request, 10_000),
            errors: null,
        });

        fireEvent.keyDown(context.scan, { key: 'F9' });
        fireEvent.click(
            screen.getByRole('radio', { name: 'Credit (pay later)' }),
        );
        await saveAndPrint();

        const asked = context.save.mock.calls[0]?.[0];
        expect(asked?.party_id).toBe(trader.id);
        expect(asked?.buyer).toBeNull();
        expect(asked?.payments).toEqual([
            { mode: 'credit', amount_paise: 10_000, tendered_paise: null },
        ]);

        // The receipt prints on the roll with no page margin, as before.
        expect(pageStyles()).toContain('@page { margin: 0; }');
        const receipt = screen.getByRole('article', { name: 'Receipt' });
        expect(receipt.textContent).toContain('Buyer: Patel Traders');
        expect(receipt.textContent).toContain('GSTIN: 27AAAPP1234C1Z5');
        expect(
            screen.getByText(
                'A bill to a GST-registered buyer: print an A4 copy for them to sign.',
            ),
        ).toBeTruthy();
        // Focus waits on "New bill" (A1b-1); the A4 copy is a click away.
        expect(document.activeElement).toBe(
            screen.getByRole('button', { name: 'New bill' }),
        );
        const a4 = screen.getByRole('button', { name: 'Print an A4 copy' });
        fireEvent.click(a4);
        expect(context.print).toHaveBeenCalledTimes(2);

        const copy = screen.getByRole('article', { name: 'A4 copy' });
        for (const particular of [
            'Tax invoice',
            'W1/2627/0002',
            'Asha Stores Private Limited',
            'GSTIN: 27AAACA1234A1Z5',
            'Buyer: Patel Traders',
            'GSTIN: 27AAAPP1234C1Z5',
            '5 Ring Road, Pune',
            'Place of supply',
            'Reverse charge',
            '3305',
            '9%: ',
            'Paid by Credit (pay later)',
            'Authorised signatory',
        ]) {
            expect(copy.textContent).toContain(particular);
        }
        // The web counter's page keeps its size and margin (the counter
        // app's has neither).
        expect(pageStyles()).toContain('@page { size: A4; margin: 12mm; }');
        expect(copy.className).not.toContain('print:p-');
        fireEvent.click(
            screen.getByRole('button', { name: 'Print an A5 copy' }),
        );
        expect(context.print).toHaveBeenCalledTimes(3);
        expect(pageStyles()).toContain('@page { size: A5; margin: 8mm; }');
        expect(
            screen.getByRole('article', { name: 'A5 copy' }).className,
        ).not.toContain('print:p-');

        // The customer isn't kept for the next bill.
        fireEvent.click(screen.getByRole('button', { name: 'New bill' }));
        expect(screen.getByText('Walk-in customer')).toBeTruthy();
    });

    it('says when the picker finds nobody', async () => {
        setUp(undefined, { customers: { customers: [], error: null } });
        fireEvent.click(
            screen.getByRole('button', { name: 'Choose a customer' }),
        );
        fireEvent.change(screen.getByLabelText('Phone number or GSTIN'), {
            target: { value: '9812345621' },
        });
        await act(async () => {
            fireEvent.click(screen.getByRole('button', { name: 'Find' }));
        });
        expect(
            screen.getByText(
                'No customer has this phone number or GSTIN. Customers are added in the back office.',
            ),
        ).toBeTruthy();
    });

    it('asks for the buyer’s details on a bill of ₹50,000 or more, with the state blank until chosen, and shows what the save refuses by its field', async () => {
        const context = setUp(undefined, {
            save: async () => ({
                invoice: null,
                errors: {
                    'buyer.delivery_address':
                        'A bill of ₹50,000 or more needs the delivery address.',
                    'buyer.state_code':
                        'A bill of ₹50,000 or more needs the buyer’s state.',
                },
            }),
        });
        await scan(context.scan, '8901234567890');
        await context.calls[0]?.answer({
            bill: billFor(context.calls[0].request, 6_000_000),
            errors: null,
        });
        fireEvent.keyDown(context.scan, { key: 'F9' });

        expect(
            screen.getByRole('group', { name: 'Buyer’s details' }),
        ).toBeTruthy();
        // Never the shop's state: blank until the cashier chooses.
        const state = screen.getByLabelText<HTMLSelectElement>('Buyer’s state');
        expect(state.value).toBe('');
        expect(state.selectedOptions[0]?.textContent).toBe(
            'Choose the buyer’s state',
        );
        expect(
            screen.getByText(
                'The place of supply is the buyer’s state, once chosen.',
            ),
        ).toBeTruthy();
        expect(context.calls[0]?.request.buyer).toBeNull();

        fireEvent.change(screen.getByLabelText('Buyer’s name'), {
            target: { value: 'R. Kumar' },
        });
        fireEvent.change(screen.getByLabelText('Buyer’s address'), {
            target: { value: '7 Station Road, Pune' },
        });
        await saveAndPrint();

        expect(context.save.mock.calls[0]?.[0].buyer).toEqual({
            name: 'R. Kumar',
            address: '7 Station Road, Pune',
            delivery_address: '',
            state_code: '',
        });
        expect(
            screen
                .getByLabelText('Delivery address')
                .getAttribute('aria-invalid'),
        ).toBe('true');
        expect(
            screen.getByText(
                'A bill of ₹50,000 or more needs the delivery address.',
            ),
        ).toBeTruthy();
        expect(state.getAttribute('aria-invalid')).toBe('true');
        expect(
            screen.getByText(
                'A bill of ₹50,000 or more needs the buyer’s state.',
            ),
        ).toBeTruthy();
        expect(context.print).not.toHaveBeenCalled();

        // Choosing a state asks for the bill again with it (IGST Act
        // s.10(1)(ca)); the fields stay while it is worked out.
        fireEvent.change(state, { target: { value: '24' } });
        expect(context.calls[1]?.request.buyer).toEqual({ state_code: '24' });
        expect(screen.getByText('Place of supply: updating…')).toBeTruthy();
        expect(screen.getByLabelText('Buyer’s name')).toBeTruthy();
        await context.calls[1]?.answer({
            bill: {
                ...billFor(context.calls[1].request, 6_000_000),
                place_of_supply: { code: '24', name: 'Gujarat' },
                inter_state: true,
            },
            errors: null,
        });
        expect(
            screen.getByText(
                'Place of supply: Gujarat (24), another state, so IGST.',
            ),
        ).toBeTruthy();

        fireEvent.change(state, { target: { value: '27' } });
        await context.calls[2]?.answer({
            bill: billFor(context.calls[2].request, 6_000_000),
            errors: null,
        });
        expect(
            screen.getByText(
                'Place of supply: Maharashtra (27), this shop’s state, so CGST and SGST.',
            ),
        ).toBeTruthy();
    });

    it('shows every key as a button, so nobody needs the keys (ADR 0047 §17)', async () => {
        const { calls, scan: box } = setUp();

        // An empty bill says what to do, and why payment waits.
        expect(
            screen.getByText('No items yet. Scan the first one.'),
        ).toBeTruthy();
        const pay = screen.getByRole('button', { name: 'Take payment' });
        expect(pay.hasAttribute('disabled')).toBe(true);
        expect(pay.getAttribute('aria-keyshortcuts')).toBe('F9');
        expect(
            document.getElementById(pay.getAttribute('aria-describedby') ?? '')
                ?.textContent,
        ).toBe('Add an item first.');
        for (const name of [
            'Quantity',
            'Unit or pack',
            'Line discount',
            'Remove the line',
        ]) {
            expect(
                screen.getByRole('button', { name }).hasAttribute('disabled'),
            ).toBe(true);
        }
        // The key shows on the button; its name stays the action's.
        expect(
            screen.getByRole('button', { name: 'Line discount' }).textContent,
        ).toBe('Line discountF8');

        await scan(box, '8901234567890');
        await calls[0]?.answer({
            bill: billFor(calls[0].request, 10_000),
            errors: null,
        });

        // A button does what its key does.
        fireEvent.click(screen.getByRole('button', { name: 'Quantity' }));
        const quantity = screen.getByLabelText('Quantity in pcs');
        expect(document.activeElement).toBe(quantity);
        fireEvent.keyDown(quantity, { key: 'Escape' });
        expect(document.activeElement).toBe(box);

        fireEvent.click(screen.getByRole('button', { name: 'Take payment' }));
        expect(
            screen.getByRole('button', { name: 'Save and print' }),
        ).toBeTruthy();
        // While paying, the bill's own buttons step aside.
        expect(
            screen.queryByRole('button', { name: 'Take payment' }),
        ).toBeNull();
    });

    it('has no accessibility violations with a line and the payment open', async () => {
        const { calls, scan: box } = setUp();
        await scan(box, '8901234567890');
        await calls[0]?.answer({
            bill: billFor(calls[0].request, 10_000),
            errors: null,
        });
        fireEvent.keyDown(box, { key: 'F9' });

        const result = await axe.run(document.body, {
            rules: {
                region: { enabled: false },
                'color-contrast': { enabled: false },
            },
        });

        expect(result.violations.map((violation) => violation.id)).toEqual([]);
    });
});

describe('PAGE_STYLES', () => {
    // The web counter, its returns and exchanges, and the bills pages print
    // copies at these sizes and margins; only the counter app's differ
    // (ADR 0047 §14).
    it('keeps the web pages’ paper sizes and margins', () => {
        expect(PAGE_STYLES).toEqual({
            A4: '@page { size: A4; margin: 12mm; }',
            A5: '@page { size: A5; margin: 8mm; }',
        });
    });
});
