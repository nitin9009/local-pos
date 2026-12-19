#!/usr/bin/env node
/**
 * Checks the Vite manifest after `npm run build` (CI and the release
 * package): every Inertia page under resources/js/pages has its own entry,
 * and nothing built is a test. A page missing from the manifest is a 500
 * in production ("Unable to locate file in Vite manifest"), as /vouchers
 * was from #81 until the page tests moved out of pages/ (#84).
 *
 * A page counts only when the manifest has its own key: Laravel's Vite
 * helper looks pages up by key. A page that is only some chunk's `src`
 * (as vouchers.tsx was, inside "_vouchers-<hash>.js") is still a 500.
 *
 * Usage:
 *   node scripts/check-vite-manifest.mjs [server directory]
 *   node scripts/check-vite-manifest.mjs --self-test
 */
import { existsSync, readdirSync, readFileSync } from 'node:fs';
import { join, relative, sep } from 'node:path';

const isTest = (path) => /\.(test|spec)\.[cm]?[jt]sx?$/.test(path);

/**
 * What is wrong with a manifest, for the files under pages/ (paths from
 * the server directory, with "/").
 */
export function manifestProblems(manifest, files) {
    const keys = new Set(Object.keys(manifest));
    const problems = [];

    for (const path of files.filter(isTest)) {
        problems.push(
            `${path} is a test under pages/: every file there is built as a page. Move it to resources/js/test/pages/.`,
        );
    }

    for (const page of files.filter(
        (path) => path.endsWith('.tsx') && !isTest(path),
    )) {
        if (keys.has(page)) {
            continue;
        }

        // Named only to explain the failure: a chunk's src doesn't count.
        const chunk = Object.keys(manifest).find(
            (key) => manifest[key].src === page,
        );
        problems.push(
            chunk === undefined
                ? `${page} has no entry in the Vite manifest.`
                : `${page} has no entry of its own in the Vite manifest, only inside the chunk ${chunk}.`,
        );
    }

    for (const key of keys) {
        if (isTest(key) || isTest(manifest[key].src ?? '')) {
            problems.push(`The manifest builds a test: ${key}.`);
        }
    }

    return problems;
}

function selfTest() {
    const page = 'resources/js/pages/accounting/vouchers.tsx';
    const cases = [
        // The #81 manifest: the page only as the src of a shared chunk.
        [
            {
                '_vouchers-a1b2c3.js': {
                    file: 'assets/vouchers-a1b2c3.js',
                    src: page,
                },
            },
            [page],
            1,
        ],
        [{}, [page], 1],
        [{ [page]: { file: 'assets/vouchers.js', src: page } }, [page], 0],
        [
            { [page]: { file: 'assets/vouchers.js', src: page } },
            [page, 'resources/js/pages/accounting/vouchers.test.tsx'],
            1,
        ],
        [
            {
                [page]: { file: 'assets/vouchers.js', src: page },
                'resources/js/test/pages/a.test.tsx': {
                    file: 'assets/a.js',
                    src: 'resources/js/test/pages/a.test.tsx',
                },
            },
            [page],
            1,
        ],
    ];

    cases.forEach(([manifest, files, expected], i) => {
        const found = manifestProblems(manifest, files).length;

        if (found !== expected) {
            console.error(
                `Self-test case ${i + 1}: expected ${expected} problem(s), found ${found}.`,
            );
            process.exit(1);
        }
    });

    console.log(`Vite manifest check: ${cases.length} self-test cases pass.`);
}

function files(dir) {
    return readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
        const path = join(dir, entry.name);

        return entry.isDirectory() ? files(path) : [path];
    });
}

function check(server) {
    const manifestPath = join(server, 'public', 'build', 'manifest.json');

    if (!existsSync(manifestPath)) {
        console.error(`No manifest at ${manifestPath}: run the build first.`);
        process.exit(1);
    }

    const manifest = JSON.parse(readFileSync(manifestPath, 'utf8'));
    const all = files(join(server, 'resources', 'js', 'pages')).map((path) =>
        relative(server, path).split(sep).join('/'),
    );
    const problems = manifestProblems(manifest, all);

    if (problems.length > 0) {
        console.error(problems.join('\n'));
        process.exit(1);
    }

    const pages = all.filter((path) => path.endsWith('.tsx')).length;
    console.log(`Vite manifest: all ${pages} pages present, no tests built.`);
}

if (process.argv[2] === '--self-test') {
    selfTest();
} else {
    check(process.argv[2] ?? 'server');
}
