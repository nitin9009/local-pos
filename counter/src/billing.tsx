import {
    BillingScreen,
    ReturnScreen,
    ShiftGate,
    buildBill,
    formatRupees,
    indiaToday,
    TAX_KINDS,
    unitPerShown,
    unitShown,
    useUiText,
} from '@local-pos/ui';
import type {
    BillCatalogue,
    BillingTill,
    BillPack,
    BillShop,
    BillUnit,
    BillVariant,
    CounterLookup,
    CreditStanding,
    CustomerLookup,
    Discount,
    ExchangeSaveRequest,
    ExchangeTools,
    GstState,
    BuiltBill,
    EntryTerms,
    KeptBill,
    NewCustomer,
    NewCustomerAnswer,
    PreviewAnswer,
    PreviewRequest,
    ReturnPreviewRequest,
    ReturnSaveAnswer,
    ReturnSaveRequest,
    Rounding,
    SaveAnswer,
    SaveRequest,
    TaxKind,
    TillReturns,
    TillShift,
    Translate,
} from '@local-pos/ui';
import { invoke } from '@tauri-apps/api/core';
import {
    useCallback,
    useEffect,
    useId,
    useMemo,
    useRef,
    useState,
} from 'react';
import gstStatesFile from '../../server/tests/Fixtures/gst-states.json';
import {
    formatCalendarDate,
    formatDateTime,
    formatTime,
} from '../../server/resources/js/lib/dates';
import {
    LastBillStrip,
    useExchangePrinter,
    useReceiptPrinter,
} from './bill-printing';
import { billBack, billHolds, billKeeper, billQueue, customerOf } from './held';
import type { CustomerRow, OpenAnswer } from './held';
import { lastBill } from './printer';
import type { LastBill } from './printer';
import type { Locale } from './i18n';
import { log } from './log';
import {
    exchangeCustomer,
    findReturnBill,
    previewReturn,
    saveExchange,
    saveReturn,
} from './returns';
import type { BillRow } from './returns';
import { InSlot, useSetupOpen } from './shell';
import { recordCleared, shiftHere, shiftToolsHere } from './shifts';

/**
 * The sale screen (A4-1b; ADR 0035 amendment of 28 Dec 2026): packages/ui's
 * BillingScreen on the counter's own data. Scanning, searching and the
 * customer picker read the local database through Rust (`bill_lookup`,
 * `find_customers`), and every figure comes from the ported `buildBill`
 * and `InvoiceMath` on what `bill_catalogue` reads: never a call to the
 * server.
 *
 * F9 takes the payment and saves the bill on this PC (A5-1, `bill_save`):
 * worked out again with `buildBill`, then numbered by Rust in the
 * counter's own series and kept with its outbox entry for the server.
 * The bill's UUID is kept with the open bill from its first line, so a
 * bill saved just before the app stopped is found again on restart
 * (`bill_saved`) and shown. Credit waits for A8.
 *
 * Once saved, the receipt prints on the PC's receipt printer (A5-2,
 * `./bill-printing`): Rust prints it off the screen's thread and records
 * it; the last bill saved here can be printed again after a restart.
 *
 * Shift+F2 holds the bill and Shift+F9 recalls one (A4-2, `./held`). The
 * open bill is kept in the encrypted database and comes back after a
 * restart to the cashier who had it; another cashier finds it held.
 *
 * The counter bills only as the shop the last pull sent: without its
 * company, GSTIN or state it says why and shows no bill. Nothing searched
 * for is logged, here or in Rust.
 */

export type UnitRow = {
    symbol: string;
    system_key: string | null;
    uqc: string;
    decimals: number;
};

export type ShopRow = {
    company_id: string;
    name: string;
    legal_name: string;
    address: string;
    signatory: string;
    gstin: string | null;
    state_code: string | null;
    branch_code: string;
    counter_code: string | null;
    six_digit_hsn: { financial_year: number; required: boolean }[];
    einvoicing_from: string | null;
};

export type BillingContext = {
    shop: ShopRow | null;
    refusal: 'no_shop' | 'no_gstin' | 'no_state' | null;
    rounding: Rounding;
    payment_modes: string[];
    paper: string;
    upi_id: string;
    max_discount_basis_points: number;
    /** What the cashier may return (A7-1b); null without `sales.return`. */
    returns: TillReturns | null;
    /** Whether the cashier may take an exchange (A7-2b): `sales.bill` too. */
    exchanges: boolean;
};

type MatchRow = {
    variant_id: string;
    name: string;
    sku: string | null;
    unit: UnitRow;
    pack_id: string | null;
    packs: { id: string; unit: UnitRow; factor: string }[];
};

type CatalogueRow = {
    variants: {
        id: string;
        item: {
            id: string;
            name: string;
            hsn: string | null;
            tax_kind: string;
            versions: {
                effective_from: string;
                rate: string;
                cess_rate: string;
                slab_threshold_paise: number | null;
                rate_above: string | null;
            }[];
            unit: UnitRow;
            prices_include_tax: boolean;
            archived: boolean;
        };
        options: string[];
        sale_paise: number;
        archived: boolean;
    }[];
    packs: {
        id: string;
        item_id: string;
        unit: UnitRow;
        factor: string;
        price_paise: number | null;
        purpose: string;
        archived: boolean;
    }[];
    customer: {
        id: string;
        name: string;
        gstin: string | null;
        state_code: string | null;
        archived: boolean;
        list: {
            id: string;
            discount_basis_points: number | null;
            round_to_rupee: boolean;
            fixed: Record<string, Record<string, number>>;
        } | null;
    } | null;
};

