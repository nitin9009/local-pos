import {
    cleanup,
    fireEvent,
    render,
    screen,
    within,
} from '@testing-library/react';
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
    canSeeLedger: true,
    balances: [],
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
        expect(
            screen.queryByRole('link', { name: 'Add a customer or supplier' }),
        ).toBeNull();

        cleanup();
        render(<PartiesIndex {...props} parties={[]} hasArchived />);
        expect(screen.getByText('No active parties')).toBeTruthy();
        expect(
            screen
                .getByRole('link', { name: 'Show archived parties' })
                .getAttribute('href'),
        ).toContain('archived=1');
    });

    it('Add a customer or supplier: the place of supply follows the registration', async () => {
        expect(
            await violations(<PartyPage {...options} party={null} />),
        ).toEqual([]);

        // Registered: a GSTIN, and the state from its first two digits.
        const registration = screen.getByLabelText('GST registration');
        fireEvent.change(registration, { target: { value: 'regular' } });
        const gstin = screen.getByLabelText('GSTIN');
        fireEvent.change(gstin, { target: { value: '07AAPFU0939F' } });
        expect(screen.getByText('07 Delhi')).toBeTruthy();
        expect(screen.queryByLabelText('State (place of supply)')).toBeNull();

        // A consumer: the business's own state to start with.
        fireEvent.change(registration, { target: { value: 'consumer' } });
        expect(
            screen
                .getByLabelText('GSTIN (if registered)')
                .hasAttribute('required'),
        ).toBe(false);
        expect(
            (
                screen.getByLabelText(
                    'State (place of supply)',
                ) as HTMLSelectElement
            ).value,
        ).toBe('27');

        // Overseas: 96 Foreign Country, no GSTIN and no PIN code.
        fireEvent.change(registration, { target: { value: 'overseas' } });
        expect(screen.queryByLabelText(/^GSTIN/)).toBeNull();
        expect(screen.getByText('96 Foreign Country')).toBeTruthy();
        expect(screen.queryByLabelText('PIN code')).toBeNull();

        // A supplier only has no customer group.
        fireEvent.click(screen.getByRole('checkbox', { name: 'Customer' }));
        expect(screen.queryByLabelText('Customer group')).toBeNull();
    });

    it('Defaults a customer to Consumer, and switches to Regular once a valid GSTIN is typed', () => {
        render(<PartyPage {...options} party={null} />);
        const registration = screen.getByLabelText(
            'GST registration',
        ) as HTMLSelectElement;
        const supplier = screen.getByRole('checkbox', { name: 'Supplier' });

        // Only Customer is ticked; a supplier is usually registered.
        expect(registration.value).toBe('consumer');
        fireEvent.click(supplier);
        expect(registration.value).toBe('regular');
        fireEvent.click(supplier);
        expect(registration.value).toBe('consumer');

        // A wrong check character isn't a GSTIN yet; typed in small
        // letters, the right one is. The field stays where it was.
        const gstin = screen.getByLabelText('GSTIN (if registered)');
        fireEvent.change(gstin, { target: { value: '27AAPFU0939F1ZA' } });
        expect(registration.value).toBe('consumer');
        fireEvent.change(gstin, { target: { value: '27aapfu0939f1zv' } });
        expect(registration.value).toBe('regular');
        expect(
            screen.getByText(
                'Changed to Regular, because the party has a GSTIN.',
            ),
        ).toBeTruthy();
        expect(screen.getByLabelText('GSTIN')).toBe(gstin);
        expect(screen.getByText('27 Maharashtra')).toBeTruthy();

        // Someone's own choice stands, whatever is ticked.
        fireEvent.change(registration, { target: { value: 'composition' } });
        fireEvent.click(supplier);
        fireEvent.change(gstin, { target: { value: '27AAPFU0939F1ZV' } });
        expect(registration.value).toBe('composition');
    });

    it('Keeps a saved party’s registration, until a GSTIN is typed', () => {
        render(
            <PartyPage
                {...options}
                party={{
                    ...sharma,
                    registration_type: 'unregistered',
                    gstin: null,
                }}
            />,
        );
        const registration = screen.getByLabelText(
            'GST registration',
        ) as HTMLSelectElement;

        fireEvent.click(screen.getByRole('checkbox', { name: 'Supplier' }));
        expect(registration.value).toBe('unregistered');
        fireEvent.change(screen.getByLabelText('GSTIN (if registered)'), {
            target: { value: '29AAPFU0939F1ZR' },
        });
        expect(registration.value).toBe('regular');
    });

    it('Warns that anonymising can’t be undone and asks for the password', () => {
        render(<PartyPage {...options} party={sharma} />);
        fireEvent.click(
            screen.getByRole('button', { name: 'Anonymise this party' }),
        );
        expect(
            screen.getByText(/can’t be undone.*asked for your password/),
        ).toBeTruthy();
    });

    it('Shows the balance in each company, and won’t anonymise while one is open', async () => {
        const balances = [
            {
                company_id: 'c-1',
                company: 'Gwalior POS',
                balance_paise: 500_000,
                ledger: true,
            },
            {
                company_id: 'c-2',
                company: 'Indore POS',
                balance_paise: 0,
                ledger: false,
            },
        ];
        expect(
            await violations(
                <PartyPage {...options} party={sharma} balances={balances} />,
            ),
        ).toEqual([]);

        const shown = screen.getByRole('region', {
            name: 'Balance by company',
        });
        expect(
            within(shown)
                .getByRole('link', { name: 'Gwalior POS' })
                .getAttribute('href'),
        ).toContain('company=c-1');
        expect(shown.textContent).toContain('₹5,000 Dr');
        // Not a link without the right to see that company's books.
        expect(
            within(shown).queryByRole('link', { name: 'Indore POS' }),
        ).toBeNull();
        expect(shown.textContent).toContain('₹0');

        const button = screen.getByRole('button', {
            name: 'Anonymise this party',
        }) as HTMLButtonElement;
        expect(button.disabled).toBe(true);
        expect(
            document.getElementById(
                button.getAttribute('aria-describedby') ?? '',
            )?.textContent,
        ).toBe(
            'Not possible while Sharma Traders has a balance of ₹5,000 Dr in Gwalior POS.',
        );

        cleanup();
        render(
            <PartyPage
                {...options}
                party={sharma}
                balances={[
                    { ...balances[0] },
                    { ...balances[1], balance_paise: -2_000 },
                ]}
            />,
        );
        expect(
            screen.getByText(
                'Not possible while Sharma Traders has a balance in 2 companies.',
            ),
        ).toBeTruthy();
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
                    groups={[
                        {
                            id: 'g-1',
                            name: 'Wholesale',
                            customers: 3,
                            price_list: { id: 'l-1', name: 'Trade prices' },
                        },
                    ]}
                    archivedGroups={[{ id: 'g-2', name: 'Staff' }]}
                    nameMax={60}
                    canManage
                    canManageWholeBusiness
                    canSeePriceLists
                />,
            ),
        ).toEqual([]);
        expect(screen.getByText('3 customers')).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Trade prices' })).toBeTruthy();
        expect(screen.getByRole('button', { name: /Restore/ })).toBeTruthy();
    });
});
