import { OPEN_WORK_CHECK_MS, ShiftGate, useShiftActions } from '@local-pos/ui';
import type {
    AwaitingClose,
    ClosedShift,
    OpenShift,
    ShiftAnswer,
    ShiftMove,
    ShiftReportData,
    ShiftTools,
    TillShift,
} from '@local-pos/ui';
import {
    act,
    cleanup,
    fireEvent,
    render,
    screen,
    within,
} from '@testing-library/react';
import axe from 'axe-core';
import { afterEach, describe, expect, it, vi } from 'vitest';

/*
 * Shifts at the web counter (S5-1, ADR 0042): with shifts required, the
 * billing screen shows only in an open shift the user holds; otherwise the
 * user opens one or takes over the one open. The holder moves cash to and
 * from the safe and closes with a blind count, by notes and coins if they
 * like; a close beyond the tolerance waits for approval, which the closer
 * gives only when nobody else may.
 */

afterEach(() => {
    cleanup();
});

const expected = {
    cash_paise: 229_900,
    upi_paise: 0,
    card_paise: 0,
    credit_paise: 0,
};

function openShift(overrides: Partial<OpenShift> = {}): OpenShift {
    return {
        id: '019b0000-0000-7000-8000-000000000001',
        business_date: '2026-12-23',
        opened_at: '2026-12-23T18:00:00+05:30',
        opened_by: 'Ravi Cashier',
        holder: 'Ravi Cashier',
        held_by_me: true,
        float_paise: 200_000,
        moves: [],
        expected: null,
        may_report: false,
        ...overrides,
    };
}

function shift(overrides: Partial<TillShift> = {}): TillShift {
    return {
        required: true,
        blind_count: true,
        may_own: true,
        may_approve: false,
        open: null,
        awaiting: [],
        today: '2026-12-23',
        pay: { reasons: [], accounts: [], warn_above_paise: 1_000_000 },
        ...overrides,
    };
}

function answer(state: TillShift): ShiftAnswer & { closed: null } {
    return { shift: state, errors: null, closed: null };
}

function tools(overrides: Partial<ShiftTools> = {}): ShiftTools {
    return {
        open: vi.fn(() => Promise.resolve(answer(shift()))),
        takeOver: vi.fn(() => Promise.resolve(answer(shift()))),
        moveCash: vi.fn(() => Promise.resolve(answer(shift()))),
        close: vi.fn(() => Promise.resolve(answer(shift()))),
        approve: vi.fn(() => Promise.resolve(answer(shift()))),
        pay: vi.fn(() => Promise.resolve(answer(shift()))),
        undo: vi.fn(() => Promise.resolve(answer(shift()))),
        report: vi.fn(() => Promise.reject(new Error('no report'))),
        refresh: vi.fn(() => Promise.resolve(answer(shift()))),
        ...overrides,
    };
}

function gate(state: TillShift, using: ShiftTools, openWork = () => false) {
    return render(
        <ShiftGate
            shift={state}
            tools={using}
            formatDate={(date) => `on ${date}`}
            formatDateTime={(iso) => `at ${iso}`}
            formatTime={(iso) => `time ${iso}`}
            openWork={openWork}
        >
            <p>Billing screen</p>
        </ShiftGate>,
    );
}

async function settle() {
    for (let round = 0; round < 3; round++) {
        await act(async () => {
            await new Promise((resolve) => setTimeout(resolve, 0));
        });
    }
}

async function violations(): Promise<string[]> {
    const result = await axe.run(document.body, {
        rules: {
            region: { enabled: false },
            'color-contrast': { enabled: false },
        },
    });

    return result.violations.map((one) => `${one.id}: ${one.help}`);
}

describe('opening a shift', () => {
    it('asks for the float before billing, and bills once the shift is open', async () => {
        const open = vi.fn(() =>
            Promise.resolve(answer(shift({ open: openShift() }))),
        );
        gate(shift(), tools({ open }));

        expect(screen.queryByText('Billing screen')).toBeNull();
        expect(await violations()).toEqual([]);

        fireEvent.change(screen.getByLabelText('Float in the drawer (₹)'), {
            target: { value: '2,000' },
        });
        fireEvent.click(screen.getByRole('button', { name: 'Open the shift' }));
        await settle();

        expect(open).toHaveBeenCalledWith(expect.any(String), 200_000);
        expect(screen.getByText('Billing screen')).toBeTruthy();
        expect(
            screen.getByText(
                'Shift of on 2026-12-23, opened time 2026-12-23T18:00:00+05:30 · float ₹2,000',
            ),
        ).toBeTruthy();
    });

    it('refuses a float that isn’t an amount, under the field', async () => {
        const open = vi.fn();
        gate(shift(), tools({ open }));

        fireEvent.change(screen.getByLabelText('Float in the drawer (₹)'), {
            target: { value: 'two thousand' },
        });
        fireEvent.click(screen.getByRole('button', { name: 'Open the shift' }));
        await settle();

        expect(open).not.toHaveBeenCalled();
        expect(
            screen
                .getByLabelText('Float in the drawer (₹)')
                .getAttribute('aria-invalid'),
        ).toBe('true');
        expect(
            screen.getByText('Type the float as an amount, 0 or more.'),
        ).toBeTruthy();
    });

    it('bills without a shift when shifts aren’t required', () => {
        gate(shift({ required: false, may_own: false }), tools());

        expect(screen.getByText('Billing screen')).toBeTruthy();
    });
});

