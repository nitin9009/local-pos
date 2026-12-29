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

const invoke = vi.fn();
vi.mock('@tauri-apps/api/core', () => ({
    invoke: (...args: unknown[]) => invoke(...args),
}));

const { AppUpdates } = await import('./updates');

type Answer = () => unknown;

/** Rust's answers by command; a thrown `{ refused }` is a refusal. */
function rust(answers: Record<string, Answer>) {
    invoke.mockImplementation(async (command: string) => {
        const answer = answers[command];
        if (answer === undefined) {
            throw new Error(`unexpected command ${command}`);
        }

        return answer();
    });
}

async function show() {
    render(
        <UiTextProvider text={textFor('en')}>
            <AppUpdates />
        </UiTextProvider>,
    );
    await act(async () => {});
}

async function press(name: string) {
    await act(async () => {
        fireEvent.click(screen.getByRole('button', { name }));
    });
}

const status = () => screen.getByRole('status').textContent;

describe('app updates', () => {
    afterEach(cleanup);
    beforeEach(() => {
        invoke.mockReset();
    });

    it('asks Rust nothing until the user checks', async () => {
        rust({});
        await show();

        expect(invoke).not.toHaveBeenCalled();
        expect(
            screen.queryByRole('button', { name: 'Install and restart' }),
        ).toBeNull();
    });

    it('says when this is the latest version, and offers no install', async () => {
        rust({ check_update: () => ({ current: '0.1.0', available: null }) });
        await show();
        await press('Check for updates');

        expect(invoke).toHaveBeenCalledWith('check_update');
        expect(status()).toBe('This is the latest version (0.1.0).');
        expect(
            screen.queryByRole('button', { name: 'Install and restart' }),
        ).toBeNull();
    });

    it('offers to install a newer version, through install_update only', async () => {
        rust({
            check_update: () => ({ current: '0.1.0', available: '0.1.1' }),
            bills_waiting: () => 0,
            install_update: () => null,
        });
        await show();
        await press('Check for updates');

        expect(status()).toBe('Version 0.1.1 is available.');
        const install = screen.getByRole('button', {
            name: 'Install and restart',
        });
        expect(install.getAttribute('aria-describedby')).toBeTruthy();
        expect(
            screen.getByText(
                'The app closes, installs the update and opens again.',
            ),
        ).toBeTruthy();

        await press('Install and restart');

        expect(invoke.mock.calls.map(([command]) => command)).toEqual([
            'check_update',
            'bills_waiting',
            'install_update',
        ]);
        expect(screen.queryByText(/reached the server/)).toBeNull();
    });

    it('says how many saved bills haven’t reached the server before installing (A5-2)', async () => {
        rust({
            check_update: () => ({ current: '0.1.0', available: '0.1.1' }),
            bills_waiting: () => 3,
        });
        await show();
        await press('Check for updates');

        expect(
            screen.getByText(
                '3 bills saved on this PC haven’t reached the server yet. They stay saved through the update.',
            ),
        ).toBeTruthy();
        expect(
            screen.getByRole('button', { name: 'Install and restart' }),
        ).toBeTruthy();
    });

    it('asks nothing about saved bills when this is the latest version', async () => {
        rust({ check_update: () => ({ current: '0.1.0', available: null }) });
        await show();
        await press('Check for updates');

        expect(invoke.mock.calls.map(([command]) => command)).toEqual([
            'check_update',
        ]);
    });

    it('says the app is unchanged when an update fails its signature or download', async () => {
        rust({
            check_update: () => ({ current: '0.1.0', available: '0.1.1' }),
            install_update: () => {
                throw { refused: 'not_installed' };
            },
        });
        await show();
        await press('Check for updates');
        await press('Install and restart');

        expect(status()).toBe(
            'The update wasn’t installed: its download failed or its signature didn’t match. This version keeps running.',
        );
        expect(
            screen.queryByRole('button', { name: 'Install and restart' }),
        ).toBeNull();
    });

    it('says the window must be in front to install', async () => {
        rust({
            check_update: () => ({ current: '0.1.0', available: '0.1.1' }),
            install_update: () => {
                throw { refused: 'not_in_front' };
            },
        });
        await show();
        await press('Check for updates');
        await press('Install and restart');

        expect(status()).toBe(
            'Nothing was installed: the counter’s window wasn’t in front.',
        );
    });

    it('says when the update server can’t be reached', async () => {
        rust({
            check_update: () => {
                throw { refused: 'unreachable' };
            },
        });
        await show();
        await press('Check for updates');

        expect(status()).toBe(
            'The update server couldn’t be reached. Check the internet connection and try again.',
        );
    });
});
