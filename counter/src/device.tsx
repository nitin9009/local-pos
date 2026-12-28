import { tk, useUiText } from '@local-pos/ui';
import { invoke } from '@tauri-apps/api/core';
import { useEffect, useId, useRef, useState } from 'react';
import type { FormEvent } from 'react';
import { formatDateTime } from '../../server/resources/js/lib/dates';
import type { Locale } from './i18n';
import { log } from './log';

/**
 * The device (A2-1; ADR 0022): sign-up with a code from the back office,
 * the wait for approval with the key code to compare, and then the
 * counter's link to the server. Rust does the work (`device_status`,
 * `device_sign_up`) and runs the loop; this asks for the state every two
 * seconds and shows it.
 */

export type DeviceState =
    | 'no_database'
    | 'not_signed_up'
    | 'pending'
    | 'active'
    | 'rejected'
    | 'revoked'
    | 'tenant_inactive';

export type DeviceStatus = {
    state: DeviceState;
    name: string | null;
    fingerprint: string | null;
    key_home: 'tpm' | 'software' | null;
    branch: string | null;
    counter: string | null;
    lease: 'none' | 'valid' | 'expired' | 'clock_behind';
    offline_until: string | null;
    last_pull_at: string | null;
    problem: 'offline' | 'refused' | 'pull_refused' | null;
};

type Refusal = { refused: string; field: 'code' | 'name' | null };

const ASK_AGAIN_MS = 2000;

const field =
    'h-10 w-full rounded-md border border-input bg-background px-3 text-base outline-none focus-visible:ring-2 focus-visible:ring-ring aria-invalid:border-destructive';
const button =
    'inline-flex h-10 items-center justify-center rounded-md border border-border px-4 text-sm font-medium outline-none hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50';

function refusalOf(error: unknown): Refusal {
    if (typeof error === 'object' && error !== null && 'refused' in error) {
        const { refused, field } = error as {
            refused: unknown;
            field?: unknown;
        };

        return {
            refused: String(refused),
            field: field === 'code' || field === 'name' ? field : null,
        };
    }

    return { refused: 'server_error', field: null };
}

export function signUpRefusalText(key: string): string {
    switch (key) {
        case 'code_required':
            return tk('Type the sign-up code.');
        case 'code_refused':
            return tk(
                'The sign-up code is wrong, used or expired. Ask for a new one.',
            );
        case 'name_required':
            return tk('Type a name for this PC.');
        case 'name_too_long':
        case 'name_refused':
            return tk('Use up to 100 characters for the name.');
        case 'offline':
            return tk(
                'The server could not be reached. Check the internet connection and try again.',
            );
        case 'too_many':
            return tk('Too many tries. Wait a minute and try again.');
        case 'already_signed_up':
            return tk('This PC is already signed up.');
        case 'busy':
            return tk('A sign-up is already under way.');
        case 'key_not_made':
            return tk(
                'This PC couldn’t make its key. Close the app and open it again; if it happens again, ask your administrator.',
            );
        case 'database_not_ready':
        case 'database_error':
            return tk(
                'This counter’s saved data isn’t open, so it can’t sign up.',
            );
        default:
            return tk('The server couldn’t sign this PC up. Try again later.');
    }
}

