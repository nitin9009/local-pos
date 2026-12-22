import {
    act,
    cleanup,
    fireEvent,
    render,
    screen,
} from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { CommandPalette } from '@/components/command-palette';
import { page } from '@/test/inertia';

vi.mock('@inertiajs/react', () => import('@/test/inertia'));
// jsdom has no matchMedia, which the theme reads.
vi.mock('@/hooks/use-appearance', () => ({
    useAppearance: () => ({ appearance: 'system', updateAppearance: vi.fn() }),
}));

/*
 * Ctrl+K finds pages and actions, not records, so it says so (#102).
 */
const props = { ...page.props };

beforeEach(() => {
    page.props = {
        ...props,
        navigation: [
            { title: 'Items', href: '/items', group: 'Masters' },
            { title: 'Customers', href: '/parties', group: 'Masters' },
        ],
        tenant: { id: 't-1', name: 'Asha Stores' },
        auth: { user: { is_super_admin: false } },
        locales: { en: 'English', hi: 'हिन्दी' },
    };
});

afterEach(() => {
    cleanup();
    page.props = props;
});

describe('CommandPalette', () => {
    it('is labelled "Go to a page…", not "Search"', async () => {
        render(<CommandPalette />);

        const button = screen.getByRole('button', { name: /Go to a page…/ });
        expect(button.getAttribute('aria-keyshortcuts')).toBe(
            'Control+K Meta+K',
        );
        expect(screen.queryByText('Search')).toBeNull();

        await act(async () => {
            fireEvent.keyDown(window, { key: 'k', ctrlKey: true });
        });

        expect(
            screen.getByRole('dialog', { name: 'Go to a page' }),
        ).toBeTruthy();
        const box = screen.getByRole('combobox', {
            name: 'Page or action to go to',
        });
        expect(box.getAttribute('placeholder')).toBe('Type a page’s name…');
        expect(
            screen.getByRole('listbox', { name: 'Pages and actions' }),
        ).toBeTruthy();

        fireEvent.change(box, { target: { value: 'cust' } });
        expect(
            screen.getAllByRole('option').map((one) => one.textContent),
        ).toEqual(['CustomersMasters']);
    });
});
