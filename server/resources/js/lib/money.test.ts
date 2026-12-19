import { describe, expect, it } from 'vitest';
import { formatRupees, rupeesToPaise } from '@/lib/money';

describe('Rupees and paise typed', () => {
    it('Reads rupees with up to two digits of paise, like the server', () => {
        expect(rupeesToPaise('1,250.50')).toBe(125050);
        expect(rupeesToPaise('₹ 1250.5')).toBe(125050);
        expect(rupeesToPaise('12')).toBe(1200);
        expect(rupeesToPaise('0.05')).toBe(5);
        expect(rupeesToPaise('99999999999.99')).toBe(9999999999999);
    });

    it('Refuses anything else', () => {
        for (const text of ['', '12.345', '-5', '1e3', '100000000000', 'abc']) {
            expect(rupeesToPaise(text)).toBeNull();
        }
    });

    it('Shows them back with Indian grouping', () => {
        expect(formatRupees(rupeesToPaise('123456.7') ?? -1)).toBe(
            '1,23,456.70',
        );
    });

    it('Shows a value below zero with a minus sign', () => {
        expect(formatRupees(-240_000)).toBe('−2,400');
        expect(formatRupees(-5)).toBe('−0.05');
        expect(formatRupees(0)).toBe('0');
        expect(formatRupees(1_23_45_600)).toBe('1,23,456');
    });

    it('Throws in development for anything but whole paise', () => {
        for (const paise of [12.5, Number.NaN, Infinity, 2 ** 53]) {
            expect(() => formatRupees(paise)).toThrow(RangeError);
        }
    });
});
