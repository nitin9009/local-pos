import { UiTextProvider } from '@local-pos/ui';
import type { PreviewRequest } from '@local-pos/ui';
import {
    act,
    cleanup,
    fireEvent,
    render,
    screen,
    within,
} from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { BillingContext, ShopRow } from './billing';
import { textFor } from './i18n';

const invoke = vi.fn();
vi.mock('@tauri-apps/api/core', () => ({
    invoke: (...args: unknown[]) => invoke(...args),
}));

const {
    financialYear,
    legalName,
    lookupCustomers,
    addCustomerHere,
    creditStandingHere,
    lookupItems,
    openBill,
    previewBill,
    refusalText,
    SaleScreen,
    saveBill,
    saveRefusal,
    tillOf,
    withCode,
} = await import('./billing');

const BILL = '0194f3a0-0000-7000-8000-0000000000b1';
const words = {
    counter: 'DEV1',
    formatDate: (date: string) => `on ${date}`,
};

const english = textFor('en').t;

/** DEV1 on staging, as the #182 check read it. */
const dev1: ShopRow = {
    company_id: '0194f3a0-0000-7000-8000-0000000000a1',
    name: 'Gwalior POS',
    legal_name: '',
    address: 'QA test address, Gwalior, Madhya Pradesh 474001',
    signatory: 'QA Test Signatory',
    gstin: '23ZZZCQ9999Z1Z0',
    state_code: '23',
    branch_code: 'GWLPOS',
    counter_code: 'DEV1',
    six_digit_hsn: [
        { financial_year: 2026, required: false },
        { financial_year: 2027, required: false },
    ],
    einvoicing_from: null,
};

const context: BillingContext = {
    shop: dev1,
    refusal: null,
    rounding: '1.00',
    payment_modes: ['cash', 'upi', 'card'],
    paper: '80mm',
    upi_id: '',
    max_discount_basis_points: 1000,
    returns: null,
    exchanges: false,
};

const pcs = { symbol: 'pcs', system_key: 'pcs', uqc: 'PCS', decimals: 0 };
const RICE = '0194f3a0-0000-7000-8000-000000000012';

/** Rice at ₹550 with 5% GST included, as the recorded pull holds it. */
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
                unit: pcs,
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

type Handler = (args: Record<string, unknown> | undefined) => unknown;

function rust(handlers: Record<string, Handler>) {
    const calls: [string, Record<string, unknown> | undefined][] = [];
    invoke.mockImplementation(
        async (command: string, args?: Record<string, unknown>) => {
            calls.push([command, args]);
            const handler = handlers[command];
            if (handler === undefined) {
                return null;
            }
            return handler(args);
        },
    );

    return calls;
}

function request(lines: PreviewRequest['lines']): PreviewRequest {
    return {
        seq: 7,
        lines,
        bill_discount_basis_points: null,
        bill_discount_paise: null,
        party_id: null,
        buyer: null,
    };
}

const riceLine = {
    variant_id: RICE,
    quantity: '2',
    pack_id: null,
    discount_basis_points: null,
    discount_paise: null,
};

afterEach(() => {
    cleanup();
    invoke.mockReset();
});

describe('the shop', () => {
    it('shows the business name when there is no legal name', () => {
        expect(legalName(dev1)).toBe('Gwalior POS');
        expect(legalName({ ...dev1, legal_name: 'Gwalior Retail LLP' })).toBe(
            'Gwalior Retail LLP',
        );
    });

    it('names a code once when the name is the same', () => {
        expect(withCode('Gwalior', 'GWLPOS')).toBe('Gwalior (GWLPOS)');
        expect(withCode('DEV1', 'DEV1')).toBe('DEV1');
        expect(withCode(null, 'DEV1')).toBe('DEV1');
        expect(withCode('Front', null)).toBe('Front');
    });

    it('says why it can’t bill', () => {
        expect(refusalText('no_gstin', english)).toContain('no GSTIN');
        expect(refusalText('no_state', english)).toContain('no state');
        expect(refusalText('no_shop', english)).toContain('hasn’t come');
    });

    it('puts a day in its financial year', () => {
        expect(financialYear('2026-04-01')).toBe(2026);
        expect(financialYear('2027-03-31')).toBe(2026);
        expect(financialYear('2026-12-28')).toBe(2026);
    });
});

