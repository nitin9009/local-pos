/**
 * Layout checks for the counter's one screen (ADR 0047 §17), in a real
 * browser: the counter app's window (./app.html) and the web counter's page
 * (server/resources/js/test/layout/web.html), each with an empty bill,
 * eight lines, the payment open, and a return of an eight-line bill with
 * its refund split between modes (A7-1b), in English and Hindi, at the
 * sizes below; and, in the counter app, an exchange's new bill and its
 * settle panel (A7-2b), and its shift screens: opening, taking over,
 * closing with bills still held, and closed (A8-3a). At each one:
 *
 *  - no two controls a cashier can see overlap, and no text spills out of
 *    its button;
 *  - nothing is wider than the window;
 *  - "Take payment" (or "Save and print") is in view, not covered;
 *  - from 768 px wide the page itself doesn't scroll (only the lines and a
 *    tall panel do); below that, nothing is left under the pinned
 *    "Take payment" bar at the foot of the page.
 *
 * playwright-core drives a browser already on the machine and downloads
 * none: Microsoft Edge on Windows, Google Chrome elsewhere (as on GitHub's
 * Ubuntu runners), or LAYOUT_BROWSER. LAYOUT_SHOTS names a folder for a
 * screenshot of each state. Run it with `npm run test:layout` in counter/.
 */
