// Fails unless THIRD-PARTY-NOTICES.txt names every crate that ships in the
// Windows app (A1c, ADR 0047 §10), so a new crate can't ship without its
// notice. Needs only cargo and Node, not cargo-about.
//
// "Ships" is cargo's own answer: `cargo tree` over normal dependencies only
// (no build or dev ones), without procedural macros (they run in the
// compiler), for x86_64-pc-windows-msvc, with the features as cargo really
// resolves them. (`cargo metadata` would count optional crates that never
// compile, and the compiler's features as the app's.) The app's own crate
// is left out.
//
// The C libraries compiled in from build crates (sqlcipher-src and
// openssl-src, A3-1) must be named in section 4 with the exact version the
// Windows build uses, so a new SQLCipher or OpenSSL can't ship with an old
// notice.
//
//   node counter/scripts/check-notices.mjs
//
// Regenerate the file with counter/scripts/notices.mjs when it fails.

import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const tauri = join(dirname(fileURLToPath(import.meta.url)), '..', 'src-tauri');

/** `name version` of every crate in `cargo tree --prefix none` output. */
export function shippedCrates(tree, own) {
    const shipped = new Set();
    for (const line of tree.split(/\r?\n/)) {
        const match = /^(\S+) v(\S+)/.exec(line.trim());
        if (match && match[1] !== own) {
            shipped.add(`${match[1]} ${match[2]}`);
        }
    }

    return [...shipped].sort();
}

/** The `name version` lines under "Used by:" in the notices file. */
export function listedCrates(notices) {
    const listed = new Set();
    for (const line of notices.split(/\r?\n/)) {
        const match = /^ {2}(\S+) (\d\S*)$/.exec(line);
        if (match) {
            listed.add(`${match[1]} ${match[2]}`);
        }
    }

    return listed;
}

/** Build crates whose C is compiled into the app, and the notice line each needs. */
export const C_LIBRARY_CRATES = ['sqlcipher-src', 'openssl-src'];

/** The "from <crate> <version>" lines section 4 must carry, from a build tree. */
export function cLibraryLines(tree) {
    const lines = new Set();
    for (const line of tree.split(/\r?\n/)) {
        const match = /^(\S+) v(\S+)/.exec(line.trim());
        if (match && C_LIBRARY_CRATES.includes(match[1])) {
            lines.add(`from ${match[1]} ${match[2]}`);
        }
    }

    return [...lines].sort();
}

function cargoTree(edges) {
    return execFileSync(
        'cargo',
        [
            'tree',
            '--locked',
            '--edges',
            edges,
            '--target',
            'x86_64-pc-windows-msvc',
            '--prefix',
            'none',
            '--format',
            '{p}',
        ],
        { cwd: tauri, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 },
    );
}

function main() {
    const notices = readFileSync(
        join(tauri, 'THIRD-PARTY-NOTICES.txt'),
        'utf8',
    );
    const unnamed = cLibraryLines(cargoTree('normal,build')).filter(
        (line) => !notices.includes(line),
    );
    if (unnamed.length > 0) {
        console.error(
            `THIRD-PARTY-NOTICES.txt doesn't name the C libraries the app compiles in, at these versions:\n  ${unnamed.join('\n  ')}\nRun node counter/scripts/notices.mjs and commit the file.`,
        );
        process.exit(1);
    }

    const tree = cargoTree('normal,no-proc-macro');
    const shipped = shippedCrates(tree, 'local-pos-counter');
    const listed = listedCrates(notices);
    const missing = shipped.filter((crate) => !listed.has(crate));

    if (missing.length > 0) {
        console.error(
            `THIRD-PARTY-NOTICES.txt is missing ${missing.length} crate(s) the app ships:\n  ${missing.join('\n  ')}\nRun node counter/scripts/notices.mjs and commit the file.`,
        );
        process.exit(1);
    }
    console.log(
        `THIRD-PARTY-NOTICES.txt names all ${shipped.length} crates the Windows app ships, and the C libraries it compiles in.`,
    );
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
    main();
}