describe('the preview', () => {
    it('works the bill out here from the local data, asking Rust only for the items', async () => {
        const calls = rust({ bill_catalogue: () => catalogue });

        const answer = await previewBill(
            request([riceLine]),
            context,
            dev1,
            '2026-12-28',
            english,
        );

        expect(calls.map(([command]) => command)).toEqual(['bill_catalogue']);
        expect(calls[0]?.[1]).toEqual({
            variantIds: [RICE],
            packIds: [],
            partyId: null,
        });
        expect(answer.seq).toBe(7);
        expect(answer.errors).toBeNull();
        const bill = answer.bill;
        if (bill === null) {
            throw new Error('The bill was refused.');
        }
        expect(bill.document_kind).toBe('tax_invoice');
        expect(bill.place_of_supply).toEqual({
            code: '23',
            name: 'Madhya Pradesh',
        });
        expect(bill.inter_state).toBe(false);
        expect(bill.lines[0]?.name).toBe('Basmati Rice (5 kg)');
        expect(bill.lines[0]?.per_unit).toBe('pc');
        expect(bill.totals.total_paise).toBe(110_000);
        expect(
            bill.totals.taxable_paise +
                bill.totals.cgst_paise +
                bill.totals.sgst_paise,
        ).toBe(110_000);
        expect(bill.totals.cgst_paise).toBe(bill.totals.sgst_paise);
    });

    it('answers an empty bill without reading anything', async () => {
        const calls = rust({});

        expect(
            await previewBill(
                request([]),
                context,
                dev1,
                '2026-12-28',
                english,
            ),
        ).toEqual({ seq: 7, bill: null, errors: null });
        expect(calls).toEqual([]);
    });

    it('refuses a day whose HSN rule hasn’t come', async () => {
        rust({ bill_catalogue: () => catalogue });

        const answer = await previewBill(
            request([riceLine]),
            context,
            dev1,
            '2028-04-01',
            english,
        );

        expect(answer.bill).toBeNull();
        expect(answer.errors?.bill).toContain('HSN rule');
    });

    it('refuses an item it can’t find, as the builder does', async () => {
        rust({ bill_catalogue: () => ({ ...catalogue, variants: [] }) });

        const answer = await previewBill(
            request([riceLine]),
            context,
            dev1,
            '2026-12-28',
            english,
        );

        expect(answer.bill).toBeNull();
        expect(Object.keys(answer.errors ?? {})).toEqual([
            'lines.0.variant_id',
        ]);
    });

    it('shows a failed read as the bill’s refusal, never the server', async () => {
        rust({
            bill_catalogue: () => {
                throw 'read_failed';
            },
        });

        const answer = await previewBill(
            request([riceLine]),
            context,
            dev1,
            '2026-12-28',
            english,
        );

        expect(answer.errors?.bill).toContain('could not be read on this PC');
    });
});