describe('taking a shift over', () => {
    it('offers to take over a shift another cashier holds, with an optional count', async () => {
        const takeOver = vi.fn(() =>
            Promise.resolve(answer(shift({ open: openShift() }))),
        );
        gate(
            shift({
                open: openShift({ held_by_me: false, holder: 'Meena Cashier' }),
            }),
            tools({ takeOver }),
        );

        expect(screen.queryByText('Billing screen')).toBeNull();
        expect(screen.getByText(/held by Meena Cashier\./)).toBeTruthy();
        expect(await violations()).toEqual([]);

        fireEvent.click(screen.getByRole('button', { name: 'Take over' }));
        await settle();

        expect(takeOver).toHaveBeenCalledWith(null);
        expect(screen.getByText('Billing screen')).toBeTruthy();
    });

    it('tells someone who may not take shifts over that they can’t bill here', () => {
        gate(
            shift({
                may_own: false,
                open: openShift({ held_by_me: false }),
            }),
            tools(),
        );

        expect(
            screen.getByText(/so you can’t bill here until it is closed\./),
        ).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'Take over' })).toBeNull();
    });
});

describe('cash to and from the safe', () => {
    it('records a drop to the safe, and undoes a move after asking', async () => {
        const drop = {
            id: '019b0000-0000-7000-8000-0000000000aa',
            direction: 'out' as const,
            reason: 'safe_drop',
            amount_paise: 50_000,
            note: null,
            account: null,
            voucher: null,
            moved_at: '2026-12-23T19:00:00+05:30',
            recorded_by: null,
            correctable: true,
        };
        const moveCash = vi.fn(() =>
            Promise.resolve(
                answer(shift({ open: openShift({ moves: [drop] }) })),
            ),
        );
        gate(shift({ open: openShift() }), tools({ moveCash }));

        fireEvent.click(
            screen.getByRole('button', { name: 'Cash to the safe' }),
        );
        fireEvent.change(screen.getByLabelText('Amount (₹)'), {
            target: { value: '500' },
        });
        fireEvent.click(screen.getByRole('button', { name: 'Record' }));
        await settle();

        expect(moveCash).toHaveBeenCalledWith({
            id: expect.any(String),
            reason: 'safe_drop',
            amount_paise: 50_000,
            note: null,
        });
        expect(
            screen.getByText(
                'Cash to the safe ₹500, at 2026-12-23T19:00:00+05:30',
            ),
        ).toBeTruthy();

        fireEvent.click(screen.getByRole('button', { name: 'Undo' }));
        expect(
            screen.getByText('Record the opposite move to undo it?'),
        ).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: 'Yes, undo it' }));
        await settle();

        expect(moveCash).toHaveBeenLastCalledWith({
            id: expect.any(String),
            corrects_id: drop.id,
        });
    });
});

describe('closing a shift', () => {
    it('won’t close while this tab has an open bill', () => {
        gate(shift({ open: openShift() }), tools(), () => true);

        fireEvent.click(
            screen.getByRole('button', { name: 'Close the shift' }),
        );

        expect(
            screen.getByText('Finish or clear the open bill first.'),
        ).toBeTruthy();
        expect(screen.getByText('Billing screen')).toBeTruthy();
    });

    it('stops asking for the open bill once it is finished or cleared', () => {
        vi.useFakeTimers();
        try {
            let work = true;
            gate(shift({ open: openShift() }), tools(), () => work);

            fireEvent.click(
                screen.getByRole('button', { name: 'Close the shift' }),
            );
            act(() => {
                vi.advanceTimersByTime(OPEN_WORK_CHECK_MS * 2);
            });
            expect(
                screen.getByText('Finish or clear the open bill first.'),
            ).toBeTruthy();

            work = false;
            act(() => {
                vi.advanceTimersByTime(OPEN_WORK_CHECK_MS);
            });
            expect(
                screen.queryByText('Finish or clear the open bill first.'),
            ).toBeNull();
            expect(screen.getByText('Billing screen')).toBeTruthy();
        } finally {
            vi.useRealTimers();
        }
    });

    it('counts blind, by notes and coins, then shows the difference and waits for approval', async () => {
        const closed: ClosedShift = {
            shift_id: openShift().id,
            needs_approval: true,
            voucher_number: null,
            may_approve_self: false,
            cash_paise: 228_900,
            upi_paise: null,
            card_paise: null,
            expected,
            difference_paise: -1_000,
        };
        const close = vi.fn(() =>
            Promise.resolve({ shift: shift(), errors: null, closed }),
        );
        gate(shift({ open: openShift() }), tools({ close }));

        fireEvent.click(
            screen.getByRole('button', { name: 'Close the shift' }),
        );

        // Blind: nothing expected is shown before the count is saved.
        expect(screen.queryByText(/Expected in the drawer/)).toBeNull();
        expect(await violations()).toEqual([]);

        fireEvent.click(screen.getByLabelText('Count by notes and coins'));
        fireEvent.change(screen.getByLabelText('₹500 notes'), {
            target: { value: '4' },
        });
        fireEvent.change(screen.getByLabelText('₹200 notes'), {
            target: { value: '1' },
        });
        fireEvent.change(screen.getByLabelText('₹50 notes'), {
            target: { value: '1' },
        });
        fireEvent.change(screen.getByLabelText('₹20 notes'), {
            target: { value: '1' },
        });
        fireEvent.change(screen.getByLabelText('Coins (₹)'), {
            target: { value: '19' },
        });

        expect(screen.getByText('Cash counted: ₹2,289')).toBeTruthy();

        fireEvent.click(
            screen.getByRole('button', { name: 'Save the count and close' }),
        );
        await settle();

        expect(close).toHaveBeenCalledWith({
            id: expect.any(String),
            notes: { '500': 4, '200': 1, '100': 0, '50': 1, '20': 1, '10': 0 },
            coins_paise: 1_900,
            upi_paise: null,
            card_paise: null,
        });
        expect(screen.getByRole('status').textContent).toBe(
            'Cash short by ₹10',
        );
        expect(
            screen.getByText(
                /the close waits for someone who approves shift closes/,
            ),
        ).toBeTruthy();
        expect(
            screen.queryByRole('button', { name: 'Approve it yourself' }),
        ).toBeNull();
        expect(await violations()).toEqual([]);

        fireEvent.click(screen.getByRole('button', { name: 'Done' }));
        expect(
            screen.getByRole('button', { name: 'Open the shift' }),
        ).toBeTruthy();
    });

    it('lets the only approver at the branch approve their own close', async () => {
        const closed: ClosedShift = {
            shift_id: openShift().id,
            needs_approval: true,
            voucher_number: null,
            may_approve_self: true,
            cash_paise: 228_900,
            upi_paise: null,
            card_paise: null,
            expected,
            difference_paise: -1_000,
        };
        const approve = vi.fn(() => Promise.resolve(answer(shift())));
        gate(
            shift({ open: openShift() }),
            tools({
                close: vi.fn(() =>
                    Promise.resolve({ shift: shift(), errors: null, closed }),
                ),
                approve,
            }),
        );

        fireEvent.click(
            screen.getByRole('button', { name: 'Close the shift' }),
        );
        fireEvent.change(screen.getByLabelText('Cash counted (₹)'), {
            target: { value: '2289' },
        });
        fireEvent.click(
            screen.getByRole('button', { name: 'Save the count and close' }),
        );
        await settle();

        fireEvent.click(
            screen.getByRole('button', { name: 'Approve it yourself' }),
        );
        await settle();

        expect(approve).toHaveBeenCalledWith(openShift().id, null);
        expect(screen.getByText('The close was approved.')).toBeTruthy();
    });

    it('shows the field the server refused under it', async () => {
        const close = vi.fn(() =>
            Promise.resolve({
                shift: null,
                errors: {
                    cash_paise:
                        'Type the cash counted as an amount, 0 or more.',
                },
                closed: null,
            }),
        );
        gate(shift({ open: openShift() }), tools({ close }));

        fireEvent.click(
            screen.getByRole('button', { name: 'Close the shift' }),
        );
        fireEvent.change(screen.getByLabelText('Cash counted (₹)'), {
            target: { value: '10' },
        });
        fireEvent.click(
            screen.getByRole('button', { name: 'Save the count and close' }),
        );
        await settle();

        const field = screen.getByLabelText('Cash counted (₹)');
        expect(field.getAttribute('aria-invalid')).toBe('true');
        expect(document.activeElement).toBe(field);
    });
});

