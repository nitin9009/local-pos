import { tk, useUiText } from '@local-pos/ui';
import { invoke } from '@tauri-apps/api/core';
import { useId, useState } from 'react';
import { billsWaiting } from './printer';

/**
 * Signed updates (A1c, ADR 0047 §10), through the app's own two commands.
 * Rust asks the host which version is current, and installs only an
 * installer signed by our update key for the version announced. Installing
 * closes the app, runs the installer with a progress bar and opens the new
 * version.
 *
 * Before "Install and restart" it says how many bills saved here haven't
 * reached the server yet (A5-2): they stay saved through the update, and
 * the cashier knows before the app closes.
 */

type Found = { current: string; available: string | null };

function keyOf(error: unknown): string {
    return typeof error === 'object' && error !== null && 'refused' in error
        ? String((error as { refused: unknown }).refused)
        : 'unreachable';
}

export function updateRefusalText(key: string): string {
    switch (key) {
        case 'nothing_to_install':
            return tk('Check for updates first.');
        case 'not_installed':
            return tk(
                'The update wasn’t installed: its download failed or its signature didn’t match. This version keeps running.',
            );
        case 'not_in_front':
            return tk(
                'Nothing was installed: the counter’s window wasn’t in front.',
            );
        default:
            return tk(
                'The update server couldn’t be reached. Check the internet connection and try again.',
            );
    }
}

export function AppUpdates() {
    const { t, tc } = useUiText();
    const id = useId();
    const [found, setFound] = useState<Found | null>(null);
    // Saved bills not yet on the server, read when an update is found.
    const [waiting, setWaiting] = useState(0);
    const [message, setMessage] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);

    const check = async () => {
        setBusy(true);
        setMessage(null);

        try {
            const answer = await invoke<Found>('check_update');
            setFound(answer);
            setWaiting(
                answer.available === null
                    ? 0
                    : await billsWaiting().catch(() => 0),
            );
            setMessage(
                answer.available === null
                    ? t('This is the latest version (:version).', {
                          version: answer.current,
                      })
                    : t('Version :version is available.', {
                          version: answer.available,
                      }),
            );
        } catch (error) {
            setFound(null);
            setMessage(t(updateRefusalText(keyOf(error))));
        } finally {
            setBusy(false);
        }
    };

    const install = async () => {
        setBusy(true);
        setMessage(t('Downloading and checking the update…'));

        try {
            // On success the app closes here and the installer takes over.
            await invoke('install_update');
        } catch (error) {
            setFound(null);
            setMessage(t(updateRefusalText(keyOf(error))));
        } finally {
            setBusy(false);
        }
    };

    const available = found?.available ?? null;

    return (
        <section
            aria-labelledby={`${id}-title`}
            className="w-full max-w-md space-y-3 rounded-md border border-border p-4"
        >
            <h2 id={`${id}-title`} className="text-base font-medium">
                {t('App updates')}
            </h2>
            <div className="flex flex-wrap gap-2">
                <button
                    type="button"
                    className="inline-flex h-10 items-center justify-center rounded-md border border-border px-4 text-sm font-medium outline-none hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50"
                    disabled={busy}
                    onClick={() => void check()}
                >
                    {t('Check for updates')}
                </button>
                {available !== null && (
                    <button
                        type="button"
                        className="inline-flex h-10 items-center justify-center rounded-md bg-primary px-4 text-sm font-medium text-primary-foreground outline-none hover:bg-primary/90 focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50"
                        disabled={busy}
                        aria-describedby={`${id}-install-note`}
                        onClick={() => void install()}
                    >
                        {t('Install and restart')}
                    </button>
                )}
            </div>
            {available !== null && (
                <p
                    id={`${id}-install-note`}
                    className="text-sm text-muted-foreground"
                >
                    {t('The app closes, installs the update and opens again.')}
                </p>
            )}
            {available !== null && waiting > 0 && (
                <p className="text-sm font-medium">
                    {tc(
                        ':count bill saved on this PC hasn’t reached the server yet. It stays saved through the update.|:count bills saved on this PC haven’t reached the server yet. They stay saved through the update.',
                        waiting,
                    )}
                </p>
            )}
            <p role="status" className="text-sm">
                {message}
            </p>
        </section>
    );
}
