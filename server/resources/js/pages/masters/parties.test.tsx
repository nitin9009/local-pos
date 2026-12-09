import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import axe from 'axe-core';
import type { ComponentProps, ReactElement } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import CustomerGroups from '@/pages/masters/customer-groups';
import PartiesIndex from '@/pages/masters/parties';
import PartyPage from '@/pages/masters/party';
import { formState, page } from '@/test/inertia';

vi.mock('@inertiajs/react', () => import('@/test/inertia'));

/*
 * Customers and suppliers (ADR 0029) with axe, as the other masters pages:
 * every control labelled, ids unique, ARIA valid. "region" and
 * "color-contrast" are left out (no layout, no colours in jsdom).
 */
async function violations(ui: ReactElement): Promise<string[]> {
    const { container } = render(ui);
    const result = await axe.run(container, {
        rules: {
            region: { enabled: false },
            'color-contrast': { enabled: false },
        },
    });

    return result.violations.map(
        (violation) =>
            `${violation.id}: ${violation.nodes.map((node) => node.target.join(' ')).join(', ')}`,
    );
}

afterEach(() => {
    formState.errors = {};
    page.flash = {};
});

const options: Omit<ComponentProps<typeof PartyPage>, 'party'> = {
    registrationTypes: [
        { value: 'regular', label: 'Regular', registered: true },
        { value: 'composition', label: 'Composition', registered: true },
        { value: 'unregistered', label: 'Unregistered', registered: false },
        { value: 'consumer', label: 'Consumer', registered: false },
        { value: 'sez_unit', label: 'SEZ unit', registered: true },
        { value: 'sez_developer', label: 'SEZ developer', registered: true },
        { value: 'overseas', label: 'Overseas', registered: false },
    ],
    states: [
        { code: '07', name: 'Delhi' },
        { code: '27', name: 'Maharashtra' },
        { code: '29', name: 'Karnataka' },
    ],
    ownState: '27',
    groups: [{ id: 'g-1', name: 'Wholesale' }],
    limits: { name: 120, address: 250, city: 60, email: 254, creditDays: 365 },
    canManage: true,
    canManageWholeBusiness: true,
    canAnonymise: true,
};

const sharma = {
    id: 'p-1',
    name: 'Sharma Traders',
    is_customer: true,
    is_supplier: true,
    registration_type: 'regular',
    gstin: '29AAPFU0939F1ZR',
    state_code: '29',
    state: 'Karnataka',
    customer_group_id: 'g-1',
    group: 'Wholesale',
    phone: '98123 45621',
    email: 'accounts@sharma.example',
    address: '12 MG Road',
    city: 'Bengaluru',
    pin_code: '560001',
    credit_limit: '50000',
    credit_days: '30',
    archived: false,
    anonymised: false,
};

