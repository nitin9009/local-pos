import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import {
    allocate,
    amountDiscount,
    buildReturn,
    calculateInvoice,
    calculateReturn,
    creditNoteLastDay,
    creditNoteReducesGst,
    documentKind,
    INCOME_TAX_SECTIONS,
    incomeTaxAct,
    incomeTaxSection,
    isFromList,
    percentDiscount,
    pieceValue,
    refundProblem,
    resolvePrice,
    roundTotal,
    taxTerms,
    DEFAULT_UNIT_SYMBOLS,
    unitPerShown,
    unitShown,
    versionOn,
} from '@local-pos/ui';
import type {
    Discount,
    DocumentKind,
    IncomeTaxProvision,
    InvoiceTax,
    LineTax,
    PriceSource,
    RefundPart,
    ReturnBillData,
    ReturnLineTax,
    ReturnTax,
    Rounding,
    TaxKind,
    TaxRateVersion,
} from '@local-pos/ui';
import { describe, expect, it } from 'vitest';
import { billCatalogue, builtCase, gstStates } from './bill-fixture';
import type { BillFixture } from './bill-fixture';

/*
 * The counter's calculators against the server's own fixtures
 * (server/tests/Fixtures): one set, read by Pest and by these tests, so
 * neither side's rules can change without the other's CI failing.
 * tests/Unit/SharedFixturesTest.php checks that both read every file.
 */

function fixture<T>(name: string): T {
    const path = resolve(
        import.meta.dirname,
        '../../../../tests/Fixtures',
        name,
    );

    return JSON.parse(readFileSync(path, 'utf8')) as T;
}

type FixtureDiscount = { basis_points: number } | { paise: number } | null;

function discount(value: FixtureDiscount): Discount | null {
    if (value === null) {
        return null;
    }

    return 'basis_points' in value
        ? percentDiscount(value.basis_points)
        : amountDiscount(value.paise);
}

type InvoiceCase = {
    name: string;
    inter_state: boolean;
    rounding: Rounding;
    bill_discount: FixtureDiscount;
    lines: {
        quantity: string;
        factor: string;
        price: number;
        includes_tax: boolean;
        terms: {
            rate: string;
            cess: string;
            slab_threshold: number | null;
            rate_above: string | null;
        };
        discount: FixtureDiscount;
        tax_kind: TaxKind;
    }[];
    expect: Record<string, unknown>;
};

const invoices = fixture<{
    cases: InvoiceCase[];
    rounding: { paise: number; rounding: Rounding; total: number }[];
}>('invoice-tax.json');

function invoiceLine(tax: LineTax): Record<string, unknown> {
    return {
        gross: tax.grossPaise,
        line_discount: tax.lineDiscountPaise,
        bill_discount: tax.billDiscountPaise,
        taxable: tax.taxablePaise,
        rate: tax.rate,
        cess_rate: tax.cessRate,
        cgst: tax.cgstPaise,
        sgst: tax.sgstPaise,
        igst: tax.igstPaise,
        cess: tax.cessPaise,
        total: tax.totalPaise,
        tax_kind: tax.taxKind,
    };
}

function invoiceTotals(tax: InvoiceTax): Record<string, unknown> {
    return {
        lines: tax.lines.map(invoiceLine),
        gross: tax.grossPaise,
        discount: tax.discountPaise,
        taxable: tax.taxablePaise,
        exempt: tax.exemptPaise,
        nil_rated: tax.nilRatedPaise,
        non_gst: tax.nonGstPaise,
        cgst: tax.cgstPaise,
        sgst: tax.sgstPaise,
        igst: tax.igstPaise,
        cess: tax.cessPaise,
        before_rounding: tax.beforeRoundingPaise,
        round_off: tax.roundOffPaise,
        total: tax.totalPaise,
    };
}

