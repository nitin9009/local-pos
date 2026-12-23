import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import axe from 'axe-core';
import type { ComponentProps } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import CounterPage from '@/pages/counter/index';
import { page } from '@/test/inertia';

vi.mock('@inertiajs/react', () => import('@/test/inertia'));

/*
 * The web counter page (ADR 0035): the billing screen for one counter, a
 * choice among several, or what to do when there are none, with axe.
 */

afterEach(() => {
    cleanup();
    page.props = {
        translations: {},
        locale: 'en',
        errors: {},
        auth: { user: null },
    };
});

const till: ComponentProps<typeof CounterPage>['till'] = {
    id: 'c-1',
    name: 'Web 1',
    code: 'W1',
    branch: 'Pune',
    payment_modes: ['cash', 'upi', 'card'],
    max_discount_basis_points: 500,
    paper: '80mm',
    registered: true,
    receipt: {
        name: 'Asha Stores',
        legal_name: 'Asha Stores',
        gstin: '27AAACA1234A1Z5',
        address: '',
        state_code: '27',
        state_name: 'Maharashtra',
        intra_state_levy: 'SGST',
        signatory: '',
    },
    upi_id: '',
    buyer_details_from_paise: 5_000_000,
    states: [{ code: '27', name: 'Maharashtra' }],
    today: '2026-12-10',
    returns: null,
    shift: {
        required: false,
        blind_count: true,
        may_own: false,
        may_approve: false,
        open: null,
        awaiting: [],
        today: '2026-12-10',
        pay: { reasons: [], accounts: [], warn_above_paise: 1_000_000 },
    },
};

const choices = [
    { id: 'c-1', name: 'Web 1', branch: 'Pune', company: 'Asha Stores' },
    { id: 'c-2', name: 'Web 2', branch: 'Pune', company: 'Asha Stores' },
];

async function violations(): Promise<string[]> {
    const result = await axe.run(document.body, {
        rules: {
            region: { enabled: false },
            'color-contrast': { enabled: false },
        },
    });

    return result.violations.map((violation) => violation.id);
}

describe('counter/index', () => {
    it('opens the billing screen, with the way back only for those with more than billing', async () => {
        render(
            <CounterPage
                counters={choices}
                till={till}
                backOffice={false}
                profileLink={null}
            />,
        );

        expect(screen.getByRole('heading', { level: 1 }).textContent).toBe(
            'Web 1, Pune',
        );
        expect(
            screen.getByRole('combobox', {
                name: 'Scan a barcode, or type a name or SKU',
            }),
        ).toBeTruthy();
        expect(
            screen
                .getByRole('link', { name: 'Change counter' })
                .getAttribute('href'),
        ).toBe('/counter');
        expect(
            screen.queryByRole('link', { name: 'Back to back office' }),
        ).toBeNull();
        expect(screen.getByRole('link', { name: 'Log out' })).toBeTruthy();
        expect(await violations()).toEqual([]);
    });

    it('opens a return from the billing screen, and keeps the bill for afterwards', async () => {
        render(
            <CounterPage
                counters={choices}
                till={{
                    ...till,
                    returns: {
                        max_return_paise: 500_000,
                        may_exceed_mode_caps: false,
                    },
                }}
                backOffice={false}
                profileLink={null}
            />,
        );

        fireEvent.click(
            screen.getByRole('button', { name: 'Take a return (Shift+F12)' }),
        );

        expect(screen.getByLabelText('Bill number')).toBeTruthy();
        expect(screen.queryByRole('combobox')).toBeNull();
        expect(await violations()).toEqual([]);

        fireEvent.click(
            screen.getByRole('button', { name: 'Back to billing' }),
        );

        expect(screen.queryByLabelText('Bill number')).toBeNull();
        expect(screen.getByRole('combobox')).toBeTruthy();
    });

    it('has no way into returns without the right to take them', () => {
        render(
            <CounterPage
                counters={choices}
                till={till}
                backOffice={false}
                profileLink={null}
            />,
        );

        expect(
            screen.queryByRole('button', { name: /Take a return/ }),
        ).toBeNull();
    });

    it('lets the user choose among several counters', async () => {
        render(
            <CounterPage
                counters={choices}
                till={null}
                backOffice
                profileLink={null}
            />,
        );

        expect(
            screen.getByRole('link', { name: /Web 2/ }).getAttribute('href'),
        ).toBe('/counter?counter=c-2');
        expect(
            screen.getByRole('link', { name: 'Back to back office' }),
        ).toBeTruthy();
        expect(await violations()).toEqual([]);
    });

    it('says how to get a web counter when there is none', async () => {
        render(
            <CounterPage
                counters={[]}
                till={null}
                backOffice
                profileLink={null}
            />,
        );

        expect(screen.getByText('No web counter for you yet')).toBeTruthy();
        expect(await violations()).toEqual([]);
    });
});

describe('counter/index for a business without a GSTIN', () => {
    it('refuses to bill, and links an Admin to the business profile', async () => {
        render(
            <CounterPage
                counters={choices}
                till={{ ...till, registered: false }}
                backOffice
                profileLink="/business-settings?level=company%3Ac-1#business-profile"
            />,
        );

        expect(screen.queryByRole('combobox')).toBeNull();
        expect(
            screen.getByRole('heading', {
                name: 'This business can’t bill at the counter yet',
            }),
        ).toBeTruthy();
        expect(
            screen
                .getByRole('link', {
                    name: 'Add the GSTIN in Business profile',
                })
                .getAttribute('href'),
        ).toBe('/business-settings?level=company%3Ac-1#business-profile');
        expect(await violations()).toEqual([]);
    });

    it('tells a Cashier to ask an Admin', () => {
        render(
            <CounterPage
                counters={choices}
                till={{ ...till, registered: false }}
                backOffice={false}
                profileLink={null}
            />,
        );

        expect(
            screen.getByText(
                'Ask an Admin to add it under Settings, in Business profile.',
            ),
        ).toBeTruthy();
    });
});
