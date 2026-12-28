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
    lookupItems,
    previewBill,
    refusalText,
    SaleScreen,
    withCode,
} = await import('./billing');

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
        expect(
            screen.getByLabelText('Scan a barcode, or type a name or SKU'),
        ).toBeTruthy();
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

    it('takes no payment yet: F9 says so', async () => {
        rust({
            billing_context: () => context,
            device_status: () => ({ branch: 'Gwalior', counter: 'DEV1' }),
        });

        renderScreen();
        await screen.findByLabelText('Scan a barcode, or type a name or SKU');
        await act(async () => {
            fireEvent.keyDown(window, { key: 'F9' });
        });

        expect(document.body.textContent).toContain(
            'Taking payment and saving bills come in the next update of the counter app.',
        );
    });
});
