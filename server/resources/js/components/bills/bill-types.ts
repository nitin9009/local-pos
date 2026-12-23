import type { DocumentKind } from '@local-pos/ui';
import type { CounterBills } from '@/components/counter-bills-notice';
import { tk } from '@/lib/i18n';

/** A review flag on a document (ADR 0043): a cost corrected says when. */
export type ReviewFlag = { flag: string; corrected_on: string | null };

export type BillFilterValues = {
    from: string;
    to: string;
    counter: string | null;
    shift: string | null;
    kind: string | null;
    mode: string | null;
    customer: string | null;
    flag: string | null;
};

export type ShiftOption = {
    id: string;
    counter_id: string;
    business_date: string;
    opened_at: string;
    opened_by: string;
};

export type ChosenCustomer = { id: string; name: string; gstin: string | null };

/** One page of a branch's bills or credit notes, with its filters. */
export type BillListData<Row> = {
    branch_id: string;
    filters: BillFilterValues;
    counters: { id: string; name: string }[];
    shifts: ShiftOption[];
    customer: ChosenCustomer | null;
    see_cost: boolean;
    rows: Row[];
    next: string | null;
    first: boolean;
    count: number;
    total_paise: number;
    counter_bills: CounterBills | null;
    /** Filters in the address the list refused and left out, by field. */
    refused: Partial<Record<string, string>>;
};

export type InvoiceRow = {
    id: string;
    number: string;
    document_date: string;
    issued_at: string;
    counter_id: string;
    /** Who billed (ADR 0044); null for a bill saved before it was kept. */
    cashier: string | null;
    buyer_name: string | null;
    buyer_gstin: string | null;
    total_paise: number;
    kind: DocumentKind | null;
    modes: string[];
    /** The new bill of an exchange: part paid by its credit note. */
    exchange: boolean;
    returned: 'none' | 'part' | 'full';
    flags: ReviewFlag[];
};

export type NoteKind =
    'gst_reduced' | 'after_cutoff' | 'no_gst' | 'bill_of_supply';

export type NoteRow = {
    id: string;
    number: string;
    document_date: string;
    issued_at: string;
    counter_id: string;
    cashier: string | null;
    invoice: { id: string; number: string };
    buyer_name: string | null;
    buyer_gstin: string | null;
    total_paise: number;
    kind: NoteKind;
    modes: string[];
    /** An exchange's new bill, which this note paid part of. */
    settled_bill: { id: string; number: string } | null;
    flags: ReviewFlag[];
};

export const INVOICE_KIND_LABELS: Record<DocumentKind, string> = {
    tax_invoice: tk('Tax invoice'),
    bill_of_supply: tk('Bill of supply'),
    invoice_cum_bill_of_supply: tk('Invoice-cum-bill of supply'),
};

export const NOTE_KIND_LABELS: Record<NoteKind, string> = {
    gst_reduced: tk('Reduces GST'),
    after_cutoff: tk('GST can’t be reduced (after the time allowed)'),
    no_gst: tk('No GST to reduce'),
    bill_of_supply: tk('Against a bill of supply'),
};

export const MODE_LABELS: Record<string, string> = {
    cash: tk('Cash'),
    upi: tk('UPI'),
    card: tk('Card'),
    credit: tk('Credit'),
    exchange: tk('Exchange'),
};

/** The review filter's choices; "any" is every flag the list knows. */
export const FLAG_LABELS: Record<string, string> = {
    any: tk('Anything to review'),
    reported_late: tk('Reported late'),
    over_credit_limit: tk('Over the credit limit'),
    figures_differ: tk('Figures differ from the server’s'),
    cash_receipt_limit: tk('Cash of ₹2,00,000 or more'),
    sold_without_cost: tk('Sold at ₹0 cost'),
    itc_reversal_pending: tk('Waiting for the buyer’s ITC reversal'),
};
