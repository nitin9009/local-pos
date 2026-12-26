// Refuses a counter release for a real shop while no escrow key is in place
// (ADR 0047 §7, Nitin, 26 Dec 2026). A3-1 went ahead before the key was
// generated: the app builds in whatever escrow public keys are in
// server/resources/escrow, and works with none. But a shop's counter must be
// able to back up its database key, so a real release needs the server's
// current key, compiled in.
//
//   node counter/scripts/check-escrow.mjs [--allow-missing]
//
// It reads server/config/escrow.php ('current') and the key files in
// server/resources/escrow. It passes when 'current' names a key ID whose
// escrow-<id>.pub.pem is there. The fingerprint is EscrowKeysTest's to check.
// It always refuses a key file that is one of the server's test keys
// (server/tests/Fixtures/escrow), --allow-missing or not; build.rs refuses
// to compile one in too.
//
// --allow-missing passes with a warning while no key is in place. The release workflow gives it only
// to pull-request builds (unsigned, never released) and to a run started with
// "Test release", which it marks "TEST, not for shops".

import { existsSync, readdirSync, readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const repo = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const configFile = join(repo, 'server', 'config', 'escrow.php');
const keyDir = join(repo, 'server', 'resources', 'escrow');
const testKeyDir = join(repo, 'server', 'tests', 'Fixtures', 'escrow');

/** A PEM's base64 body, without its armour or whitespace. */
export function pemBody(pem) {
    return pem
        .split(/\r?\n/)
        .filter((line) => !line.startsWith('-----'))
        .join('')
        .replace(/\s+/g, '');
}

/** The current key's ID in config/escrow.php, or null. */
export function currentKey(config) {
    const match = /'current'\s*=>\s*(null|'([^']*)')\s*,/.exec(config);
    if (match === null) {
        throw new Error(
            "config/escrow.php has no 'current' => … line this check can read.",
        );
    }
    return match[1] === 'null' ? null : match[2];
}

/**
 * Whether a release may go to a real shop, and what to say.
 *
 * @param {string} config config/escrow.php
 * @param {Record<string, string>} keys server/resources/escrow: file name => contents
 * @param {{ allowMissing?: boolean, testKeys?: string[] }} options testKeys: the server's test key PEMs
 * @returns {{ ok: boolean, missing: boolean, message: string }}
 */
export function checkEscrow(
    config,
    keys,
    { allowMissing = false, testKeys = [] } = {},
) {
    const testBodies = new Set(testKeys.map(pemBody));
    const copied = Object.keys(keys)
        .filter((name) => name.endsWith('.pem'))
        .filter((name) => testBodies.has(pemBody(keys[name])))
        .sort();
    if (copied.length > 0) {
        return {
            ok: false,
            missing: false,
            message: `${copied.join(', ')} in server/resources/escrow is one of the server's test keys (server/tests/Fixtures/escrow). Only a real escrow public key belongs there; no release carries a test key.`,
        };
    }

    const current = currentKey(config);
    const files = Object.keys(keys);
    let problem = null;

    if (current === null) {
        problem =
            'No escrow key is in place yet (config/escrow.php names none).';
    } else if (!/^v[1-9]\d*$/.test(current)) {
        problem = `config/escrow.php names "${current}", which isn't an escrow key ID (v1, v2, …).`;
    } else if (!files.includes(`escrow-${current}.pub.pem`)) {
        problem = `The current escrow key ${current} isn't in server/resources/escrow, so the app can't carry it.`;
    }

    if (problem === null) {
        return {
            ok: true,
            missing: false,
            message: `The current escrow key ${current} is in place and compiled into the app.`,
        };
    }

    const message = `${problem} No release goes to a real shop without one (ADR 0047 §7).`;
    return {
        ok: allowMissing,
        missing: true,
        message: allowMissing
            ? `${message} Allowed for a test release only.`
            : message,
    };
}

function main(args) {
    const unknown = args.filter((arg) => arg !== '--allow-missing');
    if (unknown.length > 0) {
        throw new Error(`Unknown option: ${unknown.join(' ')}`);
    }

    const pems = (dir) =>
        existsSync(dir)
            ? readdirSync(dir).filter((name) => name.endsWith('.pem'))
            : [];
    const keys = Object.fromEntries(
        pems(keyDir).map((name) => [
            name,
            readFileSync(join(keyDir, name), 'utf8'),
        ]),
    );
    const testKeys = pems(testKeyDir).map((name) =>
        readFileSync(join(testKeyDir, name), 'utf8'),
    );
    const result = checkEscrow(readFileSync(configFile, 'utf8'), keys, {
        allowMissing: args.includes('--allow-missing'),
        testKeys,
    });

    if (!result.ok) {
        console.error(`::error::${result.message}`);
        process.exit(1);
    }
    console.log(
        result.missing ? `::warning::${result.message}` : result.message,
    );
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
    try {
        main(process.argv.slice(2));
    } catch (error) {
        console.error(error instanceof Error ? error.message : String(error));
        process.exit(1);
    }
}
