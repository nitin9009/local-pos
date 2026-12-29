import { tk, useUiText } from '@local-pos/ui';
import { invoke } from '@tauri-apps/api/core';
import { useCallback, useEffect, useId, useRef, useState } from 'react';
import type { FormEvent } from 'react';
import { SaleScreen } from './billing';
import { billQueue, heldRefusal } from './held';
import type { Locale } from './i18n';
import { log } from './log';
import { InSlot } from './shell';

/**
 * The cashiers (A2-2; ADR 0023): who's at the counter. A cashier picks
 * their name and types their PIN; Rust signs them in through the server
 * when it can be reached, else by the offline check kept from their last
 * online sign-in here (`cashier_sign_in`). A temporary PIN is changed
 * first, online only. The session ends after its idle time without a key
 * or a click, and after 12 hours. The PIN never leaves this form except to
 * Rust, and the field is cleared after every try.
 */

export type CashierRow = {
    membership_id: string;
    name: string;
    has_pin: boolean;
    offline_ready: boolean;
};

export type SessionView = {
    membership_id: string;
    name: string;
    online: boolean;
    must_change: boolean;
    permissions: string[];
    limits: Record<string, unknown> | null;
    idle_seconds: number;
};

export type Desk = {
    available: boolean;
    cashiers: CashierRow[];
    session: SessionView | null;
};

type Refusal = {
    refused: string;
    minutes: number | null;
    field: 'pin' | 'current_pin' | 'new_pin' | null;
    message: string | null;
};

const ASK_AGAIN_MS = 5000;
/** The screens report activity at most this often; Rust does the rest. */
const TOUCH_EVERY_MS = 10_000;

const field =
    'h-10 w-full rounded-md border border-input bg-background px-3 text-base outline-none focus-visible:ring-2 focus-visible:ring-ring aria-invalid:border-destructive';
const button =
    'inline-flex h-10 items-center justify-center rounded-md border border-border px-4 text-sm font-medium outline-none hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50';

function refusalOf(error: unknown): Refusal {
    if (typeof error === 'object' && error !== null && 'refused' in error) {
        const { refused, minutes, field, message } = error as {
            refused: unknown;
            minutes?: unknown;
            field?: unknown;
            message?: unknown;
        };

        return {
            refused: String(refused),
            minutes: typeof minutes === 'number' ? minutes : null,
            field:
                field === 'pin' ||
                field === 'current_pin' ||
                field === 'new_pin'
                    ? field
                    : null,
            message: typeof message === 'string' ? message : null,
        };
    }

    return {
        refused: 'server_error',
        minutes: null,
        field: null,
        message: null,
    };
}

/** The English sentence for a refusal: t() translates it where shown. */
export function pinRefusalText(refusal: Refusal): {
    text: string;
    minutes?: number;
} {
    const minutes = refusal.minutes ?? 1;

    switch (refusal.refused) {
        case 'pin_required':
            return { text: tk('Type the PIN.') };
        case 'failed':
            return {
                text: tk(
                    'PIN sign-in failed. Check your name and PIN, and try again.',
                ),
            };
        case 'locked':
            return {
                text: tk(
                    'Too many wrong PINs. Try again in :minutes minutes, or ask an Admin to unlock it.',
                ),
                minutes,
            };
        case 'locked_offline':
            return {
                text: tk(
                    'Locked: too many wrong PINs. Connect the counter to the internet, or ask another cashier to sign in.',
                ),
            };
        case 'paused':
            return {
                text: tk(
                    'Too many failed sign-ins on this counter. Try again in :minutes minutes.',
                ),
                minutes,
            };
        case 'temporary_expired':
            return {
                text: tk(
                    'Your temporary PIN has expired. Ask an Admin for a new one.',
                ),
            };
        case 'needs_online':
            return {
                text: tk(
                    'This needs the server. Sign in while the counter is online: without it, only cashiers who signed in here online in the last 7 days can sign in.',
                ),
            };
        case 'lease_expired':
            return {
                text: tk(
                    'This counter has been offline too long. Connect it to the internet so it can start bills again.',
                ),
            };
        case 'clock_behind':
            return {
                text: tk(
                    'This PC’s clock is behind. Set the right date and time, then connect it to the internet.',
                ),
            };
        case 'offline':
            return {
                text: tk(
                    'The server could not be reached. Check the internet connection and try again.',
                ),
            };
        case 'device_not_ready':
            return {
                text: tk(
                    'This counter isn’t approved, so nobody can sign in here.',
                ),
            };
        case 'signed_in':
            return {
                text: tk('Someone is signed in already. Sign them out first.'),
            };
        case 'busy':
            return { text: tk('A sign-in is already under way.') };
        case 'session_ended':
            return {
                text: tk(
                    'Your counter session has ended. Sign in with your PIN again.',
                ),
            };
        case 'pin_too_long':
            return { text: tk('A PIN is 6 to 8 digits.') };
        case 'pin_refused':
            // The server's own sentence: its English is a key here too.
            return { text: refusal.message ?? tk('A PIN is 6 to 8 digits.') };
        default:
            return {
                text: tk('The server couldn’t sign you in. Try again later.'),
            };
    }
}

