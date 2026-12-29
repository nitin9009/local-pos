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
import type { Desk, SessionView } from './cashier';

const invoke = vi.fn();
vi.mock('@tauri-apps/api/core', () => ({
    invoke: (...args: unknown[]) => invoke(...args),
}));

const { CashierDesk, pinRefusalText } = await import('./cashier');

const CHHAYA = '0194f3a0-0000-7000-8000-000000000001';

const desk: Desk = {
    available: true,
    cashiers: [
        {
            membership_id: CHHAYA,
            name: 'Chhaya Cashier',
            has_pin: true,
            offline_ready: true,
        },
        {
            membership_id: '0194f3a0-0000-7000-8000-000000000003',
            name: 'Mohan',
            has_pin: true,
            offline_ready: false,
        },
        {
            membership_id: '0194f3a0-0000-7000-8000-000000000002',
            name: 'Raju Verma',
            has_pin: false,
            offline_ready: false,
        },
    ],
    session: null,
};

const online: SessionView = {
    membership_id: CHHAYA,
    name: 'Chhaya Cashier',
    online: true,
    must_change: false,
    permissions: ['sales.bill'],
    limits: {},
    idle_seconds: 300,
};

type Handler = (args: Record<string, unknown> | undefined) => unknown;

/** Rust's answers, by command; `cashier_desk` returns `shown`. */
function rust(shown: Desk, handlers: Record<string, Handler> = {}) {
    const calls: [string, Record<string, unknown> | undefined][] = [];
    invoke.mockImplementation(
        async (command: string, args?: Record<string, unknown>) => {
            calls.push([command, args]);
            if (command === 'cashier_desk') {
                return shown;
            }
            if (command === 'client_log') {
                return null;
            }
            const handler = handlers[command];
            if (handler === undefined) {
                throw new Error(`unexpected command ${command}`);
            }
            return handler(args);
        },
    );

    return calls;
}

async function show(locale: Locale = 'en', touchEveryMs = 10_000) {
    render(
        <UiTextProvider text={textFor(locale)}>
            <CashierDesk askAgainMs={60_000} touchEveryMs={touchEveryMs} />
        </UiTextProvider>,
    );
    await act(async () => {});
}

/** The cashier's menu in the top bar: their name and how they signed in. */
function openMenu() {
    fireEvent.click(screen.getByRole('button', { name: /^Chhaya Cashier / }));
}

async function typePin(pin: string) {
    fireEvent.change(screen.getByLabelText(/^PIN for/), {
        target: { value: pin },
    });
    await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Sign in' }));
    });
}

