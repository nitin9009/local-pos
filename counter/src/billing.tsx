import {
    BillingScreen,
    buildBill,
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
    CustomerLookup,
    Discount,
    GstState,
    KeptBill,
    PreviewAnswer,
    PreviewRequest,
    Rounding,
    TaxKind,
    Translate,
} from '@local-pos/ui';
import { invoke } from '@tauri-apps/api/core';
import { useCallback, useEffect, useId, useMemo, useState } from 'react';
import gstStatesFile from '../../server/tests/Fixtures/gst-states.json';
import {
    formatCalendarDate,
    formatDateTime,
} from '../../server/resources/js/lib/dates';
import { billBack, billHolds, billKeeper } from './held';
import type { OpenAnswer } from './held';
import type { Locale } from './i18n';
import { log } from './log';

/**
 * The sale screen (A4-1b; ADR 0035 amendment of 28 Dec 2026): packages/ui's
 * BillingScreen on the counter's own data. Scanning, searching and the
 * customer picker read the local database through Rust (`bill_lookup`,
 * `find_customers`), and every figure comes from the ported `buildBill`
 * and `InvoiceMath` on what `bill_catalogue` reads: never a call to the
 * server. Payment, saving and printing come later (A5), so F9 says so.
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

type CustomerRow = {
    id: string;
    name: string;
    gstin: string | null;
    phone: string | null;
    state_code: string | null;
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

/** The till BillingScreen reads, from the context and the device's names. */
export function tillOf(
    context: BillingContext,
    shop: ShopRow,
    names: { branch: string | null; counter: string | null },
    today: string,
): BillingTill {
    const state = STATE_ROWS.find((row) => row.code === shop.state_code);

    return {
        id: '',
        name: names.counter ?? shop.counter_code ?? '',
        code: shop.counter_code,
        branch: names.branch ?? shop.branch_code,
        payment_modes: context.payment_modes,
        max_discount_basis_points: context.max_discount_basis_points,
        paper: context.paper,
        registered: true,
        receipt: {
            name: shop.name,
            legal_name: legalName(shop),
            gstin: shop.gstin,
            address: shop.address,
            state_code: shop.state_code ?? '',
            state_name: state?.name ?? shop.state_code ?? '',
            intra_state_levy: state?.intra_state_levy ?? 'SGST',
            signatory: shop.signatory,
        },
        upi_id: context.upi_id,
        buyer_details_from_paise: BUYER_DETAILS_FROM_PAISE,
        states: STATE_ROWS.filter(
            (row) => !row.legacy && !row.place_of_supply_only,
        ).map((row) => ({ code: row.code, name: row.name })),
        today,
        returns: null,
    };
}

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

    const sixDigits = shop.six_digit_hsn.find(
        (year) => year.financial_year === financialYear(today),
    );
    if (sixDigits === undefined || shop.state_code === null) {
        return {
            seq: request.seq,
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
            seq: request.seq,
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
    const built = buildBill(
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

    return { seq: request.seq, bill: built.bill, errors: built.errors };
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
            customers: found.map((row) => {
                const code = row.state_code ?? '';

                return {
                    id: row.id,
                    name: row.name,
                    gstin: row.gstin,
                    phone: row.phone,
                    state: { code, name: GST_STATES[code]?.name ?? code },
                };
            }),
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

/** "Gwalior (GWLPOS)": a name with its code, once when they're the same. */
export function withCode(name: string | null, code: string | null): string {
    if (name === null || name === code) {
        return code ?? name ?? '';
    }

    return code === null ? name : `${name} (${code})`;
}

/** The device's branch and counter names, for the header. */
type Names = { branch: string | null; counter: string | null };

export function SaleScreen({ locale = 'en' }: { locale?: Locale }) {
    const { t, tc } = useUiText();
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
        invoke<OpenAnswer>('bill_open')
            .then((answer) => {
                if (current) {
                    setOpened({
                        kept:
                            answer.open === null ? null : billBack(answer.open),
                        heldFrom: answer.held_from,
                    });
                }
            })
            .catch(() => {
                if (current) {
                    setOpened({ kept: null, heldFrom: null });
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
    const lookup = useCallback((text: string) => lookupItems(text, t), [t]);
    const findCustomers = useCallback(
        (text: string) => lookupCustomers(text, t),
        [t],
    );
    const formatDate = useCallback(
        (date: string) => formatCalendarDate(date, locale),
        [locale],
    );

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

    if (context.refusal === null && keeper === null) {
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

    return (
        <section aria-labelledby={`${id}-shop`} className="w-full space-y-3">
            <header className="rounded-md border border-border p-3 text-sm">
                <h2 id={`${id}-shop`} className="text-base font-medium">
                    {shop.name}
                </h2>
                <dl className="mt-1 grid grid-cols-[auto_1fr] gap-x-3 gap-y-0.5">
                    <dt className="text-muted-foreground">{t('Legal name')}</dt>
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
                    <dt className="text-muted-foreground">{t('Counter')}</dt>
                    <dd>{withCode(names.counter, shop.counter_code)}</dd>
                </dl>
            </header>
            {opened?.heldFrom !== null && opened?.heldFrom !== undefined && (
                <p role="status" className="text-sm">
                    {t(
                        'The bill :name had open was held. Shift+F9 brings it back.',
                        { name: opened.heldFrom },
                    )}
                </p>
            )}
            <BillingScreen
                till={till}
                lookup={lookup}
                preview={preview}
                upiQr={() => Promise.resolve(null)}
                findCustomers={findCustomers}
                formatDate={formatDate}
                keeper={keeper}
                holds={holds}
            />
        </section>
    );
}