type StateRow = {
    code: string;
    name: string;
    intra_state_levy: string;
    legacy: boolean;
    place_of_supply_only: boolean;
};

const STATE_ROWS: StateRow[] = (gstStatesFile as { states: StateRow[] }).states;

/** gst_states, as the bill builder reads them. */
export const GST_STATES: Record<string, GstState> = Object.fromEntries(
    STATE_ROWS.map((row) => [
        row.code,
        {
            code: row.code,
            name: row.name,
            legacy: row.legacy,
            placeOfSupplyOnly: row.place_of_supply_only,
        },
    ]),
);

/** InvoiceBuilder::BUYER_DETAILS_FROM_PAISE: Rule 46(f), ₹50,000. */
const BUYER_DETAILS_FROM_PAISE = 5_000_000;

/** The financial year a day is in: 2026 for 2026-27. */
export function financialYear(day: string): number {
    const [year, month] = day.split('-').map(Number);

    return (month ?? 1) >= 4 ? (year ?? 0) : (year ?? 0) - 1;
}

/** The legal name as printed: the business's own name when none is set. */
export function legalName(shop: ShopRow): string {
    return shop.legal_name.trim() === '' ? shop.name : shop.legal_name;
}

export function refusalText(
    refusal: NonNullable<BillingContext['refusal']>,
    t: Translate,
): string {
    switch (refusal) {
        case 'no_shop':
            return t(
                'This counter can’t bill yet: the company it bills as hasn’t come from the server. Connect to the internet and wait for the items to update.',
            );
        case 'no_gstin':
            return t(
                'This counter can’t bill: its company has no GSTIN. Add the GSTIN on the Companies page in the back office, then wait for the items to update here.',
            );
        case 'no_state':
            return t(
                'This counter can’t bill: its company has no state, so the tax can’t be worked out. Set it on the Companies page in the back office, then wait for the items to update here.',
            );
    }
}

function unitOf(row: UnitRow, t: Translate): BillUnit {
    return {
        uqc: row.uqc,
        decimals: row.decimals,
        shown: unitShown(row.system_key, row.symbol, t),
        perShown: unitPerShown(row.system_key, row.symbol, t),
    };
}

function isTaxKind(kind: string): kind is TaxKind {
    return (TAX_KINDS as readonly string[]).includes(kind);
}

/** What the builder reads, from Rust's rows. A variant whose tax kind isn't known is left out, so its line is refused. */
export function catalogueOf(row: CatalogueRow, t: Translate): BillCatalogue {
    const variants: Record<string, BillVariant> = {};
    for (const variant of row.variants) {
        const kind = variant.item.tax_kind;
        if (!isTaxKind(kind)) {
            continue;
        }
        variants[variant.id] = {
            id: variant.id,
            options: variant.options,
            salePaise: variant.sale_paise,
            archived: variant.archived,
            item: {
                id: variant.item.id,
                name: variant.item.name,
                hsn: variant.item.hsn,
                taxKind: kind,
                versions: variant.item.versions.map((version) => ({
                    effectiveFrom: version.effective_from,
                    rate: version.rate,
                    cessRate: version.cess_rate,
                    slabThresholdPaise: version.slab_threshold_paise,
                    rateAbove: version.rate_above,
                })),
                unit: unitOf(variant.item.unit, t),
                pricesIncludeTax: variant.item.prices_include_tax,
                archived: variant.item.archived,
            },
        };
    }

    const packs: Record<string, BillPack> = {};
    for (const pack of row.packs) {
        packs[pack.id] = {
            id: pack.id,
            itemId: pack.item_id,
            unit: unitOf(pack.unit, t),
            factor: pack.factor,
            pricePaise: pack.price_paise,
            purpose: pack.purpose,
            archived: pack.archived,
        };
    }

    const customer = row.customer;

    return {
        variants,
        packs,
        customers:
            customer === null
                ? {}
                : {
                      [customer.id]: {
                          id: customer.id,
                          name: customer.name,
                          gstin: customer.gstin,
                          stateCode: customer.state_code,
                          // The counter pulls customers only.
                          isCustomer: true,
                          archived: customer.archived,
                          list:
                              customer.list === null
                                  ? null
                                  : {
                                        id: customer.list.id,
                                        discountBasisPoints:
                                            customer.list.discount_basis_points,
                                        roundToRupee:
                                            customer.list.round_to_rupee,
                                        fixed: customer.list.fixed,
                                    },
                      },
                  },
        states: GST_STATES,
    };
}

function discountOf(
    basisPoints: number | null,
    paise: number | null,
): Discount | null {
    if (basisPoints !== null) {
        return { basisPoints };
    }

    return paise !== null ? { paise } : null;
}

/** What the receipt prints above the lines: the shop as the last pull sent it. */
export function receiptHeader(shop: ShopRow): BillingTill['receipt'] {
    const state = STATE_ROWS.find((row) => row.code === shop.state_code);

    return {
        name: shop.name,
        legal_name: legalName(shop),
        gstin: shop.gstin,
        address: shop.address,
        state_code: shop.state_code ?? '',
        state_name: state?.name ?? shop.state_code ?? '',
        intra_state_levy: state?.intra_state_levy ?? 'SGST',
        signatory: shop.signatory,
    };
}