export function DeviceSetup({
    locale,
    askAgainMs = ASK_AGAIN_MS,
}: {
    locale: Locale;
    askAgainMs?: number;
}) {
    const { t } = useUiText();
    const [status, setStatus] = useState<DeviceStatus | null>(null);

    useEffect(() => {
        let current = true;
        let timer: ReturnType<typeof setTimeout> | undefined;

        const ask = () => {
            invoke<DeviceStatus>('device_status')
                .then((answer) => current && setStatus(answer))
                .catch(
                    () =>
                        void log(
                            'warn',
                            'The screens could not read the device state',
                        ),
                )
                .finally(() => {
                    if (current) {
                        timer = setTimeout(ask, askAgainMs);
                    }
                });
        };
        ask();

        return () => {
            current = false;
            clearTimeout(timer);
        };
    }, [askAgainMs]);

    if (status === null || status.state === 'no_database') {
        return null;
    }

    switch (status.state) {
        case 'not_signed_up':
            return <SignUp onDone={setStatus} />;
        case 'rejected':
        case 'revoked':
            return (
                <div className="w-full max-w-md space-y-4">
                    <div
                        role="status"
                        className="space-y-2 rounded-lg border border-destructive p-4"
                    >
                        <p className="font-semibold">
                            {status.state === 'revoked'
                                ? t('This PC was revoked in the back office.')
                                : t('This PC’s sign-up was rejected.')}
                        </p>
                        <p>
                            {t(
                                'Its items, cashiers and settings were removed from this PC. To use it as a counter again, sign it up with a new code.',
                            )}
                        </p>
                    </div>
                    <SignUp onDone={setStatus} />
                </div>
            );
        case 'pending':
            return <Pending status={status} />;
        case 'tenant_inactive':
            return (
                <div
                    role="status"
                    className="max-w-prose rounded-lg border border-destructive p-4"
                >
                    <p>
                        {t(
                            'This business isn’t active, so this counter can’t reach its data. Ask your administrator.',
                        )}
                    </p>
                </div>
            );
        default:
            return <Linked status={status} locale={locale} />;
    }
}

function SignUp({ onDone }: { onDone: (status: DeviceStatus) => void }) {
    const { t } = useUiText();
    const id = useId();
    const [code, setCode] = useState('');
    const [name, setName] = useState('');
    const [errors, setErrors] = useState<{ code?: string; name?: string }>({});
    const [message, setMessage] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const codeRef = useRef<HTMLInputElement>(null);
    const nameRef = useRef<HTMLInputElement>(null);

    const submit = async (event: FormEvent) => {
        event.preventDefault();
        setBusy(true);
        setMessage(null);

        try {
            const answer = await invoke<DeviceStatus>('device_sign_up', {
                code,
                name,
            });
            setErrors({});
            onDone(answer);
        } catch (error) {
            const refusal = refusalOf(error);
            const text = t(signUpRefusalText(refusal.refused));
            if (refusal.field !== null) {
                setErrors({ [refusal.field]: text });
                (refusal.field === 'code' ? codeRef : nameRef).current?.focus();
            } else {
                setErrors({});
                setMessage(text);
            }
        } finally {
            setBusy(false);
        }
    };

    const described = (key: 'code' | 'name', hint?: string) =>
        [hint, errors[key] === undefined ? undefined : `${id}-${key}-error`]
            .filter(Boolean)
            .join(' ') || undefined;

    return (
        <section
            aria-labelledby={`${id}-title`}
            className="w-full max-w-md space-y-3 rounded-md border border-border p-4"
        >
            <h2 id={`${id}-title`} className="text-base font-medium">
                {t('Sign up this PC as a counter')}
            </h2>
            <p className="text-sm text-muted-foreground">
                {t(
                    'Someone who manages devices makes a sign-up code on the Devices page in the back office.',
                )}
            </p>
            <form
                noValidate
                className="space-y-3"
                onSubmit={(event) => void submit(event)}
            >
                <div className="space-y-1">
                    <label
                        htmlFor={`${id}-code`}
                        className="text-sm font-medium"
                    >
                        {t('Sign-up code')}
                    </label>
                    <input
                        ref={codeRef}
                        id={`${id}-code`}
                        name="code"
                        className={`${field} font-mono uppercase`}
                        value={code}
                        autoComplete="off"
                        spellCheck={false}
                        maxLength={20}
                        aria-invalid={errors.code !== undefined}
                        aria-describedby={described('code')}
                        onChange={(event) => setCode(event.target.value)}
                    />
                    {errors.code !== undefined && (
                        <p
                            id={`${id}-code-error`}
                            className="text-sm text-destructive"
                        >
                            {errors.code}
                        </p>
                    )}
                </div>
                <div className="space-y-1">
                    <label
                        htmlFor={`${id}-name`}
                        className="text-sm font-medium"
                    >
                        {t('Name for this PC')}
                    </label>
                    <input
                        ref={nameRef}
                        id={`${id}-name`}
                        name="name"
                        className={field}
                        value={name}
                        maxLength={100}
                        aria-invalid={errors.name !== undefined}
                        aria-describedby={described('name', `${id}-name-hint`)}
                        onChange={(event) => setName(event.target.value)}
                    />
                    <p
                        id={`${id}-name-hint`}
                        className="text-sm text-muted-foreground"
                    >
                        {t(
                            'The back office shows this name, such as “Front counter PC”.',
                        )}
                    </p>
                    {errors.name !== undefined && (
                        <p
                            id={`${id}-name-error`}
                            className="text-sm text-destructive"
                        >
                            {errors.name}
                        </p>
                    )}
                </div>
                <button type="submit" className={button} disabled={busy}>
                    {busy ? t('Signing up…') : t('Sign up')}
                </button>
            </form>
            <p role="status" className="text-sm empty:hidden">
                {message}
            </p>
        </section>
    );
}

