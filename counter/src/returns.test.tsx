import { UiTextProvider } from '@local-pos/ui';
import { ExchangeRefusal } from '@local-pos/ui';
import type {
    ExchangeSaveRequest,
    ReturnSaveRequest,
    TillReturns,
} from '@local-pos/ui';
import {
    act,
    cleanup,
    fireEvent,
    render,
    screen,
} from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import fixture from '../../server/tests/Fixtures/return-builder.json';
import type { BillingContext, ShopRow } from './billing';
import { textFor } from './i18n';
import type { BillRow, BillRowLine } from './returns';

const invoke = vi.fn();
vi.mock('@tauri-apps/api/core', () => ({
    invoke: (...args: unknown[]) => invoke(...args),
}));

const {
    creditNoteOf,
    exchangeCustomer,
    exchangeRefusalOf,
    findReturnBill,
    noteBody,
    previewReturn,
    returnBillOf,
    saveExchange,
    saveRefusalOf,
    saveReturn,
    workOutReturn,
} = await import('./returns');
const { SaleScreen } = await import('./billing');

/*
 * Returns at the counter app (A7-1b, ADR 0047 §18): the bill found through
 * Rust, the note worked out here with buildReturn and shown as the web
 * counter's note prints, and the save through `return_save`.
 */

afterEach(() => {
    cleanup();
    invoke.mockReset();
});

const english = textFor('en');
const BILL = '0194f3a0-0000-7000-8000-0000000000b1';
const NOTE = '0194f3a0-0000-7000-8000-0000000000f1';

const dev1: ShopRow = {
    company_id: '0194f3a0-0000-7000-8000-0000000000a1',
    name: 'Gwalior POS',
    legal_name: '',
    address: 'QA test address, Gwalior, Madhya Pradesh 474001',
    signatory: 'For Gwalior POS',
    gstin: '23ZZZCQ9999Z1Z0',
    state_code: '23',
    branch_code: 'GWLPOS',
    counter_code: 'DEV1',
    six_digit_hsn: [{ financial_year: 2026, required: false }],
    einvoicing_from: null,
};

const returns: TillReturns = {
    max_return_paise: 200_000,
    may_exceed_mode_caps: false,
};

const context: BillingContext = {
    shop: dev1,
    refusal: null,
    rounding: '1.00',
    payment_modes: ['cash', 'upi', 'card'],
    paper: '80mm',
    upi_id: '',
    max_discount_basis_points: 1000,
    returns,
    exchanges: true,
};

type FixtureBill = (typeof fixture.bills)['fresh'];

/** The fixture's bill as `return_find` gives it, on DEV1. */
function rowOf(bill: FixtureBill, extra: Partial<BillRow> = {}): BillRow {
    return {
        ...bill,
        id: BILL,
        number: 'DEV1/2627/00003',
        document_kind: bill.document_kind as BillRow['document_kind'],
        rounding: bill.rounding as BillRow['rounding'],
        place_of_supply: '23',
        inter_state: false,
        prices_include_tax: true,
        buyer: null,
        source: 'local',
        party_id: null,
        lines: bill.lines.map((line): BillRowLine => ({
            ...line,
            tax_kind: line.tax_kind as BillRowLine['tax_kind'],
            item_id: null,
            variant_id: null,
            hsn_code: line.tax_kind === 'exempt' ? '0713' : '6205',
            unit_id: 'u-pcs',
            unit_symbol: 'pcs',
            unit_system_key: 'pcs',
            unit_decimals: 0,
            uqc_code: 'PCS',
            unit_price_paise: line.gross_paise,
            tax_rate: line.tax_kind === 'exempt' ? '0' : '5',
            cess_rate: '0',
        })),
        ...extra,
    };
}

const fresh = rowOf(fixture.bills.fresh);

function asked(lineNo: number, quantity = '1') {
    return [{ invoice_line_id: String(lineNo), quantity }];
}

