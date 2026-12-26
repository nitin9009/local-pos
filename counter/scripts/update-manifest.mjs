// Writes latest.json for a signed installer (A1c, ADR 0047 §10), after
// checking the signature exactly as the app will: our public key from
// tauri.conf.json, the installer's bytes, and the version the signature was
// made for. A release whose signature the app would refuse never gets a
// latest.json.
//
//   node counter/scripts/update-manifest.mjs <installer> [--out <file>]
//
// The installer must be named local-pos-counter_<version>_x64-setup.exe for
// tauri.conf.json's version, with its signature beside it (<installer>.sig,
// from `tauri signer sign --app-version <version>`). latest.json names it at
// the update folder on the host, the directory of the app's one endpoint.
//
// For the update test only (runbook counter-release.md §5), two options
// write a latest.json the app must refuse, and say so:
//   --broken-signature     the real signature with one byte changed;
//   --announce <version>   another version, with the real installer and
//                          signature (signed for the real version).

import { createHash, createPublicKey, verify } from 'node:crypto';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { basename, dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const config = join(
    dirname(fileURLToPath(import.meta.url)),
    '..',
    'src-tauri',
    'tauri.conf.json',
);

/** The hosted file name of the installer for a version. */
export function installerName(version) {
    return `local-pos-counter_${version}_x64-setup.exe`;
}

function lines(base64, what) {
    const text = Buffer.from(base64.trim(), 'base64').toString('utf8');
    const found = text.split(/\r?\n/).filter((line) => line !== '');
    if (found.length === 0 || !found[0].startsWith('untrusted comment:')) {
        throw new Error(`The ${what} isn't a minisign ${what}.`);
    }

    return found;
}

function bytes(base64, length, what) {
    const decoded = Buffer.from(base64, 'base64');
    if (decoded.length !== length) {
        throw new Error(`The ${what} has the wrong length.`);
    }

    return decoded;
}

/** Ed25519 public key from tauri.conf.json's pubkey (base64 of the .pub file). */
export function readPublicKey(pubkey) {
    if (typeof pubkey !== 'string' || pubkey.trim() === '') {
        throw new Error(
            'tauri.conf.json has no updater public key (plugins.updater.pubkey).',
        );
    }
    const [, line] = lines(pubkey, 'public key');
    const raw = bytes(line ?? '', 42, 'public key');
    if (raw.subarray(0, 2).toString('latin1') !== 'Ed') {
        throw new Error('The public key is not an Ed25519 minisign key.');
    }

    return {
        id: raw.subarray(2, 10),
        key: createPublicKey({
            key: Buffer.concat([
                Buffer.from('302a300506032b6570032100', 'hex'),
                raw.subarray(10),
            ]),
            format: 'der',
            type: 'spki',
        }),
    };
}

/** The parts of a .sig file (base64 of minisign's signature text). */
export function readSignature(signature) {
    const [, line, trusted, global] = lines(signature, 'signature');
    if (!trusted?.startsWith('trusted comment: ') || global === undefined) {
        throw new Error('The signature has no trusted comment.');
    }
    const raw = bytes(line ?? '', 74, 'signature');

    return {
        algorithm: raw.subarray(0, 2).toString('latin1'),
        id: raw.subarray(2, 10),
        signature: raw.subarray(10),
        trusted: trusted.slice('trusted comment: '.length),
        global: bytes(global, 64, 'signature'),
    };
}

/** The version a trusted comment names, as the updater reads it. */
export function signedVersion(trusted) {
    for (const field of trusted.split('\t')) {
        if (field.startsWith('version:')) {
            return field.slice('version:'.length);
        }
    }

    return null;
}

/**
 * Checks a signature as tauri-plugin-updater does (minisign, verified
 * against the key, then the version in its trusted comment) and returns the
 * signed version. Throws a sentence naming what failed.
 */
export function checkSignature(data, signature, pubkey) {
    const key = readPublicKey(pubkey);
    const sig = readSignature(signature);
    if (!sig.id.equals(key.id)) {
        throw new Error('The installer was signed with another key.');
    }
    let message;
    if (sig.algorithm === 'ED') {
        message = createHash('blake2b512').update(data).digest();
    } else if (sig.algorithm === 'Ed') {
        message = data;
    } else {
        throw new Error('The signature uses an unknown algorithm.');
    }
    if (!verify(null, message, key.key, sig.signature)) {
        throw new Error("The signature doesn't match the installer.");
    }
    const covered = Buffer.concat([
        sig.signature,
        Buffer.from(sig.trusted, 'utf8'),
    ]);
    if (!verify(null, covered, key.key, sig.global)) {
        throw new Error("The signature's trusted comment was changed.");
    }
    const version = signedVersion(sig.trusted);
    if (version === null) {
        throw new Error('The signature names no version (--app-version).');
    }

    return version;
}

/** The same signature with one byte of the signature itself changed. */
export function breakSignature(signature) {
    const found = lines(signature, 'signature');
    const raw = bytes(found[1] ?? '', 74, 'signature');
    raw[40] ^= 0x01;
    found[1] = raw.toString('base64');

    return Buffer.from(`${found.join('\n')}\n`, 'utf8').toString('base64');
}

/** latest.json, in the updater's static format. */
export function manifest({ version, signature, url, date }) {
    return {
        version,
        notes: `Local POS Counter ${version}`,
        pub_date: date.toISOString().replace(/\.\d{3}Z$/, 'Z'),
        platforms: {
            'windows-x86_64': { signature: signature.trim(), url },
        },
    };
}

/** The update folder on the host: the directory of the app's endpoint. */
export function updateFolder(updater) {
    const [endpoint, ...others] = updater?.endpoints ?? [];
    if (
        typeof endpoint !== 'string' ||
        others.length > 0 ||
        !endpoint.startsWith('https://') ||
        !endpoint.endsWith('/latest.json')
    ) {
        throw new Error('tauri.conf.json must name one HTTPS latest.json.');
    }

    return endpoint.slice(0, -'latest.json'.length);
}

function main(args) {
    const options = { out: null, broken: false, announce: null };
    const files = [];
    for (let i = 0; i < args.length; i++) {
        if (args[i] === '--out') {
            options.out = args[++i];
        } else if (args[i] === '--broken-signature') {
            options.broken = true;
        } else if (args[i] === '--announce') {
            options.announce = args[++i];
        } else {
            files.push(args[i]);
        }
    }
    if (files.length !== 1 || options.out === undefined) {
        throw new Error(
            'Usage: update-manifest.mjs <installer> [--out <file>] [--broken-signature | --announce <version>]',
        );
    }
    const [installer] = files;
    const conf = JSON.parse(readFileSync(config, 'utf8'));
    const version = conf.version;
    if (basename(installer) !== installerName(version)) {
        throw new Error(
            `The installer must be named ${installerName(version)} (tauri.conf.json's version).`,
        );
    }
    const signature = readFileSync(`${installer}.sig`, 'utf8');
    const signed = checkSignature(
        readFileSync(installer),
        signature,
        conf.plugins?.updater?.pubkey,
    );
    if (signed !== version) {
        throw new Error(
            `The signature names version ${signed}, not ${version}.`,
        );
    }

    let announced = version;
    let written = signature;
    if (options.broken) {
        written = breakSignature(signature);
        console.warn(
            'FOR THE UPDATE TEST ONLY: the signature is broken; the app must refuse this latest.json.',
        );
    } else if (options.announce) {
        announced = options.announce;
        console.warn(
            `FOR THE UPDATE TEST ONLY: announces ${announced} with ${version}'s installer; the app must refuse it.`,
        );
    }

    const out = options.out ?? join(dirname(installer), 'latest.json');
    const json = manifest({
        version: announced,
        signature: written,
        url: updateFolder(conf.plugins?.updater) + installerName(version),
        date: new Date(),
    });
    mkdirSync(dirname(out), { recursive: true });
    writeFileSync(out, `${JSON.stringify(json, null, 2)}\n`);
    console.log(
        `The signature is ours and names ${signed}. Wrote ${out} for ${announced}.`,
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
