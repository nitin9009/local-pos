// Shared UI for the back office, the counter (Phase 2) and the PWA.
// Design tokens: ./tokens.css (imported by each app's stylesheet).
export { cn } from './cn';
export { EmptyState } from './empty-state';
export {
    balanceText,
    formatRupees,
    groupWholeRupees,
    regroupRupees,
    rupeesToPaise,
    signedRupees,
    wholeRupeesToPaise,
} from './money';
export {
    formatQuantity,
    fromThousandths,
    signedQuantity,
    signedThousandths,
} from './quantity';
export { englishText, tk, UiTextProvider, useUiText } from './text';
export type { TextReplacements, UiText } from './text';
export { BillingScreen, KeyHelp } from './counter/billing-screen';
export {
    A5_COLUMNS,
    halfRate,
    invoiceColumns,
    InvoicePage,
    PAGE_STYLES,
} from './counter/invoice-page';
export type { InvoiceColumn, PageSize } from './counter/invoice-page';
export {
    BuyerBlock,
    DOCUMENT_TITLES,
    ReceiptPreview,
    taxText,
    valueRows,
} from './counter/receipt-preview';
export {
    addToBill,
    discountText,
    lineUnit,
    parseDiscount,
    percentText,
    isKeptBill,
    previewRequest,
    saveRequest,
    sortErrors,
} from './counter/bill';
export type { BillKeeper, BillLine, KeptBill } from './counter/bill';
export { COUNTER_KEYS, counterAction, splitQuantity } from './counter/keys';
export {
    CreditNotePage,
    CreditNoteReceipt,
    REFUND_LABELS,
} from './counter/credit-note';
export { ReturnScreen } from './counter/returns-screen';
export {
    isKeptReturn,
    quantityRefusal,
    returnErrors,
    returnLines,
} from './counter/returns';
export type { KeptReturn, ReturnKeeper } from './counter/returns';
export { uuid7 } from './uuid';
export type { CounterAction, CounterKey } from './counter/keys';
export type {
    BillBuyer,
    BillDiscount,
    BuyerInput,
    CounterCustomer,
    CounterLookup,
    CustomerLookup,
    CounterMatch,
    CreditNote,
    CreditNoteLine,
    DocumentKind,
    PreviewAnswer,
    PreviewBill,
    PreviewLine,
    PreviewRequest,
    PaymentInput,
    PreviewTaxRow,
    ReceiptHeader,
    RefundInput,
    ReturnBill,
    ReturnBillLine,
    ReturnBillLookup,
    ReturnLineInput,
    ReturnPreviewAnswer,
    ReturnPreviewRequest,
    ReturnSaveAnswer,
    ReturnSaveRequest,
    SavedCreditNote,
    SaveAnswer,
    SaveRequest,
    SavedInvoice,
    Till,
    TillReturns,
} from './counter/types';
