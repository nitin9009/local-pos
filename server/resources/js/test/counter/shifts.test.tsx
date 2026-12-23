import { ShiftGate } from '@local-pos/ui';
import type {
    AwaitingClose,
    ClosedShift,
    OpenShift,
    ShiftAnswer,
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
                'Shift of on 2026-12-23, opened at 2026-12-23T18:00:00+05:30 · float ₹2,000',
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
            moved_at: '2026-12-23T19:00:00+05:30',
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

describe('approving closes', () => {
    const waiting: AwaitingClose = {
        shift_id: '019b0000-0000-7000-8000-000000000009',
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