describe('the bill as the return screen shows it', () => {
    it('knows lines by number, shows units as the reader reads them, and refunds to the account of the bill’s customer (A8-2)', () => {
        const bill = returnBillOf(
            {
                ...fresh,
                buyer: {
                    name: 'Meena Joshi',
                    gstin: null,
                    address: null,
                    state_code: null,
                },
                refundable: { cash: 100_000, credit: 69_800 },
                party_id: 'p-1',
                customer_name: 'Meena Joshi',
            },
            english.t,
        );

        expect(bill.customer).toEqual({ name: 'Meena Joshi' });
        expect(bill.refundable).toEqual({ cash: 100_000, credit: 69_800 });
        // A walk-in bill, or a customer not on this PC: no account to refund to.
        expect(
            returnBillOf({ ...fresh, party_id: null }, english.t).customer,
        ).toBeNull();
        expect(
            returnBillOf(
                { ...fresh, party_id: 'p-1', customer_name: null },
                english.t,
            ).customer,
        ).toBeNull();
        expect(bill.lines.map((line) => line.id)).toEqual(['1', '2', '3']);
        expect(bill.lines[0]).toMatchObject({
            name: 'Shirt (5% off)',
            unit: 'pcs',
            per_unit: 'pc',
            decimals: 0,
            rate: '5',
            left: '1',
        });

        const hindi = returnBillOf(fresh, textFor('hi').t);
        expect(hindi.lines[0]?.unit).not.toBe('pcs');
    });

    it('falls back to the UQC, with three decimals, for a unit not pulled', () => {
        const line = fresh.lines[2] as BillRowLine;
        const bill = returnBillOf(
            {
                ...fresh,
                lines: [
                    {
                        ...line,
                        unit_symbol: null,
                        unit_system_key: null,
                        unit_decimals: null,
                        uqc_code: 'KGS',
                    },
                ],
            },
            english.t,
        );

        expect(bill.lines[0]).toMatchObject({
            unit: 'KGS',
            per_unit: 'KGS',
            decimals: 3,
        });
    });
});

