import {
    act,
    cleanup,
    fireEvent,
    render,
    screen,
} from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { LOCALE_KEY } from './i18n';

const invoke = vi.fn();
vi.mock('@tauri-apps/api/core', () => ({
    invoke: (...args: unknown[]) => invoke(...args),
}));

const { App } = await import('./app');

const notSignedUp = {
    state: 'not_signed_up',
    name: null,
    fingerprint: null,
    key_home: null,
    branch: null,
    counter: null,
    lease: 'none',
    offline_until: null,
    last_pull_at: null,
    problem: null,
    outbox: {
        bills: 0,
        oldest_at: null,
        entries: 0,
        level: 'none',
        warning_hours: 24,
        attention: null,
        sign_up_waits: false,
    },
};

function memoryStorage(initial: Record<string, string> = {}): Storage {
    const values = new Map(Object.entries(initial));

    return {
        getItem: (key: string) => values.get(key) ?? null,
        setItem: (key: string, value: string) => void values.set(key, value),
        removeItem: (key: string) => void values.delete(key),
        clear: () => values.clear(),
        key: () => null,
        get length() {
            return values.size;
        },
    };
}

describe('the counter shell', () => {
    afterEach(cleanup);

    beforeEach(() => {
        invoke.mockReset();
        invoke.mockImplementation(async (command: string) =>
            command === 'printers'
                ? { printers: [], chosen: null, paper: '80mm' }
                : command === 'database_status'
                  ? { state: 'ready' }
                  : command === 'device_status'
                    ? notSignedUp
                    : command === 'cashier_desk'
                      ? { available: false, cashiers: [], session: null }
                      : { version: '0.1.0' },
        );
    });

    it('offers the sign-up until the PC is signed up, and shows its version', async () => {
        render(<App storage={memoryStorage()} />);

        expect(
            await screen.findByRole('heading', {
                name: 'Sign up this PC as a counter',
            }),
        ).toBeTruthy();
        expect(await screen.findByText('Version 0.1.0')).toBeTruthy();
        expect(invoke).toHaveBeenCalledWith('app_info');
    });

    it('keeps the printer, updates and the item search in Setup, closed by Esc (ADR 0047 §17)', async () => {
        render(<App storage={memoryStorage()} />);
        await screen.findByText('Version 0.1.0');

        // Closed: none of it is on the screen.
        expect(
            screen.queryByRole('heading', { name: 'Receipt printer' }),
        ).toBeNull();
        expect(
            screen.queryByRole('searchbox', { name: 'Find an item' }),
        ).toBeNull();

        const setup = screen.getByRole('button', { name: 'Setup' });
        act(() => {
            fireEvent.click(setup);
        });
        const panel = screen.getByRole('dialog', { name: 'Setup' });
        expect(setup.getAttribute('aria-expanded')).toBe('true');
        expect(document.activeElement).toBe(
            screen.getByRole('button', { name: 'Close' }),
        );
        for (const part of [
            screen.getByRole('heading', { name: 'Receipt printer' }),
            screen.getByRole('heading', { name: 'App updates' }),
            screen.getByRole('searchbox', { name: 'Find an item' }),
            screen.getByText('Version 0.1.0'),
        ]) {
            expect(panel.contains(part)).toBe(true);
        }
        // The screen behind takes no clicks or keys while Setup is open.
        expect(
            screen.getByRole('main', { hidden: true }).hasAttribute('inert'),
        ).toBe(true);

        act(() => {
            fireEvent.keyDown(window, { key: 'Escape' });
        });
        expect(screen.queryByRole('dialog')).toBeNull();
        expect(setup.getAttribute('aria-expanded')).toBe('false');
        expect(document.activeElement).toBe(setup);
        expect(screen.getByRole('main').hasAttribute('inert')).toBe(false);
    });

    it('keeps everything but the bill off a printed copy (A5-2)', async () => {
        render(<App storage={memoryStorage()} />);
        await screen.findByText('Version 0.1.0');

        // Each part of the window is hidden on paper, by itself or a wrapper;
        // the cashier's desk (with the bill) isn't, and hides its own parts.
        const hidden = (element: HTMLElement) =>
            element.closest('.print\\:hidden') !== null;
        for (const part of [
            screen.getByRole('heading', { name: 'Local POS Counter' }),
            screen.getByRole('searchbox', {
                name: 'Find an item',
                hidden: true,
            }),
            screen.getByRole('heading', {
                name: 'Sign up this PC as a counter',
            }),
            screen.getByRole('heading', {
                name: 'Receipt printer',
                hidden: true,
            }),
            screen.getByRole('heading', { name: 'App updates', hidden: true }),
            screen.getByRole('group', { name: 'Language' }),
            screen.getByRole('button', { name: 'Setup' }),
            screen.getByText('Version 0.1.0'),
        ]) {
            expect(hidden(part)).toBe(true);
        }
        // Nothing holds the printed page to the window's height.
        expect(screen.getByRole('main').className).toContain('print:p-0');
        expect(screen.getByRole('main').parentElement?.className).toContain(
            'print:h-auto',
        );
    });

    it('switches to Hindi and keeps the choice for this Windows user', async () => {
        const storage = memoryStorage();
        render(<App storage={storage} />);
        await screen.findByText('Version 0.1.0');

        act(() => {
            fireEvent.click(screen.getByRole('button', { name: 'हिन्दी' }));
        });

        expect(screen.getByRole('group', { name: 'भाषा' })).toBeTruthy();
        expect(
            screen
                .getByRole('button', { name: 'हिन्दी' })
                .getAttribute('aria-pressed'),
        ).toBe('true');
        expect(document.documentElement.lang).toBe('hi');
        expect(storage.getItem(LOCALE_KEY)).toBe('hi');
    });

    it('opens in the language chosen before', () => {
        render(<App storage={memoryStorage({ [LOCALE_KEY]: 'hi' })} />);

        expect(screen.getByRole('group', { name: 'भाषा' })).toBeTruthy();
    });
});
