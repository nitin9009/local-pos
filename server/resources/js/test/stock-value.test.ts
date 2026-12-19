import { describe, expect, it } from 'vitest';
import {
    costPerUnit,
    lineValue,
    ratioHalfUp,
    thousandths,
} from '@/lib/stock-value';

/*
 * The opening stock page shows what a line is worth as the server works
 * it out (App\Stock\OpeningStock): thousandths, half up, once.
 */
describe('Stock values', () => {
    it('Reads quantities in thousandths, above zero only', () => {
        expect(thousandths('12.5')).toBe(12_500);
        expect(thousandths('0.001')).toBe(1);
        expect(thousandths('0')).toBeNull();
        expect(thousandths('1.2345')).toBeNull();
        expect(thousandths('-1')).toBeNull();
        expect(thousandths('abc')).toBeNull();
    });

    it('Rounds half up, exactly, even for large amounts', () => {
        expect(ratioHalfUp(9_000, 12_345, 1000)).toBe(111_105);
        expect(ratioHalfUp(1, 500, 1000)).toBe(1);
        expect(ratioHalfUp(1, 499, 1000)).toBe(0);
        expect(ratioHalfUp(99_999_999_999, 999_999, 1000)).toBe(
            99_999_899_999_000,
        );
    });

    it('Prices a line by the typed rate per unit entered, else the saved cost per base unit', () => {
        expect(
            lineValue({
                quantity: '12.5',
                factor: null,
                rate: '80',
                costPaise: 9_000,
            }),
        ).toBe(100_000);
        expect(
            lineValue({
                quantity: '2',
                factor: '25',
                rate: '',
                costPaise: 9_000,
            }),
        ).toBe(450_000);
        expect(
            lineValue({
                quantity: '2',
                factor: '25',
                rate: '2000',
                costPaise: 9_000,
            }),
        ).toBe(400_000);
        expect(
            lineValue({
                quantity: '1',
                factor: null,
                rate: '',
                costPaise: null,
            }),
        ).toBeNull();
        expect(
            lineValue({
                quantity: '',
                factor: null,
                rate: '80',
                costPaise: 9_000,
            }),
        ).toBeNull();
        expect(
            lineValue({
                quantity: '1',
                factor: null,
                rate: 'abc',
                costPaise: 9_000,
            }),
        ).toBeNull();
    });

    it('Offers the saved cost per pack', () => {
        expect(costPerUnit(9_000, null)).toBe(9_000);
        expect(costPerUnit(9_000, '25')).toBe(225_000);
        expect(costPerUnit(4_000, '0.5')).toBe(2_000);
        expect(costPerUnit(null, '25')).toBeNull();
        expect(costPerUnit(0, null)).toBeNull();
    });
});
