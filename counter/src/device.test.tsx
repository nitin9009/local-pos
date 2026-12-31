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
import type { Locale } from './i18n';
import type { DeviceStatus } from './device';

const invoke = vi.fn();
vi.mock('@tauri-apps/api/core', () => ({
    invoke: (...args: unknown[]) => invoke(...args),
}));

const { DeviceSetup, DeviceSummary } = await import('./device');

const base: DeviceStatus = {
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

const pending: DeviceStatus = {
    ...base,
    state: 'pending',
    name: 'Front PC',
    fingerprint: 'ACGS-F4BC-T62M-5JC7',
    key_home: 'tpm',
};

const active: DeviceStatus = {
    ...pending,
    state: 'active',
    branch: 'Pune',
    counter: 'Till 1',
    lease: 'valid',
    offline_until: '2027-01-10T10:15:00+00:00',
    last_pull_at: '2027-01-03T10:15:00.000Z',
};

/** Rust's answers: `device_status` from the queue (the last one stays). */
function rust(
    statuses: DeviceStatus[],
    signUp?: () => unknown,
): { calls: unknown[][] } {
    const queue = [...statuses];
    const calls: unknown[][] = [];
    invoke.mockImplementation(async (command: string, args?: unknown) => {
        calls.push([command, args]);
        if (command === 'device_status') {
            return queue.length > 1 ? queue.shift() : queue[0];
        }
        if (command === 'device_sign_up' && signUp !== undefined) {
            return signUp();
        }
        if (command === 'client_log') {
            return null;
        }
        throw new Error(`unexpected command ${command}`);
    });

    return { calls };
}

async function show(locale: Locale = 'en', askAgainMs = 60_000) {
    render(
        <UiTextProvider text={textFor(locale)}>
            <DeviceSetup locale={locale} askAgainMs={askAgainMs} />
        </UiTextProvider>,
    );
    await act(async () => {});
}

async function signUp(code: string, name: string) {
    fireEvent.change(screen.getByLabelText('Sign-up code'), {
        target: { value: code },
    });
    fireEvent.change(screen.getByLabelText('Name for this PC'), {
        target: { value: name },
    });
    await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Sign up' }));
    });
}