describe('finding', () => {
    it('lists items with their units as the server shows them', async () => {
        rust({
            bill_lookup: () => ({
                exact: true,
                matches: [
                    {
                        variant_id: RICE,
                        name: 'Toor Dal',
                        sku: 'DAL-1KG',
                        unit: pcs,
                        pack_id: null,
                        packs: [
                            {
                                id: 'p',
                                unit: {
                                    symbol: 'box',
                                    system_key: null,
                                    uqc: 'BOX',
                                    decimals: 0,
                                },
                                factor: '12',
                            },
                        ],
                    },
                ],
            }),
        });

        const found = await lookupItems('DAL-1KG', english);

        expect(found.exact).toBe(true);
        expect(found.matches[0]).toMatchObject({
            unit: 'pcs',
            per_unit: 'pc',
            packs: [{ unit: 'box', per_unit: 'box', factor: '12' }],
        });
    });

    it('finds customers by phone or GSTIN only, naming their state', async () => {
        rust({
            find_customers: (args) => {
                if (args?.text === 'Meena') {
                    throw 'not_phone_or_gstin';
                }
                return [
                    {
                        id: 'c',
                        name: 'Meena Joshi',
                        gstin: null,
                        phone: '98xxxxxx02',
                        state_code: '23',
                    },
                ];
            },
        });

        expect(await lookupCustomers('9876500002', english)).toEqual({
            error: null,
            customers: [
                {
                    id: 'c',
                    name: 'Meena Joshi',
                    gstin: null,
                    phone: '98xxxxxx02',
                    state: { code: '23', name: 'Madhya Pradesh' },
                },
            ],
        });
        expect((await lookupCustomers('Meena', english)).error).toBe(
            'Type a 10-digit phone number or a 15-character GSTIN.',
        );
    });

    it('adds a customer on this PC, naming their state, and says why one isn’t added', async () => {
        const asked: unknown[] = [];
        rust({
            customer_add: (args) => {
                asked.push(args);
                if (args?.name === 'Patil Stores') {
                    return { customer: null, refused: 'gstin_on_file' };
                }
                if (args?.name === 'Broken') {
                    throw 'read_failed';
                }
                return {
                    customer: {
                        id: 'n',
                        name: 'Sunita Rao',
                        gstin: null,
                        phone: '98xxxxxx45',
                        state_code: '27',
                        has_address: false,
                    },
                    refused: null,
                };
            },
        });

        expect(
            await addCustomerHere(
                { id: 'n', name: 'Sunita Rao', text: '98220 12345' },
                english,
            ),
        ).toEqual({
            customer: {
                id: 'n',
                name: 'Sunita Rao',
                gstin: null,
                phone: '98xxxxxx45',
                state: { code: '27', name: 'Maharashtra' },
                has_address: false,
            },
            errors: {},
        });
        expect(asked[0]).toEqual({
            id: 'n',
            name: 'Sunita Rao',
            text: '98220 12345',
        });
        expect(
            (
                await addCustomerHere(
                    { id: 'm', name: 'Patil Stores', text: '27AABCS1429B1ZU' },
                    english,
                )
            ).errors,
        ).toEqual({
            customer:
                'A customer already has this GSTIN. Cancel and find them again.',
        });
        expect(
            (
                await addCustomerHere(
                    { id: 'k', name: 'Broken', text: '9822012345' },
                    english,
                )
            ).errors,
        ).toEqual({
            customer:
                'The customer could not be saved on this PC. Try again; if it keeps happening, restart the app.',
        });
    });
});

function renderScreen(locale: 'en' | 'hi' = 'en') {
    return render(
        <UiTextProvider text={textFor(locale)}>
            <SaleScreen locale={locale} />
        </UiTextProvider>,
    );
}

