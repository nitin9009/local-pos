/**
 * The bill a counter previews, as App\Sales\InvoiceBuilder builds it and
 * App\Counter\ReceiptBill::ofDraft shapes it, for the counter app to work
 * out offline (A4-1, ADR 0035 §16). It refuses what the builder refuses,
 * with the same reasons by field, at the same stages:
 *
 *  1. the customer, e-invoicing, the buyer's state and the number of lines;
 *  2. each line: for sale, its pack sold, its quantity, its tax rate on the
 *     day, its HSN code (HsnRule) and its discount;
 *  3. the bill: prices that all include tax or none do, a registered
 *     buyer's exempt lines, and the bill's discount;
 *  4. the biller's discount limit, by line and for the bill.
 *
 * What the server checks and a counter can't, it leaves to the server:
 * whether the counter, branch and company are archived, and whether a
 * financial year covers the day (a device's bill posts as printed, ADR
 * 0044). Rule 46(f)'s buyer details are asked for on saving (A5).
 *
 * Pure: everything it reads is passed in. Pest runs the server's builder
 * and Vitest this one on the same cases (server/tests/Fixtures/
 * bill-builder.json). Change a rule on both sides with its cases.
 */
import type { Replacements } from '../i18n';
import type {
    BillBuyer,
    PreviewBill,
    PreviewLine,
    PreviewTaxRow,
} from '../counter/types';
import { documentKind, versionOn } from './documents';
import type { TaxRateVersion } from './documents';
import {
    calculateInvoice,
    discountOf,
    lineGross,
    taxTerms,
} from './invoice-math';
import type {
    Discount,
    InvoiceLineInput,
    InvoiceTax,
    Rounding,
    TaxKind,
} from './invoice-math';
import { big, parseDecimal, small, trimDecimal } from './numbers';
import { resolvePrice } from './price-resolver';
import type { ListPrices, PriceSource } from './price-resolver';

/** InvoiceBuilder::MAX_LINES */
export const MAX_BILL_LINES = 1000;

export type Translate = (text: string, replace?: Replacements) => string;

/** A row of gst_states: the place of supply's name, and which a buyer may be from. */
export type GstState = {
    code: string;
    name: string;
    legacy: boolean;
    placeOfSupplyOnly: boolean;
};

/** The shop the counter bills as (the pull's `shop`), for the bill's day. */
export type BillShop = {
    stateCode: string;
    /** The day e-invoicing applies to the company's PAN, or null. */
    einvoicingFrom: string | null;
    /** The bill's financial year needs 6-digit HSN codes (turnover above ₹5 crore). */
    turnoverAbove5Crore: boolean;
};

export type BillUnit = {
    uqc: string;
    decimals: number;
    /** After a number, "kg" (DefaultMasters::shownSymbol). */
    shown: string;
    /** After "/", "pc" (DefaultMasters::shownPerSymbol). */
    perShown: string;
};

export type BillItem = {
    id: string;
    name: string;
    hsn: string | null;
    taxKind: TaxKind;
    /** Its tax rate's versions. */
    versions: TaxRateVersion[];
    unit: BillUnit;
    pricesIncludeTax: boolean;
    archived: boolean;
};

export type BillVariant = {
    id: string;
    item: BillItem;
    /** Size, colour…: the option values, in their stored order. */
    options: string[];
    salePaise: number;
    archived: boolean;
};

export type BillPack = {
    id: string;
    itemId: string;
    unit: BillUnit;
    factor: string;
    pricePaise: number | null;
    /** sale, purchase or both */
    purpose: string;
    archived: boolean;
};

export type BillCustomer = {
    id: string;
    name: string;
    gstin: string | null;
    stateCode: string | null;
    isCustomer: boolean;
    archived: boolean;
    /** Their group's price list, with its prices for the bill's variants. */
    list: ListPrices | null;
};

/** What the bill needs from the counter's data, by ID. */
export type BillCatalogue = {
    variants: Record<string, BillVariant>;
    packs: Record<string, BillPack>;
    customers: Record<string, BillCustomer>;
    states: Record<string, GstState>;
};

export type BillRequestLine = {
    variantId: string;
    packId: string | null;
    quantity: string;
    discount: Discount | null;
};

export type BillRequest = {
    /** YYYY-MM-DD, the shop's day. */
    date: string;
    rounding: Rounding;
    maxDiscountBasisPoints: number;
    partyId: string | null;
    /** The buyer's state typed on the bill, or null. */
    buyerStateCode: string | null;
    lines: BillRequestLine[];
    billDiscount: Discount | null;
};

