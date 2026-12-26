import { useUiText } from '@local-pos/ui';
import { invoke } from '@tauri-apps/api/core';
import { useEffect, useState } from 'react';
import { log } from './log';

/**
 * The encrypted local database's state (A3-1, ADR 0047 §7), from Rust's
 * `database_status`. Rust opens it on its own thread; while it is opening
 * this asks again every half second.
 *
 * If its key couldn't be unwrapped (Windows reinstalled, the TPM reset),
 * Rust has moved the files aside, deleted nothing and opened nothing else.
 * This says so plainly, with the ending the kept files share.
 */
export type DatabaseStatus =
    | { state: 'opening' }
    | { state: 'ready' }
    | { state: 'unopened'; reason: string; kept_as: string }
    | { state: 'failed'; reason: string };

const ASK_AGAIN_MS = 500;

export function DatabaseNotice({ askAgainMs = ASK_AGAIN_MS }) {
    const { t } = useUiText();
    const [status, setStatus] = useState<DatabaseStatus>({ state: 'opening' });

    useEffect(() => {
        let current = true;
        let timer: ReturnType<typeof setTimeout> | undefined;

        const ask = () => {
            invoke<DatabaseStatus>('database_status')
                .then((answer) => {
                    if (!current) {
                        return;
                    }
                    setStatus(answer);
                    if (answer.state === 'opening') {
                        timer = setTimeout(ask, askAgainMs);
                    }
                })
                .catch(() => {
                    void log(
                        'warn',
                        'The screens could not read the database state',
                    );
                });
        };
        ask();

        return () => {
            current = false;
            clearTimeout(timer);
        };
    }, [askAgainMs]);

    if (status.state === 'unopened') {
        return (
            <div
                role="status"
                className="max-w-prose space-y-2 rounded-lg border border-destructive p-4"
            >
                <p className="font-semibold">
                    {t('This counter’s saved data couldn’t be unlocked.')}
                </p>
                <p>
                    {t(
                        'This happens after Windows is reinstalled or the PC’s security chip is reset. Nothing was deleted: the files were kept in the app’s data folder, ending in :ending.',
                        { ending: status.kept_as },
                    )}
                </p>
                <p>
                    {t(
                        'Bills already sent to the server are safe. Ask your administrator before you use this counter again.',
                    )}
                </p>
            </div>
        );
    }

    if (status.state === 'failed') {
        return (
            <div
                role="status"
                className="max-w-prose space-y-2 rounded-lg border border-destructive p-4"
            >
                <p className="font-semibold">
                    {t('This counter’s saved data couldn’t be opened.')}
                </p>
                <p>
                    {t(
                        'Nothing was deleted. Close the app and open it again. If this happens again, ask your administrator.',
                    )}
                </p>
            </div>
        );
    }

    return null;
}