describe('the device', () => {
    beforeEach(() => {
        invoke.mockReset();
    });
    afterEach(cleanup);

    it('shows nothing until the database is open', async () => {
        rust([{ ...base, state: 'no_database' }]);
        await show();

        expect(document.body.textContent).toBe('');
    });

    it('signs up with the code and name typed, then shows the key code to compare', async () => {
        const { calls } = rust([base], () => pending);
        await show();

        await signUp('ABCD-1234', 'Front PC');

        expect(calls).toContainEqual([
            'device_sign_up',
            { code: 'ABCD-1234', name: 'Front PC' },
        ]);
        expect(
            screen.getByRole('heading', { name: 'Waiting for approval' }),
        ).toBeTruthy();
        expect(screen.getByText('ACGS-F4BC-T62M-5JC7')).toBeTruthy();
        expect(screen.queryByText('Key kept in software (no TPM)')).toBeNull();
    });

    it('puts a refused code under its field and moves focus there', async () => {
        rust([base], () => {
            throw { refused: 'code_refused', field: 'code' };
        });
        await show();

        await signUp('WRONG', 'Front PC');

        const code = screen.getByLabelText('Sign-up code');
        expect(code.getAttribute('aria-invalid')).toBe('true');
        const error = document.getElementById(
            code.getAttribute('aria-describedby') ?? '',
        );
        expect(error?.textContent).toBe(
            'The sign-up code is wrong, used or expired. Ask for a new one.',
        );
        expect(document.activeElement).toBe(code);
        expect(
            screen
                .getByLabelText('Name for this PC')
                .getAttribute('aria-invalid'),
        ).toBe('false');
    });

    it('says plainly when the server can’t be reached', async () => {
        rust([base], () => {
            throw { refused: 'offline', field: null };
        });
        await show();

        await signUp('ABCD-1234', 'Front PC');

        expect(screen.getByRole('status').textContent).toBe(
            'The server could not be reached. Check the internet connection and try again.',
        );
    });

    it('says when the key is kept in software, while waiting and after', async () => {
        rust([{ ...pending, key_home: 'software' }]);
        await show();

        expect(screen.getByText('Key kept in software (no TPM)')).toBeTruthy();
    });

    it('moves on by itself once approved, and shows the counter, the last update and the lease', async () => {
        rust([pending, active]);
        await show('en', 10);

        expect(
            await screen.findByText('Front PC · Pune · Till 1'),
        ).toBeTruthy();
        expect(
            screen.getByText('Items updated 3 Jan 2027, 10:15 am.'),
        ).toBeTruthy();
        expect(
            screen.getByText('Works offline until 10 Jan 2027, 10:15 am.'),
        ).toBeTruthy();
    });

    it('warns when the server can’t be reached, the lease ran out or the clock is behind', async () => {
        rust([{ ...active, problem: 'offline', lease: 'expired' }]);
        await show();

        expect(
            screen.getByText(
                'The server can’t be reached. Items may be out of date until it can.',
            ),
        ).toBeTruthy();
        expect(
            screen.getByText(
                'This counter has been offline too long. Connect it to the internet so it can start bills again.',
            ),
        ).toBeTruthy();
        cleanup();

        rust([{ ...active, lease: 'clock_behind' }]);
        await show();
        expect(
            screen.getByText(
                'This PC’s clock is behind. Set the right date and time, then connect it to the internet.',
            ),
        ).toBeTruthy();
    });

    it('says a revoked PC’s data was removed and offers a new sign-up', async () => {
        rust([{ ...active, state: 'revoked' }]);
        await show();

        expect(
            screen.getByText('This PC was revoked in the back office.'),
        ).toBeTruthy();
        expect(
            screen.getByRole('heading', {
                name: 'Sign up this PC as a counter',
            }),
        ).toBeTruthy();
    });

    it('says nothing about bills waiting under an hour, then notes them, then warns beyond the setting', async () => {
        const waiting = {
            ...active.outbox,
            bills: 2,
            entries: 3,
            oldest_at: '2027-01-03T08:00:00.000Z',
        };
        rust([{ ...active, outbox: waiting }]);
        await show();
        expect(screen.queryByText(/not yet sent/)).toBeNull();
        cleanup();

        rust([{ ...active, outbox: { ...waiting, level: 'note' } }]);
        await show();
        const note = screen.getByText(
            /^2 bills not yet sent to the server, the oldest from /,
        );
        expect(note.textContent).toContain('3 Jan 2027');
        expect(note.closest('section')?.className).not.toContain(
            'border-destructive',
        );
        cleanup();

        rust([
            {
                ...active,
                outbox: { ...waiting, level: 'warning', warning_hours: 12 },
            },
        ]);
        await show();
        const warning = screen.getByText(
            /^Bills haven’t reached the server for more than 12 hours\. Connect this PC to the internet today\. 2 bills not yet sent/,
        );
        expect(warning.closest('section')?.className).toContain(
            'border-destructive',
        );
    });

    it('says when the server has other entries under this PC’s numbers, and billing goes on', async () => {
        rust([
            {
                ...active,
                outbox: {
                    ...active.outbox,
                    bills: 1,
                    entries: 1,
                    attention: 'sequence_conflict',
                },
            },
        ]);
        await show();
        const text = screen.getByText(
            'This PC’s bills can’t be sent: the server already has other entries under the same numbers. Keep billing. An Admin must revoke this PC and record its last numbers.',
        );
        expect(text.closest('section')?.className).toContain(
            'border-destructive',
        );
    });

    it('holds a revoked PC’s new sign-up until its entries have gone', async () => {
        const revoked: DeviceStatus = {
            ...active,
            state: 'revoked',
            outbox: {
                ...active.outbox,
                bills: 1,
                entries: 3,
                sign_up_waits: true,
            },
        };
        rust([revoked]);
        await show();
        expect(
            screen.getByText(
                '3 entries from this PC still go to the server, by themselves while the PC is online.',
            ),
        ).toBeTruthy();
        expect(
            screen.getByText('It can be signed up again once they have gone.'),
        ).toBeTruthy();
        expect(
            screen.queryByRole('heading', {
                name: 'Sign up this PC as a counter',
            }),
        ).toBeNull();
        cleanup();

        // The server no longer hears it: the sign-up is offered.
        rust([
            {
                ...revoked,
                outbox: {
                    ...revoked.outbox,
                    attention: 'not_heard',
                    sign_up_waits: false,
                },
            },
        ]);
        await show();
        expect(
            screen.getByText(
                'The server no longer takes this PC’s entries, so 3 stay on this PC. The last numbers recorded in the back office must cover its bills.',
            ),
        ).toBeTruthy();
        expect(
            screen.getByRole('heading', {
                name: 'Sign up this PC as a counter',
            }),
        ).toBeTruthy();
    });

    it('in the shell, shows a linked PC as one line in the top bar, and a strip only for what needs doing (ADR 0047 §17)', async () => {
        const inShell = async (status: DeviceStatus) => {
            rust([status]);
            render(
                <UiTextProvider text={textFor('en')}>
                    <DeviceSetup
                        locale="en"
                        askAgainMs={60_000}
                        details={false}
                    />
                    <DeviceSummary status={status} locale="en" />
                </UiTextProvider>,
            );
            await act(async () => {});
        };

        await inShell(active);
        // Its details are in Setup, not here.
        expect(screen.queryByText('Front PC · Pune · Till 1')).toBeNull();
        expect(
            screen.getByText(
                'All bills sent. Items updated 3 Jan 2027, 10:15 am.',
            ),
        ).toBeTruthy();
        expect(screen.queryByRole('status')).toBeNull();
        cleanup();

        await inShell({
            ...active,
            problem: 'offline',
            outbox: {
                ...active.outbox,
                bills: 2,
                entries: 3,
                oldest_at: '2027-01-03T08:00:00.000Z',
                level: 'warning',
                warning_hours: 12,
            },
        });
        expect(
            screen.getByText(
                'Offline: billing goes on. 2 bills waiting to send. Items updated 3 Jan 2027, 10:15 am.',
            ),
        ).toBeTruthy();
        const strip = screen.getByRole('status');
        expect(strip.className).toContain('bg-warning');
        expect(strip.textContent).toMatch(
            /^Bills haven’t reached the server for more than 12 hours\. Connect this PC to the internet today\. 2 bills not yet sent/,
        );
        cleanup();

        // Not much to say about a note: it waits in Setup.
        await inShell({
            ...active,
            outbox: {
                ...active.outbox,
                bills: 1,
                entries: 1,
                oldest_at: '2027-01-03T08:00:00.000Z',
                level: 'note',
            },
        });
        expect(screen.queryByRole('status')).toBeNull();
        expect(screen.getByText(/^1 bill waiting to send\./)).toBeTruthy();
        cleanup();

        // Only other entries wait (a customer added here): sending while
        // the server can be used, waiting while it can't.
        const others = {
            ...active.outbox,
            bills: 0,
            entries: 1,
            oldest_at: '2027-01-03T10:14:00.000Z',
        };
        await inShell({ ...active, outbox: others });
        expect(
            screen.getByText(
                'Sending to the server… Items updated 3 Jan 2027, 10:15 am.',
            ),
        ).toBeTruthy();
        cleanup();

        await inShell({ ...active, problem: 'offline', outbox: others });
        expect(
            screen.getByText(
                'Offline: billing goes on. Waiting to send to the server. Items updated 3 Jan 2027, 10:15 am.',
            ),
        ).toBeTruthy();
        expect(screen.queryByText(/Sending to the server/)).toBeNull();
    });

    it('speaks Hindi', async () => {
        rust([{ ...pending, key_home: 'software' }]);
        await show('hi');

        expect(
            screen.getByRole('heading', { name: 'मंज़ूरी का इंतज़ार' }),
        ).toBeTruthy();
        expect(
            screen.getByText('की सॉफ़्टवेयर में रखी गई है (TPM नहीं)'),
        ).toBeTruthy();
    });
});