/**
 * A line as the counter's device saves it (ADR 0044 entry format v1): every
 * figure printed, so the server posts it as printed.
 */
export type EntryLine = {
    variant_id: string;
    pack_id: string | null;
    quantity: string;
    factor: string;
    unit_price_paise: number;
    price_source: PriceSource;
    tax_kind: TaxKind;
    tax_rate: string;
    cess_rate: string;
    discount_basis_points: number | null;
    gross_paise: number;
    line_discount_paise: number;
    bill_discount_paise: number;
    taxable_paise: number;
    cgst_paise: number;
    sgst_paise: number;
    igst_paise: number;
    cess_paise: number;
    total_paise: number;
};

/** The bill's terms as the device saves them, beside what the screen shows. */
export type EntryTerms = {
    party_id: string | null;
    place_of_supply: string;
    inter_state: boolean;
    prices_include_tax: boolean;
    rounding: Rounding;
    price_list_id: string | null;
    bill_discount_basis_points: number | null;
    lines: EntryLine[];
    round_off_paise: number;
    total_paise: number;
};

export type BuiltBill =
    | { bill: PreviewBill; errors: null; terms: EntryTerms }
    | { bill: null; errors: Record<string, string>; terms?: undefined };

/** HsnRule::digits: 6 above ₹5 crore, else 4 for a registered buyer, else none. */
export function hsnDigits(
    registeredBuyer: boolean,
    turnoverAbove5Crore: boolean,
): number {
    if (turnoverAbove5Crore) {
        return 6;
    }

    return registeredBuyer ? 4 : 0;
}

/** HsnRule::enough: the code has the digits needed (up to 8). */
export function hsnEnough(code: string | null, digits: number): boolean {
    return (
        digits === 0 ||
        (code !== null && new RegExp(`^[0-9]{${digits},8}$`).test(code))
    );
}

type Line = {
    variant: BillVariant;
    pack: BillPack | null;
    unit: BillUnit;
    pricePaise: number;
    source: PriceSource;
    input: InvoiceLineInput;
};

class Refused extends Error {}

class Refusals {
    readonly errors: Record<string, string> = {};

    add(field: string, reason: string): void {
        this.errors[field] ??= reason;
    }

    throwIfAny(): void {
        if (Object.keys(this.errors).length > 0) {
            throw new Refused();
        }
    }
}

export function buildBill(
    shop: BillShop,
    request: BillRequest,
    catalogue: BillCatalogue,
    t: Translate,
): BuiltBill {
    const refusals = new Refusals();

    try {
        const { bill, terms } = build(shop, request, catalogue, t, refusals);

        return { bill, errors: null, terms };
    } catch (error) {
        if (error instanceof Refused) {
            return { bill: null, errors: refusals.errors };
        }

        throw error;
    }
}

