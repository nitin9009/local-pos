import { Head, Link, usePage } from '@inertiajs/react';
import {
    BillingScreen,
    EmptyState,
    isKeptBill,
    isKeptReturn,
    ReturnScreen,
    ShiftGate,
    UiTextProvider,
} from '@local-pos/ui';
import type {
    BillKeeper,
    CounterCustomer,
    CounterLookup,
    CustomerLookup,
    ExchangeSaveAnswer,
    ExchangeSaveRequest,
    ExchangeTools,
    PreviewAnswer,
    PreviewRequest,
    RecordReprint,
    ReturnBill,
    ReturnBillLookup,
    ReturnKeeper,
    ReturnPreviewAnswer,
    ReturnPreviewRequest,
    ReturnSaveAnswer,
    ReturnSaveRequest,
    SaveAnswer,
    SaveRequest,
    SavedCreditNote,
    SavedInvoice,
    ClosedShift,
    ShiftAnswer,
    ShiftCountRequest,
    ShiftReportData,
    ShiftTools,
    Till,
    TillShift,
} from '@local-pos/ui';
import { ArrowLeft, LogOut, MonitorSmartphone } from 'lucide-react';
import { useCallback, useMemo, useState } from 'react';
import { formatCalendarDate, formatDateTime, formatTime } from '@/lib/dates';
import { useTrans } from '@/lib/i18n';
import { jsonCall } from '@/lib/json';
import { dashboard, logout } from '@/routes';

import {
    customers as customersRoute,
    items as itemsRoute,
    preview as previewRoute,
    show,
    upiQr as upiQrRoute,
} from '@/routes/counter';
import { store as clearedBillRoute } from '@/routes/counter/cleared-bills';
import { store as copyRoute } from '@/routes/counter/copies';
import { store as saveRoute } from '@/routes/counter/invoices';
import {
    bill as returnBillRoute,
    customer as returnCustomerRoute,
    exchange as returnExchangeRoute,
    preview as returnPreviewRoute,
    store as returnSaveRoute,
} from '@/routes/counter/returns';
import {
    approve as approveRoute,
    cash as cashRoute,
    close as closeRoute,
    open as openRoute,
    state as stateRoute,
    takeOver as takeOverRoute,
} from '@/routes/counter/shifts';
import {
    pay as payRoute,
    report as reportRoute,
    undo as undoRoute,
} from '@/routes/shifts';

type CounterChoice = {
    id: string;
    name: string;
    branch: string;
    company: string;
};

const linkStyle =
    'inline-flex h-9 items-center gap-2 rounded-md border border-border px-3 text-sm hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none';

/**
 * The web counter (ADR 0035, W1): full screen, without the back office's
 * sidebar. With one web counter it opens straight away; with several the
 * user chooses; with none it says how to get one.
 */
