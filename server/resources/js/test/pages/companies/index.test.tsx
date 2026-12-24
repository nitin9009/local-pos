import {
    cleanup,
    fireEvent,
    render,
    screen,
    within,
} from '@testing-library/react';
import axe from 'axe-core';
import { afterEach, describe, expect, it, vi } from 'vitest';
import CompaniesIndex from '@/pages/companies/index';

vi.mock('@inertiajs/react', () => import('@/test/inertia'));

/*
 * Companies and branches (ADR 0045): each company with its GSTIN, state,
 * books and branches; adding a company, whose GSTIN decides its state,
 * and a branch.
 */

afterEach(() => cleanup());

const gwalior = {
    id: 'co-1',
    name: 'Gwalior POS',
    legal_name: null,
    gstin: '23ZZZCQ9999Z1Z0',
    state: 'Madhya Pradesh',
    books_begin_on: '2026-04-01',
    branches: [{ id: 'br-1', name: 'Gwalior', code: 'GWL' }],
    can_add_branch: true,
};

const states = [
    { code: '23', name: 'Madhya Pradesh' },
    { code: '27', name: 'Maharashtra' },
];

function renderPage(extra: Partial<Parameters<typeof CompaniesIndex>[0]> = {}) {
    render(
        <CompaniesIndex
            companies={[gwalior]}
            canAdd
            states={states}
            defaultBooksBegin="2026-04-01"
            {...extra}
        />,
    );
}

describe('companies/index', () => {
    it('lists a company with its GSTIN, state, books and branches, and both forms', async () => {
        renderPage();

        const list = within(
            screen
                .getByRole('heading', { name: 'Companies' })
                .closest('section') as HTMLElement,
        );
        expect(list.getByText('Gwalior POS')).toBeTruthy();
        expect(list.getByText('23ZZZCQ9999Z1Z0')).toBeTruthy();
        expect(list.getByText('Madhya Pradesh')).toBeTruthy();
        expect(list.getByText('1 Apr 2026')).toBeTruthy();
        expect(list.getByText('Gwalior (GWL)')).toBeTruthy();
        expect(
            screen.getByRole('button', { name: 'Add company' }),
        ).toBeTruthy();
        expect(screen.getByRole('button', { name: 'Add branch' })).toBeTruthy();
        expect(
            (screen.getByLabelText('Books begin on') as HTMLInputElement).value,
        ).toBe('2026-04-01');

        const result = await axe.run(document.body, {
            rules: {
                region: { enabled: false },
                'color-contrast': { enabled: false },
            },
        });
        expect(result.violations.map((violation) => violation.id)).toEqual([]);
    });

    it('takes the state from a GSTIN, and asks for it only without one', () => {
        renderPage();

        expect(screen.getByLabelText('State')).toBeTruthy();

        fireEvent.change(
            screen.getByLabelText('GSTIN (leave blank if not registered)'),
            { target: { value: '27aaacq9999q1z3' } },
        );

        expect(screen.queryByLabelText('State')).toBeNull();
        expect(
            screen.getByText('State: Maharashtra (from the GSTIN)'),
        ).toBeTruthy();
    });

    it('offers no forms to someone who may only see companies', () => {
        renderPage({
            canAdd: false,
            companies: [{ ...gwalior, can_add_branch: false }],
        });

        expect(
            screen.queryByRole('button', { name: 'Add company' }),
        ).toBeNull();
        expect(screen.queryByRole('button', { name: 'Add branch' })).toBeNull();
    });

    it('says so when there is no company to show', () => {
        renderPage({ companies: [], canAdd: false });

        expect(screen.getByText('No companies to show')).toBeTruthy();
    });
});