describe('Invoice tax (invoice-tax.json, as App\\Sales\\InvoiceMath)', () => {
    it.each(invoices.cases.map((c) => [c.name, c] as const))('%s', (_, c) => {
        const tax = calculateInvoice(
            c.lines.map((line) => ({
                quantity: line.quantity,
                unitPricePaise: line.price,
                pricesIncludeTax: line.includes_tax,
                terms: taxTerms(
                    line.terms.rate,
                    line.terms.cess,
                    line.terms.slab_threshold,
                    line.terms.rate_above,
                ),
                factor: line.factor,
                discount: discount(line.discount),
                taxKind: line.tax_kind,
            })),
            c.inter_state,
            discount(c.bill_discount),
            c.rounding,
        );

        expect(invoiceTotals(tax)).toEqual(c.expect);
    });

    it.each(invoices.rounding.map((c) => [c.paise, c.rounding, c.total]))(
        'rounds %i paise by %s to %i',
        (paise, rounding, total) => {
            expect(roundTotal(paise, rounding)).toBe(total);
        },
    );

    it('shares out a discount exactly and values one piece, as the server does', () => {
        expect(allocate(100, [1000, 1000, 1000])).toEqual([34, 33, 33]);
        expect(allocate(2, [1, 1, 1])).toEqual([1, 1, 0]);
        expect(allocate(10, [0, 5, 0])).toEqual([0, 10, 0]);
        expect(
            allocate(997, [333, 1, 4_999_999, 17]).reduce((a, b) => a + b),
        ).toBe(997);
        expect(pieceValue(480_000, '2', '1')).toBe(240_000);
        expect(pieceValue(600_000, '1', '3')).toBe(200_000);
        expect(pieceValue(1_000, '3', '1')).toBe(333);
    });

    it('refuses what no invoice can hold', () => {
        const line = {
            quantity: '1',
            unitPricePaise: 100,
            pricesIncludeTax: false,
            terms: taxTerms('5'),
        };

        expect(() => calculateInvoice([], false, null, '1.00')).toThrow();
        expect(() =>
            calculateInvoice([{ ...line, quantity: '0' }], false, null, '1.00'),
        ).toThrow();
        expect(() =>
            calculateInvoice(
                [line, { ...line, pricesIncludeTax: true }],
                false,
                null,
                '1.00',
            ),
        ).toThrow();
        expect(() =>
            calculateInvoice(
                [{ ...line, taxKind: 'exempt' }],
                false,
                null,
                '1.00',
            ),
        ).toThrow();
        expect(() =>
            calculateInvoice([line], false, amountDiscount(101), '1.00'),
        ).toThrow();
        expect(() =>
            calculateInvoice([line], false, null, '0.10' as Rounding),
        ).toThrow();
        expect(() => percentDiscount(10_001)).toThrow();
        expect(() => taxTerms('5', '0', 250_000, null)).toThrow();
    });
});

type ReturnCase = {
    name: string;
    rounding: Rounding;
    reduces_gst: boolean;
    credited_before: number;
    refunded_before: number;
    completes: boolean;
    invoice_total: number;
    lines: {
        sold: string;
        returned_before: string;
        quantity: string;
        tax_kind: TaxKind;
        includes_tax: boolean;
        gross: number;
        line_discount: number;
        bill_discount: number;
        taxable: number;
        cgst: number;
        sgst: number;
        igst: number;
        cess: number;
    }[];
    expect: Record<string, unknown>;
};

function returnLine(line: ReturnLineTax): Record<string, unknown> {
    return {
        quantity: line.quantity,
        tax_kind: line.taxKind,
        gross: line.grossPaise,
        line_discount: line.lineDiscountPaise,
        bill_discount: line.billDiscountPaise,
        taxable: line.taxablePaise,
        cgst: line.cgstPaise,
        sgst: line.sgstPaise,
        igst: line.igstPaise,
        cess: line.cessPaise,
        total: line.totalPaise,
    };
}