function useRefusalText() {
    const { t } = useUiText();

    return (refusal: Refusal) => {
        const { text, minutes } = pinRefusalText(refusal);

        return t(text, minutes === undefined ? {} : { minutes });
    };
}

export function CashierDesk({
    askAgainMs = ASK_AGAIN_MS,
    touchEveryMs = TOUCH_EVERY_MS,
    locale = 'en',
}: {
    askAgainMs?: number;
    touchEveryMs?: number;
    locale?: Locale;
}) {
    const [desk, setDesk] = useState<Desk | null>(null);

    const ask = useCallback(
        () =>
            invoke<Desk>('cashier_desk')
                .then(setDesk)
                .catch(
                    () =>
                        void log(
                            'warn',
                            'The screens could not read who is at the counter',
                        ),
                ),
        [],
    );

    useEffect(() => {
        let current = true;
        let timer: ReturnType<typeof setTimeout> | undefined;

        const loop = () => {
            void ask().finally(() => {
                if (current) {
                    timer = setTimeout(loop, askAgainMs);
                }
            });
        };
        loop();

        return () => {
            current = false;
            clearTimeout(timer);
        };
    }, [ask, askAgainMs]);

    const signedIn = desk?.session !== null && desk?.session !== undefined;

    // A key or a click starts the idle time again.
    useEffect(() => {
        if (!signedIn) {
            return;
        }
        let last = 0;
        const touched = () => {
            const now = Date.now();
            if (now - last < touchEveryMs) {
                return;
            }
            last = now;
            invoke<SessionView | null>('cashier_touch')
                .then((session) => {
                    if (session === null) {
                        void ask();
                    }
                })
                .catch(() => undefined);
        };
        window.addEventListener('keydown', touched);
        window.addEventListener('pointerdown', touched);

        return () => {
            window.removeEventListener('keydown', touched);
            window.removeEventListener('pointerdown', touched);
        };
    }, [signedIn, touchEveryMs, ask]);

    if (desk === null || !desk.available) {
        return null;
    }

    if (desk.session !== null) {
        return (
            <SignedIn
                session={desk.session}
                locale={locale}
                onChanged={(session) => setDesk({ ...desk, session })}
                onSignedOut={() => setDesk({ ...desk, session: null })}
            />
        );
    }

    return (
        <SignIn
            cashiers={desk.cashiers}
            onSignedIn={(session) => setDesk({ ...desk, session })}
        />
    );
}

