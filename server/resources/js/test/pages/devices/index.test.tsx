import { cleanup, render, screen, within } from '@testing-library/react';
import axe from 'axe-core';
import { afterEach, describe, expect, it, vi } from 'vitest';
import DevicesIndex from '@/pages/devices/index';

vi.mock('@inertiajs/react', () => import('@/test/inertia'));

/*
 * Counters and devices (ADR 0022, ADR 0035 §8): a web counter shows as one,
 * opens at /counter, and offers no sign-up code; a counter app's counter
 * does.
 */

afterEach(() => {
    cleanup();
});

function renderPage() {
    render(
        <DevicesIndex
            branches={[{ id: 'b-1', name: 'Pune' }]}
            counters={[
                {
                    id: 'c-web',
                    branch_id: 'b-1',
                    name: 'Web counter 1',
                    code: 'WEB1',
                    kind: 'web',
                    devices_in_use: 0,
                },
                {
                    id: 'c-pc',
                    branch_id: 'b-1',
                    name: 'Till 1',
                    code: 'T1',
                    kind: 'device',
                    devices_in_use: 1,
                },
            ]}
            devices={[]}
            held={[]}
            heldTotal={0}
            confirmLength={8}
        />,
    );
}

function counterRow(name: string): HTMLElement {
    return screen
        .getByText(name, { selector: 'span' })
        .closest('li') as HTMLElement;
}

describe('devices/index', () => {
    it('shows a web counter as one, with its link and no sign-up code', async () => {
        renderPage();

        const web = within(counterRow('Web counter 1'));
        expect(web.getByText('Web counter')).toBeTruthy();
        expect(
            web
                .getByRole('link', { name: 'Open Web counter 1 at /counter' })
                .getAttribute('href'),
        ).toBe('/counter?counter=c-web');
        expect(web.queryByRole('button', { name: /sign-up code/ })).toBeNull();

        const pc = within(counterRow('Till 1'));
        expect(
            pc.getByRole('button', { name: 'Create sign-up code for Till 1' }),
        ).toBeTruthy();
        expect(pc.queryByText('Web counter')).toBeNull();

        const result = await axe.run(document.body, {
            rules: {
                region: { enabled: false },
                'color-contrast': { enabled: false },
            },
        });
        expect(result.violations.map((violation) => violation.id)).toEqual([]);
    });

    it('asks where a new counter bills, and says the choice is permanent', () => {
        renderPage();

        expect(
            screen.getByRole('radio', { name: 'On a PC with the counter app' }),
        ).toBeTruthy();
        expect(
            screen.getByRole('radio', {
                name: 'In the browser, as a web counter at /counter',
            }),
        ).toBeTruthy();
        expect(
            screen.getByText(
                'This choice is permanent. To switch later, create a new counter with a new code and archive this one.',
            ),
        ).toBeTruthy();
    });
});