describe('the sale screen', () => {
    it('shows DEV1’s shop with both codes, and the bill screen', async () => {
        rust({
            billing_context: () => context,
            device_status: () => ({ branch: 'Gwalior', counter: 'DEV1' }),
        });

        renderScreen();
        const header = await screen.findByRole('banner');

        expect(
            within(header).getByRole('heading', { name: 'Gwalior POS' }),
        ).toBeTruthy();
        const text = header.textContent ?? '';
        expect(text).toContain('Legal nameGwalior POS');
        expect(text).toContain('23ZZZCQ9999Z1Z0');
        expect(text).toContain('Madhya Pradesh (23)');
        expect(text).toContain('Gwalior (GWLPOS)');
        expect(text).toContain('CounterDEV1');
        // Printing shows only the bill's copy (A5-2).
        expect(header.className).toContain('print:hidden');
        expect(
            screen.getByLabelText('Scan a barcode, or type a name or SKU'),
        ).toBeTruthy();
    });

    it('asks for the float first while no shift is open, and bills once it is (A8-3a)', async () => {
        const noShift = {
            required: true,
            blind_count: true,
            may_own: true,
            may_approve: false,
            open: null,
            awaiting: [],
            today: '2026-12-28',
            pay: { reasons: [], accounts: [], warn_above_paise: 0 },
            cash_moves: false,
        };
        const open = {
            ...noShift,
            open: {
                id: '0194f3a0-0000-7000-8000-000000000a01',
                business_date: '2026-12-28',
                opened_at: '2026-12-28T03:30:00.000Z',
                opened_by: 'Priya',
                holder: 'Priya',
                held_by_me: true,
                float_paise: 50_000,
                moves: [],
                expected: null,
                may_report: false,
            },
        };
        const calls = rust({
            billing_context: () => context,
            device_status: () => ({ branch: 'Gwalior', counter: 'DEV1' }),
            shift_state: () => noShift,
            shift_open: () => ({ shift: open, refused: null }),
        });

        renderScreen();
        const float = await screen.findByLabelText('Float in the drawer (₹)');

        expect(
            screen.queryByLabelText('Scan a barcode, or type a name or SKU'),
        ).toBeNull();
        fireEvent.change(float, { target: { value: '500' } });
        fireEvent.click(screen.getByRole('button', { name: 'Open the shift' }));

        expect(
            await screen.findByLabelText(
                'Scan a barcode, or type a name or SKU',
            ),
        ).toBeTruthy();
        const opened = calls.find(([command]) => command === 'shift_open');
        expect(opened?.[1]).toMatchObject({ floatPaise: 50_000 });
        // Beside "Take a return": no height to spare for a bar.
        expect(
            screen.getByRole('button', { name: 'Close the shift' }),
        ).toBeTruthy();
        // No cash moves on the app until A8-3b.
        expect(
            screen.queryByRole('button', { name: /Cash to the safe/ }),
        ).toBeNull();
    });

    it.each([
        ['no_shop', 'hasn’t come from the server'],
        ['no_gstin', 'its company has no GSTIN'],
        ['no_state', 'its company has no state'],
    ] as const)(
        'refuses to bill with %s and says why',
        async (refusal, why) => {
            rust({
                billing_context: () => ({
                    ...context,
                    shop: refusal === 'no_shop' ? null : dev1,
                    refusal,
                }),
                device_status: () => ({ branch: 'Gwalior', counter: 'DEV1' }),
            });

            renderScreen();

            expect((await screen.findByRole('status')).textContent).toContain(
                why,
            );
            expect(
                screen.queryByLabelText(
                    'Scan a barcode, or type a name or SKU',
                ),
            ).toBeNull();
        },
    );

    it('says why in Hindi too', async () => {
        rust({
            billing_context: () => ({ ...context, refusal: 'no_gstin' }),
            device_status: () => ({ branch: null, counter: null }),
        });

        renderScreen('hi');

        expect((await screen.findByRole('status')).textContent).toContain(
            'GSTIN',
        );
        expect((await screen.findByRole('status')).textContent).not.toContain(
            'This counter',
        );
    });

    it('never logs what was searched for', async () => {
        const calls = rust({
            billing_context: () => context,
            device_status: () => ({ branch: 'Gwalior', counter: 'DEV1' }),
            bill_lookup: () => {
                throw 'read_failed';
            },
        });

        renderScreen();
        const scan = await screen.findByLabelText(
            'Scan a barcode, or type a name or SKU',
        );
        await act(async () => {
            fireEvent.change(scan, { target: { value: 'secret basmati' } });
            fireEvent.keyDown(scan, { key: 'Enter' });
            const form = scan.closest('form');
            if (form !== null) {
                fireEvent.submit(form);
            }
        });

        expect(calls.some(([command]) => command === 'bill_lookup')).toBe(true);
        const logged = calls
            .filter(([command]) => command !== 'bill_lookup')
            .map(([, args]) => JSON.stringify(args ?? {}));
        expect(logged.join(' ')).not.toContain('basmati');
    });

    it('says when the open bill was saved before the app closed', async () => {
        const calls = rust({
            billing_context: () => context,
            device_status: () => ({ branch: 'Gwalior', counter: 'DEV1' }),
            bill_open: () => ({
                open: {
                    id: BILL,
                    bill: { id: BILL, lines: [], billDiscount: null },
                    figures: null,
                    held: null,
                    recalled: null,
                    customer: null,
                },
                held_from: null,
            }),
            bill_saved: () => ({ number: 'DEV1/2627/00007' }),
        });

        renderScreen();

        expect(
            (await screen.findByText(/was saved before the app closed/))
                .textContent,
        ).toBe(
            'Bill DEV1/2627/00007 was saved before the app closed. Start the next bill.',
        );
        expect(calls).toContainEqual(['bill_saved', { id: BILL }]);
    });
});