describe('shifts at the counter app (A8-3a)', () => {
    it('offers no cash to or from the safe until the app moves cash', () => {
        gate(shift({ open: openShift(), cash_moves: false }), tools());

        expect(
            screen.queryByRole('button', { name: 'Cash to the safe' }),
        ).toBeNull();
        expect(
            screen.queryByRole('button', { name: 'Change from the safe' }),
        ).toBeNull();
        expect(
            screen.getByRole('button', { name: 'Close the shift' }),
        ).toBeTruthy();
    });

    it('puts "Close the shift" beside the bill instead of the bar above it', () => {
        function Bill() {
            return <div data-testid="beside">{useShiftActions()}</div>;
        }
        let work = true;
        render(
            <ShiftGate
                shift={shift({ open: openShift(), cash_moves: false })}
                tools={tools()}
                formatDate={(date) => `on ${date}`}
                formatDateTime={(iso) => `at ${iso}`}
                formatTime={(iso) => `time ${iso}`}
                openWork={() => work}
                actionsBeside
            >
                <Bill />
            </ShiftGate>,
        );

        expect(screen.queryByRole('region', { name: 'Shift' })).toBeNull();
        const close = within(screen.getByTestId('beside')).getByRole('button', {
            name: 'Close the shift',
        });
        expect(close.getAttribute('aria-describedby')).not.toBeNull();
        expect(
            document.getElementById(
                close.getAttribute('aria-describedby') ?? '',
            )?.textContent,
        ).toBe(
            'Shift of on 2026-12-23, opened time 2026-12-23T18:00:00+05:30 · float ₹2,000',
        );

        fireEvent.click(close);
        expect(
            screen.getByText('Finish or clear the open bill first.'),
        ).toBeTruthy();

        work = false;
        fireEvent.click(close);
        expect(
            screen.getByRole('button', { name: 'Save the count and close' }),
        ).toBeTruthy();
    });

    it('lists the bills still held at the close, without stopping it', async () => {
        const held = vi.fn(() =>
            Promise.resolve([
                {
                    held_by: 'Priya',
                    held_at: '2026-12-31T06:00:00.000Z',
                    line_count: 2,
                    total_paise: 16_000,
                },
                {
                    held_by: 'Ravi',
                    held_at: '2026-12-31T07:00:00.000Z',
                    line_count: 1,
                    total_paise: null,
                },
            ]),
        );
        gate(shift({ open: openShift() }), tools({ held }));

        fireEvent.click(
            screen.getByRole('button', { name: 'Close the shift' }),
        );
        await settle();

        const list = screen.getByRole('region', {
            name: '2 held bills are still waiting',
        });
        expect(list.textContent).toContain(
            'Priya held it at 2026-12-31T06:00:00.000Z · 2 lines · ₹160',
        );
        expect(list.textContent).toContain(
            'Ravi held it at 2026-12-31T07:00:00.000Z · 1 line',
        );
        expect(
            screen.getByRole('button', { name: 'Save the count and close' }),
        ).toHaveProperty('disabled', false);
        expect(await violations()).toEqual([]);
    });

    it('leaves a close beyond the tolerance to the back office, with no report or self-approval here', async () => {
        const closed: ClosedShift = {
            shift_id: openShift().id,
            needs_approval: true,
            voucher_number: null,
            may_approve_self: true,
            settles_on_server: true,
            cash_paise: 228_900,
            upi_paise: null,
            card_paise: null,
            expected,
            difference_paise: -1_000,
        };
        const close = vi.fn(() =>
            Promise.resolve({ shift: shift(), errors: null, closed }),
        );
        gate(shift({ open: openShift() }), tools({ close }));

        fireEvent.click(
            screen.getByRole('button', { name: 'Close the shift' }),
        );
        fireEvent.change(screen.getByLabelText('Cash counted (₹)'), {
            target: { value: '2289' },
        });
        fireEvent.click(
            screen.getByRole('button', { name: 'Save the count and close' }),
        );
        await settle();

        expect(screen.getByRole('status').textContent).toBe(
            'Cash short by ₹10',
        );
        expect(
            screen.getByText(/approves it in the back office, under Shifts/),
        ).toBeTruthy();
        expect(
            screen.queryByRole('button', { name: 'Approve it yourself' }),
        ).toBeNull();
        expect(
            screen.queryByRole('button', { name: 'Print the Z report' }),
        ).toBeNull();
    });

    it('says the server posts a difference within the tolerance', async () => {
        const closed: ClosedShift = {
            shift_id: openShift().id,
            needs_approval: false,
            voucher_number: null,
            may_approve_self: false,
            settles_on_server: true,
            cash_paise: 229_900,
            upi_paise: null,
            card_paise: null,
            expected,
            difference_paise: 0,
        };
        const close = vi.fn(() =>
            Promise.resolve({ shift: shift(), errors: null, closed }),
        );
        gate(shift({ open: openShift() }), tools({ close }));

        fireEvent.click(
            screen.getByRole('button', { name: 'Close the shift' }),
        );
        fireEvent.change(screen.getByLabelText('Cash counted (₹)'), {
            target: { value: '2299' },
        });
        fireEvent.click(
            screen.getByRole('button', { name: 'Save the count and close' }),
        );
        await settle();

        expect(
            screen.getByText(
                'The server posts any difference once it has every bill of the shift.',
            ),
        ).toBeTruthy();
    });
});