export default function CounterPage({
    counters,
    till,
    backOffice,
    profileLink,
}: {
    counters: CounterChoice[];
    till: Till | null;
    backOffice: boolean;
    /** The company's business profile in Settings, for those who may change it. */
    profileLink: string | null;
}) {
    const { t, tc, locale } = useTrans();
    const text = useMemo(() => ({ t, tc }), [t, tc]);
    const userId = usePage().props.auth.user?.id ?? '';
    // The open bill, kept in this tab while the session lasts (W2a): a
    // reload after the session expires finds it again. Per user and counter.
    const keeper = useMemo((): BillKeeper | undefined => {
        if (till === null) {
            return undefined;
        }

        const key = `local-pos.counter-bill.${userId}.${till.id}`;

        return {
            load: () => {
                try {
                    const found: unknown = JSON.parse(
                        window.sessionStorage.getItem(key) ?? 'null',
                    );

                    return isKeptBill(found) ? found : null;
                } catch {
                    return null;
                }
            },
            keep: (bill) => {
                try {
                    window.sessionStorage.setItem(key, JSON.stringify(bill));
                } catch {
                    // Storage full or switched off: the bill just isn't kept.
                }
            },
            clear: () => window.sessionStorage.removeItem(key),
        };
    }, [till, userId]);

    const lookup = useCallback(
        async (search: string): Promise<CounterLookup> => {
            const answer = await jsonCall<CounterLookup>(
                itemsRoute.url({
                    query: { counter: till?.id ?? '', q: search },
                }),
            );

            return answer.data;
        },
        [till?.id],
    );

    const preview = useCallback(
        async (request: PreviewRequest): Promise<PreviewAnswer> => {
            const answer = await jsonCall<{
                seq?: number;
                bill?: PreviewAnswer['bill'];
                errors?: Record<string, string | string[]>;
            }>(previewRoute.url(), {
                method: 'POST',
                body: { counter_id: till?.id, ...request },
                accept: [422],
            });
            const errors =
                answer.data.errors === undefined
                    ? null
                    : Object.fromEntries(
                          Object.entries(answer.data.errors).map(
                              ([field, reason]) => [
                                  field,
                                  Array.isArray(reason)
                                      ? (reason[0] ?? '')
                                      : reason,
                              ],
                          ),
                      );

            // A refusal by the form's own rules carries no sequence: it
            // answers this request.
            return {
                seq: answer.data.seq ?? request.seq,
                bill: answer.data.bill ?? null,
                errors,
            };
        },
        [till?.id],
    );

    const save = useCallback(
        async (request: SaveRequest): Promise<SaveAnswer> => {
            const answer = await jsonCall<{
                invoice?: SavedInvoice;
                errors?: Record<string, string | string[]>;
            }>(saveRoute.url(), {
                method: 'POST',
                body: { counter_id: till?.id, ...request },
                accept: [422],
            });

            if (answer.data.invoice !== undefined) {
                return { invoice: answer.data.invoice, errors: null };
            }

            return {
                invoice: null,
                errors: Object.fromEntries(
                    Object.entries(answer.data.errors ?? {}).map(
                        ([field, reason]) => [
                            field,
                            Array.isArray(reason) ? (reason[0] ?? '') : reason,
                        ],
                    ),
                ),
            };
        },
        [till?.id],
    );
    const upiQr = useCallback(
        async (amountPaise: number): Promise<string | null> => {
            const answer = await jsonCall<{ qr: string | null }>(
                upiQrRoute.url({
                    query: {
                        counter: till?.id ?? '',
                        amount_paise: amountPaise,
                    },
                }),
            );

            return answer.data.qr;
        },
        [till?.id],
    );
    // The open return, kept like the open bill (W2b-1), never with the
    // customer. The return screen opens at once when a reload finds one.
    const returnKeeper = useMemo((): ReturnKeeper | undefined => {
        if (till === null) {
            return undefined;
        }

        const key = `local-pos.counter-return.${userId}.${till.id}`;

        return {
            load: () => {
                try {
                    const found: unknown = JSON.parse(
                        window.sessionStorage.getItem(key) ?? 'null',
                    );

                    return isKeptReturn(found) ? found : null;
                } catch {
                    return null;
                }
            },
            keep: (kept) => {
                try {
                    window.sessionStorage.setItem(key, JSON.stringify(kept));
                } catch {
                    // Storage full or switched off: the return just isn't kept.
                }
            },
            clear: () => window.sessionStorage.removeItem(key),
        };
    }, [till, userId]);
    const [returning, setReturning] = useState(
        () =>
            till !== null &&
            till.returns !== null &&
            (returnKeeper?.load() ?? null) !== null,
    );

    const findBill = useCallback(
        async (number: string): Promise<ReturnBillLookup> => {
            const answer = await jsonCall<{
                bill?: ReturnBill;
                errors?: Record<string, string | string[]>;
            }>(
                returnBillRoute.url({
                    query: { counter: till?.id ?? '', number },
                }),
                { accept: [422] },
            );
            const reasons = firstReasons(answer.data.errors ?? {});

            return {
                bill: answer.data.bill ?? null,
                error: reasons.number ?? Object.values(reasons)[0] ?? null,
            };
        },
        [till?.id],
    );
    const previewReturn = useCallback(
        async (request: ReturnPreviewRequest): Promise<ReturnPreviewAnswer> => {
            const answer = await jsonCall<{
                seq?: number;
                note?: ReturnPreviewAnswer['note'];
                errors?: Record<string, string | string[]>;
            }>(returnPreviewRoute.url(), {
                method: 'POST',
                body: { counter_id: till?.id, ...request },
                accept: [422],
            });

            // A refusal by the form's own rules carries no sequence: it
            // answers this request.
            return {
                seq: answer.data.seq ?? request.seq,
                note: answer.data.note ?? null,
                errors:
                    answer.data.errors === undefined
                        ? null
                        : firstReasons(answer.data.errors),
            };
        },
        [till?.id],
    );
    const saveReturn = useCallback(
        async (request: ReturnSaveRequest): Promise<ReturnSaveAnswer> => {
            const answer = await jsonCall<{
                note?: SavedCreditNote;
                errors?: Record<string, string | string[]>;
            }>(returnSaveRoute.url(), {
                method: 'POST',
                body: { counter_id: till?.id, ...request },
                accept: [422],
            });

            return answer.data.note !== undefined
                ? { note: answer.data.note, errors: null }
                : {
                      note: null,
                      errors: firstReasons(answer.data.errors ?? {}),
                  };
        },
        [till?.id],
    );

    // An exchange (W2b-2): the returned bill's customer, and the save of
    // the credit note and the new bill together.
    const customerOf = useCallback(
        async (invoiceId: string): Promise<CounterCustomer | null> => {
            const answer = await jsonCall<{ customer: CounterCustomer | null }>(
                returnCustomerRoute.url({
                    query: { counter: till?.id ?? '', invoice: invoiceId },
                }),
            );

            return answer.data.customer;
        },
        [till?.id],
    );
    const saveExchange = useCallback(
        async (request: ExchangeSaveRequest): Promise<ExchangeSaveAnswer> => {
            const answer = await jsonCall<{
                note?: SavedCreditNote;
                invoice?: SavedInvoice;
                errors?: Record<string, string | string[]>;
            }>(returnExchangeRoute.url(), {
                method: 'POST',
                body: { counter_id: till?.id, ...request },
                accept: [422],
            });

            return answer.data.note !== undefined &&
                answer.data.invoice !== undefined
                ? {
                      exchange: {
                          note: answer.data.note,
                          invoice: answer.data.invoice,
                      },
                      errors: null,
                  }
                : {
                      exchange: null,
                      errors: firstReasons(answer.data.errors ?? {}),
                  };
        },
        [till?.id],
    );
    const exchangeTools = useMemo(
        (): ExchangeTools => ({
            lookup,
            preview,
            upiQr,
            customerOf,
            save: saveExchange,
        }),
        [customerOf, lookup, preview, saveExchange, upiQr],
    );

    const findCustomers = useCallback(
        async (search: string): Promise<CustomerLookup> => {
            const answer = await jsonCall<{
                customers?: CustomerLookup['customers'];
                errors?: Record<string, string | string[]>;
            }>(
                customersRoute.url({
                    query: { counter: till?.id ?? '', q: search },
                }),
                { accept: [422] },
            );
            const reason = answer.data.errors?.q;

            return {
                customers: answer.data.customers ?? [],
                error:
                    reason === undefined
                        ? null
                        : Array.isArray(reason)
                          ? (reason[0] ?? '')
                          : reason,
            };
        },
        [till?.id],
    );
    const formatDate = useCallback(
        (date: string) => formatCalendarDate(date, locale),
        [locale],
    );
    const formatWhen = useCallback(
        (iso: string) => formatDateTime(iso, locale),
        [locale],
    );

    // "Print again" (A1b-1): recorded on the server before it prints; the
    // band carries the server's time. Throws when it can't be recorded.
    const recordReprint = useCallback<RecordReprint>(
        async ({ document, id }) => {
            const answer = await jsonCall<{
                printed_at: string;
                prints: number;
            }>(copyRoute.url(), {
                method: 'POST',
                body: { counter_id: till?.id, document, id },
            });

            return {
                printed: formatDateTime(answer.data.printed_at, locale),
                prints: answer.data.prints,
            };
        },
        [till?.id, locale],
    );
    const formatClock = useCallback(
        (iso: string) => formatTime(iso, locale),
        [locale],
    );

    // Shifts (S5-1): each answer carries the counter's shift as it is now.
    const shiftTools = useMemo((): ShiftTools => {
        const send = async (
            url: string,
            body: Record<string, unknown>,
        ): Promise<ShiftAnswer & { closed: ClosedShift | null }> => {
            const answer = await jsonCall<{
                shift?: TillShift;
                closed?: ClosedShift;
                errors?: Record<string, string | string[]> | null;
            }>(url, {
                method: 'POST',
                body: { counter_id: till?.id, ...body },
                accept: [422],
            });

            return {
                shift: answer.data.shift ?? null,
                closed: answer.data.closed ?? null,
                errors:
                    answer.data.errors === undefined ||
                    answer.data.errors === null
                        ? null
                        : firstReasons(answer.data.errors),
            };
        };

        return {
            open: (id, floatPaise) =>
                send(openRoute.url(), { id, float_paise: floatPaise }),
            takeOver: (countedPaise) =>
                send(takeOverRoute.url(), { counted_paise: countedPaise }),
            moveCash: (request) => send(cashRoute.url(), request),
            close: (request: ShiftCountRequest) =>
                send(closeRoute.url(), request),
            approve: (shiftId, recount) =>
                send(
                    approveRoute.url(shiftId),
                    recount === null ? {} : { recount },
                ),
            // S5-2: pay-outs, undo, the X and Z reports, and the shift as it is now.
            pay: (shiftId, request) => send(payRoute.url(shiftId), request),
            undo: (shiftId, moveId, id, acknowledge) =>
                send(undoRoute.url({ shift: shiftId, move: moveId }), {
                    id,
                    acknowledge: acknowledge === true,
                }),
            report: async (shiftId) =>
                (
                    await jsonCall<{ report: ShiftReportData }>(
                        reportRoute.url(shiftId),
                    )
                ).data.report,
            refresh: async () => {
                const answer = await jsonCall<{ shift: TillShift }>(
                    stateRoute.url({ query: { counter_id: till?.id ?? '' } }),
                );

                return { shift: answer.data.shift, errors: null };
            },
        };
    }, [till?.id]);
    // Whether this tab still has an open bill or return: a shift isn't
    // closed under it.
    const openWork = useCallback(
        () =>
            (keeper?.load()?.lines.length ?? 0) > 0 ||
            (returnKeeper?.load() ?? null) !== null,
        [keeper, returnKeeper],
    );
    const reportCleared = useCallback(
        (cleared: { id: string; line_count: number; total_paise: number }) => {
            // Counted on the shift's report; a lost answer loses only the count.
            void jsonCall(clearedBillRoute.url(), {
                method: 'POST',
                body: { counter_id: till?.id, ...cleared },
            }).catch(() => undefined);
        },
        [till?.id],
    );

    return (
        <UiTextProvider text={text}>
            <Head title={till === null ? t('POS counter') : till.name} />
            {/* One screen: the bill's own lists scroll, never the page (ADR 0047 §17). */}
            <div className="flex h-svh flex-col gap-3 overflow-hidden bg-background px-4 pt-3 pb-2 text-foreground print:h-auto print:overflow-visible print:p-0">
                <header className="flex shrink-0 flex-wrap items-center gap-3 border-b border-border pb-3 print:hidden">
                    <h1 className="text-lg font-semibold">
                        {till === null
                            ? t('POS counter')
                            : t(':counter, :branch', {
                                  counter: till.name,
                                  branch: till.branch,
                              })}
                    </h1>
                    <nav
                        aria-label={t('Counter')}
                        className="ml-auto flex flex-wrap items-center gap-2"
                    >
                        {till !== null && counters.length > 1 && (
                            <Link
                                href={show()}
                                className={linkStyle}
                                title={t('Change counter')}
                            >
                                <MonitorSmartphone
                                    className="size-4"
                                    aria-hidden="true"
                                />
                                <span className="max-sm:sr-only">
                                    {t('Change counter')}
                                </span>
                            </Link>
                        )}
                        {backOffice && (
                            <Link
                                href={dashboard()}
                                className={linkStyle}
                                title={t('Back to back office')}
                            >
                                <ArrowLeft
                                    className="size-4"
                                    aria-hidden="true"
                                />
                                <span className="max-sm:sr-only">
                                    {t('Back to back office')}
                                </span>
                            </Link>
                        )}
                        <Link
                            href={logout()}
                            as="button"
                            className={linkStyle}
                            title={t('Log out')}
                        >
                            <LogOut className="size-4" aria-hidden="true" />
                            <span className="max-sm:sr-only">
                                {t('Log out')}
                            </span>
                        </Link>
                    </nav>
                </header>

                {till !== null && !till.registered ? (
                    <main className="mx-auto flex min-h-0 w-full max-w-xl flex-1 flex-col gap-3 overflow-y-auto">
                        <h2 className="text-base font-medium">
                            {t('This business can’t bill at the counter yet')}
                        </h2>
                        <p className="text-sm">
                            {t(
                                'It has no GSTIN, so it can’t charge GST or issue a tax invoice. Add the GSTIN to the business profile first.',
                            )}
                        </p>
                        {profileLink !== null ? (
                            <Link
                                href={profileLink}
                                className="text-sm font-medium underline underline-offset-4"
                            >
                                {t('Add the GSTIN in Business profile')}
                            </Link>
                        ) : (
                            <p className="text-sm text-muted-foreground">
                                {t(
                                    'Ask an Admin to add it under Settings, in Business profile.',
                                )}
                            </p>
                        )}
                    </main>
                ) : till !== null ? (
                    <main className="flex min-h-0 flex-1 flex-col overflow-y-auto print:overflow-visible">
                        <ShiftGate
                            key={till.id}
                            shift={till.shift}
                            tools={shiftTools}
                            formatDate={formatDate}
                            formatDateTime={formatWhen}
                            formatTime={formatClock}
                            openWork={openWork}
                        >
                            {/* Kept while a return is open: the open bill and its
                            customer are still there afterwards. */}
                            <div
                                className="flex min-h-0 flex-1 flex-col"
                                hidden={returning}
                            >
                                <BillingScreen
                                    key={till.id}
                                    till={till}
                                    lookup={lookup}
                                    preview={preview}
                                    save={save}
                                    upiQr={upiQr}
                                    findCustomers={findCustomers}
                                    keeper={keeper}
                                    recordReprint={recordReprint}
                                    formatDate={formatDate}
                                    active={!returning}
                                    onCleared={reportCleared}
                                    onTakeReturn={
                                        till.returns === null
                                            ? undefined
                                            : () => setReturning(true)
                                    }
                                />
                            </div>
                            {returning && till.returns !== null && (
                                <ReturnScreen
                                    key={`return-${till.id}`}
                                    till={till}
                                    returns={till.returns}
                                    findBill={findBill}
                                    preview={previewReturn}
                                    save={saveReturn}
                                    keeper={returnKeeper}
                                    recordReprint={recordReprint}
                                    formatDate={formatDate}
                                    onClose={() => setReturning(false)}
                                    exchange={exchangeTools}
                                />
                            )}
                        </ShiftGate>
                    </main>
                ) : counters.length === 0 ? (
                    <main className="min-h-0 flex-1 overflow-y-auto">
                        <EmptyState
                            icon={<MonitorSmartphone className="size-6" />}
                            title={t('No web counter for you yet')}
                            description={t(
                                'An Admin creates a web counter on Counters and devices, and gives you a role that covers it.',
                            )}
                        />
                    </main>
                ) : (
                    <main className="mx-auto flex min-h-0 w-full max-w-xl flex-1 flex-col gap-3 overflow-y-auto">
                        <h2 className="text-base font-medium">
                            {t('Choose a counter')}
                        </h2>
                        <ul className="flex flex-col gap-2">
                            {counters.map((counter) => (
                                <li key={counter.id}>
                                    <Link
                                        href={show({
                                            query: { counter: counter.id },
                                        })}
                                        className="flex flex-col rounded-md border border-border p-3 hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                    >
                                        <span className="font-medium">
                                            {counter.name}
                                        </span>
                                        <span className="text-sm text-muted-foreground">
                                            {t(':branch, :company', {
                                                branch: counter.branch,
                                                company: counter.company,
                                            })}
                                        </span>
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    </main>
                )}
            </div>
        </UiTextProvider>
    );
}

/** The first reason for each field, as the screens show them. */
function firstReasons(
    errors: Record<string, string | string[]>,
): Record<string, string> {
    return Object.fromEntries(
        Object.entries(errors).map(([field, reason]) => [
            field,
            Array.isArray(reason) ? (reason[0] ?? '') : reason,
        ]),
    );
}
