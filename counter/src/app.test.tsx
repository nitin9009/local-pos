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
                  : { version: '0.1.0' },
        );
    });

    it('says it isn’t set up yet, and shows its version', async () => {
        render(<App storage={memoryStorage()} />);

        expect(
            screen
                .getAllByRole('status')
                .some((status) =>
                    status.textContent?.includes(
                        'This counter isn’t set up yet.',
                    ),
                ),
        ).toBe(true);
        expect(
            screen.getByRole('searchbox', { name: 'Find an item' }),
        ).toBeTruthy();
        expect(await screen.findByText('Version 0.1.0')).toBeTruthy();
        expect(invoke).toHaveBeenCalledWith('app_info');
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
