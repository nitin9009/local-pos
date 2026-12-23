import type { CreditNote, PreviewBill } from '@local-pos/ui';
import axe from 'axe-core';
import { act } from 'react';
import type { BillListData } from '@/components/bills/bill-types';
import type { DocumentAround } from '@/components/bills/document-details';

/* Shared data for the bills pages' tests (ADR 0043, S8). */

export async function violations(): Promise<string[]> {
    const result = await axe.run(document.body, {
        rules: {
            region: { enabled: false },
            'color-contrast': { enabled: false },
        },
    });

    return result.violations.map((one) => `${one.id}: ${one.help}`);
}

export async function settle() {
    for (let round = 0; round < 3; round++) {
        await act(async () => {
            await new Promise((resolve) => setTimeout(resolve, 0));
        });
    }
}

export function listOf<Row>(
    rows: Row[],
    more: Partial<BillListData<Row>> = {},
): BillListData<Row> {
    return {
        branch_id: 'b-1',
        filters: {
            from: '2026-12-23',
            to: '2026-12-23',
            counter: null,
            shift: null,
            kind: null,
            mode: null,
            customer: null,
            flag: null,
        },
        counters: [{ id: 'c-1', name: 'Web counter 1' }],
        shifts: [
            {
                id: 's-1',
                counter_id: 'c-1',
                business_date: '2026-12-23',
                opened_at: '2026-12-23T10:00:00+05:30',
                opened_by: 'Ravi Cashier',
            },
        ],
        customer: null,
        see_cost: false,
        rows,
        next: null,
        first: true,
        count: rows.length,
        total_paise: 0,
        refused: {},
        counter_bills: null,
        ...more,
    };
}

/** WEB1/2627/00001: a cotton shirt, ₹799 with tax included. */
export const shirtBill: PreviewBill = {
    date: '2026-12-23',
    buyer: null,
    document_kind: 'tax_invoice',
    place_of_supply: { code: '23', name: 'Madhya Pradesh' },
    inter_state: false,
    prices_include_tax: true,
    lines: [
        {
            variant_id: 'v-1',
            name: 'Cotton shirt',
            hsn: '6205',
            uqc: 'PCS',
            unit: 'pcs',
            per_unit: 'pc',
            quantity: '1',
            tax_kind: 'taxable',
            price_paise: 79_900,
            gross_paise: 79_900,
            discount_paise: 0,
            taxable_paise: 76_096,
            rate: '5',
            cess_rate: '0',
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
        gross_paise: 79_900,
        discount_paise: 0,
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
};

export const header = {
    name: 'QA Stores',
    legal_name: 'QA Stores Pvt Ltd',
    gstin: '23AAACQ1234A1Z5',
    address: 'MG Road, Indore',
    state_code: '23',
    state_name: 'Madhya Pradesh',
    intra_state_levy: 'SGST',
    signatory: '',
};

export function around(more: Partial<DocumentAround> = {}): DocumentAround {
    return {
        id: 'i-1',
        number: 'WEB1/2627/00001',
        branch: { id: 'b-1', name: 'Lashkar' },
        company: 'QA Stores',
        document_date: '2026-12-23',
        issued_at: '2026-12-23T11:05:00+05:30',
        counter: { id: 'c-1', name: 'Web counter 1' },
        issued_by: 'Ravi Cashier',
        shift: {
            id: 's-1',
            business_date: '2026-12-23',
            opened_at: '2026-12-23T10:00:00+05:30',
            opened_by: 'Ravi Cashier',
        },
        voucher: {
            id: 'v-1',
            number: 'WEB1/2627/00001',
            posting_date: '2026-12-23',
            reported_late: false,
            link: true,
        },
        printed: { count: 0, last: null },
        may_reprint: true,
        paper: '80mm',
        flags: [],
        ...more,
    };
}

/** WEB1/R2627/0001: the shirt returned, ₹799 refunded in cash. */
export const shirtNote: CreditNote = {
    number: 'WEB1/R2627/0001',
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
        number: 'WEB1/2627/00001',
        date: '2026-12-23',
        bill_of_supply: false,
    },
    place_of_supply: { code: '23', name: 'Madhya Pradesh' },
    inter_state: false,
    gst_reduced: true,
    notes: [],
    lines: [
        {
            name: 'Cotton shirt',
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
    tax_summary: shirtBill.tax_summary,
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
    refunds: [{ mode: 'cash', amount_paise: 79_900 }],
    exchanged_for: null,
    signatory: 'For QA Stores',
};
