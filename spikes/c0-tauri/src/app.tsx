import { invoke } from '@tauri-apps/api/core';
import { BillingScreen, UiTextProvider, englishText } from '@local-pos/ui';
import type {
    CounterLookup,
    CustomerLookup,
    PreviewAnswer,
    PreviewRequest,
    SaveAnswer,
    SaveRequest,
    SavedInvoice,
    Till,
} from '@local-pos/ui';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { previewFrom } from './preview';
import type { ItemTerms } from './preview';
import { ScanDetector } from './scan';
import type { ScanDecision } from './scan';

type Startup = {
    key_method: string;
    key_created: boolean;
    key_ms: number;
    open_ms: number;
    seeded_ms: number | null;
    items: number;
    scan_barcode: string;
    cipher: {
        cipher_version: string;
        cipher_provider_version: string;
        sqlite_version: string;
        fts5: boolean;
    };
};

type ScanEntry = {
    at: string;
    decision: ScanDecision['kind'];
    detail: string;
    focus: string;
    routed: boolean;
};

const MONTHS = [
    'Jan',
    'Feb',
    'Mar',
    'Apr',
    'May',
    'Jun',
    'Jul',
    'Aug',
    'Sep',
    'Oct',
    'Nov',
    'Dec',
];

function formatDate(date: string): string {
    const [y, m, d] = date.split('-').map(Number);

    return `${d} ${MONTHS[(m ?? 1) - 1]} ${y}`;
}