describe('approving closes', () => {
    const waiting: AwaitingClose = {
        shift_id: '019b0000-0000-7000-8000-000000000009',
        counter: 'Front till',
        business_date: '2026-12-23',
        opened_at: '2026-12-23T18:00:00+05:30',
        closed_at: '2026-12-23T22:00:00+05:30',
        closed_by: 'Ravi Cashier',
        closed_by_me: false,
        may_approve: true,
        cash_paise: 228_900,
        upi_paise: null,
        card_paise: null,
        expected,
        difference_paise: -1_000,
    };

    it('approves a close as counted again by the approver', async () => {
        const approve = vi.fn(() =>
            Promise.resolve(answer(shift({ may_approve: true }))),
        );
        gate(
            shift({ may_approve: true, awaiting: [waiting] }),
            tools({ approve }),
        );

        const item = screen.getByRole('form', {
            name: 'Shift of on 2026-12-23, closed by Ravi Cashier',
        });
        expect(within(item).getByText('Cash short by ₹10')).toBeTruthy();
        expect(await violations()).toEqual([]);

        fireEvent.click(
            within(item).getByLabelText('I counted the cash again'),
        );
        fireEvent.change(within(item).getByLabelText('Cash counted (₹)'), {
            target: { value: '2,299' },
        });
        fireEvent.click(
            within(item).getByRole('button', { name: 'Approve the close' }),
        );
        await settle();

        expect(approve).toHaveBeenCalledWith(waiting.shift_id, {
            id: expect.any(String),
            cash_paise: 229_900,
            upi_paise: null,
            card_paise: null,
        });
        expect(
            screen.queryByRole('heading', {
                name: 'Closes waiting for approval',
            }),
        ).toBeNull();
    });

    it('leaves your own close to someone else when they may approve it', () => {
        gate(
            shift({
                may_approve: true,
                awaiting: [
                    { ...waiting, closed_by_me: true, may_approve: false },
                ],
            }),
            tools(),
        );

        expect(
            screen.getByText(
                'Someone else who approves shift closes at this branch must approve your own close.',
            ),
        ).toBeTruthy();
        expect(
            screen.queryByRole('button', { name: 'Approve the close' }),
        ).toBeNull();
    });
});

