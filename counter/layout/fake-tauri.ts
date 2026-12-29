/**
 * Stands in for `@tauri-apps/api/core` in the layout checks (ADR 0047 §17):
 * the real screens, against a PC that is signed up as DEV1, with Chhaya
 * Cashier signed in, eight items that SKUs LP1 to LP8 find, and a last bill
 * to reprint (each reprint adds to its count). Nothing is saved or printed;
 * nothing leaves the page.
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
        payment_modes: ['cash', 'upi', 'card'],
        paper: '80mm',
        upi_id: '',
        max_discount_basis_points: 1000,
    }),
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
    bill_catalogue: ({ variantIds }) => ({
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
        customer: null,
    }),
    held_bills: () => [],
    find_customers: () => [],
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
};

export async function invoke<T>(
    command: string,
    args: Record<string, unknown> = {},
): Promise<T> {
    const answer = answers[command];

    return (answer === undefined ? null : answer(args)) as T;
}
