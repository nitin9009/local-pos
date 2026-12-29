import { BillingScreen, figureChanges, figuresOf } from '@local-pos/ui';
import type {
    BillHolds,
    BillingTill,
    BillLine,
    CounterMatch,
    HeldFigures,
    HeldSummary,
    KeptBill,
    PreviewBill,
    PreviewRequest,
    RecalledBill,
    SaveAnswer,
    SaveRequest,
} from '@local-pos/ui';
import {
    act,
    cleanup,
    fireEvent,
    render,
    screen,
    within,
} from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';

/*
 * Holding and recalling bills (A4-2), in the counter app only: the web
 * counter passes no `holds`, so Shift+F2 and Shift+F9 stay reserved there.
 */

afterEach(() => {
    cleanup();
});

const till: BillingTill = {
    id: '',
    name: 'DEV1',
    code: 'DEV1',
    branch: 'Gwalior',
    payment_modes: ['cash'],
    max_discount_basis_points: 1000,
    paper: '80mm',
    registered: true,
    receipt: {
        name: 'Gwalior POS',
        legal_name: 'Gwalior POS',
        gstin: '23ZZZCQ9999Z1Z0',
        address: 'QA test address',
        state_code: '23',
        state_name: 'Madhya Pradesh',
        intra_state_levy: 'SGST',
        signatory: '',
    },
    upi_id: '',
    buyer_details_from_paise: 5_000_000,
    states: [{ code: '23', name: 'Madhya Pradesh' }],
    today: '2026-12-28',
    returns: null,
};

const dal: CounterMatch = {
    variant_id: 'v-dal',
    name: 'Toor Dal',
    sku: 'DAL-1KG',
    unit: 'pcs',
    per_unit: 'pc',
    decimals: 0,
    pack_id: null,
    packs: [],
};

/** Today's price and rate, changed by a test to show a recall re-pricing. */
const today = { price: 16_500, rate: '5.000' };

function billFor(request: PreviewRequest): PreviewBill {
    const lines = request.lines.map((line) => {
        const total = today.price * Number(line.quantity);

        return {
            variant_id: line.variant_id,
            name: 'Toor Dal',
            hsn: '0713',
            uqc: 'PCS',
            unit: 'pcs',
            per_unit: 'pc',
            quantity: line.quantity,
            tax_kind: 'taxable',
            price_paise: today.price,
            gross_paise: total,
            discount_paise: 0,
            taxable_paise: total - 786,
            rate: today.rate,
            cess_rate: '0.000',
            tax_paise: 786,
            total_paise: total,
        };
    });
    const total = lines.reduce((sum, line) => sum + line.total_paise, 0);

    return {
        date: '2026-12-28',
        buyer: null,
        document_kind: 'tax_invoice',
        place_of_supply: { code: '23', name: 'Madhya Pradesh' },
        inter_state: false,
        prices_include_tax: true,
        lines,
        tax_summary: [],
        totals: {
            gross_paise: total,
            discount_paise: 0,
            taxable_paise: total - 786,
            exempt_paise: 0,
            nil_rated_paise: 0,
            non_gst_paise: 0,
            cgst_paise: 393,
            sgst_paise: 393,
            igst_paise: 0,
            cess_paise: 0,
            round_off_paise: 0,
            total_paise: total,
        },
    };
}

const HELD_ID = '0194f3a0-0000-7000-8000-000000000901';

const heldDal: HeldSummary = {
    id: HELD_ID,
    held_by: 'Asha',
    held_at: '2026-12-28T10:00:00.000Z',
    line_count: 1,
    total_paise: 33_000,
};

const line: BillLine = {
    key: 1,
    match: dal,
    quantity: '2',
    packId: null,
    discount: null,
};

