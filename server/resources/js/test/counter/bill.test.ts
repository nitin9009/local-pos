import {
    addToBill,
    counterAction,
    halfRate,
    discountText,
    isKeptBill,
    parseDiscount,
    percentText,
    previewRequest,
    saveRequest,
    sortErrors,
    splitQuantity,
    uuid7,
} from '@local-pos/ui';
import type { BillLine, CounterMatch } from '@local-pos/ui';
import { describe, expect, it } from 'vitest';

/*
 * The billing screen's own rules (ADR 0035 §8): what a cashier types, and
 * which keys act.
 */

const rice: CounterMatch = {
    variant_id: 'v-1',
    name: 'Basmati rice',
    sku: null,
    unit: 'kg',
    decimals: 3,
    pack_id: null,
    per_unit: 'kg',
    packs: [
        { id: 'p-1', unit: 'bag', per_unit: 'bag', decimals: 0, factor: '25' },
    ],
};

const press = (key: string, more: Partial<KeyboardEvent> = {}) =>
    counterAction({
        key,
        shiftKey: false,
        ctrlKey: false,
        altKey: false,
        metaKey: false,
        ...more,
    });

describe('the key map', () => {
    it('acts on its own keys only, never with Ctrl, Alt or Meta', () => {
        expect(press('F2')).toBe('scan');
        expect(press('F4', { shiftKey: true })).toBe('pack');
        expect(press('F8', { shiftKey: true })).toBe('billDiscount');
        expect(press('F9')).toBe('payment');
        expect(press('Escape', { shiftKey: true })).toBe('close');
        expect(press('Delete')).toBe('removeLine');
        expect(press('Delete', { shiftKey: true })).toBe('clearBill');
        expect(press('F2', { shiftKey: true })).toBe('hold');
        expect(press('F9', { shiftKey: true })).toBe('recall');
        expect(press('F5')).toBeNull();
        expect(press('F12')).toBeNull();
        expect(press('F4', { ctrlKey: true })).toBeNull();
        expect(press('F2', { altKey: true })).toBeNull();
    });

    it('reads a quantity typed before a scan', () => {
        expect(splitQuantity('3*8901234567890')).toEqual({
            quantity: '3',
            text: '8901234567890',
        });
        expect(splitQuantity(' 1.5 * rice ')).toEqual({
            quantity: '1.5',
            text: 'rice',
        });
        expect(splitQuantity('rice')).toEqual({ quantity: null, text: 'rice' });
    });
});

describe('the bill', () => {
    it('adds the same thing in the same pack to its line, unless that line has a discount', () => {
        const first = addToBill([], rice, '1.5', null, 1);
        const second = addToBill(first.lines, rice, '2', null, 2);
        expect(second.lines).toHaveLength(1);
        expect(second.lines[0]?.quantity).toBe('3.5');

        const inBags = addToBill(second.lines, rice, '1', 'p-1', 3);
        expect(inBags.lines).toHaveLength(2);
        expect(inBags.selected).toBe(1);

        const discounted = [
            { ...(second.lines[0] as BillLine), discount: { paise: 500 } },
        ];
        expect(addToBill(discounted, rice, '1', null, 4).lines).toHaveLength(2);
    });

    it('reads a discount as a percentage or rupees', () => {
        expect(parseDiscount('10%')).toEqual({ basisPoints: 1000 });
        expect(parseDiscount('2.5 %')).toEqual({ basisPoints: 250 });
        expect(parseDiscount('₹49.50')).toEqual({ paise: 4950 });
        expect(parseDiscount('')).toBeNull();
        expect(parseDiscount('120%')).toBeUndefined();
        expect(parseDiscount('ten')).toBeUndefined();
        expect(discountText({ basisPoints: 1050 })).toBe('10.5%');
        expect(discountText({ paise: 4950 })).toBe('₹49.50');
        expect(percentText(500)).toBe('5');
    });

    it('sorts refusals to their lines and the bill', () => {
        const sorted = sortErrors({
            'lines.1.quantity': 'Enter a quantity.',
            'lines.1.discount': 'Too much.',
            bill_discount: 'Too much on the bill.',
        });

        expect(sorted.byLine.get(1)).toEqual([
            'Enter a quantity.',
            'Too much.',
        ]);
        expect(sorted.bill).toEqual(['Too much on the bill.']);
    });
});

describe('keeping and saving a bill (W2a)', () => {
    const line: BillLine = {
        key: 1,
        match: rice,
        quantity: '2.5',
        packId: null,
        discount: { basisPoints: 500 },
    };

    it('makes UUIDv7s that sort by time', () => {
        const early = uuid7(Date.UTC(2026, 11, 10));
        const late = uuid7(Date.UTC(2026, 11, 11));

        expect(early).toMatch(
            /^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/,
        );
        expect(early.slice(0, 13) < late.slice(0, 13)).toBe(true);
        expect(uuid7()).not.toBe(uuid7());
    });

    it('takes back only a bill it kept, with a UUID and its lines', () => {
        const id = uuid7();

        expect(isKeptBill({ id, lines: [line], billDiscount: null })).toBe(
            true,
        );
        expect(
            isKeptBill({ id: 'not-a-uuid', lines: [], billDiscount: null }),
        ).toBe(false);
        expect(
            isKeptBill({ id, lines: [{ key: 1 }], billDiscount: null }),
        ).toBe(false);
        expect(isKeptBill(null)).toBe(false);
        expect(isKeptBill('{}')).toBe(false);
    });

    it('asks to save the lines, discounts and payments under the bill’s UUID', () => {
        const id = uuid7();

        expect(
            saveRequest(id, [line], { paise: 1_000 }, [
                { mode: 'cash', amount_paise: 50_000, tendered_paise: null },
            ]),
        ).toEqual({
            id,
            lines: [
                {
                    variant_id: 'v-1',
                    quantity: '2.5',
                    pack_id: null,
                    discount_basis_points: 500,
                    discount_paise: null,
                },
            ],
            bill_discount_basis_points: null,
            bill_discount_paise: 1_000,
            party_id: null,
            buyer: null,
            payments: [
                { mode: 'cash', amount_paise: 50_000, tendered_paise: null },
            ],
        });
    });

    it('sends the customer and the buyer’s typed details with the save only', () => {
        const id = uuid7();
        const buyer = {
            name: 'R. Kumar',
            address: '7 Station Road, Pune',
            delivery_address: 'Same',
            state_code: '27',
        };
        const asked = saveRequest(
            id,
            [line],
            null,
            [{ mode: 'credit', amount_paise: 50_000, tendered_paise: null }],
            'p-1',
            buyer,
        );

        expect(asked.party_id).toBe('p-1');
        expect(asked.buyer).toEqual(buyer);
        expect(previewRequest([line], null, 3, 'p-1')).toMatchObject({
            seq: 3,
            party_id: 'p-1',
            buyer: null,
        });
        // The buyer's state alone, for the place of supply.
        expect(previewRequest([line], null, 4, null, '24').buyer).toEqual({
            state_code: '24',
        });
    });
});

describe('halfRate', () => {
    it('halves a rate for CGST and SGST without floating point', () => {
        expect(halfRate('18')).toBe('9');
        expect(halfRate('5')).toBe('2.5');
        expect(halfRate('0.25')).toBe('0.125');
        expect(halfRate('3')).toBe('1.5');
        expect(halfRate('0')).toBe('0');
        expect(halfRate('0.0001')).toBe('0.00005');
    });
});
