import { cleanup, render, screen } from '@testing-library/react';
import axe from 'axe-core';
import type { ReactNode } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import ErrorPage from '@/pages/error';
import { page } from '@/test/inertia';

vi.mock('@inertiajs/react', () => import('@/test/inertia'));
// The real layout needs the sidebar's browser APIs; this one marks the spot.
vi.mock('@/layouts/app-layout', () => ({
    default: ({ children }: { children: ReactNode }) => (
        <div data-testid="app-layout">{children}</div>
    ),
}));

afterEach(() => {
    cleanup();
    delete page.props.auth;
    delete page.props.navigation;
});

/*
 * The error page (ErrorPage): what happened, in words, and a way back;
 * inside the app for a signed-in user, on its own otherwise.
 */
describe('error page', () => {
    it.each([
        [
            403,
            'No access',
            'You don’t have access to this page. Ask an Admin if you need it.',
        ],
        [
            404,
            'Page not found',
            'There’s no page at this address. It may have moved, or the link may be wrong.',
        ],
        [
            419,
            'Page expired',
            'The page was open too long, so nothing was saved. Go back, reload the page and try again.',
        ],
    ])(
        '%i: says what happened, with a way back',
        async (status, title, message) => {
            const { container } = render(<ErrorPage httpStatus={status} />);

            expect(screen.getByRole('heading', { level: 1 }).textContent).toBe(
                title,
            );
            expect(screen.getByText(message)).toBeTruthy();
            expect(screen.getByText(`Error ${status}`)).toBeTruthy();
            expect(
                screen.getByRole('link', { name: 'Go to the dashboard' }),
            ).toBeTruthy();
            // Signed out: no app around it.
            expect(screen.queryByTestId('app-layout')).toBeNull();

            const result = await axe.run(container, {
                rules: { 'color-contrast': { enabled: false } },
            });
            expect(result.violations.map((v) => v.id)).toEqual([]);
        },
    );

    it('is inside the app, with its sidebar, for a signed-in user', () => {
        page.props.auth = { user: { id: 'u-1', name: 'Asha' } };
        page.props.navigation = [];

        render(<ErrorPage httpStatus={403} />);

        expect(screen.getByTestId('app-layout').textContent).toContain(
            'No access',
        );
    });
});