/** The till BillingScreen reads, from the context and the device's names. */
export function tillOf(
    context: BillingContext,
    shop: ShopRow,
    names: { branch: string | null; counter: string | null },
    today: string,
): BillingTill {
    return {
        id: '',
        name: names.counter ?? shop.counter_code ?? '',
        code: shop.counter_code,
        branch: names.branch ?? shop.branch_code,
        // Credit within the customer's credit left (A8-2, `creditStandingHere`).
        payment_modes: context.payment_modes,
        max_discount_basis_points: context.max_discount_basis_points,
        paper: context.paper,
        registered: true,
        receipt: receiptHeader(shop),
        upi_id: context.upi_id,
        buyer_details_from_paise: BUYER_DETAILS_FROM_PAISE,
        states: STATE_ROWS.filter(
            (row) => !row.legacy && !row.place_of_supply_only,
        ).map((row) => ({ code: row.code, name: row.name })),
        today,
        returns: context.returns,
    };
}

export type BillAsked = Omit<PreviewRequest, 'seq'>;

/**
 * The bill's figures, worked out here: the masters from the local
 * database, then buildBill. A failure to read them is shown as the bill's
 * refusal, never as the server being unreachable.
 */
export async function previewBill(
    request: PreviewRequest,
    context: BillingContext,
    shop: ShopRow,
    today: string,
    t: Translate,
): Promise<PreviewAnswer> {
    if (request.lines.length === 0) {
        return { seq: request.seq, bill: null, errors: null };
    }

    const built = await workOut(request, context, shop, today, t);

    return { seq: request.seq, bill: built.bill, errors: built.errors };
}

export async function workOut(
    request: BillAsked,
    context: BillingContext,
    shop: ShopRow,
    today: string,
    t: Translate,
): Promise<BuiltBill> {
    const sixDigits = shop.six_digit_hsn.find(
        (year) => year.financial_year === financialYear(today),
    );
    if (sixDigits === undefined || shop.state_code === null) {
        return {
            bill: null,
            errors: {
                bill: t(
                    'This counter doesn’t yet have the HSN rule for this financial year. Connect to the internet and wait for the items to update.',
                ),
            },
        };
    }

    let row: CatalogueRow;
    try {
        row = await invoke<CatalogueRow>('bill_catalogue', {
            variantIds: request.lines.map((line) => line.variant_id),
            packIds: request.lines.flatMap((line) =>
                line.pack_id === null ? [] : [line.pack_id],
            ),
            partyId: request.party_id,
        });
    } catch {
        void log('warn', 'The sale screen could not read the bill’s items');

        return {
            bill: null,
            errors: {
                bill: t(
                    'The bill’s items could not be read on this PC. Try again; if it keeps happening, restart the app.',
                ),
            },
        };
    }

    const billShop: BillShop = {
        stateCode: shop.state_code,
        einvoicingFrom: shop.einvoicing_from,
        turnoverAbove5Crore: sixDigits.required,
    };
    const buyerState = request.buyer?.state_code ?? '';

    return buildBill(
        billShop,
        {
            date: today,
            rounding: context.rounding,
            maxDiscountBasisPoints: context.max_discount_basis_points,
            partyId: request.party_id,
            buyerStateCode: buyerState === '' ? null : buyerState,
            lines: request.lines.map((line) => ({
                variantId: line.variant_id,
                packId: line.pack_id,
                quantity: line.quantity,
                discount: discountOf(
                    line.discount_basis_points,
                    line.discount_paise,
                ),
            })),
            billDiscount: discountOf(
                request.bill_discount_basis_points,
                request.bill_discount_paise,
            ),
        },
        catalogueOf(row, t),
        t,
    );
}

/** What `bill_save` gives back. */
export type SavedRow = {
    id: string;
    doc_type: string;
    number: string;
    entry: {
        buyer: {
            name: string | null;
            address: string | null;
            delivery_address: string | null;
            state_code: string | null;
        } | null;
        buyer_gstin: string | null;
    };
};

export type RefusalRow = {
    key: string;
    doc_type: string | null;
    field: string | null;
    date: string | null;
    /** For `credit_over` (A8-2): the customer's limit and what is left. */
    limit_paise?: number | null;
    left_paise?: number | null;
};

/** Where the counter's number formats are set: quoted in the messages. */
type SaveWords = {
    counter: string;
    formatDate: (date: string) => string;
};

/**
 * A document saved outside the shift it must be in (A8-3a): no shift is
 * open while `shifts.required` is on, or another cashier holds it.
 */
export function shiftRefusalOf(key: string, t: Translate): string | null {
    switch (key) {
        case 'no_shift':
            return t('Open a shift first.');
        case 'shift_not_yours':
            return t(
                'Another cashier holds the shift here. Take it over first.',
            );
        default:
            return null;
    }
}

