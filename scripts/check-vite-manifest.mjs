#!/usr/bin/env node
/**
 * Checks the Vite manifest after `npm run build` (CI and the release
 * package): every Inertia page under resources/js/pages has its own entry,
 * and nothing built is a test. A page missing from the manifest is a 500
 * in production ("Unable to locate file in Vite manifest"), as /vouchers
 * was from #81 until the page tests moved out of pages/.
 *
 * Usage: node scripts/check-vite-manifest.mjs [server directory]
 */
import { existsSync, readdirSync, readFileSync } from 'node:fs';
import { join, relative, sep } from 'node:path';

const server = process.argv[2] ?? 'server';
const pagesDir = join(server, 'resources', 'js', 'pages');
const manifestPath = join(server, 'public', 'build', 'manifest.json');
const isTest = (path) => /\.(test|spec)\.[cm]?[jt]sx?$/.test(path);

function files(dir) {
    return readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
        const path = join(dir, entry.name);

        return entry.isDirectory() ? files(path) : [path];
    });
}

if (!existsSync(manifestPath)) {
    console.error(`No manifest at ${manifestPath}: run the build first.`);
    process.exit(1);
}

const manifest = JSON.parse(readFileSync(manifestPath, 'utf8'));
const keys = Object.keys(manifest);
const sources = new Set(
    Object.values(manifest).flatMap((chunk) =>
        typeof chunk.src === 'string' ? [chunk.src] : [],
    ),
);
const problems = [];

const all = files(pagesDir).map((path) =>
    relative(server, path).split(sep).join('/'),
);

for (const path of all.filter(isTest)) {
    problems.push(
        `${path} is a test under pages/: every file there is built as a page. Move it to resources/js/test/pages/.`,
    );
}

const pages = all.filter((path) => path.endsWith('.tsx') && !isTest(path));

for (const page of pages) {
    if (!keys.includes(page) && !sources.has(page)) {
        problems.push(`${page} has no entry in the Vite manifest.`);
    }
}

for (const key of keys) {
    const src = manifest[key].src ?? key;

    if (isTest(key) || isTest(src)) {
        problems.push(`The manifest builds a test: ${key}.`);
    }
}

if (problems.length > 0) {
    console.error(problems.join('\n'));
    process.exit(1);
}

console.log(
    `Vite manifest: all ${pages.length} pages present, no tests built.`,
);