function SignIn({
    cashiers,
    onSignedIn,
}: {
    cashiers: CashierRow[];
    onSignedIn: (session: SessionView) => void;
}) {
    const { t } = useUiText();
    const id = useId();
    const [chosen, setChosen] = useState<CashierRow | null>(null);
    const [pin, setPin] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [message, setMessage] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const pinRef = useRef<HTMLInputElement>(null);
    const refusalText = useRefusalText();

    useEffect(() => {
        if (chosen !== null) {
            pinRef.current?.focus();
        }
    }, [chosen]);

    const submit = async (event: FormEvent) => {
        event.preventDefault();
        if (chosen === null) {
            return;
        }
        setBusy(true);
        setMessage(null);
        const typed = pin;
        setPin('');

        try {
            const session = await invoke<SessionView>('cashier_sign_in', {
                membershipId: chosen.membership_id,
                pin: typed,
            });
            setError(null);
            onSignedIn(session);
        } catch (failure) {
            const refusal = refusalOf(failure);
            const text = refusalText(refusal);
            if (refusal.field === 'pin') {
                setError(text);
            } else {
                setError(null);
                setMessage(text);
            }
            pinRef.current?.focus();
        } finally {
            setBusy(false);
        }
    };

    const listed = cashiers.filter((cashier) => cashier.has_pin);
    const withoutPin = cashiers.length - listed.length;

    return (
        <section
            aria-labelledby={`${id}-title`}
            className="mt-6 w-full max-w-md space-y-4 rounded-lg border border-border p-6"
        >
            <h2 id={`${id}-title`} className="text-2xl font-bold">
                {t('Who’s at the counter?')}
            </h2>
            {listed.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    {t(
                        'Nobody can sign in here yet. An Admin gives cashiers a counter role and a PIN on the People page.',
                    )}
                </p>
            ) : chosen === null ? (
                <ul className="space-y-2">
                    {listed.map((cashier) => (
                        <li key={cashier.membership_id}>
                            <button
                                type="button"
                                className={`${button} h-14 w-full justify-between text-base`}
                                onClick={() => {
                                    setChosen(cashier);
                                    setError(null);
                                    setMessage(null);
                                }}
                            >
                                <span>{cashier.name}</span>
                                {!cashier.offline_ready && (
                                    <span className="text-xs text-muted-foreground">
                                        {t('Online only')}
                                    </span>
                                )}
                            </button>
                        </li>
                    ))}
                </ul>
            ) : (
                <form
                    noValidate
                    className="space-y-3"
                    onSubmit={(event) => void submit(event)}
                >
                    <div className="space-y-1">
                        <label
                            htmlFor={`${id}-pin`}
                            className="text-sm font-medium"
                        >
                            {t('PIN for :name', { name: chosen.name })}
                        </label>
                        <input
                            ref={pinRef}
                            id={`${id}-pin`}
                            name="pin"
                            type="password"
                            inputMode="numeric"
                            autoComplete="off"
                            spellCheck={false}
                            maxLength={16}
                            className={`${field} font-mono tracking-widest`}
                            value={pin}
                            aria-invalid={error !== null}
                            aria-describedby={
                                error === null ? undefined : `${id}-pin-error`
                            }
                            onChange={(event) => setPin(event.target.value)}
                        />
                        {error !== null && (
                            <p
                                id={`${id}-pin-error`}
                                className="text-sm text-destructive"
                            >
                                {error}
                            </p>
                        )}
                    </div>
                    <div className="flex gap-2">
                        <button
                            type="submit"
                            className={button}
                            disabled={busy}
                        >
                            {busy ? t('Signing in…') : t('Sign in')}
                        </button>
                        <button
                            type="button"
                            className={button}
                            onClick={() => {
                                setChosen(null);
                                setPin('');
                                setError(null);
                                setMessage(null);
                            }}
                        >
                            {t('Back')}
                        </button>
                    </div>
                </form>
            )}
            {withoutPin > 0 && chosen === null && (
                <p className="text-sm text-muted-foreground">
                    {t(
                        'Cashiers without a PIN aren’t listed. An Admin sets one on the People page.',
                    )}
                </p>
            )}
            <p role="status" className="text-sm empty:hidden">
                {message}
            </p>
        </section>
    );
}