describe('the note worked out here', () => {
    it('prints as CreditNoteDocument does, with the shop as supplier', () => {
        const answer = previewReturn(
            { seq: 4, invoice_id: BILL, lines: asked(1) },
            fresh,
            context,
            dev1,
            english,
            '2026-12-10',
        );

        expect(answer.seq).toBe(4);
        expect(answer.errors).toBeNull();
        const note = answer.note;
        expect(note).toMatchObject({
            number: null,
            date: '2026-12-10',
            supplier: {
                name: 'Gwalior POS',
                legal_name: 'Gwalior POS',
                gstin: '23ZZZCQ9999Z1Z0',
                state: { code: '23', name: 'Madhya Pradesh' },
            },
            recipient: null,
            original: {
                number: 'DEV1/2627/00003',
                date: '2026-12-05',
                bill_of_supply: false,
            },
            place_of_supply: { code: '23', name: 'Madhya Pradesh' },
            gst_reduced: true,
            notes: [],
            refunds: [],
            signatory: 'For Gwalior POS',
        });
        expect(note?.lines).toEqual([
            {
                name: 'Shirt (5% off)',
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
        ]);
        expect(note?.tax_summary).toEqual([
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
        ]);
        expect(note?.totals).toMatchObject({
            taxable_paise: 72_291,
            cgst_paise: 1_807,
            sgst_paise: 1_807,
            round_off_paise: -5,
            total_paise: 75_900,
        });
    });

    it('says why no GST is reduced: after the cutoff, or against a bill of supply', () => {
        const late = previewReturn(
            { seq: 1, invoice_id: BILL, lines: asked(1) },
            fresh,
            context,
            dev1,
            english,
            '2027-12-01',
        );
        expect(late.note?.gst_reduced).toBe(false);
        expect(late.note?.notes).toEqual([
            'GST can’t be reduced: this credit note is after the time allowed by section 34(2) of the CGST Act.',
        ]);

        const supply = rowOf(fixture.bills.bill_of_supply);
        const exempt = previewReturn(
            { seq: 1, invoice_id: BILL, lines: asked(1) },
            supply,
            context,
            dev1,
            english,
            '2026-12-10',
        );
        expect(exempt.note?.notes).toEqual([
            'No GST: against bill of supply DEV1/2627/00003.',
        ]);
        expect(exempt.note?.original.bill_of_supply).toBe(true);
    });

    it('names a registered buyer, with their address and state', () => {
        const built = workOutReturn(
            fresh,
            asked(2),
            returns,
            '2026-12-10',
            english,
        );
        if (built.built === null) {
            throw new Error('expected a note');
        }
        const note = creditNoteOf(
            {
                ...fresh,
                buyer: {
                    name: 'QA Traders',
                    gstin: '23AAACQ1234A1Z5',
                    address: 'Lashkar, Gwalior',
                    state_code: '23',
                },
            },
            built.built,
            dev1,
            '2026-12-10',
            english.t,
        );

        expect(note.recipient).toEqual({
            name: 'QA Traders',
            address: 'Lashkar, Gwalior',
            gstin: '23AAACQ1234A1Z5',
            state: { code: '23', name: 'Madhya Pradesh' },
        });
    });

    it('refuses as the web counter does, in its words, under its fields', () => {
        const more = previewReturn(
            { seq: 2, invoice_id: BILL, lines: asked(1, '2') },
            fresh,
            context,
            dev1,
            english,
            '2026-12-10',
        );
        expect(more.note).toBeNull();
        expect(more.errors).toEqual({
            'lines.0.quantity': 'Only 1 pc of this line is left to return.',
        });

        const over = previewReturn(
            { seq: 3, invoice_id: BILL, lines: asked(1) },
            fresh,
            { ...context, returns: { ...returns, max_return_paise: 50_000 } },
            dev1,
            english,
            '2026-12-10',
        );
        expect(over.errors).toEqual({
            lines: 'This return is above your limit of ₹500. Ask someone with a higher return limit.',
        });

        const early = previewReturn(
            { seq: 3, invoice_id: BILL, lines: asked(1) },
            fresh,
            context,
            dev1,
            english,
            '2026-12-01',
        );
        expect(early.errors).toEqual({
            document_date: 'A credit note can’t be dated before its bill.',
        });
    });

    it('asks for the bill again when it isn’t known here', () => {
        expect(
            previewReturn(
                { seq: 9, invoice_id: BILL, lines: asked(1) },
                undefined,
                context,
                dev1,
                english,
            ).errors,
        ).toEqual({ invoice_id: 'Find the bill the goods were sold on.' });
    });
});

describe('finding the bill', () => {
    it('keeps what Rust found for the preview and the save', async () => {
        invoke.mockResolvedValue({ bill: fresh, refused: null });
        const rows = new Map<string, BillRow>();

        const found = await findReturnBill('3', rows, english.t);

        expect(invoke).toHaveBeenCalledWith('return_find', { number: '3' });
        expect(found.error).toBeNull();
        expect(found.bill?.number).toBe('DEV1/2627/00003');
        expect(rows.get(BILL)).toBe(fresh);
    });

    it.each([
        [
            { key: 'needs_server', message: null },
            'This bill wasn’t saved on this PC. Another counter’s bill can be returned only while the server can be reached: connect to the internet and try again.',
        ],
        [
            { key: 'not_found', message: 'No bill WEB2/2627/00099 here.' },
            'No bill WEB2/2627/00099 here.',
        ],
        [{ key: 'type_number', message: null }, 'Type the bill’s number.'],
        [
            { key: 'session_ended', message: null },
            'Your counter session has ended. Sign in with your PIN again.',
        ],
        [
            { key: 'server_error', message: null },
            'The server could not look the bill up just now. Try again in a minute.',
        ],
    ])('says why it wasn’t found: %o', async (refused, sentence) => {
        invoke.mockResolvedValue({ bill: null, refused });

        expect(await findReturnBill('x', new Map(), english.t)).toEqual({
            bill: null,
            error: sentence,
        });
    });
});

describe('the save', () => {
    const request: ReturnSaveRequest = {
        id: NOTE,
        invoice_id: BILL,
        lines: asked(1),
        refunds: [{ mode: 'cash', amount_paise: 75_900 }],
    };

    it('sends format v1’s lines and figures', () => {
        const worked = workOutReturn(
            fresh,
            request.lines,
            returns,
            '2026-12-10',
            english,
        );
        if (worked.built === null) {
            throw new Error('expected a note');
        }

        expect(noteBody(request, worked.built)).toEqual({
            id: NOTE,
            bill_id: BILL,
            gst_reduced: true,
            lines: [
                {
                    invoice_line_no: 1,
                    quantity: '1',
                    gross_paise: 79_900,
                    line_discount_paise: 3_995,
                    bill_discount_paise: 0,
                    taxable_paise: 72_291,
                    cgst_paise: 1_807,
                    sgst_paise: 1_807,
                    igst_paise: 0,
                    cess_paise: 0,
                    total_paise: 75_905,
                },
            ],
            round_off_paise: -5,
            total_paise: 75_900,
            refunds: [{ mode: 'cash', amount_paise: 75_900 }],
        });
    });

    it('gives back the note with its number, date and refunds', async () => {
        invoke.mockResolvedValue({
            saved: {
                id: NOTE,
                number: 'DEV1/R2627/0001',
                entry: { date: '2026-12-30' },
            },
            refused: null,
        });

        const answer = await saveReturn(
            request,
            fresh,
            context,
            dev1,
            { counter: 'DEV1', formatDate: (date) => date },
            english,
        );

        expect(invoke).toHaveBeenCalledWith(
            'return_save',
            expect.objectContaining({
                note: expect.objectContaining({ id: NOTE, bill_id: BILL }),
            }),
        );
        // Its receipt goes with it (A7-1c): the note as it shows, unnumbered,
        // with the shop's levy; Rust writes in the shop and the counter.
        const sent = invoke.mock.calls.find(
            ([command]) => command === 'return_save',
        )?.[1] as { note: { receipt: Record<string, unknown> } };
        expect(sent.note.receipt).toMatchObject({
            note: {
                number: null,
                supplier: { name: 'Gwalior POS', gstin: '23ZZZCQ9999Z1Z0' },
                original: { number: fresh.number, bill_of_supply: false },
                gst_reduced: true,
                totals: { total_paise: 75_900 },
            },
            levy: 'SGST',
            counter: null,
        });
        expect(answer.errors).toBeNull();
        expect(answer.note).toMatchObject({
            id: NOTE,
            number: 'DEV1/R2627/0001',
            date: '2026-12-30',
            refunds: [{ mode: 'cash', amount_paise: 75_900 }],
        });
    });

    it('says what Rust refused, under the field the screen shows it by', () => {
        const words = { counter: 'DEV1', formatDate: (date: string) => date };
        const refusal = (key: string, extra = {}) =>
            saveRefusalOf(
                {
                    key,
                    field: null,
                    date: null,
                    line_no: null,
                    mode: null,
                    ...extra,
                },
                request,
                fresh,
                returns,
                75_900,
                words,
                english.t,
            );

        expect(refusal('more_than_left', { line_no: 1 })).toEqual({
            'lines.0.quantity': 'Only 1 pc of this line is left to return.',
        });
        expect(refusal('over_mode_cap', { mode: 'cash' })).toEqual({
            refunds:
                'This bill can be refunded ₹1,698 at most by Cash. Refund the rest another way, or ask someone who approves returns.',
        });
        expect(refusal('refunds_dont_add')).toEqual({
            refunds:
                'The refunds come to ₹759, but the credit note is ₹759. They must match exactly.',
        });
        expect(refusal('no_series').return).toContain(
            '“Credit note number format”',
        );
        expect(refusal('date_behind', { date: '2026-12-31' }).return).toBe(
            'The return wasn’t saved: this PC’s date is before 2026-12-31, the date of the last bill or credit note saved here. Correct the PC’s date and time, then save again.',
        );
        expect(Object.keys(refusal('malformed', { field: 'lines' }))).toEqual([
            'return',
        ]);
        // A8-3a: a return goes into the open shift, as a bill does.
        expect(refusal('no_shift')).toEqual({ return: 'Open a shift first.' });
        expect(refusal('shift_not_yours')).toEqual({
            return: 'Another cashier holds the shift here. Take it over first.',
        });
    });

    it('says nothing was saved when Rust couldn’t save it', async () => {
        invoke.mockRejectedValue('save_failed');

        const answer = await saveReturn(
            request,
            fresh,
            context,
            dev1,
            { counter: 'DEV1', formatDate: (date) => date },
            english,
        );

        expect(answer.errors).toEqual({
            refunds:
                'The return wasn’t saved on this PC, and nothing was printed. Try again; if it keeps happening, restart the app.',
        });
    });
});

describe('an exchange', () => {
    const NEW_BILL = '0194f3a0-0000-7000-8000-0000000000e1';
    const RICE = '0194f3a0-0000-7000-8000-000000000012';
    const words = { counter: 'DEV1', formatDate: (date: string) => date };
    /** Rice at ₹550 with 5% GST included. */
    const catalogue = {
        variants: [
            {
                id: RICE,
                item: {
                    id: '0194f3a0-0000-7000-8000-000000000009',
                    name: 'Basmati Rice',
                    hsn: '1006',
                    tax_kind: 'taxable',
                    versions: [
                        {
                            effective_from: '2017-07-01',
                            rate: '5.000',
                            cess_rate: '0.000',
                            slab_threshold_paise: null,
                            rate_above: null,
                        },
                    ],
                    unit: {
                        symbol: 'pcs',
                        system_key: 'pcs',
                        uqc: 'PCS',
                        decimals: 0,
                    },
                    prices_include_tax: true,
                    archived: false,
                },
                options: ['5 kg'],
                sale_paise: 55_000,
                archived: false,
            },
        ],
        packs: [],
        customer: null,
    };
    // The shirt back (₹759), two bags of rice (₹1,100): ₹341 paid in cash.
    const request: ExchangeSaveRequest = {
        id: NOTE,
        bill_id: NEW_BILL,
        invoice_id: BILL,
        lines: asked(1),
        sale: {
            lines: [
                {
                    variant_id: RICE,
                    quantity: '2',
                    pack_id: null,
                    discount_basis_points: null,
                    discount_paise: null,
                },
            ],
            bill_discount_basis_points: null,
            bill_discount_paise: null,
            buyer: null,
        },
        refunds: [],
        payments: [
            { mode: 'cash', amount_paise: 34_100, tendered_paise: 50_000 },
        ],
    };
    const queue = { run: <T,>(work: () => Promise<T>) => work() };

    it('saves both through exchange_save, the new bill for the returned bill’s customer', async () => {
        const calls: [string, Record<string, unknown> | undefined][] = [];
        invoke.mockImplementation(
            async (command: string, args?: Record<string, unknown>) => {
                calls.push([command, args]);
                if (command === 'bill_catalogue') {
                    return catalogue;
                }

                return {
                    saved: {
                        note: {
                            id: NOTE,
                            number: 'DEV1/R2627/0017',
                            entry: { date: '2026-12-30' },
                        },
                        bill: {
                            id: NEW_BILL,
                            doc_type: 'sales_invoice',
                            number: 'DEV1/2627/00027',
                            entry: { buyer: null, buyer_gstin: null },
                        },
                    },
                    refused: null,
                };
            },
        );

        const answer = await saveExchange(
            request,
            { ...fresh, party_id: null },
            context,
            dev1,
            words,
            english,
            queue as never,
        );

        // The bill is worked out for the returned bill's customer, here a
        // walk-in: never whoever the screen sent.
        expect(
            calls.find(([command]) => command === 'bill_catalogue')?.[1],
        ).toMatchObject({ partyId: null });
        const sent = calls.find(
            ([command]) => command === 'exchange_save',
        )?.[1] as {
            note: Record<string, unknown>;
            bill: Record<string, unknown>;
        };
        expect(sent.note).toMatchObject({
            id: NOTE,
            bill_id: BILL,
            total_paise: 75_900,
            refunds: [],
            receipt: { note: { totals: { total_paise: 75_900 } } },
        });
        expect(sent.bill).toMatchObject({
            id: NEW_BILL,
            party_id: null,
            total_paise: 110_000,
            payments: [
                { mode: 'cash', amount_paise: 34_100, tendered_paise: 50_000 },
            ],
            receipt: { counter: 'DEV1' },
        });

        expect(answer.errors).toBeNull();
        // The note is set against the bill, which names the note.
        expect(answer.exchange?.note).toMatchObject({
            id: NOTE,
            number: 'DEV1/R2627/0017',
            date: '2026-12-30',
            refunds: [{ mode: 'exchange', amount_paise: 75_900 }],
            exchanged_for: 'DEV1/2627/00027',
        });
        expect(answer.exchange?.invoice).toMatchObject({
            id: NEW_BILL,
            number: 'DEV1/2627/00027',
            payments: [
                {
                    mode: 'exchange',
                    amount_paise: 75_900,
                    tendered_paise: null,
                    credit_note_number: 'DEV1/R2627/0017',
                },
                { mode: 'cash', amount_paise: 34_100, tendered_paise: 50_000 },
            ],
        });
    });

    it('needs the right to bill as well, and saves nothing without it', async () => {
        const answer = await saveExchange(
            request,
            fresh,
            { ...context, exchanges: false },
            dev1,
            words,
            english,
            queue as never,
        );

        expect(answer.exchange).toBeNull();
        expect(Object.keys(answer.errors ?? {})).toEqual(['return.return']);
        expect(invoke).not.toHaveBeenCalled();
    });

    it('puts each refusal where its document is shown', () => {
        const refusal = (
            key: string,
            document: 'return' | 'bill' | null,
            extra = {},
        ) =>
            exchangeRefusalOf(
                {
                    key,
                    document,
                    field: null,
                    doc_type: null,
                    date: null,
                    line_no: null,
                    mode: null,
                    ...extra,
                },
                request,
                fresh,
                returns,
                75_900,
                words,
                english.t,
            );

        // The return's go back to the return screen.
        expect(refusal('more_than_left', 'return', { line_no: 1 })).toEqual({
            'return.lines.0.quantity':
                'Only 1 pc of this line is left to return.',
        });
        expect(Object.keys(refusal('no_series', 'return'))).toEqual([
            'return.return',
        ]);
        // The new bill's stay on the billing screen.
        expect(
            refusal('no_series', 'bill', { doc_type: 'bill_of_supply' }).bill,
        ).toContain('“Bill of supply number format”');
        expect(refusal('address_needed', 'bill')).toHaveProperty(
            'buyer.address',
        );
        // The exchange's own, in the payment panel.
        expect(refusal('part_saved', null)).toEqual({
            payments:
                'Part of this exchange was saved already, by someone else or on its own. Start a new exchange.',
        });
        expect(refusal('other_customer', null).payments).toContain(
            'An exchange bills the customer of the bill returned.',
        );
        expect(refusal('payments_not_needed', null).payments).toContain(
            'refund the difference instead',
        );
        expect(refusal('refunds_not_needed', null).payments).toContain(
            'take the difference as payment instead',
        );
        expect(refusal('not_allowed', null).payments).toContain(
            '“Create bills and take payments”',
        );
        // The PC's clock, as a bill's save says it.
        expect(refusal('clock_behind', null).bill).toContain(
            'this PC’s clock is behind',
        );
    });

    it('bills the returned bill’s customer as pulled, never their phone', async () => {
        expect(
            await exchangeCustomer({ ...fresh, party_id: null }, english.t),
        ).toBeNull();
        expect(invoke).not.toHaveBeenCalled();

        invoke.mockResolvedValueOnce({
            id: 'p-1',
            name: 'QA Traders',
            gstin: '23AAAPQ1234C1Z5',
            phone: '98xxxxxx21',
            state_code: '23',
            has_address: false,
        });
        expect(
            await exchangeCustomer({ ...fresh, party_id: 'p-1' }, english.t),
        ).toEqual({
            id: 'p-1',
            name: 'QA Traders',
            gstin: '23AAAPQ1234C1Z5',
            phone: null,
            state: { code: '23', name: 'Madhya Pradesh' },
            has_address: false,
        });
        expect(invoke).toHaveBeenLastCalledWith('exchange_customer', {
            partyId: 'p-1',
        });

        invoke.mockRejectedValueOnce('customer_not_here');
        const refused = await exchangeCustomer(
            { ...fresh, party_id: 'p-2' },
            english.t,
        ).catch((error: unknown) => error);
        expect(refused).toBeInstanceOf(ExchangeRefusal);
        expect((refused as Error).message).toContain(
            'This bill’s customer isn’t on this PC yet',
        );
    });
});

type Handler = (args: Record<string, unknown> | undefined) => unknown;

function rust(handlers: Record<string, Handler>) {
    const calls: [string, Record<string, unknown> | undefined][] = [];
    invoke.mockImplementation(
        async (command: string, args?: Record<string, unknown>) => {
            calls.push([command, args]);
            const handler = handlers[command];

            return handler === undefined ? null : handler(args);
        },
    );

    return calls;
}

function renderScreen() {
    return render(
        <UiTextProvider text={english}>
            <SaleScreen locale="en" />
        </UiTextProvider>,
    );
}

describe('a return at the sale screen', () => {
    it('is offered only with sales.return', async () => {
        rust({
            billing_context: () => ({ ...context, returns: null }),
            device_status: () => ({ branch: 'Gwalior', counter: 'DEV1' }),
        });

        renderScreen();
        await screen.findByLabelText('Scan a barcode, or type a name or SKU');

        expect(
            screen.queryByRole('button', { name: /Take a return/ }),
        ).toBeNull();
    });

    it('offers an exchange only with sales.bill too', async () => {
        for (const exchanges of [false, true]) {
            rust({
                billing_context: () => ({ ...context, exchanges }),
                device_status: () => ({ branch: 'Gwalior', counter: 'DEV1' }),
                return_find: () => ({ bill: fresh, refused: null }),
            });

            renderScreen();
            await screen.findByLabelText(
                'Scan a barcode, or type a name or SKU',
            );
            fireEvent.click(
                screen.getByRole('button', { name: /Take a return/ }),
            );
            const number = screen.getByLabelText('Bill number');
            fireEvent.change(number, { target: { value: '3' } });
            await act(async () => {
                fireEvent.submit(number.closest('form') as HTMLFormElement);
            });
            await act(async () => {
                await new Promise((resolve) => setTimeout(resolve, 0));
            });

            expect(
                screen.queryByRole('button', {
                    name: 'Exchange for other items',
                }) !== null,
            ).toBe(exchanges);
            cleanup();
        }
    });

    it('finds this PC’s bill, takes the return and saves it, the bill kept behind', async () => {
        const calls = rust({
            billing_context: () => context,
            device_status: () => ({ branch: 'Gwalior', counter: 'DEV1' }),
            return_find: () => ({ bill: fresh, refused: null }),
            return_save: () => ({
                saved: {
                    id: NOTE,
                    number: 'DEV1/R2627/0001',
                    entry: { date: '2026-12-30' },
                },
                refused: null,
            }),
            begin_print: () => 'token-1',
            note_print: () => ({
                prints: 1,
                printed: '30 Dec 2026, 6:05 pm',
                drawer: true,
            }),
        });
        const print = vi.spyOn(window, 'print').mockImplementation(() => {});

        renderScreen();
        const scan = await screen.findByLabelText(
            'Scan a barcode, or type a name or SKU',
        );
        fireEvent.click(screen.getByRole('button', { name: /Take a return/ }));

        const number = screen.getByLabelText('Bill number');
        fireEvent.change(number, { target: { value: '3' } });
        await act(async () => {
            fireEvent.submit(number.closest('form') as HTMLFormElement);
        });
        await act(async () => {
            await new Promise((resolve) => setTimeout(resolve, 0));
        });
        // The billing screen stays, hidden, with its open bill.
        expect(scan.closest('[hidden]')).not.toBeNull();

        await act(async () => {
            fireEvent.change(
                screen.getByLabelText(
                    'How many Shirt (5% off) come back, in pcs',
                ),
                { target: { value: '1' } },
            );
        });
        await act(async () => {
            await new Promise((resolve) => setTimeout(resolve, 0));
        });
        fireEvent.keyDown(window, { key: 'F9' });
        await act(async () => {
            fireEvent.click(
                screen.getByRole('button', { name: 'Save and print' }),
            );
        });

        const saved = calls.find(([command]) => command === 'return_save');
        expect(saved?.[1]).toMatchObject({
            note: {
                bill_id: BILL,
                lines: [{ invoice_line_no: 1, quantity: '1' }],
                refunds: [{ mode: 'cash', amount_paise: 75_900 }],
            },
        });
        expect(
            screen.getByText('Saved: credit note DEV1/R2627/0001'),
        ).toBeTruthy();
        // It prints on the receipt printer (A7-1c), started with the Save
        // click, never through the print dialog.
        await act(async () => {
            await new Promise((resolve) => setTimeout(resolve, 0));
        });
        expect(
            calls.find(([command]) => command === 'begin_print')?.[1],
        ).toMatchObject({ purpose: 'print' });
        expect(
            calls.find(([command]) => command === 'note_print')?.[1],
        ).toEqual({
            token: 'token-1',
            purpose: 'print',
            id: NOTE,
            format: 'receipt',
            nothingCameOut: false,
        });
        expect(calls.some(([command]) => command === 'bill_print')).toBe(false);
        expect(print).not.toHaveBeenCalled();
        expect(
            screen.getByRole('button', { name: 'Print again' }),
        ).toBeTruthy();
        print.mockRestore();

        fireEvent.click(
            screen.getByRole('button', { name: 'Back to billing' }),
        );
        expect(scan.closest('[hidden]')).toBeNull();
    });
});
