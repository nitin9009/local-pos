/**
 * The web counter's whole page for the layout checks (ADR 0047 §17),
 * started by counter/layout/layout.test.ts: the real page, with
 * `@inertiajs/react` swapped for test/inertia.tsx and the page's JSON calls
 * answered here. SKUs LP1 to LP8 find eight items (the same as
 * counter/layout/items.ts); any bill number finds WEB1/2627/00021 for a
 * return, those eight items paid in cash and UPI. `?lang=hi` opens it in
 * Hindi. Nothing is saved.
 */
import type {
    CounterLookup,
    CreditNote,
    PreviewBill,
    PreviewRequest,
    ReturnBill,
    ReturnPreviewRequest,
    Till,
} from '@local-pos/ui';
import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import CounterPage from '@/pages/counter/index';
import { page } from '@/test/inertia';
import '../../../css/app.css';

const ITEMS = [
    ['Basmati rice 5 kg', '1006', 5, 55_000],
    ['Toor dal 1 kg', '0713', 5, 16_000],
    ['Cold-pressed groundnut oil, 1 litre pouch', '1508', 5, 24_000],
    ['Herbal shampoo 180 ml', '3305', 18, 18_500],
    ['Mint toothpaste 150 g', '3306', 18, 9_800],
    ['Masala tea 250 g', '0902', 5, 14_500],
    ['Washing powder 1 kg', '3402', 18, 12_000],
    ['Glucose biscuits 200 g', '1905', 18, 3_000],
].map(([name, hsn, rate, pricePaise], index) => ({
    id: `v-${index + 1}`,
    sku: `LP${index + 1}`,
    name: name as string,
    hsn: hsn as string,
    rate: rate as number,
    pricePaise: pricePaise as number,
}));

const till: Till = {
    id: 'c-1',
    name: 'Web 1',
    code: 'W1',
    branch: 'Gwalior',
    payment_modes: ['cash', 'upi', 'card'],
    max_discount_basis_points: 1000,
    paper: '80mm',
    registered: true,
    receipt: {
        name: 'Gwalior POS',
        legal_name: 'Gwalior POS',
        gstin: '23ZZZCQ9999Z1Z0',
        address: 'QA test address, Gwalior, Madhya Pradesh 474001',
        state_code: '23',
        state_name: 'Madhya Pradesh',
        intra_state_levy: 'SGST',
        signatory: 'QA Test Signatory',
    },
    upi_id: '',
    buyer_details_from_paise: 5_000_000,
    states: [{ code: '23', name: 'Madhya Pradesh' }],
    today: '2026-12-29',
    returns: { max_return_paise: 500_000, may_exceed_mode_caps: false },
    shift: {
        required: false,
        blind_count: true,
        may_own: true,
        may_approve: false,
        // Open and held, as on staging: its bar sits above the bill (#207).
        open: {
            id: 's-1',
            business_date: '2026-12-29',
            opened_at: '2026-12-29T03:30:00Z',
            opened_by: 'Chhaya Cashier',
            holder: 'Chhaya Cashier',
            held_by_me: true,
            float_paise: 200_000,
            moves: [],
            expected: null,
            may_report: true,
        },
        awaiting: [],
        today: '2026-12-29',
        pay: { reasons: [], accounts: [], warn_above_paise: 1_000_000 },
    },
};

function lookup(text: string): CounterLookup {
    const item = ITEMS.find((one) => one.sku === text);

    return {
        exact: item !== undefined,
        matches:
            item === undefined
                ? []
                : [
                      {
                          variant_id: item.id,
                          name: item.name,
                          sku: item.sku,
                          unit: 'pcs',
                          per_unit: 'pc',
                          decimals: 0,
                          pack_id: null,
                          packs: [],
                      },
                  ],
    };
}

/** Prices include tax; each line's tax is split evenly into CGST and SGST. */
function preview(request: PreviewRequest): PreviewBill {
    const lines = request.lines.map((line) => {
        const item = ITEMS.find((one) => one.id === line.variant_id);
        const price = item?.pricePaise ?? 0;
        const rate = item?.rate ?? 0;
        const total = Math.round(price * Number(line.quantity));
        const taxable = Math.round((total * 100) / (100 + rate));

        return {
            variant_id: line.variant_id,
            name: item?.name ?? '',
            hsn: item?.hsn ?? '',
            uqc: 'PCS',
            unit: 'pcs',
            per_unit: 'pc',
            quantity: line.quantity,
            tax_kind: 'taxable',
            price_paise: price,
            gross_paise: total,
            discount_paise: 0,
            taxable_paise: taxable,
            rate: String(rate),
            cess_rate: '0',
            tax_paise: total - taxable,
            total_paise: total,
        };
    });
    const sum = (pick: (line: (typeof lines)[number]) => number) =>
        lines.reduce((total, line) => total + pick(line), 0);
    const tax = sum((line) => line.tax_paise);
    const cgst = Math.floor(tax / 2);

    return {
        date: till.today,
        buyer: null,
        document_kind: 'tax_invoice',
        place_of_supply: { code: '23', name: 'Madhya Pradesh' },
        inter_state: false,
        prices_include_tax: true,
        lines,
        tax_summary: [],
        totals: {
            gross_paise: sum((line) => line.gross_paise),
            discount_paise: 0,
            taxable_paise: sum((line) => line.taxable_paise),
            exempt_paise: 0,
            nil_rated_paise: 0,
            non_gst_paise: 0,
            cgst_paise: cgst,
            sgst_paise: tax - cgst,
            igst_paise: 0,
            cess_paise: 0,
            round_off_paise: 0,
            total_paise: sum((line) => line.total_paise),
        },
    };
}

