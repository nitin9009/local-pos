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
    /**
     * Whether an address is on file, where the counter app knows it (A5-1):
     * false asks a GSTIN customer's address on the bill (Rule 46).
     */
    has_address?: boolean;
};

/** The picker's answer: the customers found, or why it can't search. */
export type CustomerLookup = {
    customers: CounterCustomer[];
    error: string | null;
};

/**
 * What a customer may have on credit at the counter app (A8-2): no check
 * (a pulled customer with no limit), none until the back office sets a
 * limit (one added on this PC), none until a pull brings their balance,
 * or what is left of their limit after the last balance pulled and this
 * PC's credit since. `as_of_shown` is when the balance was read, as the
 * reader reads it ("31 Dec 2026, 1:47 pm").
 */
export type CreditStanding =
    | { kind: 'open' }
    | { kind: 'needs_limit' }
    | { kind: 'unknown' }
    | {
          kind: 'limited';
          limit_paise: number;
          left_paise: number;
          as_of_shown: string;
      };

/**
 * A customer added at billing (the counter app, A8-1): the phone or GSTIN
 * the search found no one by, and a name, under a UUID the screen made
 * (the same UUID again gives back the customer first added).
 */
export type NewCustomer = {
    id: string;
    name: string;
    /** What was searched for, as typed. */
    text: string;
};

/** The customer added, or why not: `name` under the name, `customer` above the buttons. */
export type NewCustomerAnswer = {
    customer: CounterCustomer | null;
    errors: { name?: string; customer?: string };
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
    /** An older document's copy: these are today's details, not as issued (ADR 0043). */
    as_of_today?: boolean;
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
    /** Null: this user takes no returns here. */
    returns: TillReturns | null;
    /** The counter's shift (S5-1, ADR 0042). */
    shift: TillShift;
};

/** What the billing screen reads of a till: the counter app has no shift yet (A4-1b). */
export type BillingTill = Omit<Till, 'shift'>;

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
    /** An exchange's payment names the credit note it was set against (W2b-2). */
    payments: (PaymentInput & { credit_note_number?: string | null })[];
};

/**
 * The save's answer: the invoice, or the reasons it was refused by field
 * ("lines.2.quantity", "payments", …). A save that never reached the
 * server throws instead.
 */
export type SaveAnswer =
    | { invoice: SavedInvoice; errors: null }
    | { invoice: null; errors: Record<string, string> };

/** What a user may do with returns at a counter (W2b-1); null: none. */
export type TillReturns = {
    max_return_paise: number;
    /** May refund more in a mode than the bill took in it (sales.approve). */
    may_exceed_mode_caps: boolean;
};

/** A line of the bill a return is against, with what is left of it. */
export type ReturnBillLine = {
    id: string;
    name: string;
    unit: string;
    per_unit: string;
    decimals: number;
    tax_kind: string;
    rate: string;
    total_paise: number;
    /** In the line's unit, as "1", "2.5". */
    sold: string;
    returned: string;
    left: string;
};

/** The bill a return is against, as the lookup found it. */
export type ReturnBill = {
    id: string;
    number: string;
    date: string;
    document_kind: DocumentKind;
    total_paise: number;
    /** By name only; null for a walk-in bill (no refund to an account). */
    customer: { name: string } | null;
    lines: ReturnBillLine[];
    /** What each mode the bill was paid in may still refund. */
    refundable: Record<string, number>;
};

/** The lookup's answer: the bill, or why it can't be returned. */
export type ReturnBillLookup = {
    bill: ReturnBill | null;
    error: string | null;
};

export type CreditNoteLine = {
    name: string;
    hsn: string | null;
    quantity: string;
    unit: string;
    per_unit: string;
    uqc: string;
    price_paise: number;
    /** Before discounts, and its share of them (W2b-2): the line adds up. */
    gross_paise: number;
    discount_paise: number;
    tax_kind: string;
    rate: string;
    taxable_paise: number;
    tax_paise: number;
    total_paise: number;
};