/** Why the save was refused, by the field the screen shows it under. */
export function saveRefusal(
    refused: RefusalRow,
    words: SaveWords,
    t: Translate,
): Record<string, string> {
    const { counter } = words;
    switch (refused.key) {
        case 'no_series':
            return {
                bill:
                    refused.doc_type === 'bill_of_supply'
                        ? t(
                              'This counter can’t number bills of supply yet. In the back office, open Business → Settings, choose “Counter: :counter” under “Settings for”, and check “Bill of supply number format”: it must end with the running number, such as {CTR}/B{FY}/{SEQ:4}. Then wait for the items to update here.',
                              { counter },
                          )
                        : t(
                              'This counter can’t number tax invoices yet. In the back office, open Business → Settings, choose “Counter: :counter” under “Settings for”, and check “Invoice number format”: it must end with the running number, such as {CTR}/{FY}/{SEQ:5}. Then wait for the items to update here.',
                              { counter },
                          ),
            };
        case 'series_full':
            return {
                bill:
                    refused.doc_type === 'bill_of_supply'
                        ? t(
                              'This counter has used every bill of supply number its format allows this year. In the back office, open Business → Settings, choose “Counter: :counter” under “Settings for”, and give “Bill of supply number format” more digits. Then wait for the items to update here.',
                              { counter },
                          )
                        : t(
                              'This counter has used every tax invoice number its format allows this year. In the back office, open Business → Settings, choose “Counter: :counter” under “Settings for”, and give “Invoice number format” more digits. Then wait for the items to update here.',
                              { counter },
                          ),
            };
        case 'date_behind':
            return {
                bill: t(
                    'The bill wasn’t saved: this PC’s date is before :date, the date of the last bill saved here. Correct the PC’s date and time, then save again.',
                    { date: words.formatDate(refused.date ?? '') },
                ),
            };
        case 'clock_behind':
            return {
                bill: t(
                    'The bill wasn’t saved: this PC’s clock is behind a time it has already seen. Correct the PC’s date and time, and connect to the internet.',
                ),
            };
        case 'lease_expired':
            return {
                bill: t(
                    'The bill wasn’t saved: this counter hasn’t reached the server for 7 days. Connect to the internet, then save again.',
                ),
            };
        case 'no_shop':
            return { bill: refusalText('no_shop', t) };
        case 'no_shift':
        case 'shift_not_yours':
            return { bill: shiftRefusalOf(refused.key, t) ?? '' };
        case 'address_needed':
            return {
                'buyer.address': t(
                    'Type the buyer’s address: this customer has none in Customers.',
                ),
            };
        case 'payments_dont_add':
            return {
                payments: t('The payments must add up to the bill’s total.'),
            };
        case 'cash_limit':
            return {
                payments: t(
                    'Cash of ₹2,00,000 or more can’t be taken from one person. Take the rest by UPI or card.',
                ),
            };
        case 'credit_over': {
            const limit = formatRupees(refused.limit_paise ?? 0);
            const left = refused.left_paise ?? 0;

            return {
                payments:
                    left <= 0
                        ? t(
                              'The customer has no credit left (limit ₹:limit). Take the payment by another mode.',
                              { limit },
                          )
                        : t(
                              'This bill takes the customer over their credit limit of ₹:limit: ₹:available is left. Take the rest by another mode.',
                              { limit, available: formatRupees(left) },
                          ),
            };
        }
        case 'credit_needs_limit':
            return {
                payments: t(
                    'Credit needs a credit limit set in the back office. Take cash, UPI or card.',
                ),
            };
        case 'credit_unknown':
            return {
                payments: t(
                    'This customer’s credit hasn’t reached this PC yet. Connect to the internet and wait for the items to update, or take cash, UPI or card.',
                ),
            };
        case 'credit_no_customer':
            return {
                payments: t(
                    'Credit is only for a chosen customer. Choose them, or take cash, UPI or card.',
                ),
            };
        default:
            return {
                bill: t(
                    'The bill couldn’t be read for saving. Clear it and bill again; if it keeps happening, restart the app.',
                ),
            };
    }
}

/** What a bill's receipt prints, saved with it (`bills.receipt`). */
type SavedReceipt = {
    header: BillingTill['receipt'];
    counter: string | null;
    bill: NonNullable<BuiltBill['bill']>;
};

/**
 * The bill and its payments as `bill_save` reads them, with its receipt as
 * the screen showed it (A5-2): kept with the bill, so a reprint prints what
 * was saved. Rust puts the shop's own details in its header.
 */
export function saveBody(
    request: SaveRequest,
    terms: EntryTerms,
    receipt: SavedReceipt,
) {
    return {
        id: request.id,
        ...terms,
        buyer: request.buyer,
        payments: request.payments.map((payment) => ({
            mode: payment.mode,
            amount_paise: payment.amount_paise,
            tendered_paise: payment.tendered_paise,
        })),
        receipt,
    };
}

/**
 * Saves the bill on this PC: worked out again on today's date, then
 * numbered and kept by Rust. Never throws: a failure is a refusal the
 * cashier reads, and nothing is saved.
 */
export async function saveBill(
    request: SaveRequest,
    context: BillingContext,
    shop: ShopRow,
    words: SaveWords,
    t: Translate,
    queue = billQueue,
): Promise<SaveAnswer> {
    const built = await workOut(request, context, shop, indiaToday(), t);

    if (built.bill === null) {
        return { invoice: null, errors: built.errors };
    }

    try {
        const answer = await queue.run(() =>
            invoke<{ saved: SavedRow | null; refused: RefusalRow | null }>(
                'bill_save',
                {
                    bill: saveBody(request, built.terms, {
                        header: receiptHeader(shop),
                        counter: shop.counter_code,
                        bill: built.bill,
                    }),
                },
            ),
        );

        if (answer.saved === null) {
            return {
                invoice: null,
                errors: saveRefusal(
                    answer.refused ?? {
                        key: '',
                        doc_type: null,
                        field: null,
                        date: null,
                    },
                    words,
                    t,
                ),
            };
        }

        return {
            invoice: savedInvoice(answer.saved, built.bill, request.payments),
            errors: null,
        };
    } catch {
        void log('warn', 'A bill could not be saved on this PC');

        return {
            invoice: null,
            errors: {
                payments: t(
                    'The bill wasn’t saved on this PC, and nothing was printed. Save again; if it keeps happening, restart the app.',
                ),
            },
        };
    }
}

