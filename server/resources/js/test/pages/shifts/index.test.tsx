import {
    cleanup,
    fireEvent,
    render,
    screen,
    within,
} from '@testing-library/react';
import axe from 'axe-core';
import type { ComponentProps } from 'react';
import { act } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { jsonCall } from '@/lib/json';
import ShiftsPage from '@/pages/shifts/index';
import { router } from '@/test/inertia';

vi.mock('@inertiajs/react', () => import('@/test/inertia'));
vi.mock('@/lib/json', () => ({ jsonCall: vi.fn() }));

/*
 * The Shifts page (S5-2, ADR 0042 amendment): a branch's open shifts,
 * closes waiting for approval and closed shifts, with their reports and
 * pay-outs. Every action is checked again on the server.
 */

afterEach(() => {
    cleanup();
    vi.mocked(jsonCall).mockReset();
    vi.restoreAllMocks();
});

type Props = ComponentProps<typeof ShiftsPage>;

const expected = {
    cash_paise: 229_900,
    upi_paise: 0,
    card_paise: 0,
    credit_paise: 0,
};

const branch: NonNullable<Props['branch']> = {
    id: 'b-1',
    name: 'Lashkar',
    may_approve: true,
    may_view_bills: false,
    today: '2026-12-23',
    open: [
        {
            id: 's-2',
            counter: 'Web counter 1',
            pay: ['owner_drawings', 'petty_expense'],
            business_date: '2026-12-23',
            opened_at: '2026-12-23T16:29:00+05:30',
            opened_by: 'Meena Cashier',
            holder: 'Meena Cashier',
            held_by_me: false,
            float_paise: 200_000,
            moves: [
                {
                    id: 'm-1',
                    direction: 'out',
                    reason: 'petty_expense',
                    amount_paise: 10_000,
                    note: 'Printer paper',
                    account: 'Printing and stationery',
                    voucher: 'CP/26-27/00001',
                    moved_at: '2026-12-23T17:00:00+05:30',
                    recorded_by: 'Asha Owner',
                    correctable: true,
                },
            ],
            expected: null,
            may_report: true,
        },
    ],
    awaiting: [
        {
            shift_id: 's-1',
            counter: 'Web counter 1',
            business_date: '2026-12-23',
            opened_at: '2026-12-23T10:00:00+05:30',
            closed_at: '2026-12-23T16:00:00+05:30',
            closed_by: 'Ravi Cashier',
            closed_by_me: false,
            may_approve: true,
            cash_paise: 228_900,
            upi_paise: null,
            card_paise: null,
            expected,
            difference_paise: -1_000,
        },
    ],
    closed: [
        {
            shift_id: 's-1',
            counter: 'Web counter 1',
            business_date: '2026-12-23',
            opened_at: '2026-12-23T10:00:00+05:30',
            opened_by: 'Ravi Cashier',
            closed_at: '2026-12-23T16:00:00+05:30',
            closed_by: 'Ravi Cashier',
            difference_paise: -1_000,
            status: 'waiting',
            self_approved: false,
            voucher: null,
            device: false,
            waiting_bills: 0,
            expected_differs: false,
        },
    ],
    next: 'cursor',
    pay_accounts: [{ id: 'a-1', name: 'Printing and stationery' }],
    by_directors: false,
    directors: [],
    loan_balances_paise: {},
    shared_loan_paise: 0,
    may_add_directors: false,
    directors_url: '/companies#directors-co-1',
};

async function violations(): Promise<string[]> {
    const result = await axe.run(document.body, {
        rules: {
            region: { enabled: false },
            'color-contrast': { enabled: false },
        },
    });

    return result.violations.map((one) => `${one.id}: ${one.help}`);
}

async function settle() {
    for (let round = 0; round < 3; round++) {
        await act(async () => {
            await new Promise((resolve) => setTimeout(resolve, 0));
        });
    }
}

