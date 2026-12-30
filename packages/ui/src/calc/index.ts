/**
 * The counter's calculators (A4, pulled ahead on 24 Dec 2026): the
 * server's pure rules in TypeScript, passing the same fixtures in
 * server/tests/Fixtures. Change a rule on both sides with its cases.
 */
export {
    allocate,
    amountDiscount,
    calculateInvoice,
    discountOf,
    lineGross,
    percentDiscount,
    pieceValue,
    rateFor,
    roundTotal,
    TAX_KINDS,
    taxTerms,
} from './invoice-math';
export type {
    Discount,
    InvoiceLineInput,
    InvoiceTax,
    LineTax,
    Rounding,
    TaxKind,
    TaxTerms,
} from './invoice-math';
export {
    calculateReturn,
    MAX_RETURN_ROUND_OFF,
    returnShare,
} from './return-math';
export type {
    ReturnContext,
    ReturnLineAmounts,
    ReturnLineTax,
    ReturnTax,
} from './return-math';
export {
    buildReturn,
    MAX_REFUNDS,
    quantityProblem,
    REFUND_MODES,
    refundProblem,
    returnGst,
} from './return-builder';
export type {
    BuiltReturn,
    BuiltReturnLine,
    RefundPart,
    RefundProblem,
    RefundProblemKey,
    ReturnAsk,
    ReturnBillData,
    ReturnBillDataLine,
    ReturnLimitsData,
    ReturnRefusal,
    ReturnRefusalKey,
} from './return-builder';
export { isFromList, PRICE_PAISE_MAX, resolvePrice } from './price-resolver';
export type {
    ListPrices,
    PackPrice,
    PriceSource,
    ResolvedPrice,
    VariantPrice,
} from './price-resolver';
export {
    creditNoteLastDay,
    creditNoteReducesGst,
    documentKind,
    versionOn,
} from './documents';
export type { TaxRateVersion } from './documents';
export { halfUp, parseDecimal, scaled, trimDecimal } from './numbers';
export {
    buildBill,
    hsnDigits,
    hsnEnough,
    MAX_BILL_LINES,
} from './bill-builder';
export type {
    BillCatalogue,
    BillCustomer,
    BillItem,
    BillPack,
    BillRequest,
    BillRequestLine,
    BillShop,
    BillUnit,
    BillVariant,
    BuiltBill,
    EntryLine,
    EntryTerms,
    GstState,
    Translate,
} from './bill-builder';
export {
    DEFAULT_UNIT_SYMBOLS,
    UNIT_SINGULAR_SYMBOLS,
    unitPerShown,
    unitShown,
} from './units';
export {
    ACT_2025_FROM,
    INCOME_TAX_SECTIONS,
    incomeTaxAct,
    incomeTaxSection,
} from './income-tax-sections';
export type { IncomeTaxProvision } from './income-tax-sections';
