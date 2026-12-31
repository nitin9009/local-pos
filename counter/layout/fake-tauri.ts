/**
 * Stands in for `@tauri-apps/api/core` in the layout checks (ADR 0047 §17):
 * the real screens, against a PC that is signed up as DEV1, with Chhaya
 * Cashier signed in, eight items that SKUs LP1 to LP8 find, and a last bill
 * to reprint (each reprint adds to its count). Any bill number finds
 * DEV1/2627/00021 for a return: the eight items, paid in cash and UPI.
 * A shift is open, held by Chhaya (A8-3a); `?shift=none` starts with none
 * open and two bills held, `?shift=other` with Priya's shift to take over.
 * Nothing is saved or printed; nothing leaves the page.
 */
import { ITEMS } from './items';

const now = new Date();

/** The last bill's prints: a reprint adds one, as Rust records it. */
let prints = 1;

const unit = { symbol: 'pcs', system_key: 'pcs', uqc: 'PCS', decimals: 0 };

const session = {
    membership_id: '0194f3a0-0000-7000-8000-0000000000c1',
    name: 'Chhaya Cashier',
    online: true,
    must_change: false,
    permissions: ['sales.bill', 'sales.return'],
    limits: null,
    idle_seconds: 0,
};

/** Each item's figures, prices including tax, split evenly into CGST and SGST. */
function returnLine(item: (typeof ITEMS)[number], index: number) {
    const rate = Number(item.rate);
    const taxable = Math.round((item.pricePaise * 100) / (100 + rate));
    const tax = item.pricePaise - taxable;
    const cgst = Math.floor(tax / 2);

    return {
        line_no: index + 1,
        item_id: `${item.id}-item`,
        variant_id: item.id,
        name: item.name,
        hsn_code: item.hsn,
        unit_id: 'u-pcs',
        unit_symbol: 'pcs',
        unit_system_key: 'pcs',
        unit_decimals: 0,
        uqc_code: 'PCS',
        unit_price_paise: item.pricePaise,
        tax_kind: 'taxable',
        tax_rate: item.rate,
        cess_rate: '0',
        prices_include_tax: true,
        sold: '1',
        returned: '0',
        left: '1',
        gross_paise: item.pricePaise,
        line_discount_paise: 0,
        bill_discount_paise: 0,
        taxable_paise: taxable,
        cgst_paise: cgst,
        sgst_paise: tax - cgst,
        igst_paise: 0,
        cess_paise: 0,
        total_paise: item.pricePaise,
    };
}

const billTotal = ITEMS.reduce((sum, item) => sum + item.pricePaise, 0);

const returnBill = {
    id: '0194f3a0-0000-7000-8000-0000000000b8',
    number: 'DEV1/2627/00021',
    date: now.toISOString().slice(0, 10),
    document_kind: 'tax_invoice',
    place_of_supply: '23',
    inter_state: false,
    prices_include_tax: true,
    rounding: '1.00',
    total_paise: billTotal,
    year: { ends_on: '2099-03-31', annual_return_filed_on: null },
    buyer: null,
    lines: ITEMS.map(returnLine),
    earlier: { credited_paise: 0, refunded_paise: 0 },
    refundable: { cash: billTotal - 50_000, upi: 50_000 },
    source: 'local',
    // A walk-in's bill: an exchange's new bill names nobody either.
    party_id: null,
};

/** The counter's shift (A8-3a), as `?shift=` starts it. */
const shiftStart = new URLSearchParams(location.search).get('shift');

function openShift(holder: string) {
    return {
        id: '0194f3a0-0000-7000-8000-000000000a01',
        business_date: now.toISOString().slice(0, 10),
        opened_at: now.toISOString(),
        opened_by: holder,
        holder,
        held_by_me: holder === session.name,
        float_paise: 50_000,
        moves: [],
        expected: null,
        may_report: false,
    };
}

