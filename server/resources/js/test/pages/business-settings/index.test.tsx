import { cleanup, render, screen, within } from '@testing-library/react';
import axe from 'axe-core';
import type { ComponentProps } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import BusinessSettings from '@/pages/business-settings/index';
import { formState } from '@/test/inertia';

vi.mock('@inertiajs/react', () => import('@/test/inertia'));

/*
 * Settings → Business profile (ADR 0035 §10): the company's name, legal
 * name, state and GSTIN, and the address printed on its bills.
 */
afterEach(() => {
    cleanup();
    formState.errors = {};
});

const profile = {
    company_id: 'c-1',
    name: 'Asha Stores',
    legal_name: null,
    gstin: '23ZZZCQ9999Z1Z0',
    state_code: '23',
    address: '12 Main Road, Bhopal',
    signatory_name: 'Asha Verma',
    turnover_undeclared: false,
    turnover_link: null,
    one_of: 1,
    can_change: true,
    states: [
        { code: '23', name: 'Madhya Pradesh' },
        { code: '27', name: 'Maharashtra' },
    ],
};

function renderPage(
    more: Partial<ComponentProps<typeof BusinessSettings>> = {},
) {
    return render(
        <BusinessSettings
            level="tenant"
            levels={[{ value: 'tenant', label: 'Whole business' }]}
            settings={[]}
            codes={{ branch: 'MAIN', counter: 'C1' }}
            seriesProblem={null}
            businessProfile={profile}
            {...more}
        />,
    );
}

function section(): HTMLElement {
    return screen.getByRole('region', { name: 'Business profile' });
}

describe('business-settings/index, Business profile', () => {
    it('shows the profile with the address printed on bills, for an Admin to save', async () => {
        const { container } = renderPage();
        const form = within(section());

        expect(
            (form.getByLabelText('Business name') as HTMLInputElement).value,
        ).toBe('Asha Stores');
        expect(
            (
                form.getByLabelText(
                    'GSTIN (leave empty if not registered)',
                ) as HTMLInputElement
            ).value,
        ).toBe('23ZZZCQ9999Z1Z0');
        expect((form.getByLabelText('State') as HTMLSelectElement).value).toBe(
            '23',
        );
        expect(
            (
                form.getByLabelText(
                    'Address printed on bills',
                ) as HTMLInputElement
            ).value,
        ).toBe('12 Main Road, Bhopal');
        const signatory = form.getByLabelText(
            'Signatory name printed on bills',
        ) as HTMLInputElement;
        expect(signatory.value).toBe('Asha Verma');
        expect(signatory.name).toBe('signatory_name');
        expect(
            document.getElementById('profile-signatory-hint')?.textContent,
        ).toBe(
            'Printed under “Authorised signatory”. Leave it empty to leave the line out.',
        );
        expect(
            form.getByRole('button', { name: 'Save business profile' }),
        ).toBeTruthy();
        expect(document.getElementById('business-profile')).toBe(section());

        const result = await axe.run(container, {
            rules: {
                region: { enabled: false },
                'color-contrast': { enabled: false },
            },
        });
        expect(result.violations.map((violation) => violation.id)).toEqual([]);
    });

    it('shows each refusal by its field', () => {
        formState.errors = {
            gstin: 'The GSTIN’s first two digits must be the state code, 27.',
            name: 'Give the company a name of up to 150 characters.',
        };
        renderPage();

        expect(
            document.getElementById('profile-gstin-error')?.textContent,
        ).toBe('The GSTIN’s first two digits must be the state code, 27.');
        expect(document.getElementById('profile-name-error')?.textContent).toBe(
            'Give the company a name of up to 150 characters.',
        );
    });

    it('is read-only for those who may not change it, and names the company when there are several', () => {
        renderPage({
            businessProfile: { ...profile, can_change: false, one_of: 2 },
        });
        const form = within(section());

        expect(
            (form.getByLabelText('Business name') as HTMLInputElement).disabled,
        ).toBe(true);
        expect(
            form.queryByRole('button', { name: 'Save business profile' }),
        ).toBeNull();
        expect(
            form.getByText(
                'You can see the business profile, but not change it.',
            ),
        ).toBeTruthy();
        expect(
            form.getByText(
                'This is Asha Stores. To see another company’s profile, choose it under Settings for.',
            ),
        ).toBeTruthy();
    });

    it('reminds a business with no turnover declared that HSN length goes by it', () => {
        renderPage({
            businessProfile: {
                ...profile,
                turnover_undeclared: true,
                turnover_link: '/e-invoicing',
            },
        });
        const form = within(section());

        expect(
            form.getByText(
                'Declare your turnover so the right HSN length applies.',
                { exact: false },
            ),
        ).toBeTruthy();
        expect(
            form
                .getByRole('link', { name: 'Declare it under E-invoicing' })
                .getAttribute('href'),
        ).toBe('/e-invoicing');
    });

    it('has no section before the business has a company', () => {
        renderPage({ businessProfile: null });

        expect(
            screen.queryByRole('region', { name: 'Business profile' }),
        ).toBeNull();
    });
});
