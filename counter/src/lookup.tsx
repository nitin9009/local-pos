import { formatRupees, useUiText } from '@local-pos/ui';
import { invoke } from '@tauri-apps/api/core';
import { useEffect, useId, useRef, useState } from 'react';
import { log } from './log';
import { overBudget, SearchTimer } from './perf';
import type { SearchTiming } from './perf';

/**
 * Finding an item in the local data (A3-2): a barcode or SKU by `=`, else
 * names by FTS5 (Rust's `search_items`). Each search is timed in its three
 * parts (ADR 0047 §8): Rust's query time, the bridge, and the list painted
 * on the next frame. Every search's parts are logged (numbers only, never
 * what was typed), as a warning when a part is over budget, and the last
 * total is shown, for timing on the reference PC.
 *
 * Billing builds on this in A4; until then it only lists what it finds.
 */
export type Found = {
    variant_id: string;
    item_id: string;
    name: string;
    brand: string | null;
    options: Record<string, string> | unknown[] | null;
    sku: string | null;
    mrp_paise: number | null;
    sale_price_paise: number | null;
    prices_include_tax: boolean;
    pack: {
        id: string;
        factor: string | null;
        price_paise: number | null;
    } | null;
};

export type SearchAnswer = {
    by: 'barcode' | 'sku' | 'name' | 'nothing';
    found: Found[];
    query_ms: number;
};

type Shown = {
    answer: SearchAnswer;
    timer: SearchTimer;
};

type Problem = 'not_ready' | 'failed';

function optionText(options: Found['options']): string {
    return options !== null && !Array.isArray(options)
        ? Object.values(options).join(', ')
        : '';
}

/**
 * The screen's next frame. One function for every render: a new one each
 * render would rerun the timing effect after every render, logging the same
 * search again on every frame.
 */
function onNextFrame(paint: () => void): void {
    requestAnimationFrame(paint);
}

export function ItemLookup({
    nextFrame = onNextFrame,
}: {
    nextFrame?: (paint: () => void) => void;
}) {
    const { t, tc } = useUiText();
    const inputId = useId();
    const [text, setText] = useState('');
    const [shown, setShown] = useState<Shown | null>(null);
    const [problem, setProblem] = useState<Problem | null>(null);
    const [timing, setTiming] = useState<SearchTiming | null>(null);
    const latest = useRef(0);
    // The search whose timing was logged: each is logged once.
    const logged = useRef<Shown | null>(null);

    const search = (next: string) => {
        setText(next);
        const asked = ++latest.current;

        if (next.trim() === '') {
            setShown(null);
            setProblem(null);
            setTiming(null);

            return;
        }

        const timer = new SearchTimer();
        timer.sent();
        invoke<SearchAnswer>('search_items', { text: next })
            .then((answer) => {
                if (asked !== latest.current) {
                    return;
                }
                timer.received(answer.query_ms);
                setProblem(null);
                setShown({ answer, timer });
            })
            .catch((error: unknown) => {
                if (asked !== latest.current) {
                    return;
                }
                setShown(null);
                setProblem(
                    error === 'database_not_ready' ? 'not_ready' : 'failed',
                );
            });
    };

    useEffect(() => {
        if (shown === null || logged.current === shown) {
            return;
        }
        logged.current = shown;
        nextFrame(() => {
            const parts = shown.timer.rendered();
            const over = overBudget(parts);
            setTiming(parts);
            void log(
                over.length > 0 ? 'warn' : 'info',
                over.length > 0
                    ? 'Item search over budget'
                    : 'Item search timed',
                {
                    query_ms: Math.round(parts.query * 10) / 10,
                    ipc_ms: Math.round(parts.ipc * 10) / 10,
                    render_ms: Math.round(parts.render * 10) / 10,
                    over: over.join(','),
                    by: shown.answer.by,
                    found: shown.answer.found.length,
                },
            );
        });
    }, [shown, nextFrame]);

    const found = shown?.answer.found ?? [];
    const total =
        timing === null
            ? null
            : Math.round(timing.query + timing.ipc + timing.render);

    return (
        <section className="w-full max-w-xl space-y-2">
            <label htmlFor={inputId} className="block text-sm font-medium">
                {t('Find an item')}
            </label>
            <input
                id={inputId}
                type="search"
                value={text}
                onChange={(event) => search(event.target.value)}
                placeholder={t('Name, barcode or SKU')}
                autoComplete="off"
                spellCheck={false}
                className="w-full rounded-md border border-input bg-background px-3 py-2 text-base focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
            />
            <p role="status" className="text-sm text-muted-foreground">
                {problem === 'not_ready'
                    ? t('The item list isn’t ready yet.')
                    : problem === 'failed'
                      ? t('The items couldn’t be searched. Try again.')
                      : shown === null
                        ? ''
                        : found.length === 0
                          ? t('No items match')
                          : tc(':count item|:count items', found.length)}
                {total !== null && shown !== null && (
                    <span className="ms-2">
                        {t('Search took :ms ms', { ms: total })}
                    </span>
                )}
            </p>
            {found.length > 0 && (
                <ul
                    aria-label={t('Items found')}
                    className="divide-y divide-border rounded-md border border-border"
                >
                    {found.map((item) => (
                        <li
                            key={`${item.variant_id}:${item.pack?.id ?? ''}`}
                            className="flex items-baseline justify-between gap-4 px-3 py-2"
                        >
                            <span>
                                <span className="font-medium">{item.name}</span>
                                {optionText(item.options) !== '' && (
                                    <span className="ms-2 text-sm text-muted-foreground">
                                        {optionText(item.options)}
                                    </span>
                                )}
                                {item.sku !== null && (
                                    <span className="ms-2 text-sm text-muted-foreground">
                                        {item.sku}
                                    </span>
                                )}
                            </span>
                            {(item.pack?.price_paise ??
                                item.sale_price_paise) !== null && (
                                <span className="tabular-nums">
                                    ₹
                                    {formatRupees(
                                        item.pack?.price_paise ??
                                            item.sale_price_paise ??
                                            0,
                                    )}
                                </span>
                            )}
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}