describe('customers and suppliers pages', () => {
    it('The list, with masked phones for a viewer, and “No active parties”', async () => {
        const props: ComponentProps<typeof PartiesIndex> = {
            parties: [
                {
                    id: 'p-1',
                    name: 'Ravi Kumar',
                    is_customer: true,
                    is_supplier: false,
                    registration_type: 'Consumer',
                    gstin: null,
                    group: 'Wholesale',
                    phone: '98xxxxxx21',
                    city: 'Pune',
                    archived: false,
                    anonymised: false,
                },
                {
                    id: 'p-2',
                    name: 'Anonymised party',
                    is_customer: true,
                    is_supplier: false,
                    registration_type: 'Consumer',
                    gstin: null,
                    group: null,
                    phone: null,
                    city: null,
                    archived: true,
                    anonymised: true,
                },
            ],
            next: 'p-2',
            hasArchived: false,
            filters: {
                q: '',
                kind: null,
                group: null,
                archived: false,
                after: null,
            },
            groups: [{ id: 'g-1', name: 'Wholesale' }],
            canManage: false,
        };

        expect(await violations(<PartiesIndex {...props} />)).toEqual([]);
        expect(screen.getByText('98xxxxxx21')).toBeTruthy();
        expect(screen.getByText('Anonymised')).toBeTruthy();
        expect(screen.queryByRole('link', { name: 'Add a party' })).toBeNull();

        cleanup();
        render(<PartiesIndex {...props} parties={[]} hasArchived />);
        expect(screen.getByText('No active parties')).toBeTruthy();
        expect(
            screen
                .getByRole('link', { name: 'Show archived parties' })
                .getAttribute('href'),
        ).toContain('archived=1');
    });

    it('Add a party: the place of supply follows the registration', async () => {
        expect(
            await violations(<PartyPage {...options} party={null} />),
        ).toEqual([]);

        // Registered: a GSTIN, and the state from its first two digits.
        const gstin = screen.getByLabelText('GSTIN');
        fireEvent.change(gstin, { target: { value: '07AAPFU0939F1ZV' } });
        expect(screen.getByText('07 Delhi')).toBeTruthy();
        expect(screen.queryByLabelText('State (place of supply)')).toBeNull();

        // A consumer: no GSTIN, the business's own state to start with.
        const registration = screen.getByLabelText('GST registration');
        fireEvent.change(registration, { target: { value: 'consumer' } });
        expect(screen.queryByLabelText('GSTIN')).toBeNull();
        expect(
            (
                screen.getByLabelText(
                    'State (place of supply)',
                ) as HTMLSelectElement
            ).value,
        ).toBe('27');

        // Overseas: 96 Foreign Country, and no PIN code.
        fireEvent.change(registration, { target: { value: 'overseas' } });
        expect(screen.getByText('96 Foreign Country')).toBeTruthy();
        expect(screen.queryByLabelText('PIN code')).toBeNull();

        // A supplier only has no customer group.
        fireEvent.click(screen.getByRole('checkbox', { name: 'Customer' }));
        expect(screen.queryByLabelText('Customer group')).toBeNull();
    });

    it('A party, with every error by its field and the warnings after saving', async () => {
        formState.errors = {
            gstin: '“Mill” already has this GSTIN.',
            phone: 'Enter a 10-digit Indian phone number, such as 98123 45621.',
        };
        page.flash = {
            partyWarnings: [
                'PIN code 560001 is not usually in Maharashtra. Check the PIN code and the state.',
            ],
        };

        expect(
            await violations(<PartyPage {...options} party={sharma} />),
        ).toEqual([]);
        expect(screen.getByRole('status').textContent).toContain(
            'PIN code 560001',
        );
        expect(
            screen.getByLabelText('Phone').getAttribute('aria-describedby'),
        ).toContain('party-phone-error');
        expect(
            screen.getByRole('button', { name: 'Anonymise this party' }),
        ).toBeTruthy();
    });

    it('Read-only for a viewer, with credit locked without the whole business', async () => {
        expect(
            await violations(
                <PartyPage
                    {...options}
                    party={{ ...sharma, phone: '98xxxxxx21' }}
                    canManage={false}
                    canManageWholeBusiness={false}
                    canAnonymise={false}
                />,
            ),
        ).toEqual([]);
        // Disabled by their fieldsets.
        expect(screen.getByLabelText('Phone').matches(':disabled')).toBe(true);
        expect(
            screen.getByLabelText('Credit limit (₹)').matches(':disabled'),
        ).toBe(true);
        expect(screen.queryByRole('button', { name: 'Save' })).toBeNull();
        expect(
            screen.queryByRole('button', { name: 'Anonymise this party' }),
        ).toBeNull();
    });

    it('An archived party has Restore; an anonymised one never does', async () => {
        expect(
            await violations(
                <PartyPage
                    {...options}
                    party={{ ...sharma, archived: true }}
                />,
            ),
        ).toEqual([]);
        expect(
            screen.getByRole('button', { name: 'Restore this party' }),
        ).toBeTruthy();

        cleanup();
        render(
            <PartyPage
                {...options}
                party={{
                    ...sharma,
                    name: 'Anonymised party',
                    phone: null,
                    email: null,
                    address: null,
                    city: null,
                    pin_code: null,
                    archived: true,
                    anonymised: true,
                }}
            />,
        );
        expect(screen.getByText('This party is anonymised.')).toBeTruthy();
        expect(
            screen.queryByRole('button', { name: 'Restore this party' }),
        ).toBeNull();
        expect(
            screen.queryByRole('button', { name: 'Anonymise this party' }),
        ).toBeNull();
    });

    it('Customer groups, with archived ones to restore', async () => {
        expect(
            await violations(
                <CustomerGroups
                    groups={[{ id: 'g-1', name: 'Wholesale', customers: 3 }]}
                    archivedGroups={[{ id: 'g-2', name: 'Staff' }]}
                    nameMax={60}
                    canManage
                    canManageWholeBusiness
                />,
            ),
        ).toEqual([]);
        expect(screen.getByText('3 customers')).toBeTruthy();
        expect(screen.getByRole('button', { name: /Restore/ })).toBeTruthy();
    });
});
