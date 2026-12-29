import { UiTextProvider } from '@local-pos/ui';
import { invoke } from '@tauri-apps/api/core';
import { useEffect, useMemo, useState } from 'react';
import { CashierDesk } from './cashier';
import { DatabaseNotice } from './database';
import { DeviceSetup } from './device';
import { LOCALES, saveLocale, storedLocale, textFor } from './i18n';
import type { Locale } from './i18n';
import { log } from './log';
import { ItemLookup } from './lookup';
import { PrinterSettings } from './printer-settings';
import { AppUpdates } from './updates';

type AppInfo = { version: string };

/**
 * The counter's shell (A1a, ADR 0047), in the chosen language, with its
 * version. The PC signs up with a code from the back office and then pulls
 * its items (A2-1, `DeviceSetup`), and cashiers sign in with their PIN,
 * online or offline (A2-2, `CashierDesk`), and a signed-in cashier works
 * bills out on the local data (A4-1b, `SaleScreen`). The receipt printer can be chosen
 * and tested already (A1b-2). The encrypted local database opens at start
 * (A3-1); if it can't, that is said first. Items in the local data can be
 * found already (A3-2), and each search is timed.
 */
export function App({ storage = localStorage }: { storage?: Storage }) {
    const [locale, setLocale] = useState<Locale>(() => storedLocale(storage));
    const [info, setInfo] = useState<AppInfo | null>(null);
    const text = useMemo(() => textFor(locale), [locale]);
    const { t } = text;

    useEffect(() => {
        document.documentElement.lang = locale;
    }, [locale]);

    useEffect(() => {
        let current = true;

        invoke<AppInfo>('app_info')
            .then((answer) => current && setInfo(answer))
            .catch(
                () => void log('warn', 'The app could not read its version'),
            );

        return () => {
            current = false;
        };
    }, []);

    const choose = (next: Locale) => {
        setLocale(next);
        saveLocale(storage, next);
    };

    return (
        <UiTextProvider text={text}>
            {/* Printing shows only the bill's copy: the rest of the window is
                hidden on paper (A5-2), as the web counter hides its header. */}
            <main className="flex min-h-screen flex-col items-center justify-center gap-6 p-8 print:block print:min-h-0 print:p-0">
                <h1 className="text-2xl font-semibold print:hidden">
                    Local POS Counter
                </h1>
                <div className="contents print:hidden">
                    <DatabaseNotice />
                    <ItemLookup />
                    <DeviceSetup locale={locale} />
                </div>
                <CashierDesk locale={locale} />
                <div className="contents print:hidden">
                    <PrinterSettings />
                    <AppUpdates />
                </div>
                <div
                    role="group"
                    aria-label={t('Language')}
                    className="inline-flex items-center gap-1 rounded-lg bg-muted p-1 print:hidden"
                >
                    {(Object.keys(LOCALES) as Locale[]).map((code) => (
                        <button
                            key={code}
                            type="button"
                            lang={code}
                            aria-pressed={locale === code}
                            onClick={() => locale !== code && choose(code)}
                            className={
                                locale === code
                                    ? 'rounded-md bg-background px-3 py-1 text-sm font-medium text-foreground shadow-xs'
                                    : 'rounded-md px-3 py-1 text-sm text-muted-foreground hover:text-foreground'
                            }
                        >
                            {LOCALES[code]}
                        </button>
                    ))}
                </div>
                {info !== null && (
                    <p className="text-sm text-muted-foreground print:hidden">
                        {t('Version :version', { version: info.version })}
                    </p>
                )}
            </main>
        </UiTextProvider>
    );
}
