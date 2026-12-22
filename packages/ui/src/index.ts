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
export { ReceiptPreview } from './counter/receipt-preview';
export {
    addToBill,
    discountText,
    lineUnit,
    parseDiscount,
    percentText,
    previewRequest,
    sortErrors,
} from './counter/bill';
export type { BillLine } from './counter/bill';
export { COUNTER_KEYS, counterAction, splitQuantity } from './counter/keys';
export type { CounterAction, CounterKey } from './counter/keys';
export type {
    BillDiscount,
    CounterLookup,
    CounterMatch,
    PreviewAnswer,
    PreviewBill,
    PreviewLine,
    PreviewRequest,
    PreviewTaxRow,
    ReceiptHeader,
    Till,
} from './counter/types';
