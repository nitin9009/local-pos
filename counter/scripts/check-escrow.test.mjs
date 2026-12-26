import { describe, expect, it } from 'vitest';
import { checkEscrow, currentKey } from './check-escrow.mjs';

const config = (current) => `<?php
return [
    'current' => ${current},
    'keys' => [
    ],
];`;

describe('the escrow key release check', () => {
    it('reads the current key from config/escrow.php', () => {
        expect(currentKey(config('null'))).toBeNull();
        expect(currentKey(config("'v1'"))).toBe('v1');
        expect(() => currentKey('<?php return [];')).toThrow();
    });

    it('refuses a release for a shop while no key is in place', () => {
        const result = checkEscrow(config('null'), ['README.md']);
        expect(result.ok).toBe(false);
        expect(result.missing).toBe(true);
        expect(result.message).toContain('No escrow key is in place yet');
        expect(result.message).toContain('No release goes to a real shop');
    });

    it('refuses a current key the app can’t carry', () => {
        const result = checkEscrow(config("'v2'"), ['escrow-v1.pub.pem']);
        expect(result.ok).toBe(false);
        expect(result.message).toContain(
            "The current escrow key v2 isn't in server/resources/escrow",
        );
        expect(checkEscrow(config("'x1'"), []).ok).toBe(false);
    });

    it('passes when the current key is there', () => {
        const result = checkEscrow(config("'v1'"), [
            'README.md',
            'escrow-v1.pub.pem',
        ]);
        expect(result).toEqual({
            ok: true,
            missing: false,
            message:
                'The current escrow key v1 is in place and compiled into the app.',
        });
    });

    it('lets a test release through with a warning', () => {
        const result = checkEscrow(config('null'), [], { allowMissing: true });
        expect(result.ok).toBe(true);
        expect(result.missing).toBe(true);
        expect(result.message).toContain('Allowed for a test release only.');
    });
});
