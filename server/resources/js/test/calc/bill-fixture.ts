/**
 * Reads server/tests/Fixtures/bill-builder.json into the counter's bill
 * builder (packages/ui/src/calc/bill-builder.ts): its items, packs,
 * customers and price list as a BillCatalogue, and each case as a request.
 * calculators.test.ts runs the cases; BillBuilderFixtureTest runs the
 * same ones through the server's InvoiceBuilder.
 */
import {
    amountDiscount,
    buildBill,
    percentDiscount,
    taxTerms,
    translate,
} from '@local-pos/ui';
import type {
    BillCatalogue,
    BillCustomer,
    BillPack,
    BillRequest,
    BillShop,
    BillUnit,
    BillVariant,
    BuiltBill,
    Discount,
    GstState,
    Rounding,
    TaxKind,
} from '@local-pos/ui';

export type FixtureDiscount =
    { basis_points: number } | { paise: number } | null;

function discount(value: FixtureDiscount): Discount | null {
    if (value === null) {
        return null;
    }

    return 'basis_points' in value
        ? percentDiscount(value.basis_points)
        : amountDiscount(value.paise);
}

export type FixtureVersion = {
    effective_from: string;
    rate: string;
    cess_rate: string;
    slab_threshold_paise: number | null;
    rate_above: string | null;
};

export type BillCase = {
    name: string;
    rounding: Rounding;
    max_discount_basis_points: number;
    turnover_above_5_crore: boolean;
    einvoicing_from: string | null;
    customer: string | null;
    buyer_state_code: string | null;
    bill_discount: FixtureDiscount;
    lines: {
        item: string;
        pack: string | null;
        quantity: string;
        discount: FixtureDiscount;
    }[];
    errors?: Record<string, string>;
    bill?: Record<string, unknown>;
};

export type BillFixture = {
    date: string;
    shop: { state_code: string };
    units: Record<
        string,
        { uqc: string; decimals: number; shown: string; per_shown: string }
    >;
    rates: Record<string, { kind: TaxKind; versions: FixtureVersion[] }>;
    items: Record<
        string,
        {
            name: string;
            unit: string;
            rate: string;
            hsn: string | null;
            prices_include_tax: boolean;
            sale_paise: number;
            options: Record<string, string>;
            packs: Record<
                string,
                {
                    unit: string;
                    factor: string;
                    purpose: string;
                    price_paise: number | null;
                }
            >;
        }
    >;
    lists: Record<
        string,
        {
            discount_basis_points: number | null;
            round_to_rupee: boolean;
            fixed: Record<string, Record<string, number>>;
        }
    >;
    customers: Record<
        string,
        {
            name: string;
            gstin: string | null;
            state_code: string;
            is_customer: boolean;
            list: string | null;
        }
    >;
    cases: BillCase[];
};

/** The bill builder's catalogue, from the fixture's items, packs and customers, keyed as they are. */
export function billCatalogue(
    fx: BillFixture,
    states: GstState[],
): BillCatalogue {
    const unit = (key: string): BillUnit => {
        const found = fx.units[key];

        if (found === undefined) {
            throw new RangeError(`No unit ${key}.`);
        }

        return {
            uqc: found.uqc,
            decimals: found.decimals,
            shown: found.shown,
            perShown: found.per_shown,
        };
    };
    const variants: Record<string, BillVariant> = {};
    const packs: Record<string, BillPack> = {};

    for (const [key, item] of Object.entries(fx.items)) {
        const rate = fx.rates[item.rate];

        if (rate === undefined) {
            throw new RangeError(`No rate ${item.rate}.`);
        }

        variants[key] = {
            id: key,
            options: Object.values(item.options),
            salePaise: item.sale_paise,
            archived: false,
            item: {
                id: key,
                name: item.name,
                hsn: item.hsn,
                taxKind: rate.kind,
                versions: rate.versions.map((version) => ({
                    ...taxTerms(
                        version.rate,
                        version.cess_rate,
                        version.slab_threshold_paise,
                        version.rate_above,
                    ),
                    effectiveFrom: version.effective_from,
                })),
                unit: unit(item.unit),
                pricesIncludeTax: item.prices_include_tax,
                archived: false,
            },
        };

        for (const [packKey, pack] of Object.entries(item.packs)) {
            packs[packKey] = {
                id: packKey,
                itemId: key,
                unit: unit(pack.unit),
                factor: pack.factor,
                pricePaise: pack.price_paise,
                purpose: pack.purpose,
                archived: false,
            };
        }
    }

    const customers: Record<string, BillCustomer> = {};

    for (const [key, customer] of Object.entries(fx.customers)) {
        const list =
            customer.list === null ? undefined : fx.lists[customer.list];

        customers[key] = {
            id: key,
            name: customer.name,
            gstin: customer.gstin,
            stateCode: customer.state_code,
            isCustomer: customer.is_customer,
            archived: false,
            list:
                list === undefined || customer.list === null
                    ? null
                    : {
                          id: customer.list,
                          discountBasisPoints: list.discount_basis_points,
                          roundToRupee: list.round_to_rupee,
                          fixed: list.fixed,
                      },
        };
    }

    return {
        variants,
        packs,
        customers,
        states: Object.fromEntries(states.map((state) => [state.code, state])),
    };
}

/** One case's bill as the builder makes it, refusals translated in English. */
export function builtCase(
    fx: BillFixture,
    catalogue: BillCatalogue,
    c: BillCase,
): BuiltBill {
    const shop: BillShop = {
        stateCode: fx.shop.state_code,
        einvoicingFrom: c.einvoicing_from,
        turnoverAbove5Crore: c.turnover_above_5_crore,
    };
    const request: BillRequest = {
        date: fx.date,
        rounding: c.rounding,
        maxDiscountBasisPoints: c.max_discount_basis_points,
        partyId: c.customer,
        buyerStateCode: c.buyer_state_code,
        billDiscount: discount(c.bill_discount),
        lines: c.lines.map((line) => ({
            variantId: line.item,
            packId: line.pack,
            quantity: line.quantity,
            discount: discount(line.discount),
        })),
    };

    return buildBill(shop, request, catalogue, (text, replace) =>
        translate({}, text, replace),
    );
}

/** gst-states.json's rows as the builder reads them. */
export function gstStates(file: {
    states: {
        code: string;
        name: string;
        legacy: boolean;
        place_of_supply_only: boolean;
    }[];
}): GstState[] {
    return file.states.map((state) => ({
        code: state.code,
        name: state.name,
        legacy: state.legacy,
        placeOfSupplyOnly: state.place_of_supply_only,
    }));
}
