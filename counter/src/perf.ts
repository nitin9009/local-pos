/**
 * Name search budgets (ADR 0046 §11, ADR 0047 §8). C0 measured 4–45 ms from a
 * key press to the answer on the dev PC; A1 splits that into the parts below
 * and gives each a provisional budget, to be set on the reference PC (A9).
 *
 * - query: the SQLCipher FTS5 lookup, timed in Rust and returned with the answer;
 * - ipc: the rest of the round trip (serialising, the bridge, JSON parsing);
 * - render: from the answer to the list painted (the next animation frame).
 */

export const SEARCH_BUDGET_MS = { query: 20, ipc: 10, render: 15 } as const;

export type SearchPart = keyof typeof SEARCH_BUDGET_MS;
export type SearchTiming = Record<SearchPart, number>;

/** Names of the performance marks and measures (visible in WebView2's DevTools). */
export const SEARCH_MARK = {
    sent: 'counter.search.sent',
    received: 'counter.search.received',
    rendered: 'counter.search.rendered',
} as const;

/**
 * One search's parts, from the round trip and render times measured here and
 * the query time Rust reports. A query longer than the round trip (clocks
 * read at different moments) leaves the bridge at 0, never negative.
 */
export function splitTiming(
    roundTripMs: number,
    queryMs: number,
    renderMs: number,
): SearchTiming {
    const query = Math.max(0, queryMs);

    return {
        query,
        ipc: Math.max(0, roundTripMs - query),
        render: Math.max(0, renderMs),
    };
}

/** The parts over their budget, in the order above. */
export function overBudget(timing: SearchTiming): SearchPart[] {
    return (Object.keys(SEARCH_BUDGET_MS) as SearchPart[]).filter(
        (part) => timing[part] > SEARCH_BUDGET_MS[part],
    );
}

type Clock = Pick<Performance, 'now' | 'mark' | 'measure'>;

/**
 * Times one search: sent() before invoking, received() with Rust's query
 * time, rendered() after the list paints. Marks go to the Performance
 * timeline; the result goes to the caller (to log when over budget).
 */
export class SearchTimer {
    private sentAt = 0;
    private receivedAt = 0;
    private queryMs = 0;

    constructor(private readonly clock: Clock = performance) {}

    sent(): void {
        this.sentAt = this.clock.now();
        this.clock.mark(SEARCH_MARK.sent);
    }

    received(queryMs: number): void {
        this.receivedAt = this.clock.now();
        this.queryMs = queryMs;
        this.clock.mark(SEARCH_MARK.received);
    }

    rendered(): SearchTiming {
        const renderedAt = this.clock.now();
        this.clock.mark(SEARCH_MARK.rendered);
        this.clock.measure(
            'counter.search.round-trip',
            SEARCH_MARK.sent,
            SEARCH_MARK.received,
        );
        this.clock.measure(
            'counter.search.render',
            SEARCH_MARK.received,
            SEARCH_MARK.rendered,
        );

        return splitTiming(
            this.receivedAt - this.sentAt,
            this.queryMs,
            renderedAt - this.receivedAt,
        );
    }
}
