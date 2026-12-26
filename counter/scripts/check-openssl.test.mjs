// @vitest-environment node
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, expect, it } from 'vitest';

import {
    bundledOpenssl,
    checkLock,
    compareVersions,
    MINIMUM_OPENSSL,
    opensslSrcVersions,
} from './check-openssl.mjs';

const lockWith = (...versions) =>
    [
        'version = 4',
        '',
        '[[package]]',
        'name = "hashlink"',
        'version = "0.12.3"',
        '',
        ...versions.flatMap((version) => [
            '[[package]]',
            'name = "openssl-src"',
            `version = "${version}"`,
            'source = "registry+https://github.com/rust-lang/crates.io-index"',
            '',
        ]),
        '[[package]]',
        'name = "openssl-sys"',
        'version = "0.9.119"',
        '',
    ].join('\n');

describe('the bundled OpenSSL check (ADR 0047 §9)', () => {
    it('requires OpenSSL 4.1.2 or newer', () => {
        expect(MINIMUM_OPENSSL).toBe('4.1.2');
    });

    it('reads OpenSSL from openssl-src build metadata', () => {
        expect(bundledOpenssl('400.1.0+4.1.0')).toBe('4.1.0');
        expect(bundledOpenssl('400.1.2+4.1.2')).toBe('4.1.2');
        expect(bundledOpenssl('300.6.1+3.6.3')).toBe('3.6.3');
        expect(() => bundledOpenssl('400.1.0')).toThrow(/after "\+"/);
    });

    it('compares versions part by part, not as text', () => {
        expect(compareVersions('4.1.10', '4.1.2')).toBeGreaterThan(0);
        expect(compareVersions('4.1.0', '4.1.2')).toBeLessThan(0);
        expect(compareVersions('4.1.2', '4.1.2')).toBe(0);
        expect(compareVersions('5.0.0', '4.9.9')).toBeGreaterThan(0);
    });

    it('finds every openssl-src and nothing else', () => {
        expect(opensslSrcVersions(lockWith('400.1.0+4.1.0'))).toEqual([
            '400.1.0+4.1.0',
        ]);
        expect(opensslSrcVersions(lockWith())).toEqual([]);
    });

    it('passes a lock with no OpenSSL', () => {
        expect(checkLock(lockWith())).toMatchObject({ ok: true, older: [] });
    });

    it('refuses OpenSSL 4.1.0 for a real release, and allows it only when asked', () => {
        const refused = checkLock(lockWith('400.1.0+4.1.0'));
        expect(refused.ok).toBe(false);
        expect(refused.message).toContain('older than 4.1.2');

        const test = checkLock(lockWith('400.1.0+4.1.0'), { allowOlder: true });
        expect(test.ok).toBe(true);
        expect(test.message).toContain('test release only');
    });

    it('passes 4.1.2 and newer, and refuses if any openssl-src is older', () => {
        expect(checkLock(lockWith('400.1.2+4.1.2')).ok).toBe(true);
        expect(checkLock(lockWith('400.2.0+4.2.0')).ok).toBe(true);
        expect(checkLock(lockWith('400.1.2+4.1.2', '400.1.0+4.1.0')).ok).toBe(
            false,
        );
    });

    it('reads the real Cargo.lock', () => {
        const lock = readFileSync(
            join(
                dirname(fileURLToPath(import.meta.url)),
                '..',
                'src-tauri',
                'Cargo.lock',
            ),
            'utf8',
        );
        expect(() => checkLock(lock)).not.toThrow();
    });
});