/** The saved bill as its receipt shows it, with the buyer as saved. */
export function savedInvoice(
    saved: SavedRow,
    bill: NonNullable<BuiltBill['bill']>,
    payments: SaveRequest['payments'],
) {
    const buyer = saved.entry.buyer;
    const code = buyer?.state_code ?? null;

    return {
        id: saved.id,
        number: saved.number,
        bill: {
            ...bill,
            buyer:
                bill.buyer === null && buyer === null
                    ? null
                    : {
                          name: buyer?.name ?? bill.buyer?.name ?? null,
                          gstin: saved.entry.buyer_gstin,
                          address: buyer?.address ?? null,
                          delivery_address: buyer?.delivery_address ?? null,
                          state:
                              code === null
                                  ? (bill.buyer?.state ?? null)
                                  : {
                                        code,
                                        name: GST_STATES[code]?.name ?? code,
                                    },
                      },
        },
        payments,
    };
}

/** What a scan or typed text found, as BillingScreen lists it. */
export async function lookupItems(
    text: string,
    t: Translate,
): Promise<CounterLookup> {
    const found = await invoke<{ exact: boolean; matches: MatchRow[] }>(
        'bill_lookup',
        { text },
    );

    return {
        exact: found.exact,
        matches: found.matches.map((match) => ({
            variant_id: match.variant_id,
            name: match.name,
            sku: match.sku,
            unit: unitShown(match.unit.system_key, match.unit.symbol, t),
            per_unit: unitPerShown(match.unit.system_key, match.unit.symbol, t),
            decimals: match.unit.decimals,
            pack_id: match.pack_id,
            packs: match.packs.map((pack) => ({
                id: pack.id,
                unit: unitShown(pack.unit.system_key, pack.unit.symbol, t),
                per_unit: unitPerShown(
                    pack.unit.system_key,
                    pack.unit.symbol,
                    t,
                ),
                decimals: pack.unit.decimals,
                factor: pack.factor,
            })),
        })),
    };
}

/** Customers by phone or GSTIN, from the local data. */
export async function lookupCustomers(
    text: string,
    t: Translate,
): Promise<CustomerLookup> {
    try {
        const found = await invoke<CustomerRow[]>('find_customers', { text });

        return {
            error: null,
            customers: found.map(customerOf),
        };
    } catch (error) {
        return {
            customers: [],
            error:
                error === 'not_phone_or_gstin'
                    ? t('Type a 10-digit phone number or a 15-character GSTIN.')
                    : t(
                          'Customers could not be read on this PC. Try again; if it keeps happening, restart the app.',
                      ),
        };
    }
}

/** What `credit_standing` answers (A8-2, `store::credit::Standing`). */
type StandingRow =
    | { kind: 'open' | 'needs_limit' | 'unknown' }
    | {
          kind: 'limited';
          limit_paise: number;
          balance_paise: number;
          unsent_paise: number;
          left_paise: number;
          as_of: string;
      };

/**
 * What the customer may have on credit on this PC (A8-2): read by Rust
 * from the last pulled balance and this PC's credit since. Null for a
 * customer not found. Never logs the customer or a figure.
 */
export async function creditStandingHere(
    partyId: string,
    formatWhen: (iso: string) => string,
): Promise<CreditStanding | null> {
    const row = await invoke<StandingRow | null>('credit_standing', {
        partyId,
    });

    if (row === null) {
        return null;
    }

    return row.kind === 'limited'
        ? {
              kind: 'limited',
              limit_paise: row.limit_paise,
              left_paise: row.left_paise,
              as_of_shown: formatWhen(row.as_of),
          }
        : { kind: row.kind };
}

/** What `customer_add` answers (A8-1). */
type AddedRow = { customer: CustomerRow | null; refused: string | null };

/** Why a customer wasn't added, as the cashier reads it. */
export function addRefusalText(
    key: string,
    t: Translate,
): NewCustomerAnswer['errors'] {
    switch (key) {
        case 'name_needed':
            return { name: t('Type the customer’s name.') };
        case 'name_too_long':
            return { name: t('A customer’s name is up to 120 characters.') };
        case 'gstin_format':
            return {
                customer: t(
                    'A GSTIN is 15 characters: the state code, the PAN, the entity number, Z and a check character.',
                ),
            };
        case 'gstin_check':
            return {
                customer: t(
                    'This GSTIN’s last character doesn’t match the rest. Check it for a typing mistake.',
                ),
            };
        case 'gstin_on_file':
            return {
                customer: t(
                    'A customer already has this GSTIN. Cancel and find them again.',
                ),
            };
        case 'not_phone_or_gstin':
            return {
                customer: t(
                    'Type a 10-digit phone number or a 15-character GSTIN.',
                ),
            };
        default:
            return {
                customer: t(
                    'The customer could not be saved on this PC. Try again; if it keeps happening, restart the app.',
                ),
            };
    }
}

