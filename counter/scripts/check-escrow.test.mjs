// @vitest-environment node
import { readdirSync, readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, expect, it } from 'vitest';
import { checkEscrow, currentKey, pemBody } from './check-escrow.mjs';

const repo = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const testKeyDir = join(repo, 'server', 'tests', 'Fixtures', 'escrow');
const testKeys = readdirSync(testKeyDir)
    .filter((name) => name.endsWith('.pem'))
    .map((name) => readFileSync(join(testKeyDir, name), 'utf8'));

const config = (current) => `<?php
return [
    'current' => ${current},
    'keys' => [
    ],
];`;

// Not a key: a stand-in for a real escrow public key the server never tests with.
const realKey =
    '-----BEGIN PUBLIC KEY-----\nTk9UQVRFU1RLRVk=\n-----END PUBLIC KEY-----\n';

describe('the escrow key release check', () => {
    it('reads the current key from config/escrow.php', () => {
        expect(currentKey(config('null'))).toBeNull();
        expect(currentKey(config("'v1'"))).toBe('v1');
        expect(() => currentKey('<?php return [];')).toThrow();
    });

    it('refuses a release for a shop while no key is in place', () => {
        const result = checkEscrow(config('null'), { 'README.md': '' });
        expect(result.ok).toBe(false);
        expect(result.missing).toBe(true);
        expect(result.message).toContain('No escrow key is in place yet');
        expect(result.message).toContain('No release goes to a real shop');
    });

    it('refuses a current key the app can’t carry', () => {
        const result = checkEscrow(config("'v2'"), {
            'escrow-v1.pub.pem': realKey,
        });
        expect(result.ok).toBe(false);
        expect(result.message).toContain(
            "The current escrow key v2 isn't in server/resources/escrow",
        );
        expect(checkEscrow(config("'x1'"), {}).ok).toBe(false);
    });

    it('passes when the current key is there', () => {
        const result = checkEscrow(
            config("'v1'"),
            { 'README.md': '', 'escrow-v1.pub.pem': realKey },
            { testKeys },
        );
        expect(result).toEqual({
            ok: true,
            missing: false,
            message:
                'The current escrow key v1 is in place and compiled into the app.',
        });
    });

    it('lets a test release through with a warning while no key is in place', () => {
        const result = checkEscrow(config('null'), {}, { allowMissing: true });
        expect(result.ok).toBe(true);
        expect(result.missing).toBe(true);
        expect(result.message).toContain('Allowed for a test release only.');
    });

    it('refuses a server test key as the escrow key, even for a test release', () => {
        expect(testKeys).toHaveLength(3);
        // With Windows line endings, so a copy can't hide.
        const copied = testKeys[0].replace(/\n/g, '\r\n');
        for (const allowMissing of [false, true]) {
            const result = checkEscrow(
                config("'v1'"),
                { 'escrow-v1.pub.pem': copied },
                { allowMissing, testKeys },
            );
            expect(result.ok).toBe(false);
            expect(result.missing).toBe(false);
            expect(result.message).toContain(
                "escrow-v1.pub.pem in server/resources/escrow is one of the server's test keys",
            );
        }
    });

    it('compares keys by their body, not their armour or wrapping', () => {
        expect(
            pemBody(
                '-----BEGIN PUBLIC KEY-----\r\nAB\r\nCD\n-----END PUBLIC KEY-----\n',
            ),
        ).toBe('ABCD');
    });

    it('finds no escrow key in the repository yet', () => {
        const keyDir = join(repo, 'server', 'resources', 'escrow');
        const keys = Object.fromEntries(
            readdirSync(keyDir)
                .filter((name) => name.endsWith('.pem'))
                .map((name) => [
                    name,
                    readFileSync(join(keyDir, name), 'utf8'),
                ]),
        );
        const result = checkEscrow(
            readFileSync(join(repo, 'server', 'config', 'escrow.php'), 'utf8'),
            keys,
            { testKeys },
        );
        // Until the v1 key PR: no key, so a shop's release is refused.
        // That PR changes this test with it.
        expect(keys).toEqual({});
        expect(result.ok).toBe(false);
        expect(result.missing).toBe(true);
    });
});
