import { describe, expect, it } from 'vitest';
import {
    formatQuantity,
    fromThousandths,
    signedQuantity,
    signedThousandths,
} from '@/lib/quantity';

describe('Stock quantities shown', () => {
    it('Uses a minus sign, as values do, never a hyphen', () => {
        expect(formatQuantity('-2', 'kg')).toBe('−2 kg');
        expect(formatQuantity('12.5', 'kg')).toBe('12.5 kg');
        expect(formatQuantity('0', 'kg')).toBe('0 kg');
        expect(signedQuantity('-0.25')).toBe('−0.25');
        expect(signedQuantity('3')).toBe('3');
    });

    it('Says “1 pc” for exactly one, where the unit has a singular', () => {
        expect(formatQuantity('1', 'pcs', 'pc')).toBe('1 pc');
        expect(formatQuantity('-1', 'pcs', 'pc')).toBe('−1 pc');
        expect(formatQuantity('1.5', 'pcs', 'pc')).toBe('1.5 pcs');
        expect(formatQuantity('11', 'pcs', 'pc')).toBe('11 pcs');
        expect(formatQuantity('1', 'kg')).toBe('1 kg');
    });

    it('Reads and writes signed thousandths, as the server does', () => {
        expect(signedThousandths('-12.5')).toBe(-12_500);
        expect(signedThousandths('3')).toBe(3_000);
        expect(signedThousandths('0.001')).toBe(1);
        expect(signedThousandths('1.2345')).toBeNull();
        expect(signedThousandths('abc')).toBeNull();
        expect(fromThousandths(-12_500)).toBe('-12.5');
        expect(fromThousandths(2_000)).toBe('2');
        expect(fromThousandths(0)).toBe('0');
        expect(fromThousandths(1)).toBe('0.001');
    });
});