function returnTotals(tax: ReturnTax): Record<string, unknown> {
    return {
        lines: tax.lines.map(returnLine),
        totals: {
            gross: tax.grossPaise,
            discount: tax.discountPaise,
            taxable: tax.taxablePaise,
            exempt: tax.exemptPaise,
            nil_rated: tax.nilRatedPaise,
            non_gst: tax.nonGstPaise,
            cgst: tax.cgstPaise,
            sgst: tax.sgstPaise,
            igst: tax.igstPaise,
            cess: tax.cessPaise,
            round_off: tax.roundOffPaise,
            total: tax.totalPaise,
        },
    };
}

describe('Credit notes (credit-note-tax.json, as App\\Sales\\ReturnMath)', () => {
    const notes = fixture<{ cases: ReturnCase[] }>('credit-note-tax.json');

    it.each(notes.cases.map((c) => [c.name, c] as const))('%s', (_, c) => {
        const tax = calculateReturn(
            c.lines.map((line) => ({
                soldQuantity: line.sold,
                returnedBefore: line.returned_before,
                quantity: line.quantity,
                taxKind: line.tax_kind,
                pricesIncludeTax: line.includes_tax,
                grossPaise: line.gross,
                lineDiscountPaise: line.line_discount,
                billDiscountPaise: line.bill_discount,
                taxablePaise: line.taxable,
                cgstPaise: line.cgst,
                sgstPaise: line.sgst,
                igstPaise: line.igst,
                cessPaise: line.cess,
            })),
            {
                rounding: c.rounding,
                reducesGst: c.reduces_gst,
                creditedBeforePaise: c.credited_before,
                refundedBeforePaise: c.refunded_before,
                completesInvoice: c.completes,
                invoiceTotalPaise: c.invoice_total,
            },
        );

        expect(returnTotals(tax)).toEqual(c.expect);
    });

    it('refuses more than is left of a line', () => {
        expect(() =>
            calculateReturn(
                [
                    {
                        soldQuantity: '2',
                        returnedBefore: '1.5',
                        quantity: '1',
                        taxKind: 'exempt',
                        pricesIncludeTax: true,
                        grossPaise: 100,
                        lineDiscountPaise: 0,
                        billDiscountPaise: 0,
                        taxablePaise: 100,
                        cgstPaise: 0,
                        sgstPaise: 0,
                        igstPaise: 0,
                        cessPaise: 0,
                    },
                ],
                {
                    rounding: 'none',
                    reducesGst: true,
                    creditedBeforePaise: 0,
                    refundedBeforePaise: 0,
                    completesInvoice: false,
                    invoiceTotalPaise: 100,
                },
            ),
        ).toThrow();
    });
});

type ReturnBuilderCase = {
    name: string;
    bill: string;
    asked: { line_no: number; quantity: string }[];
    date: string;
    limits: { max_return_paise: number; may_exceed_mode_caps: boolean };
    has_customer: boolean;
    refunds?: { mode: string; amount_paise: number }[];
    expect: Record<string, unknown>;
};