function KeyHome({ home }: { home: DeviceStatus['key_home'] }) {
    const { t } = useUiText();

    return home === 'software' ? (
        <p className="text-sm">{t('Key kept in software (no TPM)')}</p>
    ) : null;
}

function Pending({ status }: { status: DeviceStatus }) {
    const { t } = useUiText();

    return (
        <section
            role="status"
            className="w-full max-w-md space-y-3 rounded-md border border-border p-4"
        >
            <h2 className="text-base font-medium">
                {t('Waiting for approval')}
            </h2>
            <p>
                {t(
                    'On the Devices page in the back office, approve “:name” only if its key code is the same as this one:',
                    { name: status.name ?? '' },
                )}
            </p>
            <p className="font-mono text-2xl tracking-wider">
                <span className="sr-only">{t('Key code')}: </span>
                {status.fingerprint}
            </p>
            <KeyHome home={status.key_home} />
            <p className="text-sm text-muted-foreground">
                {t('This screen moves on by itself once the PC is approved.')}
            </p>
        </section>
    );
}

function Linked({ status, locale }: { status: DeviceStatus; locale: Locale }) {
    const { t } = useUiText();
    const place = [status.name, status.branch, status.counter]
        .filter((part): part is string => part !== null && part !== '')
        .join(' · ');

    const lease = (() => {
        switch (status.lease) {
            case 'expired':
                return t(
                    'This counter has been offline too long. Connect it to the internet so it can start bills again.',
                );
            case 'clock_behind':
                return t(
                    'This PC’s clock is behind. Set the right date and time, then connect it to the internet.',
                );
            case 'valid':
                return t('Works offline until :when.', {
                    when: formatDateTime(status.offline_until, locale),
                });
            default:
                return null;
        }
    })();

    const problem = (() => {
        switch (status.problem) {
            case 'offline':
                return t(
                    'The server can’t be reached. Items may be out of date until it can.',
                );
            case 'refused':
            case 'pull_refused':
                return t(
                    'The last update from the server couldn’t be used. It will be tried again.',
                );
            default:
                return null;
        }
    })();

    const warn = status.lease === 'expired' || status.lease === 'clock_behind';

    return (
        <section
            role="status"
            className={`w-full max-w-md space-y-1 rounded-md border p-4 text-sm ${warn ? 'border-destructive' : 'border-border'}`}
        >
            <p className="font-medium">{place}</p>
            <p>
                {status.last_pull_at === null
                    ? t('Getting items from the server…')
                    : t('Items updated :when.', {
                          when: formatDateTime(status.last_pull_at, locale),
                      })}
            </p>
            {problem !== null && <p>{problem}</p>}
            {lease !== null && <p>{lease}</p>}
            <KeyHome home={status.key_home} />
        </section>
    );
}