function SignedIn({
    session,
    locale,
    onChanged,
    onSignedOut,
}: {
    session: SessionView;
    locale: Locale;
    onChanged: (session: SessionView) => void;
    onSignedOut: () => void;
}) {
    const { t, tc } = useUiText();
    const id = useId();
    const [changing, setChanging] = useState(false);
    // Lines on the open bill: signing out asks to hold or clear it (A4-2).
    const [asking, setAsking] = useState<number | null>(null);
    const [refusal, setRefusal] = useState<string | null>(null);
    const [menu, setMenu] = useState(false);
    const menuButton = useRef<HTMLButtonElement>(null);
    const menuBox = useRef<HTMLDivElement>(null);

    // A click anywhere else closes the menu (not while it asks about the bill).
    useEffect(() => {
        if (!menu || asking !== null) {
            return;
        }
        const away = (event: PointerEvent) => {
            if (!menuBox.current?.contains(event.target as Node)) {
                setMenu(false);
            }
        };
        document.addEventListener('pointerdown', away);

        return () => document.removeEventListener('pointerdown', away);
    }, [menu, asking]);

    // Esc closes the menu and goes back to its button.
    useEffect(() => {
        if (!menu && asking === null) {
            return;
        }
        const onKey = (event: KeyboardEvent) => {
            if (event.key === 'Escape') {
                event.stopPropagation();
                setMenu(false);
                setAsking(null);
                setRefusal(null);
                menuButton.current?.focus();
            }
        };
        window.addEventListener('keydown', onKey, true);

        return () => window.removeEventListener('keydown', onKey, true);
    }, [menu, asking]);

    const endSession = () => {
        invoke('cashier_sign_out')
            .then(onSignedOut)
            .catch(
                () =>
                    void log(
                        'warn',
                        'The screens could not sign the cashier out',
                    ),
            );
    };

    // After any keep still on its way, so the bill asked about is the latest.
    const signOut = () => {
        billQueue
            .run(() => invoke<number>('bill_open_lines'))
            .then(
                (lines) => (lines > 0 ? setAsking(lines) : endSession()),
                endSession,
            );
    };

    const holdAndSignOut = () => {
        billQueue
            .run(() => invoke('bill_hold_open'))
            .then(endSession, (error: unknown) =>
                setRefusal(heldRefusal(error, t, tc)),
            );
    };

    const clearAndSignOut = () => {
        billQueue
            .run(() => invoke('bill_clear_open'))
            .then(endSession, (error: unknown) =>
                setRefusal(heldRefusal(error, t, tc)),
            );
    };

    const asks = asking !== null && (
        <section
            aria-labelledby={`${id}-asking`}
            className="space-y-2 rounded-md border border-border p-3"
        >
            <h3 id={`${id}-asking`} className="text-sm font-medium">
                {tc(
                    'The open bill has :count line. Hold it or clear it before signing out?|The open bill has :count lines. Hold it or clear it before signing out?',
                    asking,
                )}
            </h3>
            {refusal !== null && (
                <p role="status" className="text-sm">
                    {refusal}
                </p>
            )}
            <div className="flex flex-col gap-2">
                <button
                    type="button"
                    autoFocus
                    className={button}
                    onClick={holdAndSignOut}
                >
                    {t('Hold the bill and sign out')}
                </button>
                <button
                    type="button"
                    className={button}
                    onClick={clearAndSignOut}
                >
                    {t('Clear the bill and sign out')}
                </button>
                <button
                    type="button"
                    className={button}
                    onClick={() => {
                        setAsking(null);
                        setRefusal(null);
                        setMenu(false);
                    }}
                >
                    {t('Stay signed in')}
                </button>
            </div>
        </section>
    );
    // #205: how the cashier signed in, not whether the PC is online now.
    const how = session.online
        ? t('Signed in online')
        : t('Signed in offline: checked on this PC');

    return (
        <>
            {/* In the top bar: who is signed in, and their menu. */}
            <InSlot slot="cashier">
                <div ref={menuBox} className="relative shrink-0 print:hidden">
                    <button
                        ref={menuButton}
                        type="button"
                        aria-expanded={menu}
                        aria-controls={`${id}-menu`}
                        className={`${button} h-auto min-h-11 flex-col items-start gap-0 py-1 leading-tight`}
                        onClick={() => setMenu((open) => !open)}
                    >
                        <span className="font-semibold">{session.name}</span>{' '}
                        <span className="text-xs font-normal text-muted-foreground">
                            {how}
                        </span>
                    </button>
                    <section
                        id={`${id}-menu`}
                        hidden={!menu && asking === null}
                        aria-labelledby={`${id}-title`}
                        className="absolute top-full right-0 z-30 mt-2 w-80 space-y-3 rounded-md border border-border bg-popover p-4 text-popover-foreground shadow-lg"
                    >
                        <h2
                            id={`${id}-title`}
                            className="text-base font-medium"
                        >
                            {t('Signed in: :name', { name: session.name })}
                        </h2>
                        <p className="text-sm">{how}</p>
                        {asks || (
                            <div className="flex flex-col gap-2">
                                {session.online && !session.must_change && (
                                    <button
                                        type="button"
                                        className={button}
                                        onClick={() => {
                                            setMenu(false);
                                            setChanging(true);
                                        }}
                                    >
                                        {t('Change my PIN')}
                                    </button>
                                )}
                                <button
                                    type="button"
                                    className={button}
                                    onClick={signOut}
                                >
                                    {t('Sign out')}
                                </button>
                            </div>
                        )}
                    </section>
                </div>
            </InSlot>
            {(session.must_change || changing) && (
                <section
                    aria-labelledby={`${id}-pin`}
                    className="w-full max-w-md space-y-3 rounded-md border border-border p-4 print:hidden"
                >
                    <h2 id={`${id}-pin`} className="text-base font-medium">
                        {t('Change my PIN')}
                    </h2>
                    <ChangePin
                        required={session.must_change}
                        onDone={(next) => {
                            setChanging(false);
                            onChanged(next);
                        }}
                        onCancel={
                            session.must_change
                                ? undefined
                                : () => setChanging(false)
                        }
                    />
                </section>
            )}
            {/* Billing only once a temporary PIN is changed; each cashier their own screen and limits. */}
            {!session.must_change && !changing && (
                <SaleScreen key={session.membership_id} locale={locale} />
            )}
        </>
    );
}

