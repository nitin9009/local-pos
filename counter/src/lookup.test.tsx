import { UiTextProvider } from '@local-pos/ui';
import {
    act,
    cleanup,
    fireEvent,
    render,
    screen,
} from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { textFor } from './i18n';
import type { SearchAnswer } from './lookup';

const invoke = vi.fn();
vi.mock('@tauri-apps/api/core', () => ({
    invoke: (...args: unknown[]) => invoke(...args),
}));

const { ItemLookup } = await import('./lookup');

const rice = {
    variant_id: '0194f3a0-0000-7000-8000-000000000011',
    item_id: '0194f3a0-0000-7000-8000-000000000008',
    name: 'बासमती चावल',
    brand: 'Asha',
    options: { Size: '5 kg' },
    sku: 'RICE-5KG',
    mrp_paise: 60000,
    sale_price_paise: 55000,
    prices_include_tax: true,
    pack: null,
};

function answer(
    found: SearchAnswer['found'],
    by: SearchAnswer['by'] = 'name',
): SearchAnswer {
    return { by, found, query_ms: 3.2 };
}

function show(
    locale: 'en' | 'hi' = 'en',
    frames: 'at once' | 'real' = 'at once',
) {
    // The next frame comes at once, so the timing is logged in the test; a
    // new function each render, as an inline prop is. 'real' leaves the
    // app's own default, the browser's next frame.
    render(
        <UiTextProvider text={textFor(locale)}>
            {frames === 'real' ? (
                <ItemLookup />
            ) : (
                <ItemLookup nextFrame={(paint) => paint()} />
            )}
        </UiTextProvider>,
    );

    return screen.getByRole('searchbox');
}

function searchesLogged(): number {
    return invoke.mock.calls.filter(
        ([command, args]) =>
            command === 'client_log' &&
            /^Item search /.test((args as { message: string }).message),
    ).length;
}

async function type(box: HTMLElement, text: string) {
    await act(async () => {
        fireEvent.change(box, { target: { value: text } });
    });
}

describe('finding an item', () => {
    afterEach(cleanup);
    beforeEach(() => {
        invoke.mockReset();
    });

    it('searches as you type and lists what it finds, with the price', async () => {
        invoke.mockImplementation(async (command: string) =>
            command === 'search_items' ? answer([rice]) : undefined,
        );
        const box = show();
        expect(screen.getByLabelText('Find an item')).toBe(box);

        await type(box, 'चाव');

        expect(invoke).toHaveBeenCalledWith('search_items', { text: 'चाव' });
        const list = await screen.findByRole('list', { name: 'Items found' });
        expect(list.textContent).toContain('बासमती चावल');
        expect(list.textContent).toContain('5 kg');
        expect(list.textContent).toContain('RICE-5KG');
        expect(list.textContent).toContain('₹550');
        expect(screen.getByRole('status').textContent).toContain('1 item');
    });

    it('logs each search’s parts, numbers only, never what was typed', async () => {
        invoke.mockImplementation(async (command: string) =>
            command === 'search_items' ? answer([rice], 'barcode') : undefined,
        );
        const box = show();
        await type(box, '8901234567890');
        await screen.findByRole('list');

        const logged = invoke.mock.calls.find(
            ([command]) => command === 'client_log',
        );
        expect(logged?.[1]).toMatchObject({
            message: expect.stringMatching(/^Item search (timed|over budget)$/),
            fields: { query_ms: 3.2, by: 'barcode', found: 1 },
        });
        expect(JSON.stringify(logged)).not.toContain('8901234567890');
        expect(screen.getByRole('status').textContent).toMatch(
            /Search took \d+ ms/,
        );
        expect(searchesLogged()).toBe(1);
    });

    it('logs each search once, however many frames the screen draws after it', async () => {
        invoke.mockImplementation(async (command: string) =>
            command === 'search_items' ? answer([rice]) : undefined,
        );
        const box = show('en', 'real');
        await type(box, 'chawal');
        await screen.findByRole('list');
        // Several of the browser's frames go by with the answer on screen.
        await act(async () => {
            await new Promise((done) => setTimeout(done, 250));
        });
        expect(searchesLogged()).toBe(1);

        await type(box, 'chawal 5');
        await act(async () => {
            await new Promise((done) => setTimeout(done, 250));
        });
        expect(searchesLogged()).toBe(2);
    });

    it('says when nothing matches, and clears when the box is emptied', async () => {
        invoke.mockImplementation(async (command: string) =>
            command === 'search_items' ? answer([], 'nothing') : undefined,
        );
        const box = show();
        await type(box, 'zzqx');
        expect(screen.getByRole('status').textContent).toContain(
            'No items match',
        );

        await type(box, '  ');
        expect(screen.getByRole('status').textContent).toBe('');
        expect(
            invoke.mock.calls.filter(([c]) => c === 'search_items'),
        ).toHaveLength(1);
    });

    it('shows only the latest search’s answer', async () => {
        let first: (value: SearchAnswer) => void = () => {};
        invoke.mockImplementation(
            (command: string, args?: { text: string }) => {
                if (command !== 'search_items') {
                    return Promise.resolve();
                }
                if (args?.text === 'r') {
                    return new Promise<SearchAnswer>((resolve) => {
                        first = resolve;
                    });
                }
                return Promise.resolve(
                    answer([{ ...rice, name: 'Rice, the latest' }]),
                );
            },
        );
        const box = show();
        await type(box, 'r');
        await type(box, 'ri');
        await act(async () =>
            first(answer([{ ...rice, name: 'Rice, too late' }])),
        );

        expect(screen.getByRole('list').textContent).toContain(
            'Rice, the latest',
        );
        expect(screen.queryByText('Rice, too late')).toBeNull();
    });

    it('says so while the item list isn’t ready, in Hindi too', async () => {
        invoke.mockImplementation(async (command: string) => {
            if (command === 'search_items') {
                throw 'database_not_ready';
            }
        });
        const box = show('hi');
        await type(box, 'dal');
        expect(screen.getByRole('status').textContent).toBe(
            textFor('hi').t('The item list isn’t ready yet.'),
        );
        expect(screen.getByRole('status').textContent).not.toBe(
            'The item list isn’t ready yet.',
        );
    });
});