describe('pay-outs and reports (S5-2)', () => {
    const pay = {
        reasons: ['owner_drawings', 'petty_expense'],
        accounts: [{ id: 'a-1', name: 'Printing and stationery' }],
        warn_above_paise: 1_000_000,
        today: '2026-12-23',
    };

    const report: ShiftReportData = {
        final: false,
        company: { name: 'Gwalior Stores', gstin: '23AAACG1234A1Z5' },
        branch: 'Lashkar',
        counter: 'Web counter 1',
        paper: '80mm',
        business_date: '2026-12-23',
        opened_at: '2026-12-23T16:29:00+05:30',
        opened_by: 'Asha Owner',
        closed_at: null,
        closed_by: null,
        printed_at: '2026-12-23T18:00:00+05:30',
        float_paise: 200_000,
        handovers: [],
        bills: { count: 1, total_paise: 79_900, discount_paise: 0 },
        credit_notes: { count: 0, total_paise: 0 },
        exchanges: { count: 0, paid_paise: 0, refunded_paise: 0 },
        cleared: { count: 1, total_paise: 79_900, lines: 3, most_lines: 3 },
        modes: [
            { mode: 'cash', taken_paise: 79_900, refunded_paise: 0 },
            { mode: 'upi', taken_paise: 0, refunded_paise: 0 },
            { mode: 'card', taken_paise: 0, refunded_paise: 0 },
            { mode: 'credit', taken_paise: 0, refunded_paise: 0 },
        ],
        moves: [
            {
                id: 'm-1',
                reason: 'petty_expense',
                direction: 'out',
                amount_paise: 10_000,
                note: 'Printer paper',
                account: 'Printing and stationery',
                voucher: 'CP/26-27/00001',
                by: 'Asha Owner',
                at: '2026-12-23T17:00:00+05:30',
                corrects_id: null,
            },
        ],
        move_totals: [
            {
                reason: 'petty_expense',
                account: 'Printing and stationery',
                in_paise: 0,
                out_paise: 10_000,
            },
        ],
        expected: {
            cash_paise: 269_900,
            upi_paise: 0,
            card_paise: 0,
            credit_paise: 0,
        },
        count: null,
        close: null,
        approval: null,
        after_close: [],
    };

    const posted: ShiftMove = {
        id: 'm-1',
        direction: 'out',
        reason: 'petty_expense',
        amount_paise: 10_000,
        note: 'Printer paper',
        account: 'Printing and stationery',
        voucher: 'CP/26-27/00001',
        moved_at: '2026-12-23T17:00:00+05:30',
        recorded_by: 'Kiran Manager',
        correctable: true,
    };

    it('pays a petty expense with a note, asking a second tick above ₹10,000', async () => {
        const payTool = vi.fn(() => Promise.resolve(answer(shift({ pay }))));
        gate(shift({ open: openShift(), pay }), tools({ pay: payTool }));

        fireEvent.click(screen.getByRole('button', { name: 'Pay out or in' }));
        fireEvent.click(screen.getByRole('radio', { name: 'Petty expense' }));
        expect(
            (screen.getByLabelText('Expense account') as HTMLSelectElement)
                .value,
        ).toBe('a-1');
        fireEvent.change(screen.getByLabelText('Amount (₹)'), {
            target: { value: '10,001' },
        });
        fireEvent.change(screen.getByLabelText('What was it for?'), {
            target: { value: 'Shelves' },
        });
        expect(await violations()).toEqual([]);

        fireEvent.click(
            screen.getByRole('button', { name: 'Record and post' }),
        );
        await settle();
        expect(payTool).not.toHaveBeenCalled();
        expect(
            screen.getAllByText(
                'Cash payments above ₹10,000 to one person in a day aren’t allowed as a business expense under the Income-tax Act, 2025.',
            ),
        ).toHaveLength(2);

        fireEvent.click(
            screen.getByRole('checkbox', {
                name: 'I understand: record it anyway',
            }),
        );
        fireEvent.click(
            screen.getByRole('button', { name: 'Record and post' }),
        );
        await settle();

        expect(payTool).toHaveBeenCalledWith(openShift().id, {
            id: expect.any(String),
            reason: 'petty_expense',
            amount_paise: 1_000_100,
            note: 'Shelves',
            account_id: 'a-1',
            director_id: null,
            acknowledge: true,
        });
        expect(
            screen.queryByRole('button', { name: 'Record and post' }),
        ).toBeNull();
    });

    const directors = {
        reasons: ['owner_drawings', 'owner_capital'],
        accounts: [],
        warn_above_paise: 1_000_000,
        by_directors: true,
        loan_warn_from_paise: 2_000_000,
        directors: [
            { id: 'd-1', name: 'Vikram Rao' },
            { id: 'd-2', name: 'Meena Rao' },
            { id: 'd-3', name: 'Asha Verma' },
        ],
        // Owed ₹50,000, ₹18,000 and nothing.
        loan_balances_paise: { 'd-1': 5_000_000, 'd-2': 1_800_000, 'd-3': 0 },
        shared_loan_paise: 0,
        may_add_directors: true,
        directors_url: '/companies#directors-co-1',
        today: '2026-12-23',
    };
    const chooseDirector = (id: string) =>
        fireEvent.change(screen.getByLabelText('Director'), {
            target: { value: id },
        });

    it('warns on a director’s cash by what the company owes that director, with one tick (S7b-3c)', async () => {
        const payTool = vi.fn(() =>
            Promise.resolve(answer(shift({ pay: directors }))),
        );
        gate(
            shift({ open: openShift(), pay: directors }),
            tools({ pay: payTool }),
        );

        fireEvent.click(screen.getByRole('button', { name: 'Pay out or in' }));
        fireEvent.click(
            screen.getByRole('radio', { name: 'Director’s loan: cash out' }),
        );
        expect(
            screen.getByText(
                'Out of the drawer, posted to the director’s own loan account.',
            ),
        ).toBeTruthy();
        fireEvent.change(screen.getByLabelText('Amount (₹)'), {
            target: { value: '5,000' },
        });
        fireEvent.change(screen.getByLabelText('What was it for?'), {
            target: { value: 'Part repayment' },
        });

        // No director chosen: refused by its field.
        fireEvent.click(
            screen.getByRole('button', { name: 'Record and post' }),
        );
        await settle();
        expect(payTool).not.toHaveBeenCalled();
        expect(
            screen.getByText('Choose the director whose loan this is.'),
        ).toBeTruthy();

        // ₹5,000 out against ₹50,000 owed: a loan repaid in cash.
        chooseDirector('d-1');
        expect(
            screen.getByText(
                'The company owes Vikram Rao ₹50,000. Repaying loans or deposits of ₹20,000 or more in cash goes against s.188 of the Income-tax Act, 2025, and the penalty under s.453 of the Income-tax Act, 2025 equals the amount repaid: repay it by bank transfer or cheque.',
            ),
        ).toBeTruthy();
        expect(screen.queryByText(/in debit by/)).toBeNull();

        // ₹5,000 in on top of ₹18,000 owed: ₹23,000 taken in cash.
        fireEvent.click(
            screen.getByRole('radio', { name: 'Director’s loan: cash in' }),
        );
        chooseDirector('d-2');
        expect(
            screen.getByText(
                'With the ₹18,000 the company already owes Meena Rao, this comes to ₹23,000. A loan of ₹20,000 or more, counting what is already owed, isn’t to be taken in cash under s.185 of the Income-tax Act, 2025: take it by bank transfer or cheque.',
            ),
        ).toBeTruthy();
        expect(await violations()).toEqual([]);

        // ₹1,000 makes ₹19,000: nothing to warn about.
        fireEvent.change(screen.getByLabelText('Amount (₹)'), {
            target: { value: '1,000' },
        });
        expect(
            screen.queryByRole('checkbox', {
                name: 'I understand: record it anyway',
            }),
        ).toBeNull();

        fireEvent.change(screen.getByLabelText('Amount (₹)'), {
            target: { value: '5,000' },
        });
        fireEvent.click(
            screen.getByRole('checkbox', {
                name: 'I understand: record it anyway',
            }),
        );
        fireEvent.click(
            screen.getByRole('button', { name: 'Record and post' }),
        );
        await settle();
        expect(payTool).toHaveBeenCalledWith(openShift().id, {
            id: expect.any(String),
            reason: 'owner_capital',
            amount_paise: 500_000,
            note: 'Part repayment',
            account_id: null,
            director_id: 'd-2',
            acknowledge: true,
        });
    });

    it('warns only that the account is left in debit when the director is owed nothing, adding the shared account’s leftover (D4, D6)', () => {
        const pay = { ...directors, shared_loan_paise: -160_000 };
        gate(shift({ open: openShift(), pay }), tools());

        fireEvent.click(screen.getByRole('button', { name: 'Pay out or in' }));
        fireEvent.click(
            screen.getByRole('radio', { name: 'Director’s loan: cash out' }),
        );
        chooseDirector('d-3');
        fireEvent.change(screen.getByLabelText('Amount (₹)'), {
            target: { value: '25,000' },
        });

        expect(
            screen.getByText(
                'This leaves Asha Verma’s loan account in debit by ₹25,000: the company would be lending to a director. Section 185 of the Companies Act, 2013 restricts loans to directors, and income tax can treat them as a deemed dividend (the Income-tax Act, 2025).',
            ),
        ).toBeTruthy();
        expect(
            screen.getByText(
                'The shared Directors’ loan account still holds ₹1,600 Dr not yet split by director, so this check may be too low.',
            ),
        ).toBeTruthy();
        expect(screen.queryByText(/Repaying loans/)).toBeNull();
    });

    it('says where to add a director when the company has none, or to ask an Admin', async () => {
        const payTool = vi.fn();
        const none = {
            ...directors,
            directors: [],
            loan_balances_paise: {},
        };
        gate(shift({ open: openShift(), pay: none }), tools({ pay: payTool }));

        fireEvent.click(screen.getByRole('button', { name: 'Pay out or in' }));
        fireEvent.click(
            screen.getByRole('radio', { name: 'Director’s loan: cash in' }),
        );
        expect(
            screen
                .getByRole('link', { name: 'Add one on the Companies page' })
                .getAttribute('href'),
        ).toBe('/companies#directors-co-1');
        expect(await violations()).toEqual([]);
        fireEvent.change(screen.getByLabelText('Amount (₹)'), {
            target: { value: '500' },
        });
        fireEvent.change(screen.getByLabelText('What was it for?'), {
            target: { value: 'Change' },
        });
        fireEvent.click(
            screen.getByRole('button', { name: 'Record and post' }),
        );
        await settle();
        expect(payTool).not.toHaveBeenCalled();

        cleanup();
        gate(
            shift({
                open: openShift(),
                pay: { ...none, may_add_directors: false },
            }),
            tools(),
        );
        fireEvent.click(screen.getByRole('button', { name: 'Pay out or in' }));
        fireEvent.click(
            screen.getByRole('radio', { name: 'Director’s loan: cash in' }),
        );
        expect(
            screen.getByText(
                'No director is recorded for this company yet. Ask an Admin to add one on the Companies page.',
            ),
        ).toBeTruthy();
        expect(screen.queryByRole('link')).toBeNull();
    });

    // ADR 0044 D1: the Income-tax Act, 2025 from 1 April 2026, the 1961 Act before.
    it.each([
        {
            today: '2026-03-31',
            taken: 's.269SS of the Income-tax Act, 1961',
            repaid: 's.269T of the Income-tax Act, 1961',
            penalty: 's.271E of the Income-tax Act, 1961',
            dividend: 's.2(22)(e) of the Income-tax Act, 1961',
        },
        {
            today: '2026-04-01',
            taken: 's.185 of the Income-tax Act, 2025',
            repaid: 's.188 of the Income-tax Act, 2025',
            penalty: 's.453 of the Income-tax Act, 2025',
            dividend: 'the Income-tax Act, 2025',
        },
    ])(
        'cites the sections of the Act in force on $today',
        ({ today, taken, repaid, penalty, dividend }) => {
            const pay = { ...directors, today };
            gate(shift({ open: openShift(), pay }), tools());

            fireEvent.click(
                screen.getByRole('button', { name: 'Pay out or in' }),
            );
            fireEvent.click(
                screen.getByRole('radio', { name: 'Director’s loan: cash in' }),
            );
            chooseDirector('d-3');
            fireEvent.change(screen.getByLabelText('Amount (₹)'), {
                target: { value: '20,000' },
            });
            expect(
                screen.getByText(
                    `A loan of ₹20,000 or more isn’t to be taken in cash under ${taken}: take it by bank transfer or cheque.`,
                ),
            ).toBeTruthy();

            fireEvent.click(
                screen.getByRole('radio', {
                    name: 'Director’s loan: cash out',
                }),
            );
            fireEvent.change(screen.getByLabelText('Amount (₹)'), {
                target: { value: '25,000' },
            });
            expect(
                screen.getByText(
                    `This leaves Asha Verma’s loan account in debit by ₹25,000: the company would be lending to a director. Section 185 of the Companies Act, 2013 restricts loans to directors, and income tax can treat them as a deemed dividend (${dividend}).`,
                ),
            ).toBeTruthy();

            chooseDirector('d-1');
            expect(
                screen.getByText(
                    `The company owes Vikram Rao ₹50,000. Repaying loans or deposits of ₹20,000 or more in cash goes against ${repaid}, and the penalty under ${penalty} equals the amount repaid: repay it by bank transfer or cheque.`,
                ),
            ).toBeTruthy();
        },
    );

    it('labels a move’s flags in the report by the Act of the day it was recorded', async () => {
        const flagged = (id: string, day: string, at: string) => ({
            id,
            reason: 'owner_drawings',
            direction: 'out' as const,
            amount_paise: 2_500_000,
            note: null,
            account: null,
            voucher: null,
            by: 'Asha Owner',
            at,
            day,
            corrects_id: null,
            flags: ['cash_repayment_limit', 'director_loan_debit'],
        });
        const reportTool = vi.fn(() =>
            Promise.resolve({
                ...report,
                by_directors: true,
                moves: [
                    // Recorded at 11:30 pm on 31 March in India: still the 1961 Act.
                    flagged('m-old', '2026-03-31', '2026-03-31T18:00:00+00:00'),
                    flagged('m-new', '2026-04-01', '2026-04-01T09:00:00+05:30'),
                ],
                move_totals: [],
            }),
        );
        gate(
            shift({ open: openShift({ may_report: true }) }),
            tools({ report: reportTool }),
        );

        fireEvent.click(screen.getByRole('button', { name: 'X report' }));
        await settle();

        const shown = screen.getByRole('article', { name: 'X report' });
        expect(
            within(shown).getByText(
                'Loan of ₹20,000 or more repaid in cash (s.269T of the Income-tax Act, 1961)',
            ),
        ).toBeTruthy();
        expect(
            within(shown).getByText(
                'Loan of ₹20,000 or more repaid in cash (s.188 of the Income-tax Act, 2025)',
            ),
        ).toBeTruthy();
        expect(
            within(shown).getByText(
                'Director’s loan account left in debit (s.185 of the Companies Act, 2013; deemed dividend: s.2(22)(e) of the Income-tax Act, 1961)',
            ),
        ).toBeTruthy();
        expect(
            within(shown).getByText(
                'Director’s loan account left in debit (s.185 of the Companies Act, 2013; deemed dividend: the Income-tax Act, 2025)',
            ),
        ).toBeTruthy();
    });

    it('asks for a reason and a note before posting anything', async () => {
        const payTool = vi.fn(() => Promise.resolve(answer(shift({ pay }))));
        gate(shift({ open: openShift(), pay }), tools({ pay: payTool }));

        fireEvent.click(screen.getByRole('button', { name: 'Pay out or in' }));
        fireEvent.click(
            screen.getByRole('button', { name: 'Record and post' }),
        );
        await settle();

        expect(payTool).not.toHaveBeenCalled();
        expect(screen.getByText('Choose why the cash moves.')).toBeTruthy();
        expect(screen.getByText('Type an amount above nil.')).toBeTruthy();
        expect(screen.getByText('Say what it was for.')).toBeTruthy();
        expect(document.activeElement).toBe(
            screen.getByRole('radio', { name: 'Owner’s drawings' }),
        );
    });

    it('shows who recorded a move made elsewhere, and undoes a posted move by reversing it', async () => {
        const undo = vi.fn(() => Promise.resolve(answer(shift())));
        const moveCash = vi.fn(() => Promise.resolve(answer(shift())));
        gate(
            shift({ open: openShift({ moves: [posted] }) }),
            tools({ undo, moveCash }),
        );

        const list = screen.getByRole('list', {
            name: 'Cash moves in this shift',
        });
        expect(list.textContent).toContain(
            'Petty expense: Printing and stationery ₹100',
        );
        expect(list.textContent).toContain('recorded by Kiran Manager');
        expect(list.textContent).toContain('CP/26-27/00001');

        fireEvent.click(within(list).getByRole('button', { name: 'Undo' }));
        expect(
            screen.getByText(
                'Reverse its voucher and record the opposite move?',
            ),
        ).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: 'Yes, undo it' }));
        await settle();

        expect(undo).toHaveBeenCalledWith(
            openShift().id,
            'm-1',
            expect.any(String),
            false,
        );
        expect(moveCash).not.toHaveBeenCalled();
    });

    it('marks an undone move with its reversal and links it to its correction, both ways', async () => {
        const undone: ShiftMove = {
            ...posted,
            correctable: false,
            undone_by: { id: 'm-2', voucher: 'RV/26-27/00002' },
        };
        const correction: ShiftMove = {
            id: 'm-2',
            direction: 'in',
            reason: 'correction',
            amount_paise: 10_000,
            note: null,
            account: null,
            voucher: 'RV/26-27/00002',
            moved_at: '2026-12-23T17:05:00+05:30',
            recorded_by: null,
            correctable: false,
            corrects_id: 'm-1',
            undone_by: null,
        };
        gate(
            shift({ open: openShift({ moves: [undone, correction] }) }),
            tools(),
        );

        const list = screen.getByRole('list', {
            name: 'Cash moves in this shift',
        });
        const [first, second] = within(list).getAllByRole('listitem');
        const mark = within(first as HTMLElement).getByRole('link', {
            name: 'Undone · RV/26-27/00002',
        });
        expect(mark.getAttribute('href')).toBe(
            `#${(second as HTMLElement).id}`,
        );
        const back = within(second as HTMLElement).getByRole('link', {
            name: /^Undoes Petty expense ₹100 of /,
        });
        expect(back.getAttribute('href')).toBe(`#${(first as HTMLElement).id}`);
        expect(within(list).queryByRole('button', { name: 'Undo' })).toBeNull();
        expect(await violations()).toEqual([]);
    });

    it('lists each correction directly under the move it undoes, as the reports do', () => {
        const undone: ShiftMove = {
            ...posted,
            correctable: false,
            undone_by: { id: 'm-3', voucher: 'RV/26-27/00003' },
        };
        const later: ShiftMove = {
            ...posted,
            id: 'm-2',
            voucher: 'CP/26-27/00004',
            moved_at: '2026-12-23T17:00:00+05:30',
        };
        const correction: ShiftMove = {
            id: 'm-3',
            direction: 'in',
            reason: 'correction',
            amount_paise: 10_000,
            note: null,
            account: null,
            voucher: 'RV/26-27/00003',
            moved_at: '2026-12-23T17:05:00+05:30',
            recorded_by: null,
            correctable: false,
            corrects_id: 'm-1',
            undone_by: null,
        };
        gate(
            shift({
                open: openShift({ moves: [undone, later, correction] }),
            }),
            tools(),
        );

        const items = within(
            screen.getByRole('list', { name: 'Cash moves in this shift' }),
        ).getAllByRole('listitem');
        expect(items.map((item) => item.id.replace(/^.*-move-/, ''))).toEqual([
            'm-1',
            'm-3',
            'm-2',
        ]);
    });

    it('prints the X report from the shift bar, and goes back to billing', async () => {
        const print = vi.spyOn(window, 'print').mockImplementation(() => {});
        const reportTool = vi.fn(() => Promise.resolve(report));
        gate(
            shift({ open: openShift({ may_report: true }) }),
            tools({ report: reportTool }),
        );

        fireEvent.click(screen.getByRole('button', { name: 'X report' }));
        await settle();

        expect(reportTool).toHaveBeenCalledWith(openShift().id);
        const shown = screen.getByRole('article', { name: 'X report' });
        expect(shown.textContent).toContain('Shift still open');
        expect(shown.textContent).toContain(
            'Petty expense: Printing and stationery',
        );
        expect(shown.textContent).toContain('₹2,699');
        expect(shown.textContent).toContain('1 cleared bill (3 lines)');
        // One pay-out is listed once: no total of one move (#135's staging fix).
        expect(
            within(shown).getAllByText(
                'Petty expense: Printing and stationery',
            ),
        ).toHaveLength(1);
        expect(within(shown).queryByText(/^Total by reason/)).toBeNull();
        expect(await violations()).toEqual([]);

        fireEvent.click(screen.getByRole('button', { name: 'Print' }));
        await settle();
        expect(print).toHaveBeenCalledTimes(1);

        fireEvent.click(screen.getByRole('button', { name: 'Back' }));
        expect(screen.queryByRole('article', { name: 'X report' })).toBeNull();
        expect(
            screen.getByText('Billing screen').closest('[hidden]'),
        ).toBeNull();
        print.mockRestore();
    });

    it('totals a reason under "Total by reason" only when it has more than one move', async () => {
        const [first] = report.moves;
        const [firstTotal] = report.move_totals;

        if (first === undefined || firstTotal === undefined) {
            throw new Error('The report fixture has a move.');
        }

        const second = {
            ...first,
            id: 'm-2',
            amount_paise: 5_000,
            note: 'Pens',
            voucher: 'CP/26-27/00002',
        };
        const reportTool = vi.fn(() =>
            Promise.resolve({
                ...report,
                moves: [
                    ...report.moves,
                    second,
                    {
                        ...second,
                        id: 'm-3',
                        reason: 'owner_drawings',
                        account: null,
                        voucher: 'CP/26-27/00003',
                        note: null,
                    },
                ],
                move_totals: [
                    { ...firstTotal, out_paise: 15_000 },
                    {
                        reason: 'owner_drawings',
                        account: null,
                        in_paise: 0,
                        out_paise: 5_000,
                    },
                ],
            }),
        );
        gate(
            shift({ open: openShift({ may_report: true }) }),
            tools({ report: reportTool }),
        );

        fireEvent.click(screen.getByRole('button', { name: 'X report' }));
        await settle();

        const shown = screen.getByRole('article', { name: 'X report' });
        expect(
            within(shown).getByText(
                'Total by reason, only where a reason has more than one move',
            ),
        ).toBeTruthy();
        // Two petty expenses: listed twice, and totalled once at −₹150.
        expect(
            within(shown).getAllByText(
                'Petty expense: Printing and stationery',
            ),
        ).toHaveLength(3);
        expect(shown.textContent).toContain('₹150');
        expect(await violations()).toEqual([]);
    });

    it('prints the Z report once the shift is closed', async () => {
        const closed: ClosedShift = {
            shift_id: openShift().id,
            needs_approval: false,
            voucher_number: null,
            may_approve_self: false,
            cash_paise: 269_900,
            upi_paise: null,
            card_paise: null,
            expected: { ...expected, cash_paise: 269_900 },
            difference_paise: 0,
        };
        const reportTool = vi.fn(() =>
            Promise.resolve({
                ...report,
                final: true,
                closed_at: '2026-12-23T22:00:00+05:30',
                closed_by: 'Asha Owner',
                count: {
                    cash_paise: 269_900,
                    upi_paise: null,
                    card_paise: null,
                    difference_paise: 0,
                    blind: true,
                },
                close: {
                    needs_approval: false,
                    tolerance_paise: 0,
                    voucher: null,
                    counted_paise: 269_900,
                },
            }),
        );
        gate(
            shift({ open: openShift() }),
            tools({
                close: vi.fn(() =>
                    Promise.resolve({ shift: shift(), errors: null, closed }),
                ),
                report: reportTool,
            }),
        );

        fireEvent.click(
            screen.getByRole('button', { name: 'Close the shift' }),
        );
        fireEvent.change(screen.getByLabelText('Cash counted (₹)'), {
            target: { value: '2699' },
        });
        fireEvent.click(
            screen.getByRole('button', { name: 'Save the count and close' }),
        );
        await settle();
        fireEvent.click(
            screen.getByRole('button', { name: 'Print the Z report' }),
        );
        await settle();

        const shown = screen.getByRole('article', { name: 'Z report' });
        expect(shown.textContent).toContain('No approval needed');
        expect(shown.textContent).not.toContain('Shift still open');
        expect(await violations()).toEqual([]);
    });

    it('shows the shift’s date once while it is today’s, and both date-times past midnight', () => {
        gate(shift({ open: openShift(), today: '2026-12-24' }), tools());

        expect(
            screen.getByText(
                'Shift of on 2026-12-23, opened at 2026-12-23T18:00:00+05:30 · float ₹2,000',
            ),
        ).toBeTruthy();
    });

    it('fetches an open shift again every 30 seconds, so a move made elsewhere shows', async () => {
        vi.useFakeTimers();

        try {
            const refresh = vi.fn(() =>
                Promise.resolve(
                    answer(shift({ open: openShift({ moves: [posted] }) })),
                ),
            );
            gate(shift({ open: openShift() }), tools({ refresh }));

            expect(refresh).not.toHaveBeenCalled();
            await act(async () => {
                await vi.advanceTimersByTimeAsync(30_000);
            });

            expect(refresh).toHaveBeenCalledTimes(1);
            expect(screen.getByText(/recorded by Kiran Manager/)).toBeTruthy();
        } finally {
            vi.useRealTimers();
        }
    });
});
