// @vitest-environment node
import { createHash, generateKeyPairSync, sign } from 'node:crypto';
import { describe, expect, it } from 'vitest';

import {
    breakSignature,
    checkSignature,
    installerName,
    manifest,
    updateFolder,
} from './update-manifest.mjs';

const b64 = (text) => Buffer.from(text, 'utf8').toString('base64');

// tauri-plugin-updater 2.14.1's own test vector: a throwaway key from
// `tauri signer generate`, and its signature of the payload `test` made by
// `tauri signer sign --app-version 2.0.0`.
const PLUGIN_PUBLIC_KEY = b64(
    'untrusted comment: minisign public key: A49EF4746FA6E6D7\nRWTX5qZvdPSepDGWg2bz8n6ArQnBMwgQK1geVosorcbLzcunD+KJ+cYe',
);
const PLUGIN_SIGNATURE = b64(
    'untrusted comment: signature from tauri secret key\nRUTX5qZvdPSepPF2zsjvP/L/TQtBLRnWRvaq+4omK1UEugtQp/USrGiI1v762sDy3id3aor7bRC9ETyeot6lMHHrWoZ5hjUM1Qc=\ntrusted comment: timestamp:1791649051\tfile:payload\tversion:2.0.0\nDDq2CLOEl5cQmC2eJRHlnZPVViOZsu1CjpPKQoei4A/XBfkDqGO0B+QMrcrHgEQ5qV3mne75tdFWhJpqUXh9AA==',
);

/** A key made here, in minisign's format, as tauri signer writes it. */
function keyPair(id = '0123456789abcdef') {
    const { publicKey, privateKey } = generateKeyPairSync('ed25519');
    const raw = publicKey.export({ format: 'der', type: 'spki' }).subarray(12);
    const keyId = Buffer.from(id, 'hex');
    const line = Buffer.concat([Buffer.from('Ed'), keyId, raw]).toString(
        'base64',
    );

    return {
        keyId,
        privateKey,
        pubkey: b64(`untrusted comment: minisign public key: ${id}\n${line}\n`),
    };
}

function signed(data, pair, trusted) {
    const signature = sign(
        null,
        createHash('blake2b512').update(data).digest(),
        pair.privateKey,
    );
    const global = sign(
        null,
        Buffer.concat([signature, Buffer.from(trusted, 'utf8')]),
        pair.privateKey,
    );
    const line = Buffer.concat([
        Buffer.from('ED'),
        pair.keyId,
        signature,
    ]).toString('base64');

    return b64(
        `untrusted comment: signature from tauri secret key\n${line}\ntrusted comment: ${trusted}\n${global.toString('base64')}\n`,
    );
}

const data = Buffer.from('an installer');
const trusted = 'timestamp:1798246824\tfile:x.exe\tversion:0.1.1';

describe('checkSignature', () => {
    it('accepts what tauri signer signs, and reads its version', () => {
        expect(
            checkSignature(
                Buffer.from('test'),
                PLUGIN_SIGNATURE,
                PLUGIN_PUBLIC_KEY,
            ),
        ).toBe('2.0.0');

        const pair = keyPair();
        expect(
            checkSignature(data, signed(data, pair, trusted), pair.pubkey),
        ).toBe('0.1.1');
    });

    it('refuses other bytes, a broken signature and another key', () => {
        const pair = keyPair();
        const signature = signed(data, pair, trusted);

        expect(() =>
            checkSignature(Buffer.from('an installeR'), signature, pair.pubkey),
        ).toThrow("doesn't match the installer");
        expect(() =>
            checkSignature(data, breakSignature(signature), pair.pubkey),
        ).toThrow("doesn't match the installer");
        expect(() =>
            checkSignature(data, signature, keyPair('fedcba9876543210').pubkey),
        ).toThrow('another key');
        expect(() => checkSignature(data, signature, keyPair().pubkey)).toThrow(
            "doesn't match the installer",
        );
    });

    it('refuses a changed trusted comment, so its version is bound', () => {
        const pair = keyPair();
        const lines = Buffer.from(signed(data, pair, trusted), 'base64')
            .toString('utf8')
            .replace('version:0.1.1', 'version:0.1.2');

        expect(() => checkSignature(data, b64(lines), pair.pubkey)).toThrow(
            'trusted comment was changed',
        );
    });

    it('refuses a signature with no version, and no public key at all', () => {
        const pair = keyPair();

        expect(() =>
            checkSignature(
                data,
                signed(data, pair, 'timestamp:1\tfile:x.exe'),
                pair.pubkey,
            ),
        ).toThrow('names no version');
        expect(() => checkSignature(data, PLUGIN_SIGNATURE, '')).toThrow(
            'no updater public key',
        );
    });
});

describe('latest.json', () => {
    it('names the hosted installer in the update folder', () => {
        const folder = updateFolder({
            endpoints: [
                'https://pos.adaptiveenterprisesolutions.com/counter-updates/latest.json',
            ],
        });

        expect(
            manifest({
                version: '0.1.1',
                signature: `${PLUGIN_SIGNATURE}\n`,
                url: folder + installerName('0.1.1'),
                date: new Date('2026-12-26T06:40:12.345Z'),
            }),
        ).toEqual({
            version: '0.1.1',
            notes: 'Local POS Counter 0.1.1',
            pub_date: '2026-12-26T06:40:12Z',
            platforms: {
                'windows-x86_64': {
                    signature: PLUGIN_SIGNATURE,
                    url: 'https://pos.adaptiveenterprisesolutions.com/counter-updates/local-pos-counter_0.1.1_x64-setup.exe',
                },
            },
        });
    });

    it('needs one HTTPS endpoint', () => {
        for (const endpoints of [
            [],
            [
                'http://pos.adaptiveenterprisesolutions.com/counter-updates/latest.json',
            ],
            ['https://a.example/latest.json', 'https://b.example/latest.json'],
        ]) {
            expect(() => updateFolder({ endpoints })).toThrow('one HTTPS');
        }
    });
});