function build(
    shop: BillShop,
    request: BillRequest,
    catalogue: BillCatalogue,
    t: Translate,
    refusals: Refusals,
): { bill: PreviewBill; terms: EntryTerms } {
    const { date } = request;
    let party =
        request.partyId === null
            ? null
            : (catalogue.customers[request.partyId] ?? null);

    if (
        request.partyId !== null &&
        (party === null || party.archived || !party.isCustomer)
    ) {
        refusals.add('party_id', t('Choose an active customer.'));
        party = null;
    }

    if (
        party?.gstin != null &&
        shop.einvoicingFrom !== null &&
        shop.einvoicingFrom <= date
    ) {
        refusals.add(
            'party_id',
            t(
                'E-invoicing applies to this business, so a bill to a registered buyer needs an IRN. That comes in a later release: bill them without their GSTIN, or from the back office later.',
            ),
        );
    }

    const stateCode = request.buyerStateCode;

    if (stateCode !== null) {
        const state = catalogue.states[stateCode];

        if (state === undefined || state.legacy || state.placeOfSupplyOnly) {
            refusals.add(
                'buyer.state_code',
                t('Choose the buyer’s state from the list.'),
            );
        }
    }

    if (request.lines.length === 0) {
        refusals.add('lines', t('Add at least one item.'));
    } else if (request.lines.length > MAX_BILL_LINES) {
        refusals.add(
            'lines',
            t('A bill has at most :count lines.', { count: MAX_BILL_LINES }),
        );
    }

    refusals.throwIfAny();

    const registered = party?.gstin != null;
    const digits = hsnDigits(registered, shop.turnoverAbove5Crore);
    const lines: Line[] = [];

    request.lines.forEach((asked, index) => {
        const field = `lines.${index}`;
        const variant = catalogue.variants[asked.variantId];

        if (
            variant === undefined ||
            variant.archived ||
            variant.item.archived
        ) {
            refusals.add(
                `${field}.variant_id`,
                t("This item isn't for sale any more."),
            );

            return;
        }

        const { item } = variant;
        const pack =
            asked.packId === null
                ? null
                : (catalogue.packs[asked.packId] ?? null);

        if (
            asked.packId !== null &&
            (pack === null ||
                pack.archived ||
                pack.itemId !== item.id ||
                pack.purpose === 'purchase')
        ) {
            refusals.add(`${field}.pack_id`, t("This pack isn't sold."));

            return;
        }

        const unit = pack !== null ? pack.unit : item.unit;
        const quantity = parseDecimal(asked.quantity, 12, unit.decimals);

        if (quantity === null || quantity === '0') {
            refusals.add(
                `${field}.quantity`,
                unit.decimals === 0
                    ? t('Enter a whole number above 0.')
                    : t(
                          'Enter a quantity above 0, with no more decimal places than :places.',
                          { places: unit.decimals },
                      ),
            );

            return;
        }

        const version = versionOn(item.versions, date);

        if (version === null) {
            refusals.add(
                `${field}.variant_id`,
                t(
                    "This item's tax rate has no rate in force on the bill's date.",
                ),
            );

            return;
        }

        if (!hsnEnough(item.hsn, digits)) {
            refusals.add(
                `${field}.variant_id`,
                shop.turnoverAbove5Crore
                    ? t(
                          'This business’s turnover is above ₹5 crore, so every item needs an HSN code of at least :digits digits. Set it on the item.',
                          { digits },
                      )
                    : t(
                          'A bill to a GST-registered buyer needs each item’s HSN code, at least :digits digits. Set it on the item.',
                          { digits },
                      ),
            );

            return;
        }

        const price = resolvePrice(
            { variantId: variant.id, salePaise: variant.salePaise },
            pack === null
                ? null
                : {
                      packId: pack.id,
                      factor: pack.factor,
                      pricePaise: pack.pricePaise,
                  },
            party?.list ?? null,
        );
        const input: InvoiceLineInput = {
            quantity,
            unitPricePaise: price.pricePaise,
            pricesIncludeTax: item.pricesIncludeTax,
            terms: taxTerms(
                version.rate,
                version.cessRate,
                version.slabThresholdPaise,
                version.rateAbove,
            ),
            factor: pack !== null ? trimDecimal(pack.factor) : '1',
            discount: asked.discount,
            taxKind: item.taxKind,
        };
        const gross = lineGross(input);

        if (
            asked.discount !== null &&
            small(discountOf(asked.discount, big(gross))) > gross
        ) {
            refusals.add(
                `${field}.discount`,
                t("A discount can't be more than the line's value."),
            );

            return;
        }

        lines.push({
            variant,
            pack,
            unit,
            pricePaise: price.pricePaise,
            source: price.source,
            input,
        });
    });

    refusals.throwIfAny();

    const inputs = lines.map((line) => line.input);

    if (new Set(inputs.map((input) => input.pricesIncludeTax)).size > 1) {
        refusals.add(
            'lines',
            t(
                'Every item on a bill must have prices that include tax, or every item prices before tax. Bill these items separately.',
            ),
        );
    }

    // Rule 46A's invoice-cum-bill of supply is for unregistered buyers.
    if (
        registered &&
        new Set(inputs.map((input) => input.taxKind === 'taxable')).size > 1
    ) {
        refusals.add(
            'lines',
            t('For a GST-registered buyer, bill exempt items separately.'),
        );
    }

    const afterLineDiscounts = inputs.reduce((sum, input) => {
        const gross = lineGross(input);

        return (
            sum -
            (input.discount
                ? small(discountOf(input.discount, big(gross)))
                : 0) +
            gross
        );
    }, 0);

    if (
        request.billDiscount !== null &&
        small(discountOf(request.billDiscount, big(afterLineDiscounts))) >
            afterLineDiscounts
    ) {
        refusals.add(
            'bill_discount',
            t("A discount can't be more than the bill's value."),
        );
    }

    refusals.throwIfAny();

    // s.10(1)(ca): for a buyer not registered, the state recorded on the bill.
    const placeOfSupply =
        party?.gstin != null && party.stateCode !== null
            ? party.stateCode
            : (stateCode ?? party?.stateCode ?? shop.stateCode);
    const interState = placeOfSupply !== shop.stateCode;
    const tax = calculateInvoice(
        inputs,
        interState,
        request.billDiscount,
        request.rounding,
    );

    checkDiscountLimits(tax, request.maxDiscountBasisPoints, refusals, t);
    refusals.throwIfAny();

    const buyerStateCode =
        party?.gstin != null
            ? party.stateCode
            : (stateCode ?? party?.stateCode ?? null);

    const bill = shape(
        date,
        {
            name: party?.name ?? null,
            gstin: party?.gstin ?? null,
            stateCode: buyerStateCode,
        },
        placeOfSupply,
        interState,
        lines,
        tax,
        catalogue.states,
    );

    return {
        bill,
        terms: entryTerms(
            party?.id ?? null,
            placeOfSupply,
            interState,
            request,
            party?.list?.id ?? null,
            lines,
            tax,
        ),
    };
}

