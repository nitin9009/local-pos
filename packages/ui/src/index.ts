// Shared UI for the back office, the counter (Phase 2) and the PWA.
// Design tokens: ./tokens.css (imported by each app's stylesheet).
export { cn } from './cn';
export { EmptyState } from './empty-state';
export { isNoLimit, NO_LIMIT } from './limits';
export type { LimitKey } from './limits';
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
export { choose, translate } from './i18n';
export type { Replacements } from './i18n';
export { englishText, tk, UiTextProvider, useUiText } from './text';
export type { TextReplacements, UiText } from './text';
export { BillingScreen, KeyHelp } from './counter/billing-screen';
export type { ExchangeMode } from './counter/billing-screen';
export { ExchangeRefusal, SavedExchangeView } from './counter/exchange';
export type {
    ExchangeAsk,
    ExchangePrint,
    ExchangePrints,
    ExchangeTools,
} from './counter/exchange';
export {
    keptToken,
    mayPrintNow,
    ReprintConfirm,
    ReprintRefusal,
    reprintMark,
    useReprintAsk,
} from './counter/reprint';
export type {
    BillPrinted,
    ExchangePrinted,
    ExchangePrinter,
    ReceiptPrinter,
    ReceiptPrintState,
    RecordReprint,
    ReprintDocument,
    ReprintRecorded,
} from './counter/reprint';
export { ReturnLimit, useRefundModes } from './counter/refund-modes';
export type { RefundSource } from './counter/refund-modes';
export {
    A5_COLUMNS,
    halfRate,
    invoiceColumns,
    InvoicePage,
    PAGE_STYLES,
} from './counter/invoice-page';
export type { InvoiceColumn, PageSize } from './counter/invoice-page';
export {
    COPY_LABELS,
    CopyMarking,
    INVOICE_COPIES,
    originalFor,
    TodaysDetails,
} from './counter/copy-mark';
export type { CopyKind, CopyMark } from './counter/copy-mark';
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
export {
    ChangesPanel,
    figureChanges,
    figuresOf,
    RecallPanel,
} from './counter/held';
export type {
    BillHolds,
    FigureChange,
    HeldBy,
    HeldFigureLine,
    HeldFigures,
    HeldSummary,
    RecalledBill,
} from './counter/held';
export { COUNTER_KEYS, counterAction, splitQuantity } from './counter/keys';
export {
    DEFAULT_SCAN,
    SCAN_GAP_MS,
    ScanDetector,
    scanGapMs,
} from './counter/scan-detector';
export type {
    ScanDecision,
    ScanKey,
    ScanSettings,
} from './counter/scan-detector';
export {
    CreditNotePage,
    CreditNoteReceipt,
    REFUND_LABELS,
    refundLine,
} from './counter/credit-note';
export { refundSource, ReturnScreen } from './counter/returns-screen';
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
    NewCustomer,
    NewCustomerAnswer,
    CreditStanding,
    CounterMatch,
    CreditNote,
    CreditNoteLine,
    DocumentKind,
    ExchangeSaveAnswer,
    ExchangeSaveRequest,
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
    SavedExchange,
    SaveAnswer,
    SaveRequest,
    SavedInvoice,
    AwaitingClose,
    ClosedShift,
    OpenShift,
    ShiftAnswer,
    ShiftCountRequest,
    ShiftCountResult,
    ShiftExpected,
    HeldWaiting,
    ShiftMove,
    ShiftPayOptions,
    ShiftPayRequest,
    ShiftReportData,
    ShiftTools,
    BillingTill,
    Till,
    TillReturns,
    TillShift,
} from './counter/types';
export {
    Approvals,
    MoveList,
    OPEN_WORK_CHECK_MS,
    PayForm,
    SHIFT_NOTES,
    SHIFT_REFRESH_MS,
    ShiftGate,
    useShiftActions,
} from './counter/shifts';
export { moveReasonLabel, ShiftReportView } from './counter/shift-report';
export { voucherFlagLabel } from './counter/voucher-flags';
export {
    CASH_EXPENSE_WARNING_PAISE,
    CASH_RECEIPT_LIMIT_PAISE,
    citeIncomeTax,
    indiaDay,
    indiaToday,
    LOAN_CASH_LIMIT_PAISE,
} from './counter/cash-limits';
export * from './calc';
