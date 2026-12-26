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

function main() {
    const tree = execFileSync(
        'cargo',
        [
            'tree',
            '--locked',
            '--edges',
            'normal,no-proc-macro',
            '--target',
            'x86_64-pc-windows-msvc',
            '--prefix',
            'none',
            '--format',
            '{p}',
        ],
        { cwd: tauri, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 },
    );
    const shipped = shippedCrates(tree, 'local-pos-counter');
    const listed = listedCrates(
        readFileSync(join(tauri, 'THIRD-PARTY-NOTICES.txt'), 'utf8'),
    );
    const missing = shipped.filter((crate) => !listed.has(crate));

    if (missing.length > 0) {
        console.error(
            `THIRD-PARTY-NOTICES.txt is missing ${missing.length} crate(s) the app ships:\n  ${missing.join('\n  ')}\nRun node counter/scripts/notices.mjs and commit the file.`,
        );
        process.exit(1);
    }
    console.log(
        `THIRD-PARTY-NOTICES.txt names all ${shipped.length} crates the Windows app ships.`,
    );
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
    main();
}
