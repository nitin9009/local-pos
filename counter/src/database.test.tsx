import { UiTextProvider } from '@local-pos/ui';
import { act, cleanup, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { textFor } from './i18n';
import type { Locale } from './i18n';

const invoke = vi.fn();
vi.mock('@tauri-apps/api/core', () => ({
    invoke: (...args: unknown[]) => invoke(...args),
}));

const { DatabaseNotice } = await import('./database');

async function show(locale: Locale = 'en', askAgainMs = 500) {
    render(
        <UiTextProvider text={textFor(locale)}>
            <DatabaseNotice askAgainMs={askAgainMs} />
        </UiTextProvider>,
    );
    await act(async () => {});
}

function answers(...states: unknown[]) {
    const queue = [...states];
    invoke.mockImplementation(async (command: string) => {
        if (command === 'database_status') {
            return queue.length > 1 ? queue.shift() : queue[0];
        }
        if (command === 'client_log') {
            return null;
        }
        throw new Error(`unexpected command ${command}`);
    });
}

describe('the local database notice', () => {
    beforeEach(() => {
        invoke.mockReset();
    });
    afterEach(cleanup);

    it('says nothing while the database opens and once it is ready', async () => {
        answers({ state: 'opening' }, { state: 'ready' });
        await show('en', 1);
        expect(screen.queryByRole('status')).toBeNull();

        await act(async () => {
            await new Promise((resolve) => setTimeout(resolve, 20));
        });
        expect(
            invoke.mock.calls.filter(([c]) => c === 'database_status').length,
        ).toBe(2);
        expect(screen.queryByRole('status')).toBeNull();
    });

    it('says plainly that nothing was deleted, and where the files are', async () => {
        answers({
            state: 'unopened',
            reason: 'key_not_unwrapped',
            kept_as: 'unopened-20261226-101500',
        });
        await show();

        const notice = screen.getByRole('status').textContent ?? '';
        expect(notice).toContain(
            'This counter’s saved data couldn’t be unlocked.',
        );
        expect(notice).toContain('Nothing was deleted');
        expect(notice).toContain('ending in unopened-20261226-101500');
        expect(notice).toContain('Bills already sent to the server are safe.');
        expect(notice).not.toContain('key_not_unwrapped');
    });

    it('says so in Hindi too', async () => {
        answers({
            state: 'unopened',
            reason: 'key_not_unwrapped',
            kept_as: 'unopened-20261226-101500',
        });
        await show('hi');

        const notice = screen.getByRole('status').textContent ?? '';
        expect(notice).toContain('unopened-20261226-101500');
        expect(notice).not.toContain('couldn’t be unlocked');
    });

    it('says when the database couldn’t be opened at all', async () => {
        answers({ state: 'failed', reason: 'newer_database' });
        await show();

        const notice = screen.getByRole('status').textContent ?? '';
        expect(notice).toContain(
            'This counter’s saved data couldn’t be opened.',
        );
        expect(notice).toContain('Nothing was deleted.');
    });
});
