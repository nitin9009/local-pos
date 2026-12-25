import { describe, expect, it, vi } from 'vitest';
import { overBudget, SEARCH_BUDGET_MS, SearchTimer, splitTiming } from './perf';

describe('name search budgets', () => {
    it('are the provisional figures in ADR 0047 §8', () => {
        expect(SEARCH_BUDGET_MS).toEqual({ query: 20, ipc: 10, render: 15 });
    });

    it('splits a round trip into the query and the bridge', () => {
        expect(splitTiming(30, 8, 12)).toEqual({
            query: 8,
            ipc: 22,
            render: 12,
        });
        // Clocks read at different moments never make the bridge negative.
        expect(splitTiming(5, 8, 1)).toEqual({ query: 8, ipc: 0, render: 1 });
    });

    it('names the parts over budget', () => {
        expect(overBudget({ query: 20, ipc: 10, render: 15 })).toEqual([]);
        expect(overBudget({ query: 21, ipc: 4, render: 16 })).toEqual([
            'query',
            'render',
        ]);
    });

    it('times one search with marks on the timeline', () => {
        const times = [100, 130, 142];
        const clock = {
            now: vi.fn(() => times.shift() ?? 0),
            mark: vi.fn(),
            measure: vi.fn(),
        };
        const timer = new SearchTimer(clock as unknown as Performance);

        timer.sent();
        timer.received(8);

        expect(timer.rendered()).toEqual({ query: 8, ipc: 22, render: 12 });
        expect(clock.mark).toHaveBeenCalledWith('counter.search.sent');
        expect(clock.mark).toHaveBeenCalledWith('counter.search.rendered');
        expect(clock.measure).toHaveBeenCalledTimes(2);
    });
});