describe('Returns at the counter app (return-builder.json, as App\\Sales\\SalesReturns)', () => {
    const fx = fixture<{
        bills: Record<string, ReturnBillData>;
        cases: ReturnBuilderCase[];
    }>('return-builder.json');

    it.each(fx.cases.map((c) => [c.name, c] as const))('%s', (_, c) => {
        const bill = fx.bills[c.bill];

        if (bill === undefined) {
            throw new Error(`No bill ${c.bill} in the fixture.`);
        }

        const limits = {
            maxReturnPaise: c.limits.max_return_paise,
            mayExceedModeCaps: c.limits.may_exceed_mode_caps,
        };
        const built = buildReturn(
            bill,
            c.asked.map((a) => ({ lineNo: a.line_no, quantity: a.quantity })),
            c.date,
            limits,
        );

        if (!built.ok) {
            expect({ refused: built.refusals }).toEqual(c.expect);

            return;
        }

        const refunds: RefundPart[] | undefined = c.refunds?.map((r) => ({
            mode: r.mode,
            amountPaise: r.amount_paise,
        }));
        const totals = returnTotals(built.tax);

        expect({
            gst_reduced: built.gstReduced,
            after_cutoff: built.afterCutoff,
            lines: built.tax.lines.map((line, i) => ({
                line_no: built.lines[i]?.lineNo,
                ...returnLine(line),
            })),
            totals: totals.totals,
            refund_problem:
                refunds === undefined
                    ? null
                    : refundProblem(
                          refunds,
                          built.tax.totalPaise,
                          bill.refundable,
                          c.has_customer,
                          limits,
                      ),
        }).toEqual(c.expect);
    });

    it('allows "exchange" only from an exchange, never capped', () => {
        const limits = { maxReturnPaise: 5_000_000, mayExceedModeCaps: false };
        const exchange = [{ mode: 'exchange', amountPaise: 75_900 }];

        expect(
            refundProblem(exchange, 75_900, { cash: 100 }, false, limits),
        ).toEqual({ key: 'bad_refund', mode: null });
        expect(
            refundProblem(exchange, 75_900, { cash: 100 }, false, limits, true),
        ).toBeNull();
        expect(
            refundProblem(
                [
                    { mode: 'exchange', amountPaise: 70_000 },
                    { mode: 'cash', amountPaise: 5_900 },
                ],
                75_900,
                { cash: 5_000 },
                false,
                limits,
                true,
            ),
        ).toEqual({ key: 'over_mode_cap', mode: 'cash' });
    });
});

describe('The s.34(2) cutoff (credit-note-cutoff.json, as App\\Sales\\CreditNoteCutoff)', () => {
    const cutoffs = fixture<{
        cases: {
            name: string;
            year_ends_on: string;
            annual_return_filed_on: string | null;
            last_day: string;
            note_date: string;
            reduces: boolean;
        }[];
    }>('credit-note-cutoff.json');

    it.each(cutoffs.cases.map((c) => [c.name, c] as const))('%s', (_, c) => {
        expect(
            creditNoteLastDay(c.year_ends_on, c.annual_return_filed_on),
        ).toBe(c.last_day);
        expect(
            creditNoteReducesGst(
                c.note_date,
                c.year_ends_on,
                c.annual_return_filed_on,
            ),
        ).toBe(c.reduces);
    });
});

describe('Prices (price-rules.json, as App\\Pricing\\PriceResolver)', () => {
    const rules = fixture<{
        cases: {
            name: string;
            sale: number;
            pack: { factor: string; price: number | null } | null;
            list: {
                discount: number | null;
                rupee: boolean;
                item?: number;
                pack?: number;
            } | null;
            price: number;
            source: PriceSource;
            from_list: boolean;
            normal: number;
        }[];
    }>('price-rules.json');

    it.each(rules.cases.map((c) => [c.name, c] as const))('%s', (_, c) => {
        const fixed: Record<string, number> = {};

        if (c.list?.item !== undefined) {
            fixed[''] = c.list.item;
        }

        if (c.list?.pack !== undefined) {
            fixed['pack-1'] = c.list.pack;
        }

        const resolved = resolvePrice(
            { variantId: 'variant-1', salePaise: c.sale },
            c.pack === null
                ? null
                : {
                      packId: 'pack-1',
                      factor: c.pack.factor,
                      pricePaise: c.pack.price,
                  },
            c.list === null
                ? null
                : {
                      id: 'list-1',
                      discountBasisPoints: c.list.discount,
                      roundToRupee: c.list.rupee,
                      fixed: { 'variant-1': fixed },
                  },
        );

        expect(resolved).toEqual({
            pricePaise: c.price,
            source: c.source,
            priceListId: c.from_list ? 'list-1' : null,
            normalPaise: c.normal,
        });
        expect(isFromList(c.source)).toBe(c.from_list);
    });

    it('keeps another variant’s or pack’s fixed price to itself', () => {
        const list = {
            id: 'list-1',
            discountBasisPoints: null,
            roundToRupee: false,
            fixed: { 'variant-2': { '': 100, 'pack-2': 900 } },
        };

        expect(
            resolvePrice({ variantId: 'variant-1', salePaise: 500 }, null, list)
                .pricePaise,
        ).toBe(500);
        expect(
            resolvePrice({ variantId: 'variant-2', salePaise: 500 }, null, list)
                .pricePaise,
        ).toBe(100);
        expect(
            resolvePrice(
                { variantId: 'variant-2', salePaise: 500 },
                { packId: 'pack-1', factor: '10', pricePaise: null },
                list,
            ).pricePaise,
        ).toBe(1000);
        expect(
            resolvePrice(
                { variantId: 'variant-2', salePaise: 500 },
                { packId: 'pack-2', factor: '10', pricePaise: null },
                list,
            ).pricePaise,
        ).toBe(900);
    });
});

