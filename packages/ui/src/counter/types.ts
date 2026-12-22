/**
 * What the billing screen exchanges with the app around it (ADR 0035 §2).
 * The web counter answers from the server; the counter app (A4) will
 * answer from its local database with the same shapes.
 */

/** A thing to sell, as a search or scan found it. */
export type CounterMatch = {
    variant_id: string;
    name: string;
    sku: string | null;
    /** The base unit's symbol, "kg". */
    unit: string;
    decimals: number;
    /** The pack a scanned barcode belongs to. */
    pack_id: string | null;
    packs: { id: string; unit: string; decimals: number; factor: string }[];
};

export type CounterLookup = {
    /** A barcode or SKU matched exactly: add it at once. */
    exact: boolean;
    matches: CounterMatch[];
};

export type BillDiscount = { basisPoints: number } | { paise: number };

export type PreviewRequest = {
    /** Echoed back, so an answer that arrives late is ignored. */
    seq: number;
    lines: {
        variant_id: string;
        quantity: string;
        pack_id: string | null;
        discount_basis_points: number | null;
        discount_paise: number | null;
    }[];
    bill_discount_basis_points: number | null;
    bill_discount_paise: number | null;
};

export type PreviewLine = {
    variant_id: string;
    name: string;
    hsn: string | null;
    uqc: string;
    unit: string;
    quantity: string;
    price_paise: number;
    gross_paise: number;
    discount_paise: number;
    taxable_paise: number;
    rate: string;
    cess_rate: string;
    tax_paise: number;
    total_paise: number;
};

export type PreviewTaxRow = {
    rate: string;
    cess_rate: string;
    taxable_paise: number;
    cgst_paise: number;
    sgst_paise: number;
    igst_paise: number;
    cess_paise: number;
};

export type PreviewBill = {
    date: string;
    place_of_supply: { code: string; name: string };
    inter_state: boolean;
    prices_include_tax: boolean;
    lines: PreviewLine[];
    tax_summary: PreviewTaxRow[];
    totals: {
        gross_paise: number;
        discount_paise: number;
        taxable_paise: number;
        cgst_paise: number;
        sgst_paise: number;
        igst_paise: number;
        cess_paise: number;
        round_off_paise: number;
        total_paise: number;
    };
};

export type PreviewAnswer = {
    seq: number;
    /** Null for an empty bill, or when it was refused. */
    bill: PreviewBill | null;
    /** Field → reason: "lines.2.quantity", "bill_discount", … */
    errors: Record<string, string> | null;
};

/** What the receipt prints above the lines (CGST Rule 46). */
export type ReceiptHeader = {
    name: string;
    legal_name: string;
    gstin: string | null;
    address: string;
    state_code: string;
    state_name: string;
    /** SGST, or UTGST in a union territory. */
    intra_state_levy: string;
};

export type Till = {
    id: string;
    name: string;
    code: string | null;
    branch: string;
    payment_modes: string[];
    max_discount_basis_points: number;
    paper: string;
    receipt: ReceiptHeader;
    today: string;
};
