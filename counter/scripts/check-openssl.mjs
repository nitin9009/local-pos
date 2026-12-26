// Refuses a counter release whose bundled OpenSSL is older than the minimum
// (ADR 0047 §9, Nitin, 26 Dec 2026): no release goes to a real shop until
// openssl-src carries OpenSSL 4.1.2 or newer. OpenSSL is built into the app
// for SQLCipher (A3-1), so nothing on the PC updates it.
//
//   node counter/scripts/check-openssl.mjs [--allow-older]
//
// It reads counter/src-tauri/Cargo.lock. Every openssl-src there is checked:
// its version's build metadata is the OpenSSL version (400.1.0+4.1.0 carries
// 4.1.0). With no openssl-src, there is nothing to check.
//
// --allow-older passes an older OpenSSL with a warning. The release workflow
// gives it only to pull-request builds (unsigned, never released) and to a
// run started with "Test release", which it marks "TEST, not for shops".

import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

/** The oldest OpenSSL a release for a real shop may carry. */
export const MINIMUM_OPENSSL = '4.1.2';

const lockFile = join(
    dirname(fileURLToPath(import.meta.url)),
    '..',
    'src-tauri',
    'Cargo.lock',
);

/** Every openssl-src version in a Cargo.lock, such as "400.1.0+4.1.0". */
export function opensslSrcVersions(lock) {
    const versions = [];
    for (const block of lock.split(/\r?\n\[\[package\]\]\r?\n/)) {
        if (/^name = "openssl-src"$/m.test(block)) {
            const version = /^version = "([^"]+)"$/m.exec(block);
            if (version === null) {
                throw new Error(
                    'An openssl-src entry in Cargo.lock has no version.',
                );
            }
            versions.push(version[1]);
        }
    }
    return versions;
}

/** The OpenSSL version an openssl-src version carries: "400.1.0+4.1.0" → "4.1.0". */
export function bundledOpenssl(crateVersion) {
    const match = /\+(\d+)\.(\d+)\.(\d+)$/.exec(crateVersion);
    if (match === null) {
        throw new Error(
            `openssl-src ${crateVersion} doesn't name its OpenSSL version after "+".`,
        );
    }
    return match.slice(1, 4).join('.');
}

/** Negative, zero or positive, as a is older than, the same as or newer than b. */
export function compareVersions(a, b) {
    const left = a.split('.').map(Number);
    const right = b.split('.').map(Number);
    for (let i = 0; i < 3; i++) {
        if (left[i] !== right[i]) {
            return left[i] - right[i];
        }
    }
    return 0;
}

/**
 * Whether a Cargo.lock may be released, and what to say.
 *
 * @returns {{ ok: boolean, older: string[], message: string }}
 */
export function checkLock(lock, { allowOlder = false } = {}) {
    const versions = opensslSrcVersions(lock);
    if (versions.length === 0) {
        return {
            ok: true,
            older: [],
            message: 'No bundled OpenSSL (no openssl-src in Cargo.lock).',
        };
    }

    const older = versions.filter(
        (version) =>
            compareVersions(bundledOpenssl(version), MINIMUM_OPENSSL) < 0,
    );
    const named = versions
        .map(
            (version) =>
                `OpenSSL ${bundledOpenssl(version)} (openssl-src ${version})`,
        )
        .join(', ');

    if (older.length === 0) {
        return {
            ok: true,
            older,
            message: `Bundled ${named}: ${MINIMUM_OPENSSL} or newer.`,
        };
    }

    const message = `Bundled ${named} is older than ${MINIMUM_OPENSSL}. No release goes to a real shop with it (ADR 0047 §9).`;
    return {
        ok: allowOlder,
        older,
        message: allowOlder
            ? `${message} Allowed for a test release only.`
            : message,
    };
}

function main(args) {
    const unknown = args.filter((arg) => arg !== '--allow-older');
    if (unknown.length > 0) {
        throw new Error(`Unknown option: ${unknown.join(' ')}`);
    }

    const result = checkLock(readFileSync(lockFile, 'utf8'), {
        allowOlder: args.includes('--allow-older'),
    });

    if (!result.ok) {
        console.error(`::error::${result.message}`);
        process.exit(1);
    }
    console.log(
        result.older.length > 0
            ? `::warning::${result.message}`
            : result.message,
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