let shiftOpen: ReturnType<typeof openShift> | null =
    shiftStart === 'none'
        ? null
        : openShift(shiftStart === 'other' ? 'Priya Cashier' : session.name);

function till() {
    return {
        required: true,
        blind_count: true,
        may_own: true,
        may_approve: false,
        open: shiftOpen,
        awaiting: [],
        today: now.toISOString().slice(0, 10),
        pay: { reasons: [], accounts: [], warn_above_paise: 0 },
        cash_moves: false,
    };
}

const answers: Record<string, (args: Record<string, unknown>) => unknown> = {
    app_info: () => ({ version: '0.1.0' }),
    database_status: () => ({ state: 'ready' }),
    device_status: () => ({
        state: 'active',
        name: 'Front PC',
        fingerprint: 'ACGS-F4BC-T62M-5JC7',
        key_home: 'tpm',
        branch: 'Gwalior',
        counter: 'DEV1',
        lease: 'valid',
        offline_until: new Date(now.getTime() + 7 * 86_400_000).toISOString(),
        last_pull_at: now.toISOString(),
        problem: null,
        outbox: {
            bills: 0,
            oldest_at: null,
            entries: 0,
            level: 'none',
            warning_hours: 24,
            attention: null,
            sign_up_waits: false,
        },
    }),
    cashier_desk: () => ({
        available: true,
        cashiers: [
            {
                membership_id: session.membership_id,
                name: session.name,
                has_pin: true,
                offline_ready: true,
            },
        ],
        session,
    }),
    cashier_touch: () => session,
    billing_context: () => ({
        shop: {
            company_id: '0194f3a0-0000-7000-8000-0000000000a1',
            name: 'Gwalior POS',
            legal_name: '',
            address: 'QA test address, Gwalior, Madhya Pradesh 474001',
            signatory: 'QA Test Signatory',
            gstin: '23ZZZCQ9999Z1Z0',
            state_code: '23',
            branch_code: 'GWLPOS',
            counter_code: 'DEV1',
            six_digit_hsn: [2025, 2026, 2027].map((financial_year) => ({
                financial_year,
                required: false,
            })),
            einvoicing_from: null,
        },
        refusal: null,
        rounding: '1.00',
        payment_modes: ['cash', 'upi', 'card', 'credit'],
        paper: '80mm',
        upi_id: '',
        max_discount_basis_points: 1000,
        returns: { max_return_paise: 500_000, may_exceed_mode_caps: false },
        exchanges: true,
    }),
    return_find: () => ({ bill: returnBill, refused: null }),
    bill_open: () => ({ open: null, held_from: null }),
    bill_lookup: ({ text }) => {
        const item = ITEMS.find((one) => one.sku === text);

        return item === undefined
            ? { exact: false, matches: [] }
            : {
                  exact: true,
                  matches: [
                      {
                          variant_id: item.id,
                          name: item.name,
                          sku: item.sku,
                          unit,
                          pack_id: null,
                          packs: [],
                      },
                  ],
              };
    },
    bill_catalogue: ({ variantIds, partyId }) => ({
        variants: ITEMS.filter((item) =>
            (variantIds as string[]).includes(item.id),
        ).map((item) => ({
            id: item.id,
            item: {
                id: `${item.id}-item`,
                name: item.name,
                hsn: item.hsn,
                tax_kind: 'taxable',
                versions: [
                    {
                        effective_from: '2017-07-01',
                        rate: item.rate,
                        cess_rate: '0.000',
                        slab_threshold_paise: null,
                        rate_above: null,
                    },
                ],
                unit,
                prices_include_tax: true,
                archived: false,
            },
            options: [],
            sale_paise: item.pricePaise,
            archived: false,
        })),
        packs: [],
        // The customer added here, once chosen (A8-1).
        customer:
            typeof partyId === 'string'
                ? {
                      id: partyId,
                      name: 'Sunita Rao',
                      gstin: null,
                      state_code: '23',
                      archived: false,
                      list: null,
                  }
                : null,
    }),
    // Two bills held, listed when a shift closes (A8-3a).
    held_bills: () =>
        shiftStart === null
            ? []
            : [
                  {
                      id: '0194f3a0-0000-7000-8000-000000000a11',
                      held_by: session.name,
                      held_at: now.toISOString(),
                      line_count: 3,
                      total_paise: 1_23_400,
                  },
                  {
                      id: '0194f3a0-0000-7000-8000-000000000a12',
                      held_by: 'Priya Cashier',
                      held_at: now.toISOString(),
                      line_count: 12,
                      total_paise: 12_34_500,
                  },
              ],
    shift_state: () => till(),
    shift_open: () => {
        shiftOpen = openShift(session.name);

        return { shift: till(), refused: null };
    },
    shift_take_over: () => {
        shiftOpen = openShift(session.name);

        return { shift: till(), refused: null };
    },
    shift_close: ({ count }) => {
        const cash = (count as { cash_paise?: number }).cash_paise ?? 0;
        shiftOpen = null;

        return {
            shift: till(),
            refused: null,
            closed: {
                shift_id: '0194f3a0-0000-7000-8000-000000000a01',
                cash_paise: cash,
                upi_paise: null,
                card_paise: null,
                expected: {
                    cash_paise: 2_34_500,
                    upi_paise: 18_000,
                    card_paise: 0,
                    credit_paise: 9_900,
                },
                difference_paise: cash - 2_34_500,
                needs_approval: cash !== 2_34_500,
            },
        };
    },
    bill_cleared: () => true,
    find_customers: () => [],
    // A customer's credit (A8-2): ₹99 of ₹1,000 left.
    credit_standing: () => ({
        kind: 'limited',
        limit_paise: 100_000,
        balance_paise: 90_100,
        unsent_paise: 0,
        left_paise: 9_900,
        as_of: '2026-12-31T08:17:00Z',
    }),
    // A customer added here (A8-1), chosen with their masked phone on the card.
    customer_add: ({ id, name }) => ({
        customer: {
            id,
            name,
            gstin: null,
            phone: '98xxxxxx45',
            state_code: '23',
            has_address: false,
        },
        refused: null,
    }),
    printers: () => ({ printers: [], chosen: null, paper: '80mm' }),
    last_bill: () => ({
        id: '0194f3a0-0000-7000-8000-0000000000b9',
        number: 'DEV1/2627/00022',
        prints,
        printable: true,
    }),
    begin_print: () => 't-print',
    bill_print: () => {
        prints += 1;

        return { prints, printed: now.toISOString(), drawer: false };
    },
    bills_waiting: () => 0,
    // A return saved and printed (A7-1c), for the saved screen's states.
    return_save: () => ({
        saved: {
            id: '0194f3a0-0000-7000-8000-0000000000d3',
            number: 'DEV1/R2627/0008',
            entry: { date: now.toISOString().slice(0, 10) },
        },
        refused: null,
    }),
    note_print: () => ({ prints: 1, printed: now.toISOString(), drawer: true }),
    // An exchange saved and printed (A7-2b), for the saved screen's states.
    exchange_save: () => ({
        saved: {
            note: {
                id: '0194f3a0-0000-7000-8000-0000000000d1',
                number: 'DEV1/R2627/0009',
                entry: { date: now.toISOString().slice(0, 10) },
            },
            bill: {
                id: '0194f3a0-0000-7000-8000-0000000000d2',
                doc_type: 'sales_invoice',
                number: 'DEV1/2627/00023',
                entry: { buyer: null, buyer_gstin: null },
            },
        },
        refused: null,
    }),
    exchange_print: () => ({
        note: { prints: 1, printed: now.toISOString(), drawer: false },
        bill: { prints: 1, printed: now.toISOString(), drawer: true },
    }),
};

export async function invoke<T>(
    command: string,
    args: Record<string, unknown> = {},
): Promise<T> {
    const answer = answers[command];

    return (answer === undefined ? null : answer(args)) as T;
}
