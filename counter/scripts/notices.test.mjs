import { describe, expect, it } from 'vitest';
import { cLibraryLines } from './check-notices.mjs';
import {
    opensslVersion,
    sqlcipherVersions,
    sqliteBlessing,
} from './notices.mjs';

describe('the C libraries’ notices', () => {
    it('reads SQLCipher’s, SQLite’s and OpenSSL’s versions from their crates', () => {
        expect(
            sqlcipherVersions(
                '421.0.0+sqlcipher-4.21.0-sqlite-3.54.1-libtomcrypt-1.18.2',
            ),
        ).toEqual({ sqlcipher: '4.21.0', sqlite: '3.54.1' });
        expect(opensslVersion('400.1.0+4.1.0')).toBe('4.1.0');
        expect(() => sqlcipherVersions('421.0.0')).toThrow();
        expect(() => opensslVersion('400.1.0')).toThrow();
    });

    it('takes SQLite’s blessing from the top of its header', () => {
        const header = [
            '/*',
            '** 2001-09-15',
            '**',
            '** The author disclaims copyright to this source code.  In place of',
            '** a legal notice, here is a blessing:',
            '**',
            '**    May you do good and not evil.',
            '**',
            '*************************************************************************',
            '** This header file defines the interface.',
        ].join('\n');
        const blessing = sqliteBlessing(header);
        expect(blessing).toContain('May you do good and not evil.');
        expect(blessing).not.toContain('This header file');
        expect(() => sqliteBlessing('/*\n** something else\n*****')).toThrow();
    });

    it('needs each compiled-in C library named at its build’s version', () => {
        const tree = [
            'local-pos-counter v0.1.0',
            'libsqlite3-sys v0.41.0',
            'sqlcipher-src v421.0.0+sqlcipher-4.21.0-sqlite-3.54.1-libtomcrypt-1.18.2',
            'openssl-src v400.1.0+4.1.0',
            'cc v1.2.0',
        ].join('\n');
        expect(cLibraryLines(tree)).toEqual([
            'from openssl-src 400.1.0+4.1.0',
            'from sqlcipher-src 421.0.0+sqlcipher-4.21.0-sqlite-3.54.1-libtomcrypt-1.18.2',
        ]);
    });
});