function basisPointsOf(discount: Discount | null | undefined): number | null {
    return discount != null && 'basisPoints' in discount
        ? discount.basisPoints
        : null;
}

function entryTerms(
    partyId: string | null,
    placeOfSupply: string,
    interState: boolean,
    request: BillRequest,
    priceListId: string | null,
    lines: Line[],
    tax: InvoiceTax,
): EntryTerms {
    return {
        party_id: partyId,
        place_of_supply: placeOfSupply,
        inter_state: interState,
        prices_include_tax: lines[0]?.input.pricesIncludeTax ?? false,
        rounding: request.rounding,
        price_list_id: priceListId,
        bill_discount_basis_points: basisPointsOf(request.billDiscount),
        lines: lines.map((line, index) => {
            const lineTax = tax.lines[index];

            if (lineTax === undefined) {
                throw new RangeError('A line without its tax.');
            }

            return {
                variant_id: line.variant.id,
                pack_id: line.pack?.id ?? null,
                quantity: trimDecimal(line.input.quantity),
                factor: line.input.factor ?? '1',
                unit_price_paise: line.pricePaise,
                price_source: line.source,
                tax_kind: lineTax.taxKind,
                tax_rate: trimDecimal(lineTax.rate),
                cess_rate: trimDecimal(lineTax.cessRate),
                discount_basis_points: basisPointsOf(line.input.discount),
                gross_paise: lineTax.grossPaise,
                line_discount_paise: lineTax.lineDiscountPaise,
                bill_discount_paise: lineTax.billDiscountPaise,
                taxable_paise: lineTax.taxablePaise,
                cgst_paise: lineTax.cgstPaise,
                sgst_paise: lineTax.sgstPaise,
                igst_paise: lineTax.igstPaise,
                cess_paise: lineTax.cessPaise,
                total_paise: lineTax.totalPaise,
            };
        }),
        round_off_paise: tax.roundOffPaise,
        total_paise: tax.totalPaise,
    };
}

/**
 * Each line's own discount plus its share of the bill's, and the bill's
 * discounts as a whole, against the limit, as parts of gross.
 */
function checkDiscountLimits(
    tax: InvoiceTax,
    limit: number,
    refusals: Refusals,
    t: Translate,
): void {
    tax.lines.forEach((line, index) => {
        const discount = line.lineDiscountPaise + line.billDiscountPaise;

        if (discount > allowed(limit, line.grossPaise)) {
            refusals.add(
                `lines.${index}.discount`,
                t(
                    'The discounts on this line come to :percent, above your limit of :limit.',
                    {
                        percent: percent(discount, line.grossPaise),
                        limit: percent(limit, 10_000),
                    },
                ),
            );
        }
    });

    if (tax.discountPaise > allowed(limit, tax.grossPaise)) {
        refusals.add(
            'bill_discount',
            t(
                "The bill's discounts come to :percent, above your limit of :limit.",
                {
                    percent: percent(tax.discountPaise, tax.grossPaise),
                    limit: percent(limit, 10_000),
                },
            ),
        );
    }
}

/** The most discount the limit allows on `gross`: rounded up to the paisa. */
function allowed(limitBasisPoints: number, gross: number): number {
    return small((big(limitBasisPoints) * big(gross) + 9_999n) / 10_000n);
}