describe('Document kind (document-kind.json, as App\\Sales\\DocumentKind)', () => {
    const kinds = fixture<{
        cases: { name: string; kinds: TaxKind[]; kind: DocumentKind }[];
    }>('document-kind.json');

    it.each(kinds.cases.map((c) => [c.name, c] as const))('%s', (_, c) => {
        expect(documentKind(c.kinds)).toBe(c.kind);
    });

    it('refuses an empty bill and an unknown kind', () => {
        expect(() => documentKind([])).toThrow();
        expect(() => documentKind(['zero_rated' as TaxKind])).toThrow();
    });
});

describe('Tax rate versions (tax-rate-versions.json, as App\\Tax\\TaxRates::on)', () => {
    type Version = [string, string, number | null, string | null];
    const versions = fixture<{
        rates: Record<string, Version[]>;
        cases: {
            name: string;
            rate: string;
            date: string;
            version: Version | null;
        }[];
    }>('tax-rate-versions.json');
    const asVersion = ([effectiveFrom, rate, threshold, above]: Version) => ({
        effectiveFrom,
        ...taxTerms(rate, '0', threshold, above),
    });

    it.each(versions.cases.map((c) => [c.name, c] as const))('%s', (_, c) => {
        const found = versionOn(
            (versions.rates[c.rate] ?? []).map(asVersion),
            c.date,
        );

        expect(found).toEqual(c.version === null ? null : asVersion(c.version));
    });

    it('bills the same ₹1,999 shirt at the version in force on its date', () => {
        const apparel: TaxRateVersion[] = (versions.rates.apparel ?? []).map(
            asVersion,
        );
        const bill = (date: string) => {
            const terms = versionOn(apparel, date);

            if (terms === null) {
                throw new Error('No version in force.');
            }

            return calculateInvoice(
                [
                    {
                        quantity: '1',
                        unitPricePaise: 199_900,
                        pricesIncludeTax: true,
                        terms,
                    },
                ],
                false,
                null,
                '1.00',
            );
        };

        expect(bill('2025-09-21').lines[0]?.rate).toBe('12');
        expect(bill('2025-09-22').lines[0]?.rate).toBe('5');
    });
});

describe('Income-tax sections by date (income-tax-sections.json, as App\\Tax\\IncomeTaxSections)', () => {
    const fx = fixture<{
        from_2025_act: string;
        sections: Record<string, [string, string | null]>;
        cases: {
            name: string;
            provision: IncomeTaxProvision;
            day: string;
            act: number;
            number: string | null;
        }[];
    }>('income-tax-sections.json');

    it('holds the same table as the fixture', () => {
        expect(INCOME_TAX_SECTIONS).toEqual(fx.sections);
    });

    it.each(fx.cases)('$name', (c) => {
        expect(incomeTaxAct(c.day)).toBe(c.act);
        expect(incomeTaxSection(c.provision, c.day)).toBe(c.number);
    });
});

