// Writes counter/src-tauri/THIRD-PARTY-NOTICES.txt (A1c, ADR 0047 §10), which
// the installer puts beside the app. Four parts:
//
//   1. the Rust crates the Windows app ships, from cargo-about 0.9.3
//      (counter/src-tauri/about.toml and about.hbs);
//   2. the npm packages built into the screens, read from node_modules;
//   3. the installer's own code: NSIS 3.13 and nsis_tauri_utils 0.6.1, from
//      the files counter/scripts/bundler-tools.ps1 unpacks;
//   4. the C libraries compiled into the app for its database (A3-1):
//      SQLCipher, SQLite and OpenSSL, from the build crates that carry their
//      sources (sqlcipher-src, openssl-src). cargo-about leaves build
//      crates out, so their licence texts are read from those sources.
//
// No date or path goes in, so the same inputs give the same file.
//
//   powershell -File counter\scripts\bundler-tools.ps1   (once)
//   node counter/scripts/notices.mjs [--tools <dir>]
//
// counter/scripts/check-notices.mjs checks the result in CI.

import { execFileSync } from 'node:child_process';
import { existsSync, readdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const counter = join(dirname(fileURLToPath(import.meta.url)), '..');
const repo = join(counter, '..');
const tauri = join(counter, 'src-tauri');

const toolsArg = process.argv.indexOf('--tools');
const tools =
    toolsArg > 0
        ? process.argv[toolsArg + 1]
        : join(process.env.LOCALAPPDATA ?? '', 'tauri');

const RULE = '='.repeat(72);
const THIN = '-'.repeat(72);

/** The screens' own workspace packages, which are this product's code. */
const OURS = new Set(['@local-pos/ui', '@local-pos/counter']);

/**
 * Built into the screens without being a runtime dependency: Tailwind
 * generates the CSS in the bundle, including its preflight styles.
 */
const BUILD_OUTPUT = ['tailwindcss'];

function packageDir(name, from) {
    // Node's lookup: nearest node_modules first, then upwards to the root.
    for (let dir = from; ; dir = dirname(dir)) {
        const candidate = join(dir, 'node_modules', name);
        if (existsSync(join(candidate, 'package.json'))) {
            return candidate;
        }
        if (dirname(dir) === dir) {
            throw new Error(`${name} isn't installed; run npm ci first`);
        }
    }
}

function readJson(path) {
    return JSON.parse(readFileSync(path, 'utf8'));
}

/** The npm packages that ship in the screens, with their licence texts. */
function npmPackages() {
    const found = new Map();
    const visit = (name, from) => {
        if (OURS.has(name)) {
            const dir =
                name === '@local-pos/ui'
                    ? join(repo, 'packages', 'ui')
                    : counter;
            for (const dep of Object.keys(
                readJson(join(dir, 'package.json')).dependencies ?? {},
            )) {
                visit(dep, dir);
            }
            return;
        }
        const dir = packageDir(name, from);
        const pkg = readJson(join(dir, 'package.json'));
        const key = `${pkg.name} ${pkg.version}`;
        if (found.has(key)) {
            return;
        }
        const files = readdirSync(dir)
            .filter((file) => /^(licen[cs]e|copying|notice)/i.test(file))
            .sort();
        if (files.length === 0) {
            throw new Error(`${key} has no licence file in ${dir}`);
        }
        found.set(key, {
            licence: typeof pkg.license === 'string' ? pkg.license : 'see text',
            texts: files.map((file) =>
                readFileSync(join(dir, file), 'utf8').trim(),
            ),
        });
        for (const dep of Object.keys(pkg.dependencies ?? {})) {
            visit(dep, dir);
        }
    };

    visit('@local-pos/counter', counter);
    for (const name of BUILD_OUTPUT) {
        visit(name, counter);
    }

    return [...found.entries()].sort(([a], [b]) => a.localeCompare(b));
}

function crates() {
    return execFileSync(
        'cargo',
        [
            'about',
            'generate',
            '--frozen',
            '--fail',
            '-c',
            'about.toml',
            'about.hbs',
        ],
        { cwd: tauri, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 },
    ).trim();
}

function installerNotices() {
    const nsis = join(tools, 'NSIS-3.13', 'COPYING');
    const utils = join(tools, 'NSIS-plugins', 'nsis_tauri_utils-0.6.1');
    for (const file of [
        nsis,
        join(utils, 'LICENSE_MIT'),
        join(utils, 'LICENSE_APACHE-2.0'),
    ]) {
        if (!existsSync(file)) {
            throw new Error(
                `${file} is missing; run counter/scripts/bundler-tools.ps1`,
            );
        }
    }

    return [
        THIN,
        'NSIS 3.13 (the installer and uninstaller): zlib/libpng licence, with parts under bzip2 and CPL as its COPYING says',
        '',
        readFileSync(nsis, 'utf8').trim(),
        '',
        THIN,
        "nsis_tauri_utils 0.6.1 (Tauri's NSIS plugin): MIT OR Apache-2.0",
        '',
        readFileSync(join(utils, 'LICENSE_MIT'), 'utf8').trim(),
        '',
        readFileSync(join(utils, 'LICENSE_APACHE-2.0'), 'utf8').trim(),
    ].join('\n');
}

/** The build crates that compile C into the app for Windows, as cargo resolves them. */
function buildCrate(name) {
    const tree = execFileSync(
        'cargo',
        [
            'tree',
            '--frozen',
            '--edges',
            'normal,build',
            '--target',
            'x86_64-pc-windows-msvc',
            '--prefix',
            'none',
            '--format',
            '{p}',
        ],
        { cwd: tauri, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 },
    );
    const versions = new Set();
    for (const line of tree.split(/\r?\n/)) {
        const match = /^(\S+) v(\S+)/.exec(line.trim());
        if (match && match[1] === name) {
            versions.add(match[2]);
        }
    }
    if (versions.size !== 1) {
        throw new Error(
            `Expected one ${name} in the Windows build, found ${versions.size}.`,
        );
    }
    const version = [...versions][0];
    const metadata = JSON.parse(
        execFileSync(
            'cargo',
            ['metadata', '--frozen', '--format-version', '1'],
            { cwd: tauri, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 },
        ),
    );
    const found = metadata.packages.find(
        (pkg) => pkg.name === name && pkg.version === version,
    );
    if (found === undefined) {
        throw new Error(`${name} ${version} isn't in cargo metadata.`);
    }

    return { version, dir: dirname(found.manifest_path) };
}

/** SQLite's blessing, from the top of its own header. */
export function sqliteBlessing(header) {
    const lines = [];
    for (const line of header.split(/\r?\n/).slice(1)) {
        if (line.startsWith('*****')) {
            break;
        }
        lines.push(line.replace(/^\*\* ?/, ''));
    }
    const text = lines.join('\n').trim();
    if (!text.includes('May you do good and not evil.')) {
        throw new Error("SQLite's header no longer starts with its blessing.");
    }

    return text;
}

/** "421.0.0+sqlcipher-4.21.0-sqlite-3.54.1-…" → SQLCipher and SQLite versions. */
export function sqlcipherVersions(crateVersion) {
    const match = /\+sqlcipher-(\d+\.\d+\.\d+)-sqlite-(\d+\.\d+\.\d+)/.exec(
        crateVersion,
    );
    if (match === null) {
        throw new Error(
            `sqlcipher-src ${crateVersion} doesn't name SQLCipher's and SQLite's versions.`,
        );
    }

    return { sqlcipher: match[1], sqlite: match[2] };
}

/** "400.1.0+4.1.0" → "4.1.0". */
export function opensslVersion(crateVersion) {
    const match = /\+(\d+\.\d+\.\d+)$/.exec(crateVersion);
    if (match === null) {
        throw new Error(
            `openssl-src ${crateVersion} doesn't name OpenSSL's version.`,
        );
    }

    return match[1];
}

function cLibraries() {
    const sqlcipher = buildCrate('sqlcipher-src');
    const openssl = buildCrate('openssl-src');
    const { sqlcipher: cipherVersion, sqlite } = sqlcipherVersions(
        sqlcipher.version,
    );
    const read = (...parts) => readFileSync(join(...parts), 'utf8').trim();

    return [
        THIN,
        `SQLCipher ${cipherVersion} Community Edition (from sqlcipher-src ${sqlcipher.version}): BSD-3-Clause`,
        '',
        read(sqlcipher.dir, 'sqlcipher', 'LICENSE-sqlcipher'),
        '',
        THIN,
        `SQLite ${sqlite} (inside SQLCipher): public domain`,
        '',
        sqliteBlessing(read(sqlcipher.dir, 'sqlcipher', 'sqlite3.h')),
        '',
        THIN,
        `OpenSSL ${opensslVersion(openssl.version)} (from openssl-src ${openssl.version}): Apache-2.0`,
        '',
        read(openssl.dir, 'openssl', 'LICENSE.txt'),
    ].join('\n');
}

function main() {
    const npm = npmPackages();
    const text = [
        'Local POS Counter: third-party notices',
        '',
        'This app includes the software below. Each part is used under the',
        'licence shown with it.',
        '',
        RULE,
        '1. Rust crates in the app',
        RULE,
        crates(),
        '',
        RULE,
        `2. npm packages in the app's screens (${npm.length})`,
        RULE,
        ...npm.flatMap(([key, { licence, texts }]) => [
            THIN,
            `${key}: ${licence}`,
            '',
            ...texts.flatMap((t) => [t, '']),
        ]),
        RULE,
        '3. The installer',
        RULE,
        installerNotices(),
        '',
        RULE,
        '4. C libraries compiled into the app',
        RULE,
        cLibraries(),
        '',
    ].join('\n');

    writeFileSync(
        join(tauri, 'THIRD-PARTY-NOTICES.txt'),
        text.replace(/\r\n/g, '\n'),
    );
    console.log(
        `Wrote THIRD-PARTY-NOTICES.txt: ${npm.length} npm packages, installer notices, and the crates.`,
    );
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
    main();
}