describe('saving a bill (A5-1)', () => {
    const saveRequest = {
        ...request([riceLine]),
        id: BILL,
        payments: [
            { mode: 'cash', amount_paise: 110_000, tendered_paise: 200_000 },
        ],
    };

    it('sends Rust the bill as worked out, every figure printed, and shows its number', async () => {
        const calls = rust({
            bill_catalogue: () => catalogue,
            bill_save: () => ({
                saved: {
                    id: BILL,
                    doc_type: 'sales_invoice',
                    number: 'DEV1/2627/00001',
                    entry: { buyer: null, buyer_gstin: null },
                },
                refused: null,
            }),
        });

        const answer = await saveBill(
            saveRequest,
            context,
            dev1,
            words,
            english,
        );

        const sent = calls.find(([command]) => command === 'bill_save')?.[1];
        const body = sent?.bill as Record<string, unknown> & {
            lines: Record<string, unknown>[];
        };
        expect(body.id).toBe(BILL);
        expect(body.place_of_supply).toBe('23');
        expect(body.inter_state).toBe(false);
        expect(body.prices_include_tax).toBe(true);
        expect(body.rounding).toBe('1.00');
        expect(body.total_paise).toBe(110_000);
        expect(body.buyer).toBeNull();
        expect(body.payments).toEqual(saveRequest.payments);
        expect(body.lines[0]).toMatchObject({
            variant_id: RICE,
            pack_id: null,
            quantity: '2',
            factor: '1',
            unit_price_paise: 55_000,
            price_source: expect.any(String),
            tax_kind: 'taxable',
            tax_rate: '5',
            total_paise: 110_000,
        });
        // The receipt as the screen showed it goes with the bill (A5-2): the
        // header from the shop, the counter's code and every line's figures.
        const receipt = body.receipt as {
            header: Record<string, unknown>;
            counter: string | null;
            bill: {
                document_kind: string;
                lines: Record<string, unknown>[];
                totals: { total_paise: number };
            };
        };
        expect(receipt.header).toMatchObject({
            name: dev1.name,
            gstin: dev1.gstin,
            state_code: dev1.state_code,
        });
        expect(receipt.counter).toBe(dev1.counter_code);
        expect(receipt.bill.document_kind).toBe('tax_invoice');
        expect(receipt.bill.lines).toHaveLength(1);
        expect(receipt.bill.lines[0]).toMatchObject({
            hsn: expect.anything(),
            quantity: '2',
            total_paise: 110_000,
        });
        expect(receipt.bill.totals.total_paise).toBe(110_000);
        expect(answer.errors).toBeNull();
        expect(answer.invoice?.number).toBe('DEV1/2627/00001');
        expect(answer.invoice?.bill.totals.total_paise).toBe(110_000);
        expect(answer.invoice?.payments).toEqual(saveRequest.payments);
    });

    it('names the document and the back-office setting when there is no series', () => {
        const invoice = saveRefusal(
            {
                key: 'no_series',
                doc_type: 'sales_invoice',
                field: null,
                date: null,
            },
            words,
            english,
        ).bill;
        expect(invoice).toContain(
            'This counter can’t number tax invoices yet.',
        );
        expect(invoice).toContain('Business → Settings');
        expect(invoice).toContain('“Counter: DEV1” under “Settings for”');
        expect(invoice).toContain('“Invoice number format”');

        const supply = saveRefusal(
            {
                key: 'no_series',
                doc_type: 'bill_of_supply',
                field: null,
                date: null,
            },
            words,
            english,
        ).bill;
        expect(supply).toContain(
            'This counter can’t number bills of supply yet.',
        );
        expect(supply).toContain('“Bill of supply number format”');
    });

    it('says why the clock refused the save', () => {
        expect(
            saveRefusal(
                {
                    key: 'date_behind',
                    doc_type: null,
                    field: null,
                    date: '2026-12-29',
                },
                words,
                english,
            ).bill,
        ).toContain(
            'before on 2026-12-29, the date of the last bill saved here',
        );
        expect(
            saveRefusal(
                {
                    key: 'clock_behind',
                    doc_type: null,
                    field: null,
                    date: null,
                },
                words,
                english,
            ).bill,
        ).toContain('clock is behind a time it has already seen');
        expect(
            saveRefusal(
                {
                    key: 'address_needed',
                    doc_type: null,
                    field: null,
                    date: null,
                },
                words,
                english,
            ),
        ).toHaveProperty('buyer.address');
    });

    it('says when the bill is outside the shift it must be in (A8-3a)', () => {
        const refused = (key: string) =>
            saveRefusal(
                { key, doc_type: null, field: null, date: null },
                words,
                english,
            );

        expect(refused('no_shift')).toEqual({ bill: 'Open a shift first.' });
        expect(refused('shift_not_yours')).toEqual({
            bill: 'Another cashier holds the shift here. Take it over first.',
        });
    });

    it('shows a failed save as the PC’s, never the server’s, and saves nothing', async () => {
        rust({
            bill_catalogue: () => catalogue,
            bill_save: () => {
                throw new Error('save_failed');
            },
        });

        const answer = await saveBill(
            saveRequest,
            context,
            dev1,
            words,
            english,
        );

        expect(answer.invoice).toBeNull();
        expect(answer.errors?.payments).toContain(
            'The bill wasn’t saved on this PC, and nothing was printed.',
        );
    });

    it('doesn’t ask Rust to save a bill the builder refuses', async () => {
        const calls = rust({
            bill_catalogue: () => ({ ...catalogue, variants: [] }),
        });

        const answer = await saveBill(
            saveRequest,
            context,
            dev1,
            words,
            english,
        );

        expect(answer.invoice).toBeNull();
        expect(calls.map(([command]) => command)).not.toContain('bill_save');
    });

    it('finds an open bill already saved, and opens it no more', async () => {
        rust({
            bill_open: () => ({
                open: {
                    id: BILL,
                    bill: { id: BILL, lines: [], billDiscount: null },
                    figures: null,
                    held: null,
                    recalled: null,
                    customer: null,
                },
                held_from: null,
            }),
            bill_saved: () => ({ number: 'DEV1/2627/00001' }),
        });

        expect(await openBill()).toEqual({
            kept: null,
            heldFrom: null,
            savedAs: 'DEV1/2627/00001',
        });
    });

    it('offers credit where the counter takes it (A8-2)', () => {
        const till = tillOf(
            { ...context, payment_modes: ['cash', 'credit', 'upi'] },
            dev1,
            { branch: null, counter: null },
            '2026-12-29',
        );

        expect(till.payment_modes).toEqual(['cash', 'credit', 'upi']);
    });

    it('reads what a customer may have on credit, with when the balance was read (A8-2)', async () => {
        rust({
            credit_standing: (args) =>
                args?.partyId === 'p-1'
                    ? {
                          kind: 'limited',
                          limit_paise: 100_000,
                          balance_paise: 90_100,
                          unsent_paise: 0,
                          left_paise: 9_900,
                          as_of: '2026-12-31T08:17:00Z',
                      }
                    : args?.partyId === 'p-2'
                      ? { kind: 'needs_limit' }
                      : null,
        });

        expect(await creditStandingHere('p-1', (iso) => `at ${iso}`)).toEqual({
            kind: 'limited',
            limit_paise: 100_000,
            left_paise: 9_900,
            as_of_shown: 'at 2026-12-31T08:17:00Z',
        });
        expect(await creditStandingHere('p-2', (iso) => iso)).toEqual({
            kind: 'needs_limit',
        });
        expect(await creditStandingHere('p-3', (iso) => iso)).toBeNull();
    });

    it('says why the save refused credit, with what is left', () => {
        const words = { counter: 'Till 1', formatDate: (date: string) => date };
        const refused = (key: string, extra = {}) =>
            saveRefusal(
                { key, doc_type: null, field: null, date: null, ...extra },
                words,
                english,
            ).payments;

        expect(
            refused('credit_over', { limit_paise: 100_000, left_paise: 1_900 }),
        ).toBe(
            'This bill takes the customer over their credit limit of ₹1,000: ₹19 is left. Take the rest by another mode.',
        );
        expect(
            refused('credit_over', { limit_paise: 100_000, left_paise: 0 }),
        ).toBe(
            'The customer has no credit left (limit ₹1,000). Take the payment by another mode.',
        );
        expect(refused('credit_needs_limit')).toBe(
            'Credit needs a credit limit set in the back office. Take cash, UPI or card.',
        );
    });
});