const zReport = {
    final: true,
    company: { name: 'Gwalior Stores', gstin: null },
    branch: 'Lashkar',
    counter: 'Web counter 1',
    paper: 'a4',
    business_date: '2026-12-23',
    opened_at: '2026-12-23T10:00:00+05:30',
    opened_by: 'Ravi Cashier',
    closed_at: '2026-12-23T16:00:00+05:30',
    closed_by: 'Ravi Cashier',
    printed_at: '2026-12-23T18:00:00+05:30',
    float_paise: 200_000,
    handovers: [],
    bills: { count: 0, total_paise: 0, discount_paise: 0 },
    credit_notes: { count: 0, total_paise: 0 },
    exchanges: { count: 0, paid_paise: 0, refunded_paise: 0 },
    cleared: {
        count: 0,
        total_paise: 0,
        lines: 0,
        most_lines: 0,
    },
    modes: [{ mode: 'cash', taken_paise: 0, refunded_paise: 0 }],
    moves: [],
    move_totals: [],
    expected,
    count: {
        cash_paise: 228_900,
        upi_paise: null,
        card_paise: null,
        difference_paise: -1_000,
        blind: true,
    },
    close: {
        needs_approval: true,
        tolerance_paise: 0,
        voucher: null,
        counted_paise: 228_900,
    },
    approval: {
        by: 'Asha Owner',
        at: '2026-12-23T17:00:00+05:30',
        self_approved: true,
        recounted: false,
        voucher: 'CD/26-27/00001',
    },
    after_close: [],
};