/**
 * Adds a customer on this PC (A8-1, `customer_add`): saved with their
 * outbox entry, sent with the next push. Never logs what was typed.
 */
export async function addCustomerHere(
    customer: NewCustomer,
    t: Translate,
): Promise<NewCustomerAnswer> {
    try {
        const added = await invoke<AddedRow>('customer_add', {
            id: customer.id,
            name: customer.name,
            text: customer.text,
        });

        return added.customer !== null
            ? { customer: customerOf(added.customer), errors: {} }
            : {
                  customer: null,
                  errors: addRefusalText(added.refused ?? '', t),
              };
    } catch (error) {
        return {
            customer: null,
            errors: addRefusalText(typeof error === 'string' ? error : '', t),
        };
    }
}

/**
 * The open bill on signing in. One already saved (the app stopped between
 * the save and the screen) is found by its UUID and not opened again.
 */
export async function openBill(): Promise<{
    kept: KeptBill | null;
    heldFrom: string | null;
    savedAs: string | null;
}> {
    const answer = await invoke<OpenAnswer>('bill_open');

    if (answer.open !== null) {
        const saved = await invoke<{ number: string } | null>('bill_saved', {
            id: answer.open.id,
        });

        if (saved !== null) {
            return {
                kept: null,
                heldFrom: answer.held_from,
                savedAs: saved.number,
            };
        }
    }

    return {
        kept: answer.open === null ? null : billBack(answer.open),
        heldFrom: answer.held_from,
        savedAs: null,
    };
}

/** "Gwalior (GWLPOS)": a name with its code, once when they're the same. */
export function withCode(name: string | null, code: string | null): string {
    if (name === null || name === code) {
        return code ?? name ?? '';
    }

    return code === null ? name : `${name} (${code})`;
}

/** The device's branch and counter names, for the header. */
type Names = { branch: string | null; counter: string | null };

/** Nothing to read again after a credit note prints: it isn't the last bill. */
const noAfter = () => undefined;