/** `part` of `whole` as a percentage, to two places at most: "10.01%". */
function percent(part: number, whole: number): string {
    const basisPoints =
        whole === 0
            ? 0n
            : (2n * big(part) * 10_000n + big(whole)) / (2n * big(whole));
    const fraction = String(basisPoints % 100n)
        .padStart(2, '0')
        .replace(/0+$/, '');

    return `${basisPoints / 100n}${fraction === '' ? '' : `.${fraction}`}%`;
}

function shape(
    date: string,
    buyer: {
        name: string | null;
        gstin: string | null;
        stateCode: string | null;
    },
    placeOfSupply: string,
    interState: boolean,
    lines: Line[],
    tax: InvoiceTax,
    states: Record<string, GstState>,
): PreviewBill {
    const named = (code: string) => ({
        code,
        name: states[code]?.name ?? code,
    });
    const shown: PreviewLine[] = lines.map((line, index) => {
        const lineTax = tax.lines[index];

        if (lineTax === undefined) {
            throw new RangeError('A line without its tax.');
        }

        const { item } = line.variant;

        return {
            variant_id: line.variant.id,
            name:
                line.variant.options.length === 0
                    ? item.name
                    : `${item.name} (${line.variant.options.join(', ')})`,
            hsn: item.hsn,
            uqc: line.unit.uqc,
            unit: line.unit.shown,
            per_unit: line.unit.perShown,
            quantity: trimDecimal(line.input.quantity),
            tax_kind: lineTax.taxKind,
            price_paise: line.pricePaise,
            gross_paise: lineTax.grossPaise,
            discount_paise:
                lineTax.lineDiscountPaise + lineTax.billDiscountPaise,
            taxable_paise: lineTax.taxablePaise,
            rate: trimDecimal(lineTax.rate),
            cess_rate: trimDecimal(lineTax.cessRate),
            tax_paise:
                lineTax.cgstPaise +
                lineTax.sgstPaise +
                lineTax.igstPaise +
                lineTax.cessPaise,
            total_paise: lineTax.totalPaise,
        };
    });

    // Tax by rate, with exempt, nil-rated and non-GST lines apart from a
    // taxable 0%.
    const summary = new Map<string, PreviewTaxRow>();

    tax.lines.forEach((line) => {
        const rate = trimDecimal(line.rate);
        const cessRate = trimDecimal(line.cessRate);
        const key = `${rate}|${cessRate}|${line.taxKind}`;
        const row = summary.get(key) ?? {
            rate,
            cess_rate: cessRate,
            tax_kind: line.taxKind,
            taxable_paise: 0,
            cgst_paise: 0,
            sgst_paise: 0,
            igst_paise: 0,
            cess_paise: 0,
        };

        row.taxable_paise += line.taxablePaise;
        row.cgst_paise += line.cgstPaise;
        row.sgst_paise += line.sgstPaise;
        row.igst_paise += line.igstPaise;
        row.cess_paise += line.cessPaise;
        summary.set(key, row);
    });

    const billBuyer: BillBuyer | null =
        buyer.name === null && buyer.gstin === null
            ? null
            : {
                  name: buyer.name,
                  gstin: buyer.gstin,
                  address: null,
                  delivery_address: null,
                  state:
                      buyer.stateCode === null ? null : named(buyer.stateCode),
              };

    return {
        date,
        buyer: billBuyer,
        // Each line's tax kind names the document (Rules 46, 46A, 49).
        document_kind: documentKind(tax.lines.map((line) => line.taxKind)),
        place_of_supply: named(placeOfSupply),
        inter_state: interState,
        prices_include_tax: lines[0]?.input.pricesIncludeTax ?? false,
        lines: shown,
        tax_summary: [...summary.values()],
        totals: {
            gross_paise: tax.grossPaise,
            discount_paise: tax.discountPaise,
            taxable_paise: tax.taxablePaise,
            exempt_paise: tax.exemptPaise,
            nil_rated_paise: tax.nilRatedPaise,
            non_gst_paise: tax.nonGstPaise,
            cgst_paise: tax.cgstPaise,
            sgst_paise: tax.sgstPaise,
            igst_paise: tax.igstPaise,
            cess_paise: tax.cessPaise,
            round_off_paise: tax.roundOffPaise,
            total_paise: tax.totalPaise,
        },
    };
}