describe('ShiftsPage', () => {
    it('shows the open shifts, the closes waiting and the closed shifts, with no accessibility violations', async () => {
        render(
            <ShiftsPage
                branches={[{ id: 'b-1', name: 'Lashkar' }]}
                branch={branch}
            />,
        );

        const open = screen.getByRole('region', { name: 'Open shifts' });
        expect(open.textContent).toContain('Web counter 1');
        expect(open.textContent).toContain(
            'Held by Meena Cashier · float ₹2,000',
        );
        expect(open.textContent).toContain(
            'Petty expense: Printing and stationery ₹100',
        );
        expect(
            screen.getByRole('region', { name: 'Closes waiting for approval' })
                .textContent,
        ).toContain('Web counter 1: ');
        const closed = screen.getByRole('table', {
            name: 'Closed shifts, newest first',
        });
        expect(closed.textContent).toContain('Short by ₹10');
        expect(closed.textContent).toContain('Waiting for approval');
        expect(screen.getByRole('link', { name: 'Older shifts' })).toBeTruthy();
        expect(await violations()).toEqual([]);
    });

    it('reprints a closed shift’s Z report', async () => {
        vi.mocked(jsonCall).mockResolvedValue({
            status: 200,
            data: {
                report: zReport,
            },
        } as never);
        render(
            <ShiftsPage
                branches={[{ id: 'b-1', name: 'Lashkar' }]}
                branch={branch}
            />,
        );

        fireEvent.click(
            screen.getByRole('button', { name: /^Z report of Web counter 1/ }),
        );
        await settle();

        const report = screen.getByRole('article', { name: 'Z report' });
        expect(report.textContent).toContain(
            'Approved by the person who closed it',
        );
        expect(report.textContent).toContain(
            'The difference is posted as CD/26-27/00001.',
        );
        // A4 paper: no roll button.
        expect(screen.queryByRole('button', { name: 'Print' })).toBeNull();
        expect(await violations()).toEqual([]);

        fireEvent.click(screen.getByRole('button', { name: 'Back' }));
        expect(screen.getByRole('heading', { name: 'Shifts' })).toBeTruthy();
    });

    it('marks an undone move and its correction, as the counter does, and undoes through the shift', async () => {
        vi.mocked(jsonCall).mockResolvedValue({
            status: 200,
            data: { shift: null, errors: null },
        } as never);
        const [first] = branch.open[0]?.moves ?? [];
        render(
            <ShiftsPage
                branches={[{ id: 'b-1', name: 'Lashkar' }]}
                branch={{
                    ...branch,
                    open: [
                        {
                            ...(branch.open[0] as (typeof branch.open)[0]),
                            moves: [
                                {
                                    ...(first as NonNullable<typeof first>),
                                    correctable: false,
                                    undone_by: {
                                        id: 'm-2',
                                        voucher: 'RV/26-27/00004',
                                    },
                                },
                                {
                                    id: 'm-2',
                                    direction: 'in',
                                    reason: 'correction',
                                    amount_paise: 10_000,
                                    note: null,
                                    account: null,
                                    voucher: 'RV/26-27/00004',
                                    moved_at: '2026-12-23T17:05:00+05:30',
                                    recorded_by: null,
                                    correctable: false,
                                    corrects_id: 'm-1',
                                    undone_by: null,
                                },
                                {
                                    ...(first as NonNullable<typeof first>),
                                    id: 'm-3',
                                    voucher: 'CP/26-27/00002',
                                },
                            ],
                        },
                    ],
                }}
            />,
        );

        const list = screen.getByRole('list', {
            name: 'Cash moves in this shift',
        });
        const [undone, correction] = within(list).getAllByRole('listitem');
        expect(
            within(undone as HTMLElement)
                .getByRole('link', { name: 'Undone · RV/26-27/00004' })
                .getAttribute('href'),
        ).toBe(`#${(correction as HTMLElement).id}`);
        expect(
            within(correction as HTMLElement)
                .getByRole('link', { name: /^Undoes Petty expense ₹100 of / })
                .getAttribute('href'),
        ).toBe(`#${(undone as HTMLElement).id}`);
        expect(
            within(list).getAllByRole('button', { name: 'Undo' }),
        ).toHaveLength(1);
        expect(await violations()).toEqual([]);

        fireEvent.click(within(list).getByRole('button', { name: 'Undo' }));
        fireEvent.click(screen.getByRole('button', { name: 'Yes, undo it' }));
        await settle();
        expect(vi.mocked(jsonCall).mock.calls[0]?.[0]).toContain(
            '/shifts/s-2/moves/m-3/undo',
        );
    });

    it('pairs an undone move with its correction in the report', async () => {
        vi.mocked(jsonCall).mockResolvedValue({
            status: 200,
            data: {
                report: {
                    ...zReport,
                    moves: [
                        {
                            id: 'm-1',
                            reason: 'owner_capital',
                            direction: 'in',
                            amount_paise: 100_000,
                            note: 'Staging undo test',
                            account: null,
                            voucher: 'CR/26-27/00005',
                            by: 'Asha Owner',
                            at: '2026-12-23T12:00:00+05:30',
                            day: '2026-12-23',
                            corrects_id: null,
                            flags: [],
                        },
                        {
                            id: 'm-2',
                            reason: 'correction',
                            direction: 'out',
                            amount_paise: 100_000,
                            note: null,
                            account: null,
                            voucher: 'RV/26-27/00004',
                            by: 'Asha Owner',
                            at: '2026-12-23T12:05:00+05:30',
                            day: '2026-12-23',
                            corrects_id: 'm-1',
                            flags: [],
                        },
                    ],
                    by_directors: true,
                },
            },
        } as never);
        render(
            <ShiftsPage
                branches={[{ id: 'b-1', name: 'Lashkar' }]}
                branch={branch}
            />,
        );

        fireEvent.click(
            screen.getByRole('button', { name: /^Z report of Web counter 1/ }),
        );
        await settle();

        const report = screen.getByRole('article', { name: 'Z report' });
        expect(report.textContent).toContain('Undone · RV/26-27/00004');
        expect(report.textContent).toMatch(
            /Undoes Director’s loan: cash in ₹1,000 of /,
        );
        expect(await violations()).toEqual([]);
    });
    it('shows what an undo warns about in its confirmation, and sends the tick with the same move', async () => {
        const warning =
            'This leaves Vikram Rao’s loan account in debit by ₹500: the company would be lending to a director.';
        vi.mocked(jsonCall)
            .mockResolvedValueOnce({
                status: 422,
                data: { errors: { acknowledge: [warning] } },
            } as never)
            .mockResolvedValueOnce({
                status: 200,
                data: { shift: null, errors: null },
            } as never);
        const [first] = branch.open[0]?.moves ?? [];
        render(
            <ShiftsPage
                branches={[{ id: 'b-1', name: 'Lashkar' }]}
                branch={{
                    ...branch,
                    open: [
                        {
                            ...(branch.open[0] as (typeof branch.open)[0]),
                            moves: [
                                {
                                    ...(first as NonNullable<typeof first>),
                                    id: 'm-3',
                                    direction: 'in',
                                    reason: 'owner_capital',
                                    amount_paise: 100_000,
                                    voucher: 'CR/26-27/00006',
                                },
                            ],
                        },
                    ],
                }}
            />,
        );

        fireEvent.click(screen.getByRole('button', { name: 'Undo' }));
        fireEvent.click(screen.getByRole('button', { name: 'Yes, undo it' }));
        await settle();

        const list = screen.getByRole('list', {
            name: 'Cash moves in this shift',
        });
        expect(within(list).getByRole('status').textContent).toBe(warning);
        const yes = screen.getByRole('button', { name: 'Yes, undo it' });
        expect((yes as HTMLButtonElement).disabled).toBe(true);
        expect(await violations()).toEqual([]);

        fireEvent.click(
            screen.getByRole('checkbox', {
                name: 'I understand: undo it anyway',
            }),
        );
        fireEvent.click(yes);
        await settle();

        const [refused, accepted] = vi.mocked(jsonCall).mock.calls;
        expect(refused?.[1]).toMatchObject({
            body: { acknowledge: false },
        });
        // The same correction, now ticked: a retry records it once.
        expect(accepted?.[1]).toMatchObject({
            body: {
                id: (refused?.[1] as { body: { id: string } }).body.id,
                acknowledge: true,
            },
        });
        expect(accepted?.[0]).toContain('/shifts/s-2/moves/m-3/undo');
    });

    it('lists each correction in the report directly under the move it undoes', async () => {
        const move = {
            note: null,
            account: null,
            by: 'Asha Owner',
            day: '2026-12-23',
            flags: [],
        };
        vi.mocked(jsonCall).mockResolvedValue({
            status: 200,
            data: {
                report: {
                    ...zReport,
                    moves: [
                        {
                            ...move,
                            id: 'm-1',
                            reason: 'owner_capital',
                            direction: 'in',
                            amount_paise: 100_000,
                            voucher: 'CR/26-27/00006',
                            at: '2026-12-23T12:00:00+05:30',
                            corrects_id: null,
                        },
                        {
                            ...move,
                            id: 'm-2',
                            reason: 'owner_drawings',
                            direction: 'out',
                            amount_paise: 50_000,
                            voucher: 'CP/26-27/00008',
                            at: '2026-12-23T12:02:00+05:30',
                            corrects_id: null,
                        },
                        {
                            ...move,
                            id: 'm-3',
                            reason: 'correction',
                            direction: 'out',
                            amount_paise: 100_000,
                            voucher: 'RV/26-27/00005',
                            at: '2026-12-23T12:05:00+05:30',
                            corrects_id: 'm-1',
                        },
                    ],
                    by_directors: true,
                },
            },
        } as never);
        render(
            <ShiftsPage
                branches={[{ id: 'b-1', name: 'Lashkar' }]}
                branch={branch}
            />,
        );

        fireEvent.click(
            screen.getByRole('button', { name: /^Z report of Web counter 1/ }),
        );
        await settle();

        const report = screen.getByRole('article', { name: 'Z report' });
        const text = report.textContent ?? '';
        const cashIn = text.indexOf('CR/26-27/00006');
        const correction = text.indexOf('Undoes Director’s loan: cash in');
        const cashOut = text.indexOf('CP/26-27/00008');
        expect(cashIn).toBeGreaterThan(-1);
        expect(correction).toBeGreaterThan(cashIn);
        expect(cashOut).toBeGreaterThan(correction);
    });

    it('records a pay-out on a shift someone else holds, then reloads the branch', async () => {
        vi.mocked(jsonCall).mockResolvedValue({
            status: 200,
            data: { shift: null, errors: null },
        } as never);
        const reload = vi.spyOn(router, 'reload');
        render(
            <ShiftsPage
                branches={[{ id: 'b-1', name: 'Lashkar' }]}
                branch={branch}
            />,
        );

        const open = screen.getByRole('region', { name: 'Open shifts' });
        fireEvent.click(
            within(open).getByRole('button', { name: 'Pay out or in' }),
        );
        fireEvent.click(
            screen.getByRole('radio', { name: 'Owner’s drawings' }),
        );
        fireEvent.change(screen.getByLabelText('Amount (₹)'), {
            target: { value: '500' },
        });
        fireEvent.change(screen.getByLabelText('What was it for?'), {
            target: { value: 'For home' },
        });
        fireEvent.click(
            screen.getByRole('button', { name: 'Record and post' }),
        );
        await settle();

        expect(vi.mocked(jsonCall).mock.calls[0]?.[0]).toContain(
            '/shifts/s-2/pay',
        );
        expect(vi.mocked(jsonCall).mock.calls[0]?.[1]).toMatchObject({
            method: 'POST',
            body: {
                reason: 'owner_drawings',
                amount_paise: 50_000,
                note: 'For home',
                account_id: null,
            },
        });
        expect(reload).toHaveBeenCalledWith({ only: ['branch'] });
    });

    it('says so when there is no branch to show', () => {
        render(<ShiftsPage branches={[]} branch={null} />);

        expect(screen.getByText('No shifts to show')).toBeTruthy();
    });
});