const recalled: RecalledBill = {
    id: HELD_ID,
    lines: [line],
    billDiscount: null,
    customer: null,
    figures: {
        lines: [
            {
                variant_id: 'v-dal',
                pack_id: null,
                name: 'Toor Dal',
                price_paise: 16_500,
                rate: '5.000',
                total_paise: 33_000,
            },
        ],
        total_paise: 33_000,
    },
    held: { name: 'Asha', at: '2026-12-28T10:00:00.000Z' },
    recalled: { name: 'Raju', at: '2026-12-28T11:00:00.000Z' },
};

function holdsWith(overrides: Partial<BillHolds> = {}): BillHolds {
    return {
        limit: 10,
        formatTime: (iso) => `at ${iso.slice(11, 16)}`,
        hold: vi.fn(async () => null),
        list: vi.fn(async () => [heldDal]),
        recall: vi.fn(async () => ({ bill: recalled, error: null })),
        discard: vi.fn(async () => null),
        ...overrides,
    };
}

function renderScreen(
    holds?: BillHolds,
    kept: KeptBill | null = null,
    save?: (request: SaveRequest) => Promise<SaveAnswer>,
) {
    const keeper = {
        keepsCustomer: true,
        load: () => kept,
        keep: vi.fn(),
        clear: vi.fn(),
    };
    render(
        <BillingScreen
            till={till}
            lookup={async () => ({ exact: true, matches: [dal] })}
            preview={async (request) => ({
                seq: request.seq,
                bill: request.lines.length === 0 ? null : billFor(request),
                errors: null,
            })}
            upiQr={async () => null}
            findCustomers={async () => ({ customers: [], error: null })}
            formatDate={(date) => date}
            keeper={holds === undefined ? undefined : keeper}
            holds={holds}
            save={save}
            printing={save === undefined}
        />,
    );

    return keeper;
}

async function press(key: string, shiftKey = false) {
    await act(async () => {
        fireEvent.keyDown(window, { key, shiftKey });
    });
}

async function scanDal() {
    const scan = screen.getByLabelText('Scan a barcode, or type a name or SKU');
    await act(async () => {
        fireEvent.change(scan, { target: { value: 'DAL-1KG' } });
        fireEvent.submit(scan.closest('form') as HTMLFormElement);
    });
}

function status(): string {
    return screen
        .getAllByRole('status')
        .map((node) => node.textContent)
        .join(' ');
}

describe('the figures kept with a held bill', () => {
    it('are the bill’s lines and total, only once every line is worked out', () => {
        const request: PreviewRequest = {
            seq: 1,
            lines: [
                {
                    variant_id: 'v-dal',
                    quantity: '2',
                    pack_id: null,
                    discount_basis_points: null,
                    discount_paise: null,
                },
            ],
            bill_discount_basis_points: null,
            bill_discount_paise: null,
            party_id: null,
            buyer: null,
        };
        const bill = billFor(request);

        expect(figuresOf(bill, [line])).toEqual(recalled.figures);
        expect(figuresOf(null, [line])).toBeNull();
        expect(figuresOf(bill, [line, { ...line, key: 2 }])).toBeNull();
    });

    it('show each price, rate and total that changed', () => {
        const held = recalled.figures as HeldFigures;
        const now = billFor({
            seq: 1,
            lines: [
                {
                    variant_id: 'v-dal',
                    quantity: '2',
                    pack_id: null,
                    discount_basis_points: null,
                    discount_paise: null,
                },
            ],
            bill_discount_basis_points: null,
            bill_discount_paise: null,
            party_id: null,
            buyer: null,
        });

        expect(figureChanges(held, now)).toEqual([]);
        expect(
            figureChanges(held, {
                ...now,
                lines: now.lines.map((one) => ({
                    ...one,
                    price_paise: 17_000,
                    rate: '12',
                })),
                totals: { ...now.totals, total_paise: 34_000 },
            }),
        ).toEqual([
            { kind: 'price', name: 'Toor Dal', before: 16_500, after: 17_000 },
            { kind: 'rate', name: 'Toor Dal', before: '5', after: '12' },
            { kind: 'total', before: 33_000, after: 34_000 },
        ]);
    });
});

