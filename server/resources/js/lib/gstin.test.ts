import { describe, expect, it } from 'vitest';
import { isValidGstin } from '@/lib/gstin';

/* The same answers as App\Settings\Gstin, which decides on the server. */
describe('isValidGstin', () => {
    it.each(['27AAPFU0939F1ZV', '29AAPFU0939F1ZR', ' 27aapfu0939f1zv '])(
        'accepts %s',
        (gstin) => expect(isValidGstin(gstin)).toBe(true),
    );

    it.each(['', '27AAPFU0939F1Z', '27AAPFU0939F1ZA', '27AAPFU0939F1YV'])(
        'refuses “%s”',
        (gstin) => expect(isValidGstin(gstin)).toBe(false),
    );
});
