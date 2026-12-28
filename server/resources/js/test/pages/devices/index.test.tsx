import {
    cleanup,
    fireEvent,
    render,
    screen,
    within,
} from '@testing-library/react';
import axe from 'axe-core';
import { afterEach, describe, expect, it, vi } from 'vitest';
import DevicesIndex from '@/pages/devices/index';
import { formState, page } from '@/test/inertia';

vi.mock('@inertiajs/react', () => import('@/test/inertia'));

/*
 * Counters and devices (ADR 0022, ADR 0035 §8): a web counter shows as one,
 * opens at /counter, and offers no sign-up code; a counter app's counter
 * does.
 */

afterEach(() => {
    cleanup();
    delete page.props.canViewBills;
});

const tillPc = {
    id: 'd-1',
    name: 'Till PC',
    status: 'active' as const,
    branch: 'Pune',
    counter: 'Till 1',
    fingerprint: 'ABCD EFGH',
    app_version: '1.0.0',
    key_protection: 'tpm' as const,
    last_seen_at: null,
    signed_up_at: null,
    approved_by: 'Asha',
    reason: null,
    awaits_handover: false,
    handover: null,
    attention: null,
    sync: {
        last_pull_at: null,
        last_push_at: null,
        outbox_count: 0,
        outbox_oldest_at: null,
        outbox_reported_at: null,
        outbox_warning: null,
        posted: 7,
        waiting_to_post: 0,
        bills_held: 1,
        figures_differ: 2,
        counter_id: 'c-pc',
        held: 0,
    },
};

const heldBill = {
    id: 'h-1',
    device: 'Till PC',
    counter: 'Till 1',
    counter_code: 'T1',
    kind: 'sales_invoice',
    exchange: false,
    number: 'T1/2627/0009',
    date: '2026-12-22',
    reason: 'figures_inconsistent',
    detail: 'The lines and round-off come to ₹100.00, but the bill’s total is ₹99.00.',
    accept_refusal: null as string | null,
    held_at: null,
    can_decide: true,
};
const heldPayOut = {
    id: 'p-1',
    device: 'Till PC',
    counter: 'Till 1',
    counter_code: 'T1',
    what: 'petty_expense',
    direction: 'out' as const,
    amount_paise: 50_000,
    note: 'Tea for the staff',
    recorded_account: 'Rent',
    cashier: 'Asha',
    moved_at: '2026-12-22T10:15:00+05:30',
    reason: 'account_not_chosen',
    detail: '“Rent” isn’t one of the company’s petty expense accounts.',
    held_at: null,
    can_decide: true,
    by_directors: false,
    accounts: [{ id: 'a-1', name: 'Staff welfare' }],
    director_id: null,
    directors: [],
    shared_note: null,
};

function renderPage(extra: Partial<Parameters<typeof DevicesIndex>[0]> = {}) {
    render(
        <DevicesIndex
            branches={[{ id: 'b-1', name: 'Pune' }]}
            counters={[
                {
                    id: 'c-web',
                    branch_id: 'b-1',
                    name: 'Web counter 1',
                    code: 'WEB1',
                    kind: 'web',
                    devices_in_use: 0,
                },
                {
                    id: 'c-pc',
                    branch_id: 'b-1',
                    name: 'Till 1',
                    code: 'T1',
                    kind: 'device',
                    devices_in_use: 1,
                },
            ]}
            devices={[]}
            held={[]}
            heldTotal={0}
            heldBills={[]}
            heldPayOuts={[]}
            canViewBills={false}
            confirmLength={8}
            {...extra}
        />,
    );
}

function counterRow(name: string): HTMLElement {
    return screen
        .getByText(name, { selector: 'span' })
        .closest('li') as HTMLElement;
}