describe('on the web counter', () => {
    it('keeps Shift+F2 and Shift+F9 reserved, and out of the key list', async () => {
        renderScreen();
        await press('F2', true);

        expect(status()).toContain(
            'Holding and recalling bills come in a later update of the counter app.',
        );
        const keys = screen.getByRole('region', { name: 'Keys' });
        expect(within(keys).queryByText('Shift+F2')).toBeNull();
        expect(within(keys).queryByText('Shift+F9')).toBeNull();
    });
});

describe('in the counter app', () => {
    it('shows Shift+F2 and Shift+F9 on their buttons', () => {
        renderScreen(holdsWith());

        expect(
            screen
                .getByRole('button', { name: /^Hold the bill/ })
                .getAttribute('aria-keyshortcuts'),
        ).toBe('Shift+F2');
        expect(
            screen
                .getByRole('button', { name: /^Recall a held bill/ })
                .getAttribute('aria-keyshortcuts'),
        ).toBe('Shift+F9');
    });

    it('holds the bill with its figures and starts a new one', async () => {
        const holds = holdsWith();
        renderScreen(holds);
        await scanDal();
        await press('F2', true);

        expect(holds.hold).toHaveBeenCalledTimes(1);
        const [bill, figures] = vi.mocked(holds.hold).mock.calls[0] ?? [];
        expect(bill?.lines.map((one) => one.match.variant_id)).toEqual([
            'v-dal',
        ]);
        expect(figures?.total_paise).toBe(16_500);
        expect(status()).toContain('The bill is held.');
        expect(screen.queryByText('Toor Dal')).toBeNull();
    });

    it('says plainly when the limit is reached, keeping the bill', async () => {
        const holds = holdsWith({
            hold: vi.fn(
                async () =>
                    '10 bills are held, the most this counter keeps. Recall or discard one first.',
            ),
        });
        renderScreen(holds);
        await scanDal();
        await press('F2', true);

        expect(status()).toContain('10 bills are held');
        expect(screen.getAllByText('Toor Dal').length).toBeGreaterThan(0);
    });

    it('recalls only into an empty bill', async () => {
        const holds = holdsWith();
        renderScreen(holds);
        await scanDal();
        await press('F9', true);

        expect(status()).toContain('Hold or clear this bill first');
        expect(holds.list).not.toHaveBeenCalled();
    });

    it('recalls a bill, shows who held and recalled it, and what changed since', async () => {
        today.price = 17_000;
        try {
            const holds = holdsWith();
            renderScreen(holds);
            await press('F9', true);
            const panel = screen.getByRole('region', { name: 'Held bills' });
            expect(panel.textContent).toContain('Held by Asha, at 10:00');
            expect(panel.textContent).toContain('1 line');
            expect(panel.textContent).toContain('₹330');

            await act(async () => {
                fireEvent.click(
                    within(panel).getByRole('button', { name: 'Recall' }),
                );
            });

            expect(holds.recall).toHaveBeenCalledWith(HELD_ID);
            expect(document.body.textContent).toContain(
                'Held by Asha, at 10:00 · Recalled by Raju, at 11:00',
            );
            const changed = await screen.findByRole('region', {
                name: 'Changed since the bill was held',
            });
            expect(changed.textContent).toContain(
                'Toor Dal: price ₹165 → ₹170',
            );
            expect(changed.textContent).toContain('Total ₹330 → ₹340');
        } finally {
            today.price = 16_500;
        }
    });

    it('drops who held and recalled it once the recalled bill is saved', async () => {
        const save = vi.fn(
            async (request: SaveRequest): Promise<SaveAnswer> => ({
                invoice: {
                    id: request.id,
                    number: 'DEV1/2627/00009',
                    bill: billFor({ seq: 0, ...request }),
                    payments: request.payments,
                },
                errors: null,
            }),
        );
        renderScreen(holdsWith(), null, save);
        await press('F9', true);
        await act(async () => {
            fireEvent.click(screen.getByRole('button', { name: 'Recall' }));
        });
        expect(document.body.textContent).toContain(
            'Held by Asha, at 10:00 · Recalled by Raju, at 11:00',
        );

        await press('F9');
        await act(async () => {
            fireEvent.click(screen.getByRole('button', { name: 'Save' }));
        });

        expect(save).toHaveBeenCalledTimes(1);
        expect(screen.getByText('Saved: DEV1/2627/00009')).toBeTruthy();
        expect(document.body.textContent).not.toContain('Held by Asha');
        expect(document.body.textContent).not.toContain('Recalled by Raju');

        await act(async () => {
            fireEvent.click(screen.getByRole('button', { name: 'New bill' }));
        });
        await scanDal();

        expect(document.body.textContent).not.toContain('Held by Asha');
        expect(document.body.textContent).not.toContain('Recalled by Raju');
    });

    it('carries on without a panel when nothing changed', async () => {
        renderScreen(holdsWith());
        await press('F9', true);
        await act(async () => {
            fireEvent.click(screen.getByRole('button', { name: 'Recall' }));
        });

        expect(
            screen.queryByRole('region', {
                name: 'Changed since the bill was held',
            }),
        ).toBeNull();
        expect(status()).toContain('The bill is back.');
    });

    it('asks in the page before discarding, then records it', async () => {
        const holds = holdsWith({
            list: vi
                .fn<BillHolds['list']>()
                .mockResolvedValueOnce([heldDal])
                .mockResolvedValueOnce([]),
        });
        renderScreen(holds);
        await press('F9', true);
        await act(async () => {
            fireEvent.click(screen.getByRole('button', { name: 'Discard' }));
        });

        expect(holds.discard).not.toHaveBeenCalled();
        expect(document.body.textContent).toContain('Discard this held bill?');
        await act(async () => {
            fireEvent.click(
                screen.getByRole('button', {
                    name: 'Yes, discard the held bill',
                }),
            );
        });

        expect(holds.discard).toHaveBeenCalledWith(HELD_ID);
        expect(status()).toContain('The held bill was discarded.');
    });

    it('warns when more bills are held than the counter keeps', async () => {
        const many = (count: number) =>
            Array.from({ length: count }, (_, index) => ({
                ...heldDal,
                id: `${HELD_ID.slice(0, -2)}${String(index).padStart(2, '0')}`,
            }));
        const atLimit = holdsWith({ list: vi.fn(async () => many(10)) });
        renderScreen(atLimit);
        await press('F9', true);

        expect(document.body.textContent).not.toContain('more than the');
        cleanup();

        renderScreen(holdsWith({ list: vi.fn(async () => many(11)) }));
        await press('F9', true);

        expect(document.body.textContent).toContain(
            '11 bills are held, more than the 10 this counter keeps',
        );
    });

    it('says when no bill is held', async () => {
        renderScreen(holdsWith({ list: vi.fn(async () => []) }));
        await press('F9', true);

        expect(status()).toContain('No bills are held.');
    });

    it('keeps the open bill with its customer and figures, and brings back who held it', async () => {
        const keeper = renderScreen(holdsWith(), {
            id: HELD_ID,
            lines: [line],
            billDiscount: null,
            customer: null,
            held: recalled.held,
            recalled: recalled.recalled,
        });
        await act(async () => undefined);

        expect(document.body.textContent).toContain(
            'Held by Asha, at 10:00 · Recalled by Raju, at 11:00',
        );
        const last = keeper.keep.mock.calls.at(-1) as
            [KeptBill, HeldFigures | null] | undefined;
        expect(last?.[0]).toMatchObject({ id: HELD_ID, customer: null });
        expect(last?.[1]?.total_paise).toBe(33_000);
    });
});
