import { UiTextProvider } from '@local-pos/ui';
import { invoke } from '@tauri-apps/api/core';
import { useEffect, useMemo, useRef, useState } from 'react';
import { CashierDesk } from './cashier';
import { DatabaseNotice } from './database';
import { DeviceDetails, DeviceSetup, DeviceSummary } from './device';
import type { DeviceStatus } from './device';
import { LOCALES, saveLocale, storedLocale, textFor } from './i18n';
import type { Locale } from './i18n';
import { log } from './log';
import { ItemLookup } from './lookup';
import { PrinterSettings } from './printer-settings';
import { SetupButton, SetupPanel, SlotProvider } from './shell';
import { AppUpdates } from './updates';

type AppInfo = { version: string };

/**
 * The counter's shell (A1a, ADR 0047), in the chosen language, with its
 * version. The PC signs up with a code from the back office and then pulls
 * its items (A2-1, `DeviceSetup`), and cashiers sign in with their PIN,
 * online or offline (A2-2, `CashierDesk`), and a signed-in cashier works
 * bills out on the local data (A4-1b, `SaleScreen`). The encrypted local
 * database opens at start (A3-1); if it can't, that is said first.
 *
 * One screen (ADR 0047 §17): a top bar with where this is, the link in one
 * line, the language, the cashier and Setup; the work fills the rest and
 * the window never scrolls. Setup, a side panel, holds the PC's details,
 * the shop's details on the bill, the receipt printer (A1b-2), updates, the
 * item search check (A3-2) and the version.
 */
export function App({ storage = localStorage }: { storage?: Storage }) {
    const [locale, setLocale] = useState<Locale>(() => storedLocale(storage));
    const [info, setInfo] = useState<AppInfo | null>(null);
    const [device, setDevice] = useState<DeviceStatus | null>(null);
    const [setupOpen, setSetupOpen] = useState(false);
    const [cashierSlot, setCashierSlot] = useState<HTMLElement | null>(null);
    const [shopSlot, setShopSlot] = useState<HTMLElement | null>(null);
    const setupButton = useRef<HTMLButtonElement>(null);
    const text = useMemo(() => textFor(locale), [locale]);
    const { t } = text;
    const slots = useMemo(
        () => ({ cashier: cashierSlot, shop: shopSlot, setupOpen }),
        [cashierSlot, shopSlot, setupOpen],
    );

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

    // Focus goes back once the panel has gone: until then the bar is inert
    // and can't take it.
    const wasOpen = useRef(false);

    useEffect(() => {
        if (wasOpen.current && !setupOpen) {
            setupButton.current?.focus();
        }

        wasOpen.current = setupOpen;
    }, [setupOpen]);

    const closeSetup = () => setSetupOpen(false);

    const linked = device?.state === 'active' ? device : null;
    const where =
        linked === null || linked.counter === null
            ? null
            : linked.branch === null
              ? linked.counter
              : t(':counter, :branch', {
                    counter: linked.counter,
                    branch: linked.branch,
                });

    return (
        <UiTextProvider text={text}>
            <SlotProvider value={slots}>
                {/* Printing shows only the bill's copy: the rest of the window
                    is hidden on paper (A5-2), as the web counter hides its
                    header, and nothing holds the page to the window's height. */}
                <div className="flex h-screen flex-col overflow-hidden print:block print:h-auto print:overflow-visible">
                    <header
                        inert={setupOpen}
                        className="flex min-h-16 shrink-0 items-center gap-x-5 border-b border-border px-5 py-2 print:hidden"
                    >
                        <div className="flex shrink-0 flex-col leading-tight">
                            <h1 className="text-lg font-bold">
                                {where ?? 'Local POS Counter'}
                            </h1>
                            {linked?.name != null && (
                                <span className="text-xs text-muted-foreground">
                                    {linked.name}
                                </span>
                            )}
                        </div>
                        {/* Its words wrap in its own space: the bar stays one row. */}
                        <div
                            role="status"
                            className="flex min-w-0 flex-1 justify-end"
                        >
                            <DeviceSummary status={device} locale={locale} />
                        </div>
                        <div
                            role="group"
                            aria-label={t('Language')}
                            className="inline-flex shrink-0 items-center gap-1 rounded-lg bg-muted p-1"
                        >
                            {(Object.keys(LOCALES) as Locale[]).map((code) => (
                                <button
                                    key={code}
                                    type="button"
                                    lang={code}
                                    aria-pressed={locale === code}
                                    onClick={() =>
                                        locale !== code && choose(code)
                                    }
                                    className={
                                        locale === code
                                            ? 'h-9 rounded-md bg-background px-3 text-sm font-medium text-foreground shadow-xs'
                                            : 'h-9 rounded-md px-3 text-sm text-foreground hover:bg-background/60'
                                    }
                                >
                                    {LOCALES[code]}
                                </button>
                            ))}
                        </div>
                        <div ref={setCashierSlot} className="contents" />
                        <SetupButton
                            open={setupOpen}
                            onOpen={() => setSetupOpen(true)}
                            buttonRef={setupButton}
                        />
                    </header>
                    <main
                        inert={setupOpen}
                        className="flex min-h-0 flex-1 flex-col items-center gap-4 overflow-y-auto px-5 py-3 print:block print:overflow-visible print:p-0"
                    >
                        <div className="contents print:hidden">
                            <DatabaseNotice />
                            <DeviceSetup
                                locale={locale}
                                details={false}
                                onStatus={setDevice}
                            />
                        </div>
                        <CashierDesk locale={locale} />
                    </main>
                    <SetupPanel open={setupOpen} onClose={closeSetup}>
                        {linked !== null && (
                            <section className="space-y-2">
                                <h3 className="text-base font-semibold">
                                    {t('This PC')}
                                </h3>
                                <DeviceDetails
                                    status={linked}
                                    locale={locale}
                                />
                            </section>
                        )}
                        <div ref={setShopSlot} className="empty:hidden" />
                        <PrinterSettings />
                        <AppUpdates />
                        <ItemLookup />
                        {info !== null && (
                            <p className="text-sm text-muted-foreground">
                                {t('Version :version', {
                                    version: info.version,
                                })}
                            </p>
                        )}
                    </SetupPanel>
                </div>
            </SlotProvider>
        </UiTextProvider>
    );
}