const billTotal = ITEMS.reduce((sum, item) => sum + item.pricePaise, 0);

const returnBill: ReturnBill = {
    id: 'b-21',
    number: 'WEB1/2627/00021',
    date: till.today,
    document_kind: 'tax_invoice',
    total_paise: billTotal,
    customer: null,
    lines: ITEMS.map((item) => ({
        id: `l-${item.id}`,
        name: item.name,
        unit: 'pcs',
        per_unit: 'pc',
        decimals: 0,
        tax_kind: 'taxable',
        rate: String(item.rate),
        total_paise: item.pricePaise,
        sold: '1',
        returned: '0',
        left: '1',
    })),
    refundable: { cash: billTotal - 50_000, upi: 50_000 },
};

/** The note for what comes back, from the same figures as the bill. */
function returnNote(request: ReturnPreviewRequest): CreditNote {
    const bill = preview({
        seq: 0,
        lines: request.lines.map((line) => ({
            variant_id: line.invoice_line_id.slice(2),
            quantity: line.quantity,
            pack_id: null,
            discount_basis_points: null,
            discount_paise: null,
        })),
        bill_discount_basis_points: null,
        bill_discount_paise: null,
        party_id: null,
        buyer: null,
    });

    return {
        number: null,
        date: till.today,
        supplier: {
            name: till.receipt.name,
            legal_name: till.receipt.legal_name,
            address: till.receipt.address,
            gstin: till.receipt.gstin,
            state: { code: '23', name: 'Madhya Pradesh' },
        },
        recipient: null,
        original: {
            number: returnBill.number,
            date: returnBill.date,
            bill_of_supply: false,
        },
        place_of_supply: bill.place_of_supply,
        inter_state: false,
        gst_reduced: true,
        notes: [],
        lines: bill.lines.map((line) => ({ ...line, hsn: line.hsn })),
        tax_summary: [],
        totals: bill.totals,
        refunds: [],
        exchanged_for: null,
        signatory: till.receipt.signatory,
    };
}

const realFetch = window.fetch.bind(window);

window.fetch = async (input, init) => {
    const url = new URL(String(input), window.location.href);
    const json = (body: unknown) =>
        new Response(JSON.stringify(body), {
            headers: { 'Content-Type': 'application/json' },
        });

    if (url.pathname === '/counter/items') {
        return json(lookup(url.searchParams.get('q') ?? ''));
    }

    if (url.pathname === '/counter/preview') {
        const request = JSON.parse(String(init?.body)) as PreviewRequest;

        return json({ seq: request.seq, bill: preview(request) });
    }

    if (url.pathname === '/counter/returns/bill') {
        return json({ bill: returnBill });
    }

    if (url.pathname === '/counter/returns/preview') {
        const request = JSON.parse(String(init?.body)) as ReturnPreviewRequest;

        return json({ seq: request.seq, note: returnNote(request) });
    }

    if (url.pathname.startsWith('/counter/')) {
        return json({});
    }

    return realFetch(input, init);
};

async function start() {
    const hindi = new URLSearchParams(window.location.search).get('lang');
    const translations: Record<string, string> =
        hindi === 'hi' ? await (await realFetch('/lang/hi.json')).json() : {};
    document.documentElement.lang = hindi === 'hi' ? 'hi' : 'en';
    page.props = {
        translations,
        locale: hindi === 'hi' ? 'hi' : 'en',
        errors: {},
        auth: { user: { id: 'u-1', name: 'Chhaya Cashier' } },
    };

    const root = document.getElementById('app');

    if (root !== null) {
        createRoot(root).render(
            <StrictMode>
                <CounterPage
                    counters={[
                        {
                            id: 'c-1',
                            name: 'Web 1',
                            branch: 'Gwalior',
                            company: 'Gwalior POS',
                        },
                        {
                            id: 'c-2',
                            name: 'Web 2',
                            branch: 'Gwalior',
                            company: 'Gwalior POS',
                        },
                    ]}
                    till={till}
                    backOffice
                    profileLink={null}
                />
            </StrictMode>,
        );
    }
}

void start();
