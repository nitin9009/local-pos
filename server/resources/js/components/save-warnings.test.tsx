import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import SaveWarnings from '@/components/save-warnings';
import { page } from '@/test/inertia';

vi.mock('@inertiajs/react', () => import('@/test/inertia'));

/*
 * What a save wants checked is scrolled to and focused: the save may have
 * been far down the page, and the toast says only that it was saved.
 */
describe('Warnings after saving', () => {
    // jsdom has no layout to scroll.
    const scrolled = vi.fn();

    beforeEach(() => {
        Element.prototype.scrollIntoView = scrolled;
    });

    afterEach(() => {
        cleanup();
        scrolled.mockClear();
        page.flash = {};
    });

    const warnings = (
        <SaveWarnings<string> from="partyWarnings" title="Please check:">
            {(line) => line}
        </SaveWarnings>
    );

    it('Shows nothing when there is nothing to check', () => {
        render(warnings);

        expect(screen.queryByRole('status')).toBeNull();
        expect(scrolled).not.toHaveBeenCalled();
    });

    it('Lists them, scrolls to them and focuses them, after each save', () => {
        page.flash = { partyWarnings: ['Same phone', 'Wrong PIN code'] };
        const { rerender } = render(warnings);

        const box = screen.getByRole('status');
        expect(document.activeElement).toBe(box);
        expect(scrolled).toHaveBeenCalledTimes(1);
        expect(screen.getAllByRole('listitem')).toHaveLength(2);

        // The same page, drawn again: focus is left where the user put it.
        rerender(warnings);
        expect(scrolled).toHaveBeenCalledTimes(1);

        page.flash = { partyWarnings: ['Same phone'] };
        rerender(
            <SaveWarnings<string> from="partyWarnings" title="Please check:">
                {(line) => line}
            </SaveWarnings>,
        );
        expect(scrolled).toHaveBeenCalledTimes(2);
    });
});