describe('devices/index', () => {
    it('counts a counter’s bills and links to them for those who may see bills (ADR 0044)', () => {
        page.props.canViewBills = true;
        renderPage({ devices: [tillPc], canViewBills: true });

        expect(screen.getByText('Bills posted').nextSibling?.textContent).toBe(
            '7 (2 with figures that differ from the server’s)',
        );
        expect(screen.getByText('Bills held').nextSibling?.textContent).toBe(
            '1',
        );
        expect(
            screen
                .getByRole('link', { name: 'See this counter’s bills' })
                .getAttribute('href'),
        ).toBe('/bills?counter=c-pc');
    });

    it('hides the bills link from those who may not see bills', () => {
        renderPage({ devices: [tillPc] });

        expect(
            screen.queryByRole('link', { name: 'See this counter’s bills' }),
        ).toBeNull();
    });

    it('lists a held bill with its reason, accept and reject (ADR 0044)', async () => {
        renderPage({ heldBills: [heldBill] });

        const section = within(
            screen
                .getByRole('heading', { name: 'Bills held before posting' })
                .closest('section') as HTMLElement,
        );
        expect(section.getByText('Invoice T1/2627/0009')).toBeTruthy();
        expect(section.getByText('Figures don’t add up')).toBeTruthy();
        expect(section.getByText(heldBill.detail)).toBeTruthy();
        expect(
            section.getByRole('button', {
                name: 'Accept and post bill T1/2627/0009',
            }),
        ).toBeTruthy();
        expect(
            section.getByRole('button', { name: 'Reject bill T1/2627/0009' }),
        ).toBeTruthy();

        const result = await axe.run(document.body, {
            rules: {
                region: { enabled: false },
                'color-contrast': { enabled: false },
            },
        });
        expect(result.violations.map((violation) => violation.id)).toEqual([]);
    });

    it('offers only rejection for a bill in the old format', () => {
        const refusal =
            'This bill was sent before the bill format was fixed: it has no lines to post. Reject it, with the reason.';
        renderPage({
            heldBills: [
                { ...heldBill, reason: 'old_format', accept_refusal: refusal },
            ],
        });

        expect(screen.getByText('Sent in an old format')).toBeTruthy();
        expect(screen.getByText(refusal)).toBeTruthy();
        expect(
            screen.queryByRole('button', { name: /Accept and post/ }),
        ).toBeNull();
        expect(
            screen.getByRole('button', { name: 'Reject bill T1/2627/0009' }),
        ).toBeTruthy();
    });

    it('names the sender once when the device and its counter share a name', () => {
        renderPage({
            heldBills: [
                { ...heldBill, device: 'Till 1' },
                { ...heldBill, id: 'h-2', number: 'T1/2627/0010' },
            ],
        });

        expect(screen.getByText('Till 1 (counter T1)')).toBeTruthy();
        expect(screen.getByText('Till PC at Till 1')).toBeTruthy();
    });

    it('lists an exchange’s credit note, and offers only rejection when its bill was rejected (S7b-2)', () => {
        renderPage({
            heldBills: [
                {
                    ...heldBill,
                    kind: 'credit_note',
                    number: 'T1/R2627/0002',
                    exchange: true,
                    reason: 'bill_rejected',
                    accept_refusal:
                        'Its bill was rejected, so this credit note can only be rejected too. Reject it, with the reason.',
                },
            ],
        });

        expect(
            screen.getByText('Exchange: credit note T1/R2627/0002'),
        ).toBeTruthy();
        expect(screen.getByText('Its bill was rejected')).toBeTruthy();
        expect(
            screen.queryByRole('button', { name: /Accept and post/ }),
        ).toBeNull();
        expect(
            screen.getByRole('button', {
                name: 'Reject credit note T1/R2627/0002',
            }),
        ).toBeTruthy();
    });

    it('says why a note returning more than is left can only be rejected (S7b-2)', () => {
        const refusal =
            'Accepting can’t post it: the bill’s credit notes in the books already return what is left of it. Reject it, with the reason.';
        renderPage({
            heldBills: [
                {
                    ...heldBill,
                    kind: 'credit_note',
                    number: 'T1/R2627/0003',
                    reason: 'return_exceeds_sale',
                    detail: 'Line 1 returns 1 pc of “Neem soap”, but none of it is left on the bill.',
                    accept_refusal: refusal,
                },
            ],
        });

        expect(screen.getByText('Returns more than is left')).toBeTruthy();
        expect(screen.getByText(refusal)).toBeTruthy();
        expect(
            screen.queryByRole('button', { name: /Accept and post/ }),
        ).toBeNull();
        expect(
            screen.getByRole('button', {
                name: 'Reject credit note T1/R2627/0003',
            }),
        ).toBeTruthy();
    });

    it('offers to accept a note whose bill is in the books now (S7b-2)', () => {
        renderPage({
            heldBills: [
                {
                    ...heldBill,
                    kind: 'credit_note',
                    number: 'T1/R2627/0004',
                    reason: 'bill_posted',
                    detail: 'Its bill T1/2627/0009 is in the books now. Accept this credit note to post it.',
                },
            ],
        });

        expect(screen.getByText('Its bill is in the books now')).toBeTruthy();
        expect(
            screen.getByRole('button', {
                name: 'Accept and post credit note T1/R2627/0004',
            }),
        ).toBeTruthy();
    });

    it('keeps counting what a revoked device sent, under Revoked and rejected (S7b-2)', () => {
        renderPage({
            devices: [
                {
                    ...tillPc,
                    status: 'revoked' as const,
                    reason: 'PC replaced',
                    sync: {
                        ...tillPc.sync,
                        posted: 10,
                        bills_held: 0,
                        held: 1,
                    },
                },
            ],
        });

        const section = within(
            screen
                .getByRole('heading', { name: 'Revoked and rejected' })
                .closest('section') as HTMLElement,
        );
        expect(section.getByText('Bills posted').nextSibling?.textContent).toBe(
            '10 (2 with figures that differ from the server’s)',
        );
        expect(
            section.getByText('Held for review').nextSibling?.textContent,
        ).toBe('1');
    });

    it('asks for the last numbers in each open financial year of a replaced PC (ADR 0037 amendment)', async () => {
        const examples = (year: string) => ({
            invoice_example: `T1/${year}/00001`,
            bill_of_supply_example: `T1/B${year}/0001`,
            credit_note_example: `T1/R${year}/0001`,
        });
        formState.errors = {
            'earlier.2025.last_invoice':
                'Enter one number for each financial year: 2025-26 already has T1/2526/00002.',
        };
        renderPage({
            devices: [
                {
                    ...tillPc,
                    status: 'revoked' as const,
                    reason: 'PC replaced',
                    awaits_handover: true,
                    handover: {
                        year: '2026-27',
                        ...examples('2627'),
                        earlier: [
                            {
                                year: 2025,
                                label: '2025-26',
                                ...examples('2526'),
                            },
                        ],
                    },
                },
            ],
        });

        const current = within(
            screen.getByRole('group', { name: 'Financial year 2026-27' }),
        );
        const earlier = within(
            screen.getByRole('group', { name: 'Financial year 2025-26' }),
        );
        expect(
            current
                .getByLabelText('Last invoice number on its receipts')
                .getAttribute('name'),
        ).toBe('last_invoice');
        const earlierInvoice = earlier.getByLabelText(
            'Last invoice number on its receipts',
        );
        expect(earlierInvoice.getAttribute('name')).toBe(
            'earlier[2025][last_invoice]',
        );
        expect(earlierInvoice.getAttribute('data-field')).toBe(
            'earlier.2025.last_invoice',
        );
        expect(
            (earlierInvoice.getAttribute('aria-describedby') ?? '')
                .split(' ')
                .map((id) => document.getElementById(id)?.textContent)
                .join(' | '),
        ).toBe(
            'Like T1/2526/00001 | Enter one number for each financial year: 2025-26 already has T1/2526/00002.',
        );
        expect(earlier.getByText('Like T1/B2526/0001')).toBeTruthy();
        const results = await axe.run(document.body);
        expect(results.violations).toEqual([]);
        formState.errors = {};
    });

    it('lists a held pay-out with the three ways to post it (S7b-3b)', async () => {
        renderPage({ heldPayOuts: [heldPayOut] });

        const section = within(
            screen
                .getByRole('heading', { name: 'Pay-outs held before posting' })
                .closest('section') as HTMLElement,
        );
        expect(section.getByText('Petty expense ₹500')).toBeTruthy();
        expect(section.getByText('Not a petty expense account')).toBeTruthy();
        expect(section.getByText('Rent')).toBeTruthy();
        expect(section.getByText(heldPayOut.detail)).toBeTruthy();
        expect(section.getAllByRole('radio')).toHaveLength(3);
        expect(
            section.getByRole('button', { name: 'Decide and post' }),
        ).toBeTruthy();

        const result = await axe.run(document.body, {
            rules: {
                region: { enabled: false },
                'color-contrast': { enabled: false },
            },
        });
        expect(result.violations.map((violation) => violation.id)).toEqual([]);
    });

    it('offers only “as recorded” for a director’s loan held, by its name', () => {
        renderPage({
            heldPayOuts: [
                {
                    ...heldPayOut,
                    what: 'owner_drawings',
                    reason: 'account_archived',
                    recorded_account: null,
                    by_directors: true,
                },
            ],
        });

        expect(screen.getByText('Director’s loan: cash out ₹500')).toBeTruthy();
        const section = within(
            screen
                .getByRole('heading', { name: 'Pay-outs held before posting' })
                .closest('section') as HTMLElement,
        );
        expect(section.getAllByRole('radio')).toHaveLength(1);
        expect(screen.queryByText('Account it named')).toBeNull();
        // No director yet: where to add one.
        expect(
            section
                .getByRole('link', { name: 'Add one on the Companies page' })
                .getAttribute('href'),
        ).toBe('/companies');
    });

    it('asks which director a held cash move is, and shows the checks on that director’s balance (S7b-3c)', async () => {
        const debit =
            'This leaves Vikram Rao’s loan account in debit by ₹3,000: the company would be lending to a director. Section 185 of the Companies Act, 2013 restricts loans to directors, and income tax can treat them as a deemed dividend (the Income-tax Act, 2025).';
        const shared =
            'The shared Directors’ loan account still holds ₹1,600 Dr not yet split by director, so this check may be too low.';
        renderPage({
            heldPayOuts: [
                {
                    ...heldPayOut,
                    what: 'owner_drawings',
                    reason: 'director_not_named',
                    detail: 'It doesn’t name the director whose loan it is.',
                    recorded_account: null,
                    by_directors: true,
                    directors: [
                        { id: 'd-1', name: 'Vikram Rao', warnings: [debit] },
                        { id: 'd-2', name: 'Meena Rao', warnings: [] },
                    ],
                    shared_note: shared,
                },
            ],
        });

        expect(screen.getByText('No director named')).toBeTruthy();
        const director = screen.getByLabelText('Director') as HTMLSelectElement;
        expect(director.value).toBe('');
        expect(screen.queryByRole('status')).toBeNull();

        fireEvent.change(director, { target: { value: 'd-1' } });
        const status = screen.getByRole('status');
        expect(status.textContent).toContain(debit);
        expect(status.textContent).toContain(shared);
        expect(director.getAttribute('aria-describedby')).toContain(status.id);

        // Nothing to warn about on her balance: no shared line either.
        fireEvent.change(director, { target: { value: 'd-2' } });
        expect(screen.queryByRole('status')).toBeNull();

        const results = await axe.run(document.body, {
            rules: {
                region: { enabled: false },
                'color-contrast': { enabled: false },
            },
        });
        expect(results.violations.map((violation) => violation.id)).toEqual([]);
    });

    it('waits for an Admin to decide a held pay-out where the user may not', () => {
        renderPage({ heldPayOuts: [{ ...heldPayOut, can_decide: false }] });

        expect(
            screen.getByText('Waiting for an Admin to decide it.'),
        ).toBeTruthy();
        expect(
            screen.queryByRole('button', { name: 'Decide and post' }),
        ).toBeNull();
    });

    it('waits for an Admin where the user may not decide', () => {
        renderPage({ heldBills: [{ ...heldBill, can_decide: false }] });

        expect(
            screen.getByText('Waiting for an Admin to accept or reject it.'),
        ).toBeTruthy();
        expect(
            screen.queryByRole('button', { name: /Reject bill/ }),
        ).toBeNull();
    });
    it('warns before approving a PC that keeps its key in software (A2-1)', () => {
        const waiting = {
            ...tillPc,
            id: 'd-2',
            name: 'Back PC',
            status: 'pending' as const,
            counter: null,
            sync: null,
            approved_by: null,
        };
        renderPage({
            devices: [
                { ...waiting, key_protection: 'software' as const },
                { ...waiting, id: 'd-3', name: 'Chip PC' },
            ],
        });

        const notes = screen.getAllByRole('note');
        expect(notes).toHaveLength(1);
        expect(notes[0]?.textContent).toContain(
            'Key kept in software (no TPM).',
        );
        expect(notes[0]?.closest('li')?.textContent).toContain('Back PC');
    });

    it('shows a web counter as one, with its link and no sign-up code', async () => {
        renderPage();

        const web = within(counterRow('Web counter 1'));
        expect(web.getByText('Web counter')).toBeTruthy();
        expect(
            web
                .getByRole('link', { name: 'Open Web counter 1 at /counter' })
                .getAttribute('href'),
        ).toBe('/counter?counter=c-web');
        expect(web.queryByRole('button', { name: /sign-up code/ })).toBeNull();

        const pc = within(counterRow('Till 1'));
        expect(
            pc.getByRole('button', { name: 'Create sign-up code for Till 1' }),
        ).toBeTruthy();
        expect(pc.queryByText('Web counter')).toBeNull();

        const result = await axe.run(document.body, {
            rules: {
                region: { enabled: false },
                'color-contrast': { enabled: false },
            },
        });
        expect(result.violations.map((violation) => violation.id)).toEqual([]);
    });

    it('asks where a new counter bills, and says the choice is permanent', () => {
        renderPage();

        expect(
            screen.getByRole('radio', { name: 'On a PC with the counter app' }),
        ).toBeTruthy();
        expect(
            screen.getByRole('radio', {
                name: 'In the browser, as a web counter at /counter',
            }),
        ).toBeTruthy();
        expect(
            screen.getByText(
                'This choice is permanent. To switch later, create a new counter with a new code and archive this one.',
            ),
        ).toBeTruthy();
    });
});