describe('the cashiers at the counter', () => {
    afterEach(cleanup);
    beforeEach(() => {
        invoke.mockReset();
    });

    it('shows nothing until the device is approved', async () => {
        rust({ available: false, cashiers: [], session: null });
        await show();
        expect(screen.queryByText('Who’s at the counter?')).toBeNull();
    });

    it('lists cashiers with a PIN, marking who can sign in only online', async () => {
        rust(desk);
        await show();
        const names = screen
            .getAllByRole('button')
            .map((button) => button.textContent);
        expect(names).toEqual(['Chhaya Cashier', 'MohanOnline only']);
        expect(
            screen.getByText(
                'Cashiers without a PIN aren’t listed. An Admin sets one on the People page.',
            ),
        ).toBeTruthy();
    });

    it('signs a cashier in with their PIN and clears the field', async () => {
        const calls = rust(desk, { cashier_sign_in: () => online });
        await show();
        fireEvent.click(screen.getByRole('button', { name: 'Chhaya Cashier' }));
        const field = screen.getByLabelText('PIN for Chhaya Cashier');
        expect(document.activeElement).toBe(field);
        expect(field.getAttribute('type')).toBe('password');
        expect(field.getAttribute('inputmode')).toBe('numeric');
        await typePin('246810');
        expect(calls).toContainEqual([
            'cashier_sign_in',
            { membershipId: CHHAYA, pin: '246810' },
        ]);
        // #205: how they signed in, not whether the PC is online now.
        const menu = screen.getByRole('button', {
            name: 'Chhaya Cashier Signed in online',
        });
        expect(menu.getAttribute('aria-expanded')).toBe('false');
        openMenu();
        expect(menu.getAttribute('aria-expanded')).toBe('true');
        expect(
            screen.getByRole('heading', { name: 'Signed in: Chhaya Cashier' }),
        ).toBeTruthy();
        expect(
            screen.getByRole('button', { name: 'Change my PIN' }),
        ).toBeTruthy();
        // The cashier's menu stays off a printed copy (A5-2).
        expect(menu.closest('.print\\:hidden')).not.toBeNull();

        // Esc closes it and goes back to its button.
        act(() => {
            fireEvent.keyDown(window, { key: 'Escape' });
        });
        expect(menu.getAttribute('aria-expanded')).toBe('false');
        expect(document.activeElement).toBe(menu);
    });

    it('shows a wrong PIN under the field, and a lock as a message', async () => {
        let answer: unknown = {
            refused: 'failed',
            minutes: null,
            field: 'pin',
            message: null,
        };
        rust(desk, {
            cashier_sign_in: () => {
                throw answer;
            },
        });
        await show();
        fireEvent.click(screen.getByRole('button', { name: 'Chhaya Cashier' }));
        await typePin('111111');
        const field = screen.getByLabelText('PIN for Chhaya Cashier');
        expect((field as HTMLInputElement).value).toBe('');
        expect(field.getAttribute('aria-invalid')).toBe('true');
        expect(
            document.getElementById(
                field.getAttribute('aria-describedby') ?? '',
            )?.textContent,
        ).toBe('PIN sign-in failed. Check your name and PIN, and try again.');

        answer = { refused: 'locked', minutes: 5, field: null, message: null };
        await typePin('111111');
        expect(screen.getByRole('status').textContent).toBe(
            'Too many wrong PINs. Try again in 5 minutes, or ask an Admin to unlock it.',
        );

        answer = {
            refused: 'locked_offline',
            minutes: null,
            field: null,
            message: null,
        };
        await typePin('246810');
        expect(screen.getByRole('status').textContent).toBe(
            'Locked: too many wrong PINs. Connect the counter to the internet, or ask another cashier to sign in.',
        );
    });

    it('says why an offline sign-in needs the server, in Hindi too', async () => {
        rust(desk, {
            cashier_sign_in: () => {
                throw {
                    refused: 'needs_online',
                    minutes: null,
                    field: null,
                    message: null,
                };
            },
        });
        await show('hi');
        fireEvent.click(screen.getByRole('button', { name: /Mohan/ }));
        fireEvent.change(screen.getByLabelText(/Mohan/), {
            target: { value: '246810' },
        });
        await act(async () => {
            fireEvent.click(screen.getByRole('button', { name: 'साइन इन करें' }));
        });
        expect(screen.getByRole('status').textContent).toContain('सर्वर');
    });

    it('makes a temporary PIN be changed first, checking the two new PINs agree', async () => {
        const calls = rust(
            {
                ...desk,
                session: { ...online, must_change: true, permissions: [] },
            },
            {
                cashier_change_pin: (args) =>
                    args?.newPin === '12'
                        ? Promise.reject({
                              refused: 'pin_refused',
                              minutes: null,
                              field: 'new_pin',
                              message: 'A PIN is 6 to 8 digits.',
                          })
                        : online,
            },
        );
        await show();
        expect(
            screen.getByText('Change your temporary PIN first.'),
        ).toBeTruthy();
        expect(document.activeElement).toBe(
            screen.getByLabelText('Current PIN'),
        );
        const fill = (current: string, next: string, again: string) => {
            fireEvent.change(screen.getByLabelText('Current PIN'), {
                target: { value: current },
            });
            fireEvent.change(screen.getByLabelText('New PIN'), {
                target: { value: next },
            });
            fireEvent.change(screen.getByLabelText('New PIN again'), {
                target: { value: again },
            });
        };

        fill('908172', '13579246', '13579247');
        await act(async () => {
            fireEvent.click(screen.getByRole('button', { name: 'Change PIN' }));
        });
        expect(
            screen.getByText('The two new PINs aren’t the same.'),
        ).toBeTruthy();
        expect(
            calls.some(([command]) => command === 'cashier_change_pin'),
        ).toBe(false);

        fill('908172', '12', '12');
        await act(async () => {
            fireEvent.click(screen.getByRole('button', { name: 'Change PIN' }));
        });
        const newPin = screen.getByLabelText('New PIN');
        expect(newPin.getAttribute('aria-invalid')).toBe('true');
        expect(document.activeElement).toBe(newPin);

        fill('908172', '13579246', '13579246');
        await act(async () => {
            fireEvent.click(screen.getByRole('button', { name: 'Change PIN' }));
        });
        expect(calls).toContainEqual([
            'cashier_change_pin',
            { currentPin: '908172', newPin: '13579246' },
        ]);
        openMenu();
        expect(screen.getByRole('button', { name: 'Sign out' })).toBeTruthy();
        expect(screen.queryByLabelText('Current PIN')).toBeNull();
    });

    it('offers no PIN change offline, and signs out', async () => {
        const calls = rust(
            { ...desk, session: { ...online, online: false } },
            { cashier_sign_out: () => null },
        );
        await show();
        expect(
            screen.getByRole('button', {
                name: 'Chhaya Cashier Signed in offline: checked on this PC',
            }),
        ).toBeTruthy();
        openMenu();
        expect(
            screen.queryByRole('button', { name: 'Change my PIN' }),
        ).toBeNull();
        await act(async () => {
            fireEvent.click(screen.getByRole('button', { name: 'Sign out' }));
        });
        expect(calls.some(([command]) => command === 'cashier_sign_out')).toBe(
            true,
        );
        expect(screen.getByText('Who’s at the counter?')).toBeTruthy();
    });

    it('asks to hold or clear an open bill before signing out (A4-2)', async () => {
        const calls = rust(
            { ...desk, session: online },
            {
                bill_open_lines: () => 3,
                bill_hold_open: () => true,
                cashier_sign_out: () => null,
            },
        );
        await show();
        openMenu();
        await act(async () => {
            fireEvent.click(screen.getByRole('button', { name: 'Sign out' }));
        });

        expect(
            screen.getByText(
                'The open bill has 3 lines. Hold it or clear it before signing out?',
            ),
        ).toBeTruthy();
        expect(calls.some(([command]) => command === 'cashier_sign_out')).toBe(
            false,
        );
        await act(async () => {
            fireEvent.click(
                screen.getByRole('button', {
                    name: 'Hold the bill and sign out',
                }),
            );
        });
        const order = calls.map(([command]) => command);
        expect(order.indexOf('bill_hold_open')).toBeLessThan(
            order.indexOf('cashier_sign_out'),
        );
        expect(screen.getByText('Who’s at the counter?')).toBeTruthy();
    });

    it('says why an open bill can’t be held, and can clear it instead', async () => {
        const calls = rust(
            { ...desk, session: online },
            {
                bill_open_lines: () => 1,
                bill_hold_open: () => {
                    throw 'held_limit';
                },
                bill_clear_open: () => null,
                cashier_sign_out: () => null,
            },
        );
        await show();
        openMenu();
        await act(async () => {
            fireEvent.click(screen.getByRole('button', { name: 'Sign out' }));
        });
        await act(async () => {
            fireEvent.click(
                screen.getByRole('button', {
                    name: 'Hold the bill and sign out',
                }),
            );
        });
        expect(
            screen
                .getAllByRole('status')
                .map((node) => node.textContent)
                .join(' '),
        ).toContain('10 bills are held, the most this counter keeps.');
        expect(calls.some(([command]) => command === 'cashier_sign_out')).toBe(
            false,
        );

        await act(async () => {
            fireEvent.click(
                screen.getByRole('button', {
                    name: 'Clear the bill and sign out',
                }),
            );
        });
        expect(calls.map(([command]) => command)).toContain('bill_clear_open');
        expect(screen.getByText('Who’s at the counter?')).toBeTruthy();
    });

    it('signs straight out without an open bill', async () => {
        const calls = rust(
            { ...desk, session: online },
            { bill_open_lines: () => 0, cashier_sign_out: () => null },
        );
        await show();
        openMenu();
        await act(async () => {
            fireEvent.click(screen.getByRole('button', { name: 'Sign out' }));
        });
        expect(calls.map(([command]) => command)).toContain('cashier_sign_out');
        expect(screen.queryByText(/Hold it or clear it/)).toBeNull();
    });

    it('reports activity at most once in its interval', async () => {
        const calls = rust(
            { ...desk, session: online },
            { cashier_touch: () => online },
        );
        await show('en', 60_000);
        await act(async () => {
            fireEvent.keyDown(window, { key: 'a' });
            fireEvent.pointerDown(window);
            fireEvent.keyDown(window, { key: 'b' });
        });
        expect(
            calls.filter(([command]) => command === 'cashier_touch'),
        ).toHaveLength(1);
    });

    it('has a sentence for every refusal Rust sends', () => {
        const keys = [
            'pin_required',
            'failed',
            'locked',
            'locked_offline',
            'paused',
            'temporary_expired',
            'needs_online',
            'lease_expired',
            'clock_behind',
            'offline',
            'device_not_ready',
            'signed_in',
            'busy',
            'session_ended',
            'pin_too_long',
        ];
        const fallback = pinRefusalText({
            refused: 'server_error',
            minutes: null,
            field: null,
            message: null,
        }).text;
        for (const key of keys) {
            expect(
                pinRefusalText({
                    refused: key,
                    minutes: 3,
                    field: null,
                    message: null,
                }).text,
            ).not.toBe(fallback);
        }
    });
});
