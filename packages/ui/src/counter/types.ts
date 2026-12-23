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
    /** The symbol for exactly one, "pc" where "pcs" has one. */
    per_unit: string;
    decimals: number;
    /** The pack a scanned barcode belongs to. */
    pack_id: string | null;
    packs: {
        id: string;
        unit: string;
        per_unit: string;
        decimals: number;
        factor: string;
    }[];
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
    /** The customer chosen (W2a-2): their prices and place of supply. */
    party_id: string | null;
    /**
     * What was typed of the buyer (Rule 46(f)); never kept in the tab. The
     * preview sends the buyer's state alone, for the place of supply.
     */
    buyer: BuyerInput | Pick<BuyerInput, 'state_code'> | null;
};

/** The buyer's details as typed on a bill (CGST Rule 46(f)). */
export type BuyerInput = {
    name: string;
    address: string;
    delivery_address: string;
    state_code: string;
};

/** A customer the picker found, by phone or GSTIN. */
export type CounterCustomer = {
    id: string;
    name: string;
    gstin: string | null;
    /** Masked (98xxxxxx21) for those who may not manage customers. */
    phone: string | null;
    state: { code: string; name: string };
};

/** The picker's answer: the customers found, or why it can't search. */
export type CustomerLookup = {
    customers: CounterCustomer[];
    error: string | null;
};

/** The buyer a bill names, as the receipt and the A4 or A5 copy print it. */
export type BillBuyer = {
    name: string | null;
    gstin: string | null;
    address: string | null;
    delivery_address: string | null;
    state: { code: string; name: string } | null;
};

export type PreviewLine = {
    variant_id: string;
    name: string;
    hsn: string | null;
    uqc: string;
    unit: string;
    per_unit: string;
    quantity: string;
    /** The tax rate's kind: taxable, exempt, nil_rated or non_gst. */
    tax_kind: string;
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
    tax_kind: string;
    taxable_paise: number;
    cgst_paise: number;
    sgst_paise: number;
    igst_paise: number;
    cess_paise: number;
};

/** Which document the bill is (CGST Rules 46, 46A and 49). */
export type DocumentKind =
    'tax_invoice' | 'bill_of_supply' | 'invoice_cum_bill_of_supply';

export type PreviewBill = {
    date: string;
    /** Null with no customer chosen and nothing typed of the buyer. */
    buyer: BillBuyer | null;
    document_kind: DocumentKind;
    place_of_supply: { code: string; name: string };
    inter_state: boolean;
    prices_include_tax: boolean;
    lines: PreviewLine[];
    tax_summary: PreviewTaxRow[];
    totals: {
        gross_paise: number;
        discount_paise: number;
        /** Only what GST is charged on. */
        taxable_paise: number;
        exempt_paise: number;
        nil_rated_paise: number;
        non_gst_paise: number;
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
    /** Printed under "Authorised signatory"; empty leaves the line out. */
    signatory: string;
};

export type Till = {
    id: string;
    name: string;
    code: string | null;
    branch: string;
    payment_modes: string[];
    max_discount_basis_points: number;
    paper: string;
    /** False when the company has no GSTIN: the counter doesn't bill. */
    registered: boolean;
    receipt: ReceiptHeader;
    /** The UPI ID put in the payment QR; empty: UPI without a QR. */
    upi_id: string;
    /** Rule 46(f): from this total, a buyer without a GSTIN is named. */
    buyer_details_from_paise: number;
    /** The states a buyer may be from. */
    states: { code: string; name: string }[];
    today: string;
};

/** One payment towards a bill: a split payment is several. */
export type PaymentInput = {
    /** cash, upi, card or credit */
    mode: string;
    amount_paise: number;
    /** Cash only: what was handed over, when not exact. */
    tendered_paise: number | null;
};

/** A bill to save (W2a): `id` is its UUID, made when the bill started. */
export type SaveRequest = Omit<PreviewRequest, 'seq'> & {
    id: string;
    payments: PaymentInput[];
};

/** A saved invoice, as its receipt prints it. */
export type SavedInvoice = {
    id: string;
    number: string;
    bill: PreviewBill;
    payments: PaymentInput[];
};

/**
 * The save's answer: the invoice, or the reasons it was refused by field
 * ("lines.2.quantity", "payments", …). A save that never reached the
 * server throws instead.
 */
export type SaveAnswer =
    | { invoice: SavedInvoice; errors: null }
    | { invoice: null; errors: Record<string, string> };