import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import { mkdirSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright-core';
import type { Browser, Page } from 'playwright-core';
import { createServer } from 'vite';
import type { Alias, ViteDevServer } from 'vite';
import { afterAll, beforeAll, describe, expect, it } from 'vitest';

const repo = fileURLToPath(new URL('../../', import.meta.url));
const counterDir = join(repo, 'counter');
const serverDir = join(repo, 'server');

type Size = [width: number, height: number];

/** The web counter: phones, tablets, laptops and a desktop (#206's checks). */
const WEB_SIZES: Size[] = [
    [360, 740],
    [390, 844],
    [440, 956],
    [768, 1024],
    [800, 800],
    [1000, 700],
    [1024, 768],
    [1150, 762],
    [1280, 650],
    [1366, 768],
    [1920, 1080],
];

/** The counter app: its smallest window, its first window, and full screens. */
const APP_SIZES: Size[] = [
    [1024, 600],
    [1280, 800],
    [1366, 768],
    [1920, 1080],
];

/** From this width the page holds still (ADR 0047 §17). */
const STILL_FROM = 768;

const PAY = '[aria-keyshortcuts="F9"]';
const SAVE = 'aside form button[type="submit"]';
/** "Take payment" on the screen in view: an exchange's sale screen keeps the first one hidden. */
const SHOWN_PAY = '[aria-keyshortcuts="F9"]:not([hidden] *)';

let browser: Browser;
const servers: ViteDevServer[] = [];

async function serve(
    root: string,
    page: string,
    alias: Alias[],
): Promise<string> {
    const server = await createServer({
        configFile: false,
        root,
        plugins: [react(), tailwindcss()],
        resolve: { alias, dedupe: ['react', 'react-dom'] },
        // Only the page's own imports: the whole workspace (Rust's target,
        // Composer's vendor) is too much to scan or watch.
        optimizeDeps: { entries: [page] },
        server: {
            watch: null,
            host: '127.0.0.1',
            port: 5300 + servers.length,
            fs: { allow: [repo] },
        },
        logLevel: 'error',
        clearScreen: false,
    });
    servers.push(server);
    await server.listen();
    const url = server.resolvedUrls?.local[0];

    if (url === undefined) {
        throw new Error(`The layout check's server for ${root} didn't start.`);
    }

    return `${url}${page}`;
}

let appUrl: string;
let webUrl: string;

beforeAll(async () => {
    appUrl = await serve(counterDir, 'layout/app.html', [
        {
            find: '@tauri-apps/api/core',
            replacement: join(counterDir, 'layout/fake-tauri.ts'),
        },
    ]);
    webUrl = await serve(serverDir, 'resources/js/test/layout/web.html', [
        {
            find: '@inertiajs/react',
            replacement: join(serverDir, 'resources/js/test/inertia.tsx'),
        },
        { find: /^@\/(.*)$/, replacement: `${serverDir}/resources/js/$1` },
    ]);
    browser = await chromium.launch({
        channel:
            process.env.LAYOUT_BROWSER ??
            (process.platform === 'win32' ? 'msedge' : 'chrome'),
    });

    // The first visit to each lets Vite find and bundle what they import,
    // which reloads the page once; the checks start after that.
    for (const url of [appUrl, webUrl]) {
        const page = await browser.newPage();
        await page.goto(url);
        await page.locator('[role="combobox"]').waitFor({ timeout: 60_000 });
        await page.waitForLoadState('networkidle');
        await page.close();
    }
}, 120_000);

afterAll(async () => {
    await browser?.close();
    await Promise.all(servers.map((server) => server.close()));
});

/** What is wrong with the screen as it stands, in words. Runs in the page. */
function problemsOnScreen({
    still,
    mustSee,
}: {
    still: boolean;
    mustSee: string[];
}): string[] {
    const problems: string[] = [];
    const width = document.documentElement.clientWidth;
    const height = window.innerHeight;
    const page = document.scrollingElement ?? document.documentElement;

    if (page.scrollWidth > width + 1) {
        problems.push(
            `the page is ${page.scrollWidth - width} px wider than the window`,
        );
    }
    // Or wider than the part of it that scrolls (#206's 4 px).
    for (const scroller of document.querySelectorAll('main, aside')) {
        if (scroller.scrollWidth > scroller.clientWidth + 1) {
            problems.push(
                `<${scroller.tagName.toLowerCase()}> is ${scroller.scrollWidth - scroller.clientWidth} px wider than its box`,
            );
        }
    }

    type Box = { left: number; top: number; right: number; bottom: number };

    // The part of an element on screen, inside every box that clips it.
    const shown = (element: Element): Box | null => {
        const rect = element.getBoundingClientRect();
        let box: Box = {
            left: Math.max(rect.left, 0),
            top: Math.max(rect.top, 0),
            right: Math.min(rect.right, width),
            bottom: Math.min(rect.bottom, height),
        };
        for (
            let parent = element.parentElement;
            parent !== null && parent !== document.body;
            parent = parent.parentElement
        ) {
            const style = getComputedStyle(parent);
            if (
                style.overflowX !== 'visible' ||
                style.overflowY !== 'visible'
            ) {
                const clip = parent.getBoundingClientRect();
                box = {
                    left: Math.max(box.left, clip.left),
                    top: Math.max(box.top, clip.top),
                    right: Math.min(box.right, clip.right),
                    bottom: Math.min(box.bottom, clip.bottom),
                };
            }
        }

        return box.right - box.left > 0.5 && box.bottom - box.top > 0.5
            ? box
            : null;
    };
    const pinnedBy = (element: Element): string | null => {
        for (
            let at: Element | null = element;
            at !== null;
            at = at.parentElement
        ) {
            const position = getComputedStyle(at).position;
            if (position === 'fixed' || position === 'sticky') {
                return position;
            }
        }

        return null;
    };
    const named = (element: Element) =>
        (
            element.getAttribute('aria-label') ??
            (element.textContent?.trim() ||
                element.getAttribute('placeholder') ||
                element.tagName.toLowerCase())
        )
            .replace(/\s+/g, ' ')
            .slice(0, 40);

    const controls = [
        ...document.querySelectorAll(
            'button, a[href], input:not([type="hidden"]), select, textarea, [role="listbox"]',
        ),
    ]
        .filter(
            (element) =>
                element.closest('[inert], [hidden]') === null &&
                element.checkVisibility({ visibilityProperty: true }),
        )
        .flatMap((element) => {
            const box = shown(element);

            return box === null
                ? []
                : [{ element, box, pinned: pinnedBy(element) }];
        });

    // The smallest button the screens are drawn with (h-9): anything less
    // was squashed by its column (#208 at 1000 × 700).
    const SMALLEST_BUTTON = 36;

    for (const { element } of controls) {
        if (
            element instanceof HTMLButtonElement &&
            element.getBoundingClientRect().height < SMALLEST_BUTTON - 0.5
        ) {
            problems.push(
                `"${named(element)}" is squashed to ${Math.round(element.getBoundingClientRect().height)} px`,
            );
        }

        // Cut off by a box that doesn't scroll, with nothing between that
        // does: no scrolling brings it into view.
        const rect = element.getBoundingClientRect();
        for (
            let parent = element.parentElement;
            parent !== null && parent !== document.body;
            parent = parent.parentElement
        ) {
            const style = getComputedStyle(parent);
            if (/auto|scroll/.test(style.overflowY + style.overflowX)) {
                break;
            }
            if (/hidden|clip/.test(style.overflowY + style.overflowX)) {
                const clip = parent.getBoundingClientRect();
                if (
                    rect.bottom > clip.bottom + 1 ||
                    rect.top < clip.top - 1 ||
                    rect.right > clip.right + 1 ||
                    rect.left < clip.left - 1
                ) {
                    problems.push(
                        `"${named(element)}" is cut off where nothing scrolls`,
                    );
                }
                break;
            }
        }
    }

    controls.forEach((one, index) => {
        if (
            one.element instanceof HTMLButtonElement &&
            one.element.scrollWidth > one.element.clientWidth + 1
        ) {
            problems.push(`"${named(one.element)}" spills out of its button`);
        }

        for (const other of controls.slice(index + 1)) {
            if (
                one.element.contains(other.element) ||
                other.element.contains(one.element) ||
                // A pinned bar over the page that scrolls under it.
                one.pinned !== other.pinned
            ) {
                continue;
            }
            const across =
                Math.min(one.box.right, other.box.right) -
                Math.max(one.box.left, other.box.left);
            const down =
                Math.min(one.box.bottom, other.box.bottom) -
                Math.max(one.box.top, other.box.top);
            if (across > 1 && down > 1) {
                problems.push(
                    `"${named(one.element)}" and "${named(other.element)}" overlap`,
                );
            }
        }
    });

    if (still) {
        for (const scroller of [page, ...document.querySelectorAll('main')]) {
            // Even 1 px draws a scroll bar (#207).
            if (scroller.scrollHeight > scroller.clientHeight) {
                problems.push(
                    `the page scrolls: ${scroller.scrollHeight} px in ${scroller.clientHeight} px`,
                );
            }
        }
    }

    // A part of the grid whose content runs out of it, over its neighbour
    // (#207 at 768 px, under a shift's bar).
    for (const grid of document.querySelectorAll('*')) {
        if (
            getComputedStyle(grid).display !== 'grid' ||
            grid.closest('[inert], [hidden]') !== null
        ) {
            continue;
        }
        for (const part of grid.children) {
            const style = getComputedStyle(part);
            if (
                style.display !== 'none' &&
                style.overflowY === 'visible' &&
                part.scrollHeight > part.clientHeight + 1
            ) {
                problems.push(
                    `a part of the screen runs ${part.scrollHeight - part.clientHeight} px out of its area`,
                );
            }
        }
    }

    for (const selector of mustSee) {
        const element = document.querySelector(selector);
        if (element === null) {
            problems.push(`nothing matches ${selector}`);
            continue;
        }
        const rect = element.getBoundingClientRect();
        const atCentre = document.elementFromPoint(
            rect.left + rect.width / 2,
            rect.top + rect.height / 2,
        );
        if (
            rect.top < 0 ||
            rect.bottom > height + 0.5 ||
            atCentre === null ||
            !element.contains(atCentre)
        ) {
            problems.push(`"${named(element)}" is not in view`);
        }
    }

    return problems;
}

/** Below 768 px: scrolled to the end, is anything left under the pinned bar? */
function hiddenUnderTheBar(): string[] {
    for (const scroller of [
        document.scrollingElement,
        ...document.querySelectorAll('main'),
    ]) {
        scroller?.scrollTo({ top: scroller.scrollHeight });
    }
    const bars = [...document.querySelectorAll('*')].filter(
        (element) =>
            getComputedStyle(element).position === 'fixed' &&
            element.closest('[inert], [hidden]') === null &&
            element.getBoundingClientRect().height > 0,
    );
    const problems: string[] = [];

    for (const bar of bars) {
        const under = bar.getBoundingClientRect();
        for (const element of document.querySelectorAll(
            'button, a[href], input, select, textarea',
        )) {
            if (
                bar.contains(element) ||
                element.closest('[inert], [hidden]') !== null
            ) {
                continue;
            }
            const rect = element.getBoundingClientRect();
            if (
                rect.height > 0 &&
                rect.bottom > under.top + 1 &&
                rect.top < under.bottom - 1
            ) {
                problems.push(
                    `"${(element.textContent ?? '').trim().slice(0, 40)}" is left under the pinned bar`,
                );
            }
        }
    }

    return problems;
}

async function check(
    page: Page,
    state: string,
    [width]: Size,
    mustSee: string[],
    name: string,
): Promise<string[]> {
    await shot(page, `${name}-${state.replace(/\s+/g, '-')}`);
    const still = width >= STILL_FROM;
    const problems = await page.evaluate(problemsOnScreen, { still, mustSee });
    if (!still) {
        problems.push(...(await page.evaluate(hiddenUnderTheBar)));
        await page.evaluate(() => {
            for (const scroller of [
                document.scrollingElement,
                ...document.querySelectorAll('main'),
            ]) {
                scroller?.scrollTo({ top: 0 });
            }
        });
    }

    return problems.map((problem) => `${state}: ${problem}`);
}

async function shot(page: Page, name: string) {
    const folder = process.env.LAYOUT_SHOTS;
    if (folder !== undefined && folder !== '') {
        mkdirSync(folder, { recursive: true });
        await page.screenshot({ path: join(folder, `${name}.png`) });
    }
}

/** The three states, one after the other on one page. */
async function problemsAt(
    url: string,
    size: Size,
    lang: 'en' | 'hi',
    name: string,
): Promise<string[]> {
    const page = await browser.newPage({
        viewport: { width: size[0], height: size[1] },
    });

    try {
        await page.goto(`${url}?lang=${lang}`);
        const search = page.locator('[role="combobox"]');
        await search.waitFor();
        await page.waitForLoadState('networkidle');
        const problems = await check(page, 'empty bill', size, [PAY], name);

        const lines = page.locator(
            '[role="listbox"][aria-label] [role="option"]',
        );
        for (let item = 1; item <= 8; item++) {
            await search.fill(`LP${item}`);
            await search.press('Enter');
            await expect.poll(() => lines.count()).toBe(item);
        }
        await page.waitForLoadState('networkidle');
        problems.push(...(await check(page, 'eight lines', size, [PAY], name)));

        await page.keyboard.press('F9');
        await page.locator(SAVE).waitFor();
        problems.push(
            ...(await check(page, 'payment open', size, [SAVE], name)),
        );

        return problems;
    } finally {
        await page.close();
    }
}

/** The customer picker's labels, as each language shows them (A8-1). */
const CHOOSE = { en: 'Choose a customer', hi: 'ग्राहक चुनें' } as const;
const ADD_NEW = { en: 'Add a new customer', hi: 'नया ग्राहक जोड़ें' } as const;

/**
 * A customer the search found no one by, then the form adding them, then
 * the card with them chosen (A8-1), then the payment panel with their
 * credit left (A8-2), on a bill of eight lines: the counter app only.
 */
async function customerProblemsAt(
    url: string,
    size: Size,
    lang: 'en' | 'hi',
    name: string,
): Promise<string[]> {
    const page = await browser.newPage({
        viewport: { width: size[0], height: size[1] },
    });

    try {
        await page.goto(`${url}?lang=${lang}`);
        const search = page.locator('[role="combobox"]');
        await search.waitFor();
        const lines = page.locator(
            '[role="listbox"][aria-label] [role="option"]',
        );
        for (let item = 1; item <= 8; item++) {
            await search.fill(`LP${item}`);
            await search.press('Enter');
            await expect.poll(() => lines.count()).toBe(item);
        }
        await page
            .getByRole('button', { name: CHOOSE[lang], exact: true })
            .first()
            .click();
        const phone = page.locator('aside form input').first();
        await phone.fill('98220 12345');
        await phone.press('Enter');
        const add = page.getByRole('button', { name: ADD_NEW[lang] });
        await add.waitFor();
        const problems = await check(
            page,
            'customer not found',
            size,
            [SAVE],
            name,
        );

        await add.click();
        const customerName = page.locator('aside form input').first();
        await customerName.waitFor();
        problems.push(
            ...(await check(page, 'customer add', size, [SAVE], name)),
        );

        // Added and chosen: the card shows them with their masked phone.
        await customerName.fill('Sunita Rao');
        await customerName.press('Enter');
        await page.getByText('98xxxxxx45').waitFor();
        problems.push(
            ...(await check(page, 'customer chosen', size, [PAY], name)),
        );

        // Paying on credit (A8-2): what is left shows in the panel.
        await page.keyboard.press('F9');
        await page.getByText('₹99').first().waitFor();
        problems.push(
            ...(await check(page, 'credit chosen', size, [SAVE], name)),
        );

        return problems;
    } finally {
        await page.close();
    }
}

/** "Print again" on a saved note, as each language shows it. */
const PRINT_AGAIN = { en: 'Print again', hi: 'फिर से प्रिंट करें' } as const;

/**
 * A return (A7-1b): an eight-line bill found, two lines coming back, and
 * the refund split between modes, the tallest the refund panel gets
 * (Chrome's B2 at 1150 × 762). At the counter app, then saved and printed
 * (A7-1c), and its "Print again?" open.
 */
async function returnProblemsAt(
    url: string,
    size: Size,
    lang: 'en' | 'hi',
    name: string,
    saves: boolean,
): Promise<string[]> {
    const page = await browser.newPage({
        viewport: { width: size[0], height: size[1] },
    });

    try {
        await page.goto(`${url}?lang=${lang}`);
        await page.locator('[role="combobox"]').waitFor();
        await page.waitForLoadState('networkidle');
        await page.keyboard.press('Shift+F12');
        const number = page
            .locator('form input[autocomplete="off"]:visible')
            .first();
        await number.waitFor();
        await number.fill('21');
        await number.press('Enter');
        const quantities = page.locator('table input:visible');
        await expect.poll(() => quantities.count()).toBe(8);
        await quantities.nth(0).fill('1');
        await quantities.nth(1).fill('1');
        await page.waitForLoadState('networkidle');
        const problems = await check(page, 'return found', size, [], name);

        await page.keyboard.press('F9');
        await page.locator(SAVE).waitFor();
        await page.locator('aside form input[type="checkbox"]').first().check();
        problems.push(
            ...(await check(page, 'return split refund', size, [SAVE], name)),
        );
        if (!saves) {
            return problems;
        }

        // One refund mode, all in cash, so it saves.
        await page
            .locator('aside form input[type="checkbox"]')
            .first()
            .uncheck();
        await page.locator(SAVE).click();
        const again = page.getByRole('button', {
            name: PRINT_AGAIN[lang],
            exact: true,
        });
        await again.waitFor();
        problems.push(...(await check(page, 'return saved', size, [], name)));
        await again.click();
        await page.locator(REPRINT_ASK).first().waitFor();
        problems.push(
            ...(await check(
                page,
                'return print again',
                size,
                [REPRINT_ASK],
                name,
            )),
        );

        return problems;
    } finally {
        await page.close();
    }
}

/** "Exchange for other items", as each language shows it. */
const EXCHANGE = {
    en: 'Exchange for other items',
    hi: 'दूसरे आइटम से एक्सचेंज करें',
} as const;

/** "Print the credit note" on a saved exchange, as each language shows it. */
const PRINT_NOTE = {
    en: 'Print the credit note',
    hi: 'क्रेडिट नोट प्रिंट करें',
} as const;

/** The reprint question's answers, in view while it asks. */
const REPRINT_ASK = '[role="alertdialog"] button';

/**
 * An exchange (A7-2b, the counter app): two lines of the eight-line bill
 * back, then the new bill on the billing screen with its banner and three
 * lines, the panel that settles the difference, and once saved and
 * printed, the saved screen with "Print again?" open (Claude desktop saw
 * a scrollbar there on DEV1, 31 Dec 2026).
 */
async function exchangeProblemsAt(
    url: string,
    size: Size,
    lang: 'en' | 'hi',
    name: string,
): Promise<string[]> {
    const page = await browser.newPage({
        viewport: { width: size[0], height: size[1] },
    });

    try {
        await page.goto(`${url}?lang=${lang}`);
        await page.locator('[role="combobox"]').waitFor();
        await page.waitForLoadState('networkidle');
        await page.keyboard.press('Shift+F12');
        const number = page
            .locator('form input[autocomplete="off"]:visible')
            .first();
        await number.waitFor();
        await number.fill('21');
        await number.press('Enter');
        const quantities = page.locator('table input:visible');
        await expect.poll(() => quantities.count()).toBe(8);
        await quantities.nth(0).fill('1');
        await quantities.nth(1).fill('1');
        await page.waitForLoadState('networkidle');
        await page.getByRole('button', { name: EXCHANGE[lang] }).click();

        const search = page.locator('[role="combobox"]:visible');
        await search.waitFor();
        const lines = page.locator(
            '[role="listbox"][aria-label]:visible [role="option"]',
        );
        for (let item = 1; item <= 3; item++) {
            await search.fill(`LP${item}`);
            await search.press('Enter');
            await expect.poll(() => lines.count()).toBe(item);
        }
        await page.waitForLoadState('networkidle');
        const problems = await check(
            page,
            'exchange new bill',
            size,
            [SHOWN_PAY],
            name,
        );

        await page.keyboard.press('F9');
        await page.locator(SAVE).waitFor();
        problems.push(
            ...(await check(page, 'exchange settle', size, [SAVE], name)),
        );

        await page.locator(SAVE).click();
        const printNote = page.getByRole('button', { name: PRINT_NOTE[lang] });
        await printNote.waitFor();
        problems.push(...(await check(page, 'exchange saved', size, [], name)));
        await printNote.click();
        await page.locator(REPRINT_ASK).first().waitFor();
        problems.push(
            ...(await check(
                page,
                'exchange print again',
                size,
                [REPRINT_ASK],
                name,
            )),
        );

        return problems;
    } finally {
        await page.close();
    }
}

/** The shift screens' buttons, as each language shows them (A8-3a). */
const OPEN_SHIFT = { en: 'Open the shift', hi: 'शिफ़्ट खोलें' } as const;
const CLOSE_SHIFT = { en: 'Close the shift', hi: 'शिफ़्ट बंद करें' } as const;
const SAVE_COUNT = {
    en: 'Save the count and close',
    hi: 'गिनती सेव करें और बंद करें',
} as const;
const TAKE_OVER = { en: 'Take over the shift', hi: 'शिफ़्ट सँभालें' } as const;
const SUBMIT = 'form button[type="submit"]';

/**
 * The counter app's shift screens (A8-3a): the float asked for before the
 * first bill, the shift bar over the bill once open, the close's count
 * with two bills still held, the close as counted beyond the tolerance,
 * and another cashier's shift to take over.
 */
async function shiftProblemsAt(
    url: string,
    size: Size,
    lang: 'en' | 'hi',
    name: string,
): Promise<string[]> {
    const page = await browser.newPage({
        viewport: { width: size[0], height: size[1] },
    });

    try {
        await page.goto(`${url}?lang=${lang}&shift=none`);
        const open = page.getByRole('button', { name: OPEN_SHIFT[lang] });
        await open.waitFor();
        await page.waitForLoadState('networkidle');
        const problems = await check(
            page,
            'shift to open',
            size,
            [SUBMIT],
            name,
        );

        await page.locator('form input:visible').first().fill('500');
        await open.click();
        await page.locator('[role="combobox"]').waitFor();
        problems.push(...(await check(page, 'shift open', size, [PAY], name)));

        await page.getByRole('button', { name: CLOSE_SHIFT[lang] }).click();
        const save = page.getByRole('button', { name: SAVE_COUNT[lang] });
        await save.waitFor();
        await page.locator('form ul li').first().waitFor();
        problems.push(
            ...(await check(page, 'shift closing', size, [SUBMIT], name)),
        );

        await page
            .locator('form input[inputmode="decimal"]:visible')
            .first()
            .fill('2300');
        await save.click();
        await page.locator('[role="status"]').first().waitFor();
        await page.waitForLoadState('networkidle');
        problems.push(...(await check(page, 'shift closed', size, [], name)));

        await page.goto(`${url}?lang=${lang}&shift=other`);
        await page.getByRole('heading', { name: TAKE_OVER[lang] }).waitFor();
        await page.waitForLoadState('networkidle');
        problems.push(
            ...(await check(page, 'shift to take over', size, [], name)),
        );

        return problems;
    } finally {
        await page.close();
    }
}

const LANGS = ['en', 'hi'] as const;

describe.each([
    { shell: 'the counter app', sizes: APP_SIZES, url: () => appUrl },
    { shell: 'the web counter', sizes: WEB_SIZES, url: () => webUrl },
])('$shell', ({ shell, sizes, url }) => {
    for (const size of sizes) {
        for (const lang of LANGS) {
            const name = `${shell.replace(/\s+/g, '-')}-${size[0]}x${size[1]}-${lang}`;
            it(`at ${size[0]} × ${size[1]} in ${lang === 'en' ? 'English' : 'Hindi'}`, async () => {
                expect([
                    ...(await problemsAt(url(), size, lang, name)),
                    ...(await returnProblemsAt(
                        url(),
                        size,
                        lang,
                        name,
                        shell === 'the counter app',
                    )),
                    ...(shell === 'the counter app'
                        ? await exchangeProblemsAt(url(), size, lang, name)
                        : []),
                    ...(shell === 'the counter app'
                        ? await customerProblemsAt(url(), size, lang, name)
                        : []),
                    ...(shell === 'the counter app'
                        ? await shiftProblemsAt(url(), size, lang, name)
                        : []),
                ]).toEqual([]);
            });
        }
    }
});

// jsdom has no `inert`, so this needs a browser: closing Setup gives the
// keyboard back to its button, not to the start of the page (#206).
it('gives the focus back to Setup when Esc closes it', async () => {
    const page = await browser.newPage({
        viewport: { width: 1280, height: 800 },
    });

    try {
        await page.goto(`${appUrl}?lang=en`);
        await page.locator('[role="combobox"]').waitFor();
        const setup = page.locator('button[aria-haspopup="dialog"]');
        await setup.click();
        await page.getByRole('dialog').waitFor();
        await page.keyboard.press('Escape');
        await expect
            .poll(() =>
                setup.evaluate((button) => document.activeElement === button),
            )
            .toBe(true);
    } finally {
        await page.close();
    }
});

// A reprint raises the last bill's count, which once rebuilt the strip and
// lost its message (#207); the unit test's count never changed.
it('says "Printed again." once a reprint has gone', async () => {
    const page = await browser.newPage({
        viewport: { width: 1280, height: 800 },
    });

    try {
        await page.goto(`${appUrl}?lang=en`);
        await page.locator('[role="combobox"]').waitFor();
        await page.getByRole('button', { name: 'Print again' }).click();
        await page
            .getByRole('alertdialog')
            .getByRole('button', { name: 'Yes, print again' })
            .click();
        await expect
            .poll(() =>
                page.getByText('Printed again.', { exact: true }).count(),
            )
            .toBe(1);
    } finally {
        await page.close();
    }
});