type PinErrors = { current_pin?: string; new_pin?: string; again?: string };

function ChangePin({
    required,
    onDone,
    onCancel,
}: {
    required: boolean;
    onDone: (session: SessionView) => void;
    onCancel?: () => void;
}) {
    const { t } = useUiText();
    const id = useId();
    const [current, setCurrent] = useState('');
    const [next, setNext] = useState('');
    const [again, setAgain] = useState('');
    const [errors, setErrors] = useState<PinErrors>({});
    const [message, setMessage] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const refs = {
        current_pin: useRef<HTMLInputElement>(null),
        new_pin: useRef<HTMLInputElement>(null),
        again: useRef<HTMLInputElement>(null),
    };
    const refusalText = useRefusalText();

    useEffect(() => {
        refs.current_pin.current?.focus();
        // Focus once, when the form opens.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const submit = async (event: FormEvent) => {
        event.preventDefault();
        setMessage(null);
        if (next !== again) {
            setErrors({ again: t('The two new PINs aren’t the same.') });
            setAgain('');
            refs.again.current?.focus();
            return;
        }
        setBusy(true);
        const [typedCurrent, typedNext] = [current, next];
        setCurrent('');
        setNext('');
        setAgain('');

        try {
            const session = await invoke<SessionView>('cashier_change_pin', {
                currentPin: typedCurrent,
                newPin: typedNext,
            });
            setErrors({});
            onDone(session);
        } catch (failure) {
            const refusal = refusalOf(failure);
            const text = refusalText(refusal);
            if (
                refusal.field === 'current_pin' ||
                refusal.field === 'new_pin'
            ) {
                setErrors({ [refusal.field]: text });
                refs[refusal.field].current?.focus();
            } else {
                setErrors({});
                setMessage(text);
            }
        } finally {
            setBusy(false);
        }
    };

    const input = (
        key: keyof PinErrors,
        label: string,
        value: string,
        set: (value: string) => void,
    ) => (
        <div className="space-y-1">
            <label htmlFor={`${id}-${key}`} className="text-sm font-medium">
                {label}
            </label>
            <input
                ref={refs[key]}
                id={`${id}-${key}`}
                name={key}
                type="password"
                inputMode="numeric"
                autoComplete="off"
                spellCheck={false}
                maxLength={16}
                className={`${field} font-mono tracking-widest`}
                value={value}
                aria-invalid={errors[key] !== undefined}
                aria-describedby={
                    errors[key] === undefined ? undefined : `${id}-${key}-error`
                }
                onChange={(event) => set(event.target.value)}
            />
            {errors[key] !== undefined && (
                <p
                    id={`${id}-${key}-error`}
                    className="text-sm text-destructive"
                >
                    {errors[key]}
                </p>
            )}
        </div>
    );

    return (
        <form
            noValidate
            className="space-y-3"
            onSubmit={(event) => void submit(event)}
        >
            {required && (
                <p className="text-sm">
                    {t('Change your temporary PIN first.')}
                </p>
            )}
            {input('current_pin', t('Current PIN'), current, setCurrent)}
            {input('new_pin', t('New PIN'), next, setNext)}
            {input('again', t('New PIN again'), again, setAgain)}
            <p className="text-sm text-muted-foreground">
                {t('A PIN is 6 to 8 digits.')}
            </p>
            <div className="flex gap-2">
                <button type="submit" className={button} disabled={busy}>
                    {busy ? t('Changing…') : t('Change PIN')}
                </button>
                {onCancel !== undefined && (
                    <button type="button" className={button} onClick={onCancel}>
                        {t('Cancel')}
                    </button>
                )}
            </div>
            <p role="status" className="text-sm empty:hidden">
                {message}
            </p>
        </form>
    );
}