export function SaleScreen({ locale = 'en' }: { locale?: Locale }) {
    const text = useUiText();
    const { t, tc } = text;
    const setupOpen = useSetupOpen();
    const id = useId();
    const [context, setContext] = useState<BillingContext | null>(null);
    const [failed, setFailed] = useState(false);
    const [names, setNames] = useState<Names>({ branch: null, counter: null });
    // The shop's day, read once: a bill left open past midnight keeps it
    // until the screen opens again (the save, in A5, takes the day it saves).
    const [today] = useState(indiaToday);
    // The open bill found on signing in, or whose it was if it was held.
    const [opened, setOpened] = useState<{
        kept: KeptBill | null;
        heldFrom: string | null;
        /** The open bill's number when it was saved before the app stopped. */
        savedAs: string | null;
    } | null>(null);

    useEffect(() => {
        let current = true;
        invoke<BillingContext>('billing_context')
            .then((answer) => current && setContext(answer))
            .catch(() => {
                if (current) {
                    setFailed(true);
                }
                void log('warn', 'The sale screen could not read the shop');
            });
        invoke<Names>('device_status')
            .then(
                (status) =>
                    current &&
                    setNames({
                        branch: status.branch,
                        counter: status.counter,
                    }),
            )
            .catch(() => undefined);

        return () => {
            current = false;
        };
    }, []);

    const canBill = context !== null && context.refusal === null;
    useEffect(() => {
        if (!canBill) {
            return;
        }
        let current = true;
        openBill()
            .then((found) => {
                if (current) {
                    setOpened(found);
                }
            })
            .catch(() => {
                if (current) {
                    setOpened({ kept: null, heldFrom: null, savedAs: null });
                }
                void log('warn', 'The open bill could not be read on this PC');
            });

        return () => {
            current = false;
        };
    }, [canBill]);

    const keeper = useMemo(
        () => (opened === null ? null : billKeeper(opened.kept)),
        [opened],
    );

    // The counter's shift (A8-3a), read once the screen may bill; a PC
    // that can't read it bills as before, and the save still checks.
    const [shift, setShift] = useState<TillShift | 'unread' | null>(null);
    useEffect(() => {
        if (!canBill) {
            return;
        }
        let current = true;
        shiftHere()
            .then((found) => current && setShift(found ?? 'unread'))
            .catch(() => {
                if (current) {
                    setShift('unread');
                }
                void log('warn', 'The shift could not be read on this PC');
            });

        return () => {
            current = false;
        };
    }, [canBill]);
    const shiftTools = useMemo(() => shiftToolsHere(t), [t]);
    const formatWhen = useCallback(
        (iso: string) => formatDateTime(iso, locale),
        [locale],
    );
    const formatClock = useCallback(
        (iso: string) => formatTime(iso, locale),
        [locale],
    );
    const holds = useMemo(
        () => billHolds(t, tc, (iso: string) => formatDateTime(iso, locale)),
        [t, tc, locale],
    );

    const shop = context?.refusal === null ? context.shop : null;
    const till = useMemo(
        () =>
            context !== null && shop !== null
                ? tillOf(context, shop, names, today)
                : null,
        [context, shop, names, today],
    );
    const preview = useCallback(
        (request: PreviewRequest) =>
            context !== null && shop !== null
                ? previewBill(request, context, shop, today, t)
                : Promise.resolve({
                      seq: request.seq,
                      bill: null,
                      errors: null,
                  }),
        [context, shop, today, t],
    );
    const save = useCallback(
        (request: SaveRequest) =>
            context !== null && shop !== null
                ? saveBill(
                      request,
                      context,
                      shop,
                      {
                          counter: names.counter ?? shop.counter_code ?? '',
                          formatDate: (date: string) =>
                              formatCalendarDate(date, locale),
                      },
                      t,
                  )
                : Promise.resolve<SaveAnswer>({
                      invoice: null,
                      errors: { bill: refusalText('no_shop', t) },
                  }),
        [context, shop, names, locale, t],
    );
    const lookup = useCallback((text: string) => lookupItems(text, t), [t]);
    const findCustomers = useCallback(
        (text: string) => lookupCustomers(text, t),
        [t],
    );
    // What a customer may have on credit (A8-2), with when their balance
    // was read in the reader's words.
    const creditOf = useCallback(
        (partyId: string) =>
            creditStandingHere(partyId, (iso: string) =>
                formatDateTime(iso, locale),
            ),
        [locale],
    );
    const addCustomer = useCallback(
        (customer: NewCustomer) => addCustomerHere(customer, t),
        [t],
    );
    const formatDate = useCallback(
        (date: string) => formatCalendarDate(date, locale),
        [locale],
    );
    // The last bill saved here, to print after a restart or once "New bill"
    // has closed it (A5-2); read again after every save and print.
    const [last, setLast] = useState<LastBill | null>(null);
    const [showing, setShowing] = useState<string | null>(null);
    const readLast = useCallback(() => {
        lastBill()
            .then(setLast)
            .catch(() => setLast(null));
    }, []);
    const receiptPrinter = useReceiptPrinter(readLast);
    const notePrinter = useReceiptPrinter(noAfter, 'credit_note');
    const exchangePrinter = useExchangePrinter(readLast);
    useEffect(() => {
        readLast();
    }, [readLast, showing]);

    // Returns (A7-1b, ./returns): the bills found in this return, for its
    // preview and save; the billing screen stays mounted, hidden, so the
    // open bill is still there afterwards.
    const [returning, setReturning] = useState(false);
    const returnRows = useRef(new Map<string, BillRow>());
    const findBill = useCallback(
        (number: string) => findReturnBill(number, returnRows.current, t),
        [t],
    );
    const previewNote = useCallback(
        (request: ReturnPreviewRequest) =>
            Promise.resolve(
                context !== null && shop !== null
                    ? previewReturn(
                          request,
                          returnRows.current.get(request.invoice_id),
                          context,
                          shop,
                          text,
                      )
                    : { seq: request.seq, note: null, errors: null },
            ),
        [context, shop, text],
    );
    const saveNote = useCallback(
        (request: ReturnSaveRequest) =>
            context !== null && shop !== null
                ? saveReturn(
                      request,
                      returnRows.current.get(request.invoice_id),
                      context,
                      shop,
                      {
                          counter: names.counter ?? shop.counter_code ?? '',
                          formatDate,
                      },
                      text,
                  )
                : Promise.resolve<ReturnSaveAnswer>({
                      note: null,
                      errors: { return: refusalText('no_shop', t) },
                  }),
        [context, shop, names, formatDate, text, t],
    );
    // An exchange (A7-2b): the new bill on the billing screen's own calls,
    // for the returned bill's customer; offered only with `sales.bill` too.
    const exchangeTools = useMemo((): ExchangeTools | undefined => {
        if (context === null || shop === null || !context.exchanges) {
            return undefined;
        }

        return {
            lookup,
            preview,
            // No UPI QR on the counter app's screen yet.
            upiQr: () => Promise.resolve(null),
            customerOf: (invoiceId: string) =>
                exchangeCustomer(returnRows.current.get(invoiceId), t),
            creditOf,
            save: (request: ExchangeSaveRequest) =>
                saveExchange(
                    request,
                    returnRows.current.get(request.invoice_id),
                    context,
                    shop,
                    {
                        counter: names.counter ?? shop.counter_code ?? '',
                        formatDate,
                    },
                    text,
                ),
        };
    }, [context, shop, lookup, preview, names, formatDate, text, t, creditOf]);
    const closeReturn = useCallback(() => {
        returnRows.current.clear();
        setReturning(false);
    }, []);

    if (failed) {
        return (
            <p role="status" className="text-sm">
                {t(
                    'The sale screen could not open. Sign out and in again; if it keeps happening, restart the app.',
                )}
            </p>
        );
    }

    if (context === null) {
        return null;
    }

    if (context.refusal === null && (keeper === null || shift === null)) {
        return null;
    }

    if (
        context.refusal !== null ||
        shop === null ||
        till === null ||
        keeper === null
    ) {
        return (
            <section
                aria-labelledby={`${id}-refused`}
                className="w-full max-w-2xl rounded-md border border-border p-4"
            >
                <h2 id={`${id}-refused`} className="text-base font-medium">
                    {t('Billing')}
                </h2>
                <p role="status" className="mt-2 text-sm">
                    {refusalText(context.refusal ?? 'no_shop', t)}
                </p>
            </section>
        );
    }

    const state = STATE_ROWS.find((row) => row.code === shop.state_code);
    const openWork = () => keeper.openLines() > 0 || returning;

    return (
        <section
            aria-labelledby={`${id}-shop`}
            className="flex min-h-0 w-full flex-1 flex-col gap-2 self-stretch print:block"
        >
            {/* In Setup (ADR 0047 §17): checked now and then, not while billing. */}
            <InSlot slot="shop">
                <header className="space-y-1 text-sm print:hidden">
                    <p className="text-base font-semibold">
                        {t('Shop’s details on the bill')}
                    </p>
                    <h2 id={`${id}-shop`} className="font-medium">
                        {shop.name}
                    </h2>
                    <dl className="mt-1 grid grid-cols-[auto_1fr] gap-x-3 gap-y-0.5">
                        <dt className="text-muted-foreground">
                            {t('Legal name')}
                        </dt>
                        <dd>{legalName(shop)}</dd>
                        <dt className="text-muted-foreground">{t('GSTIN')}</dt>
                        <dd>{shop.gstin}</dd>
                        <dt className="text-muted-foreground">{t('State')}</dt>
                        <dd>
                            {state === undefined
                                ? shop.state_code
                                : `${state.name} (${state.code})`}
                        </dd>
                        <dt className="text-muted-foreground">{t('Branch')}</dt>
                        <dd>{withCode(names.branch, shop.branch_code)}</dd>
                        <dt className="text-muted-foreground">
                            {t('Counter')}
                        </dt>
                        <dd>{withCode(names.counter, shop.counter_code)}</dd>
                    </dl>
                </header>
            </InSlot>
            {opened?.savedAs != null && (
                <p role="status" className="text-sm print:hidden">
                    {t(
                        'Bill :number was saved before the app closed. Start the next bill.',
                        { number: opened.savedAs },
                    )}
                </p>
            )}
            {opened?.heldFrom !== null && opened?.heldFrom !== undefined && (
                <p role="status" className="text-sm print:hidden">
                    {t(
                        'The bill :name had open was held. Shift+F9 brings it back.',
                        { name: opened.heldFrom },
                    )}
                </p>
            )}
            {shift === null || shift === 'unread' ? (
                <>
                    {/* Kept while a return is open: the open bill is still there afterwards. */}
                    <div
                        className="flex min-h-0 flex-1 flex-col print:block"
                        hidden={returning}
                    >
                        <BillingScreen
                            till={till}
                            lookup={lookup}
                            preview={preview}
                            save={save}
                            creditOf={creditOf}
                            receiptPrinter={receiptPrinter}
                            onSavedChange={setShowing}
                            findCustomers={findCustomers}
                            addCustomer={addCustomer}
                            formatDate={formatDate}
                            keeper={keeper}
                            holds={holds}
                            onCleared={recordCleared}
                            active={!setupOpen && !returning}
                            onTakeReturn={
                                till.returns === null
                                    ? undefined
                                    : () => setReturning(true)
                            }
                            asideFooter={
                                last !== null && last.id !== showing ? (
                                    <LastBillStrip
                                        // By the bill alone: a reprint raises its count,
                                        // and a new key would lose "Printed again." (#207).
                                        key={last.id}
                                        last={last}
                                        printer={receiptPrinter}
                                    />
                                ) : undefined
                            }
                        />
                    </div>
                    {returning && till.returns !== null && (
                        <ReturnScreen
                            till={till}
                            returns={till.returns}
                            findBill={findBill}
                            preview={previewNote}
                            save={saveNote}
                            receiptPrinter={notePrinter}
                            exchangePrinter={exchangePrinter}
                            exchange={exchangeTools}
                            formatDate={formatDate}
                            onClose={closeReturn}
                        />
                    )}
                </>
            ) : (
                <ShiftGate
                    shift={shift}
                    tools={shiftTools}
                    formatDate={formatDate}
                    formatDateTime={formatWhen}
                    formatTime={formatClock}
                    openWork={openWork}
                    actionsBeside
                >
                    <>
                        {/* Kept while a return is open: the open bill is still there afterwards. */}
                        <div
                            className="flex min-h-0 flex-1 flex-col print:block"
                            hidden={returning}
                        >
                            <BillingScreen
                                till={till}
                                lookup={lookup}
                                preview={preview}
                                save={save}
                                creditOf={creditOf}
                                receiptPrinter={receiptPrinter}
                                onSavedChange={setShowing}
                                findCustomers={findCustomers}
                                addCustomer={addCustomer}
                                formatDate={formatDate}
                                keeper={keeper}
                                holds={holds}
                                onCleared={recordCleared}
                                active={!setupOpen && !returning}
                                onTakeReturn={
                                    till.returns === null
                                        ? undefined
                                        : () => setReturning(true)
                                }
                                asideFooter={
                                    last !== null && last.id !== showing ? (
                                        <LastBillStrip
                                            // By the bill alone: a reprint raises its count,
                                            // and a new key would lose "Printed again." (#207).
                                            key={last.id}
                                            last={last}
                                            printer={receiptPrinter}
                                        />
                                    ) : undefined
                                }
                            />
                        </div>
                        {returning && till.returns !== null && (
                            <ReturnScreen
                                till={till}
                                returns={till.returns}
                                findBill={findBill}
                                preview={previewNote}
                                save={saveNote}
                                receiptPrinter={notePrinter}
                                exchangePrinter={exchangePrinter}
                                exchange={exchangeTools}
                                formatDate={formatDate}
                                onClose={closeReturn}
                            />
                        )}
                    </>
                </ShiftGate>
            )}
        </section>
    );
}