function today(): string {
    const now = new Date();
    const pad = (n: number) => String(n).padStart(2, '0');

    return `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
}

function tillFor(paper: string): Till {
    const day = today();

    return {
        id: 'c0-counter',
        name: 'C0 spike counter',
        code: 'C0',
        branch: 'Pune',
        payment_modes: ['cash', 'upi', 'card'],
        max_discount_basis_points: 1_000,
        paper,
        registered: true,
        receipt: {
            name: 'Asha Stores',
            legal_name: 'Asha Stores Private Limited',
            gstin: '27AAACA1234A1Z5',
            address: '12 MG Road, Pune 411001',
            state_code: '27',
            state_name: 'Maharashtra',
            intra_state_levy: 'SGST',
            signatory: '',
        },
        upi_id: 'ashastores@examplebank',
        buyer_details_from_paise: 5_000_000,
        states: [{ code: '27', name: 'Maharashtra' }],
        today: day,
        returns: null,
        shift: {
            required: false,
            blind_count: true,
            may_own: false,
            may_approve: false,
            open: null,
            awaiting: [],
            today: day,
            pay: { reasons: [], accounts: [], warn_above_paise: 1_000_000 },
        },
    };
}

/** Sets an input's value so React sees it, as typing would. */
function setValue(
    input: HTMLInputElement | HTMLTextAreaElement,
    value: string,
): void {
    const proto =
        input instanceof HTMLTextAreaElement
            ? HTMLTextAreaElement.prototype
            : HTMLInputElement.prototype;
    Object.getOwnPropertyDescriptor(proto, 'value')?.set?.call(input, value);
    input.dispatchEvent(new Event('input', { bubbles: true }));
}

function describe(element: Element | null): string {
    if (element === null || element === document.body) {
        return 'nothing focused';
    }

    if (element.getAttribute('role') === 'combobox') {
        return 'scan box';
    }

    const label =
        element.getAttribute('aria-label') ??
        element.getAttribute('name') ??
        element.id;

    return `${element.tagName.toLowerCase()}${label ? ` "${label}"` : ''}`;
}

export function App() {
    const [paper, setPaper] = useState('80mm');
    const till = useMemo(() => tillFor(paper), [paper]);
    const [startup, setStartup] = useState<Startup | null>(null);
    const [scans, setScans] = useState<ScanEntry[]>([]);
    const [lookups, setLookups] = useState<string[]>([]);
    const [printed, setPrinted] = useState<string | null>(null);
    const terms = useRef(new Map<string, ItemTerms>());
    const saved = useRef<SavedInvoice | null>(null);
    const number = useRef(0);
    const notes = useRef<HTMLInputElement>(null);

    useEffect(() => {
        void invoke<Startup>('startup').then(setStartup);
    }, []);

    // Scans are caught at the window, before any control sees the keys.
    useEffect(() => {
        const detector = new ScanDetector();
        let before: { element: Element | null; value: string | null } = {
            element: null,
            value: null,
        };

        const onKey = (event: KeyboardEvent) => {
            if (
                event.ctrlKey &&
                event.shiftKey &&
                event.key.toLowerCase() === 'n'
            ) {
                event.preventDefault();
                notes.current?.focus();

                return;
            }

            const key = {
                key: event.key,
                at: event.timeStamp,
                repeat: event.repeat,
                modifier: event.ctrlKey || event.altKey || event.metaKey,
            };

            if (detector.startsBurst(key)) {
                const element = document.activeElement;
                before = {
                    element,
                    value:
                        element instanceof HTMLInputElement ||
                        element instanceof HTMLTextAreaElement
                            ? element.value
                            : null,
                };
            }

            const decision = detector.feed(key);

            if (decision === null) {
                return;
            }

            const scanBox = document.querySelector<HTMLInputElement>(
                'input[role="combobox"]',
            );
            const inScanBox = before.element === scanBox;
            const route =
                decision.kind === 'scan' && !inScanBox && scanBox !== null;

            if (route && scanBox !== null) {
                // Keep Enter from pressing a focused button, undo the burst
                // in the field it landed in, and scan it in the scan box.
                event.preventDefault();
                event.stopPropagation();

                if (
                    before.value !== null &&
                    (before.element instanceof HTMLInputElement ||
                        before.element instanceof HTMLTextAreaElement)
                ) {
                    setValue(before.element, before.value);
                }

                scanBox.focus();
                setValue(scanBox, decision.code);
                window.setTimeout(() => scanBox.form?.requestSubmit(), 0);
            }

            const entry: ScanEntry = {
                at: new Date().toISOString(),
                decision: decision.kind,
                detail:
                    decision.kind === 'scan'
                        ? `${decision.code.length} chars in ${decision.totalMs.toFixed(1)} ms, longest gap ${decision.maxGapMs.toFixed(1)} ms`
                        : `${decision.text.length} chars, ${decision.reason}, longest gap ${decision.maxGapMs.toFixed(1)} ms`,
                focus: describe(before.element),
                routed: route,
            };
            setScans((now) => [entry, ...now].slice(0, 12));
            void invoke('log_scan', {
                entry: {
                    ...entry,
                    code:
                        decision.kind === 'scan'
                            ? decision.code
                            : decision.text,
                },
            });
        };

        window.addEventListener('keydown', onKey, true);

        return () => window.removeEventListener('keydown', onKey, true);
    }, []);

    const lookup = useCallback(async (text: string): Promise<CounterLookup> => {
        const started = performance.now();
        const answer = await invoke<CounterLookup>('lookup', { text });
        const ms = performance.now() - started;
        setLookups((now) =>
            [
                `"${text}": ${answer.matches.length} found${answer.exact ? ' (exact)' : ''} in ${ms.toFixed(1)} ms`,
                ...now,
            ].slice(0, 8),
        );
        void invoke('log_scan', {
            entry: {
                at: new Date().toISOString(),
                lookup: text,
                found: answer.matches.length,
                exact: answer.exact,
                ms,
            },
        });

        return answer;
    }, []);

    const preview = useCallback(
        async (request: PreviewRequest): Promise<PreviewAnswer> => {
            const missing = request.lines
                .map((l) => l.variant_id)
                .filter((id) => !terms.current.has(id));

            if (missing.length > 0) {
                const found = await invoke<ItemTerms[]>('item_terms', {
                    ids: missing,
                });
                found.forEach((t) => terms.current.set(t.variant_id, t));
            }

            return previewFrom(request, terms.current, till.today);
        },
        [till.today],
    );

    const save = useCallback(
        async (request: SaveRequest): Promise<SaveAnswer> => {
            const answer = await preview({ seq: 0, ...request });

            if (answer.bill === null) {
                return {
                    invoice: null,
                    errors: answer.errors ?? { lines: 'Nothing to save.' },
                };
            }

            number.current += 1;
            const invoice: SavedInvoice = {
                id: request.id,
                number: `C0/26-27/${String(number.current).padStart(5, '0')}`,
                bill: answer.bill,
                payments: request.payments,
            };
            saved.current = invoice;

            return { invoice, errors: null };
        },
        [preview],
    );

    const print = useCallback(() => {
        const invoice = saved.current;

        if (invoice === null) {
            return;
        }

        const bill = invoice.bill;
        const receipt = {
            header: till.receipt,
            number: invoice.number,
            date: formatDate(bill.date),
            document_kind: bill.document_kind,
            lines: bill.lines.map((l) => ({
                name: l.name,
                hsn: l.hsn,
                quantity: `${l.quantity} ${l.unit}`,
                per_unit: l.per_unit,
                price_paise: l.price_paise,
                total_paise: l.total_paise,
                rate: l.rate,
            })),
            tax_summary: bill.tax_summary,
            totals: bill.totals,
            payments: invoice.payments.map((p) => ({
                mode: p.mode,
                amount_paise: p.amount_paise,
                tendered_paise: p.tendered_paise,
            })),
            upi_uri: null,
        };

        invoke<{
            spooled: { identical: boolean; bytes_in_file: number };
            printed: { default_after: string | null };
        }>('print_receipt', { receipt, paper })
            .then((result) =>
                setPrinted(
                    `${invoice.number} on ${paper}: ${result.spooled.bytes_in_file} bytes spooled, ${
                        result.spooled.identical
                            ? 'identical to what was sent'
                            : 'DIFFERENT from what was sent'
                    }. Default printer now: ${result.printed.default_after ?? 'none'}.`,
                ),
            )
            .catch((error: unknown) =>
                setPrinted(`Print failed: ${String(error)}`),
            );
    }, [paper, till.receipt]);

    const findCustomers = useCallback(
        async (): Promise<CustomerLookup> => ({
            customers: [],
            error: 'Customers are not in the spike.',
        }),
        [],
    );

    return (
        <UiTextProvider text={englishText}>
            <div className="grid min-h-screen grid-cols-[1fr_320px] gap-4 p-4">
                <main>
                    <BillingScreen
                        key={paper}
                        till={till}
                        lookup={lookup}
                        preview={preview}
                        save={save}
                        upiQr={async (amountPaise) =>
                            `data:image/svg+xml;base64,${btoa(
                                await invoke<string>('upi_qr', {
                                    upiId: till.upi_id,
                                    name: till.receipt.name,
                                    amountPaise,
                                }),
                            )}`
                        }
                        findCustomers={findCustomers}
                        print={print}
                        formatDate={formatDate}
                    />
                </main>
                <aside
                    className="space-y-4 border-l pl-4 text-sm"
                    aria-label="Spike measurements"
                >
                    <h2 className="text-base font-semibold">
                        C0 spike (throwaway)
                    </h2>
                    {startup !== null && (
                        <dl className="grid grid-cols-[auto_1fr] gap-x-2 gap-y-1">
                            <dt className="text-muted-foreground">Key</dt>
                            <dd>
                                {startup.key_method} (
                                {startup.key_ms.toFixed(0)} ms
                                {startup.key_created ? ', new' : ''})
                            </dd>
                            <dt className="text-muted-foreground">Database</dt>
                            <dd>
                                SQLCipher {startup.cipher.cipher_version},
                                SQLite {startup.cipher.sqlite_version}, FTS5{' '}
                                {startup.cipher.fts5 ? 'on' : 'off'}
                            </dd>
                            <dt className="text-muted-foreground">Opened</dt>
                            <dd>{startup.open_ms.toFixed(1)} ms</dd>
                            <dt className="text-muted-foreground">Items</dt>
                            <dd>{startup.items.toLocaleString('en-IN')}</dd>
                            <dt className="text-muted-foreground">Try</dt>
                            <dd>{startup.scan_barcode}</dd>
                        </dl>
                    )}
                    <div className="flex items-center gap-2">
                        <label htmlFor="paper">Paper</label>
                        <select
                            id="paper"
                            className="rounded border px-2 py-1"
                            value={paper}
                            onChange={(e) => setPaper(e.target.value)}
                        >
                            <option value="80mm">80 mm</option>
                            <option value="58mm">58 mm</option>
                        </select>
                    </div>
                    <div>
                        <label htmlFor="notes" className="block">
                            Notes (Ctrl+Shift+N: a field away from the scan box)
                        </label>
                        <input
                            id="notes"
                            ref={notes}
                            name="notes"
                            className="w-full rounded border px-2 py-1"
                        />
                    </div>
                    <section aria-label="Scans">
                        <h3 className="font-medium">Scan or typing</h3>
                        <ul role="status" className="space-y-1">
                            {scans.map((s) => (
                                <li key={s.at}>
                                    <strong>{s.decision}</strong>: {s.detail};
                                    focus: {s.focus}
                                    {s.routed ? '; sent to the scan box' : ''}
                                </li>
                            ))}
                        </ul>
                    </section>
                    <section aria-label="Lookups">
                        <h3 className="font-medium">Lookups (IPC and FTS5)</h3>
                        <ul className="space-y-1">
                            {lookups.map((l, i) => (
                                <li key={`${i}-${l}`}>{l}</li>
                            ))}
                        </ul>
                    </section>
                    {printed !== null && (
                        <p role="status" className="rounded border p-2">
                            {printed}
                        </p>
                    )}
                </aside>
            </div>
        </UiTextProvider>
    );
}