/** A credit note as it prints (CGST Rule 53(1A)); number null in a preview. */
export type CreditNote = {
    number: string | null;
    date: string;
    supplier: {
        name: string;
        legal_name: string;
        address: string;
        gstin: string | null;
        state: { code: string; name: string };
        /** An older note's copy: today's details, not as issued (ADR 0043). */
        as_of_today?: boolean;
    };
    /** Null for a walk-in bill. */
    recipient: {
        name: string | null;
        address: string | null;
        gstin: string | null;
        state: { code: string; name: string } | null;
    } | null;
    original: { number: string; date: string; bill_of_supply: boolean };
    place_of_supply: { code: string; name: string };
    inter_state: boolean;
    gst_reduced: boolean;
    /** "GST can't be reduced: …" or "No GST: against bill of supply …". */
    notes: string[];
    lines: CreditNoteLine[];
    tax_summary: PreviewTaxRow[];
    totals: {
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
    refunds: { mode: string; amount_paise: number }[];
    /** The bill an exchange's note was set against, else null. */
    exchanged_for: string | null;
    signatory: string;
};

export type SavedCreditNote = CreditNote & { id: string; number: string };

export type ReturnLineInput = { invoice_line_id: string; quantity: string };

export type ReturnPreviewRequest = {
    /** Echoed back, so an answer that arrives late is ignored. */
    seq: number;
    invoice_id: string;
    lines: ReturnLineInput[];
};

export type ReturnPreviewAnswer = {
    seq: number;
    note: CreditNote | null;
    errors: Record<string, string> | null;
};

/** One refund: a split refund is several. */
export type RefundInput = { mode: string; amount_paise: number };

/** A return to save: `id` is its UUID, made when the return started. */
export type ReturnSaveRequest = {
    id: string;
    invoice_id: string;
    lines: ReturnLineInput[];
    refunds: RefundInput[];
};

/**
 * An exchange to save (W2b-2): the return, the new bill under `sale`, and
 * the balance refunded or paid, or neither when even. `id` is the note's
 * UUID, the exchange's one key; `bill_id` the new bill's, made with it.
 */
export type ExchangeSaveRequest = {
    id: string;
    bill_id: string;
    invoice_id: string;
    lines: ReturnLineInput[];
    sale: Omit<SaveRequest, 'id' | 'payments' | 'party_id'>;
    refunds: RefundInput[];
    payments: PaymentInput[];
};

/** A saved exchange: the credit note, then the new bill. */
export type SavedExchange = { note: SavedCreditNote; invoice: SavedInvoice };

export type ExchangeSaveAnswer =
    | { exchange: SavedExchange; errors: null }
    | { exchange: null; errors: Record<string, string> };

export type ReturnSaveAnswer =
    | { note: SavedCreditNote; errors: null }
    | { note: null; errors: Record<string, string> };

/** Cash into or out of a shift's drawer (ADR 0042). */
export type ShiftMove = {
    id: string;
    direction: 'in' | 'out';
    /** safe_drop, safe_change, owner_drawings, owner_capital, petty_expense or correction */
    reason: string;
    amount_paise: number;
    note: string | null;
    /** A petty expense's account. */
    account: string | null;
    /** The voucher it posted as (a pay-out or pay-in, or an undo of one). */
    voucher: string | null;
    moved_at: string;
    /** Who recorded it, when not the holder (on the Shifts page, say). */
    recorded_by: string | null;
    /** Not a correction, not corrected yet, and the user may undo it. */
    correctable: boolean;
    /** The move a correction undoes. */
    corrects_id?: string | null;
    /** The correction that undid this move, with its voucher (a reversal) when it posted. */
    undone_by?: { id: string; voucher: string | null } | null;
};

/** What a shift's posted documents and moves come to, by mode. */
export type ShiftExpected = {
    cash_paise: number;
    upi_paise: number;
    card_paise: number;
    /** Shown, never counted. */
    credit_paise: number;
};

/** The shift open at a counter. */
export type OpenShift = {
    id: string;
    business_date: string;
    opened_at: string;
    opened_by: string;
    holder: string;
    held_by_me: boolean;
    float_paise: number;
    /** The holder's view only. */
    moves: ShiftMove[];
    /** Only with blind counting off, to the holder. */
    expected: ShiftExpected | null;
    /** Whether the user may print the X report. */
    may_report: boolean;
};

/** A count, with what was expected when it was saved. */
export type ShiftCountResult = {
    cash_paise: number;
    upi_paise: number | null;
    card_paise: number | null;
    expected: ShiftExpected;
    /** Counted less expected cash: below nil is short. */
    difference_paise: number;
};

/** A close waiting for approval at the counter. */
export type AwaitingClose = ShiftCountResult & {
    shift_id: string;
    counter: string;
    business_date: string;
    opened_at: string;
    closed_at: string;
    closed_by: string;
    closed_by_me: boolean;
    /** False for your own close while someone else may approve it, and for a counter app's close not settled yet. */
    may_approve: boolean;
    /** A counter app's close: its bills and notes not yet posted or decided (S7b-3a). */
    waiting_bills?: number;
};

/** A counter's shift as this user may see it (S5-1). */
export type TillShift = {
    /** On: bills, returns and exchanges only in an open shift the user holds. */
    required: boolean;
    blind_count: boolean;
    may_own: boolean;
    may_approve: boolean;
    open: OpenShift | null;
    awaiting: AwaitingClose[];
    /** The shop's calendar day. */
    today: string;
    /** What the user may pay out of or into the drawer here (S5-2). */
    pay: ShiftPayOptions;
    /** False where cash to and from the safe isn't offered yet (the counter app until A8-3b). */
    cash_moves?: boolean;
};

/** Pay-outs and pay-ins that post (S5-2): the reasons the user may record, and where petty expenses go. */
export type ShiftPayOptions = {
    /** owner_drawings, owner_capital, petty_expense */
    reasons: string[];
    accounts: { id: string; name: string }[];
    /** A petty expense above this needs a second tick (`cash_expense`). */
    warn_above_paise: number;
    /** A company's owners are directors: their cash is a director's loan (S7b-3b). */
    by_directors?: boolean;
    /** A director's loan in cash from this much needs a second tick (`loan_taken_in_cash`). */
    loan_warn_from_paise?: number;
    /** The company's directors in use, one of whom a director's cash names (ADR 0044 D3). */
    directors?: { id: string; name: string }[];
    /** What the company owes each director today, by director ID (below nil: in debit). Empty unless the user may record their cash. */
    loan_balances_paise?: Record<string, number>;
    /** What the shared Directors' loan account still holds (in credit above nil), not yet split by director (D6). */
    shared_loan_paise?: number;
    /** Whether the user may add directors, on the Companies page at directors_url. */
    may_add_directors?: boolean;
    directors_url?: string;
    /** The shop's calendar day, which decides the Income-tax Act a warning cites (ADR 0044 D1). */
    today?: string;
};

/** A pay-out or pay-in asked for. */
export type ShiftPayRequest = {
    id: string;
    reason: string;
    amount_paise: number;
    note: string;
    account_id: string | null;
    /** A company's owner's cash: whose loan it is (ADR 0044 D3). */
    director_id?: string | null;
    acknowledge: boolean;
};

/** A close just saved. */
export type ClosedShift = ShiftCountResult & {
    shift_id: string;
    needs_approval: boolean;
    voucher_number: string | null;
    /** Nobody else may approve it here: the closer may, recorded as such. */
    may_approve_self: boolean;
    /**
     * A counter app's close (A8-3a): the server settles it once it has
     * every bill of the shift, and the back office approves it; no Z
     * report on screen until A8-3b.
     */
    settles_on_server?: boolean;
};

/** A bill held at the counter, listed when its shift closes (A8-3a). */
export type HeldWaiting = {
    held_by: string;
    held_at: string;
    line_count: number;
    total_paise: number | null;
};

/** Cash counted: one amount, or notes by count and coins. */
export type ShiftCountRequest = {
    id: string;
    cash_paise?: number;
    notes?: Record<string, number>;
    coins_paise?: number;
    upi_paise?: number | null;
    card_paise?: number | null;
};

/** An answer about the counter's shift: its new state, or the reasons by field. */
export type ShiftAnswer = {
    shift: TillShift | null;
    errors: Record<string, string> | null;
};

/** What the shift screens ask the server for. */
export type ShiftTools = {
    open: (id: string, floatPaise: number) => Promise<ShiftAnswer>;
    takeOver: (countedPaise: number | null) => Promise<ShiftAnswer>;
    moveCash: (request: {
        id: string;
        reason?: string;
        amount_paise?: number;
        note?: string | null;
        corrects_id?: string;
    }) => Promise<ShiftAnswer>;
    close: (
        request: ShiftCountRequest,
    ) => Promise<ShiftAnswer & { closed: ClosedShift | null }>;
    approve: (
        shiftId: string,
        recount: ShiftCountRequest | null,
    ) => Promise<ShiftAnswer>;
    /** A pay-out or pay-in that posts, on the open shift. */
    pay: (shiftId: string, request: ShiftPayRequest) => Promise<ShiftAnswer>;
    /**
     * Undoes a move: `id` names the opposite move. `acknowledge` is the
     * tick under a warning the undo gave (a director's account in debit).
     */
    undo: (
        shiftId: string,
        moveId: string,
        id: string,
        acknowledge?: boolean,
    ) => Promise<ShiftAnswer>;
    /** The X report of an open shift, or the Z report of a closed one. */
    report: (shiftId: string) => Promise<ShiftReportData>;
    /** The counter's shift as it is now. */
    refresh: () => Promise<ShiftAnswer>;
    /** The bills held at the counter, listed at the close (the counter app, A8-3a). */
    held?: () => Promise<HeldWaiting[]>;
};

/** A shift's X report (open) or Z report (closed), from ShiftReport. */
export type ShiftReportData = {
    final: boolean;
    company: { name: string; gstin: string | null };
    branch: string;
    counter: string;
    /** 58mm or 80mm; a4 or a5 prints the page. */
    paper: string;
    business_date: string;
    opened_at: string;
    opened_by: string;
    closed_at: string | null;
    closed_by: string | null;
    printed_at: string;
    float_paise: number;
    handovers: {
        from: string;
        to: string;
        at: string;
        counted_paise: number | null;
        expected_paise: number | null;
    }[];
    bills: { count: number; total_paise: number; discount_paise: number };
    credit_notes: { count: number; total_paise: number };
    exchanges: { count: number; paid_paise: number; refunded_paise: number };
    cleared: {
        count: number;
        total_paise: number;
        /** Lines on all of them, and the most on one. */
        lines: number;
        most_lines: number;
    };
    modes: { mode: string; taken_paise: number; refunded_paise: number }[];
    moves: {
        id: string;
        reason: string;
        direction: 'in' | 'out';
        amount_paise: number;
        note: string | null;
        account: string | null;
        voucher: string | null;
        by: string;
        at: string;
        corrects_id: string | null;
        /** A counter app's pay-out the server holds for an Admin: the hold's reason (S7b-3b). */
        held?: string | null;
        /** The day in India it was recorded, which decides the Act its flags cite (ADR 0044 D1). */
        day?: string;
        /** Its voucher's flags: without_right, cash_loan_limit, account_not_chosen. */
        flags?: string[];
    }[];
    /** A company's owners are directors: their cash is a director's loan (S7b-3b). */
    by_directors?: boolean;
    /** The shift by who billed and who moved cash (S7b-3b). */
    cashiers?: {
        name: string;
        bills: number;
        bills_paise: number;
        notes: number;
        notes_paise: number;
        /** Cash taken less cash refunded. */
        cash_paise: number;
        moved_in_paise: number;
        moved_out_paise: number;
    }[];
    /** Moves neither undone nor undoing, by reason and account. */
    move_totals: {
        reason: string;
        account: string | null;
        in_paise: number;
        out_paise: number;
    }[];
    expected: ShiftExpected;
    count: {
        cash_paise: number;
        upi_paise: number | null;
        card_paise: number | null;
        difference_paise: number;
        blind: boolean;
    } | null;
    close: {
        needs_approval: boolean;
        tolerance_paise: number;
        voucher: string | null;
        counted_paise: number | null;
    } | null;
    approval: {
        by: string;
        at: string;
        self_approved: boolean;
        recounted: boolean;
        voucher: string | null;
    } | null;
    after_close: {
        number: string;
        kind: string;
        posting_date: string;
        amount_paise: number;
    }[];
    /** A counter app's shift (S7b-3a); null for a web counter's. */
    device?: {
        /** Until its difference has posted. */
        provisional: boolean;
        /** Its bills and notes not yet posted or decided. */
        waiting_bills: number;
        /** The server's expected figures, when they differ from the device's. */
        server_expected: {
            cash_paise: number;
            upi_paise: number;
            card_paise: number;
        } | null;
    } | null;
};