describe('the bill builder (bill-builder.json)', () => {
    const fx = fixture<BillFixture>('bill-builder.json');
    const catalogue = billCatalogue(
        fx,
        gstStates(fixture<Parameters<typeof gstStates>[0]>('gst-states.json')),
    );

    it.each(fx.cases)('$name', (c) => {
        const built = builtCase(fx, catalogue, c);

        if (c.errors !== undefined) {
            expect(built.errors).toEqual(c.errors);
            expect(built.bill).toBeNull();
        } else {
            expect(built.errors).toBeNull();
            expect(built.bill).toEqual(c.bill);
        }
    });

    // A5-1: what the device saves is what the screen shows, line by line.
    it.each(fx.cases.filter((c) => c.errors === undefined))(
        'saves the figures it shows: $name',
        (c) => {
            const built = builtCase(fx, catalogue, c);

            if (built.bill === null) {
                throw new Error('expected a bill');
            }

            const { bill, terms } = built;

            expect(terms.lines).toHaveLength(bill.lines.length);
            terms.lines.forEach((line, index) => {
                const shown = bill.lines[index];

                expect(line.variant_id).toBe(shown?.variant_id);
                expect(line.unit_price_paise).toBe(shown?.price_paise);
                expect(line.gross_paise).toBe(shown?.gross_paise);
                expect(
                    line.line_discount_paise + line.bill_discount_paise,
                ).toBe(shown?.discount_paise);
                expect(line.taxable_paise).toBe(shown?.taxable_paise);
                expect(
                    line.cgst_paise +
                        line.sgst_paise +
                        line.igst_paise +
                        line.cess_paise,
                ).toBe(shown?.tax_paise);
                expect(line.total_paise).toBe(shown?.total_paise);
                expect(line.tax_kind).toBe(shown?.tax_kind);
            });
            expect(
                terms.lines.reduce((sum, line) => sum + line.total_paise, 0) +
                    terms.round_off_paise,
            ).toBe(bill.totals.total_paise);
            expect(terms.total_paise).toBe(bill.totals.total_paise);
            expect(terms.place_of_supply).toBe(bill.place_of_supply.code);
            expect(terms.inter_state).toBe(bill.inter_state);
            expect(terms.prices_include_tax).toBe(bill.prices_include_tax);
        },
    );

    it('names every state as gst-states.json does', () => {
        expect(Object.keys(catalogue.states)).toHaveLength(40);
        expect(catalogue.states['27']?.name).toBe('Maharashtra');
    });
});

describe('Unit symbols (unit-symbols.json, as App\\Masters\\DefaultMasters)', () => {
    const fx = fixture<{
        cases: {
            about: string;
            system_key: string | null;
            symbol: string;
            shown: string;
            per_shown: string;
        }[];
    }>('unit-symbols.json');
    const english = (text: string) => text;

    it.each(fx.cases)('$about', (c) => {
        expect(unitShown(c.system_key, c.symbol, english)).toBe(c.shown);
        expect(unitPerShown(c.system_key, c.symbol, english)).toBe(c.per_shown);
    });

    it('has a case for every default unit', () => {
        const covered = new Set(
            fx.cases.map((c) => `${c.system_key}:${c.symbol}`),
        );

        for (const [key, symbol] of Object.entries(DEFAULT_UNIT_SYMBOLS)) {
            expect(covered.has(`${key}:${symbol}`)).toBe(true);
        }
    });

    it('translates only a default symbol', () => {
        const hindi = (text: string) => `hi:${text}`;

        expect(unitPerShown('pcs', 'pcs', hindi)).toBe('hi:pc');
        expect(unitShown('kg', 'kg', hindi)).toBe('hi:kg');
        expect(unitShown(null, 'thali', hindi)).toBe('thali');
    });
});
