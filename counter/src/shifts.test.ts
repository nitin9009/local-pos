import { afterEach, describe, expect, it, vi } from 'vitest';
import { textFor } from './i18n';

/*
 * Shifts at the counter app (A8-3a): packages/ui's shift screens on the
 * counter's own database. The store refuses by a field and a reason, the
 * screen says why in words under that field; cash moves, pay-outs and the
 * reports aren't on the app until A8-3b.
 */

const invoke = vi.fn();
vi.mock('@tauri-apps/api/core', () => ({
    invoke: (...args: unknown[]) => invoke(...args),
}));

const {
    closedOf,
    recordCleared,
    shiftAnswerOf,
    shiftRefusalText,
    shiftToolsHere,
} = await import('./shifts');

const { t } = textFor('en');
const SHIFT = '0194f3a0-0000-7000-8000-000000000a01';

const till = {
    required: true,
    blind_count: true,
    may_own: true,
    may_approve: false,
    open: null,
    awaiting: [],
    today: '2026-12-31',
    pay: { reasons: [], accounts: [], warn_above_paise: 0 },
    cash_moves: false,
};

const closedRow = {
    shift_id: SHIFT,
    cash_paise: 50_000,
    upi_paise: 8_000,
    card_paise: null,
    expected: {
        cash_paise: 50_000,
        upi_paise: 8_000,
        card_paise: 0,
        credit_paise: 0,
    },
    difference_paise: 0,
    needs_approval: false,
};

afterEach(() => {
    invoke.mockReset();
});

describe('a refused shift change', () => {
    it('says why in words, naming the holder where it matters', () => {
        const refused = (reason: string, holder: string | null = null) =>
            shiftRefusalText({ field: 'counter_id', reason, holder }, t);

        expect(refused('not_allowed')).toBe(
            'You can’t open, take over or close shifts here.',
        );
        expect(refused('clock_behind')).toContain('clock is behind');
        expect(refused('lease_expired')).toContain('7 days');
        expect(refused('already_open', 'Priya')).toBe(
            'A shift is open here already, held by Priya.',
        );
        expect(refused('not_holder', 'Priya')).toBe(
            'Only Priya, who holds the shift, can close it.',
        );
        expect(refused('open_bill')).toBe(
            'Finish or clear the open bill first.',
        );
        expect(refused('no_shift')).toBe(
            'No shift is open here. Open one first.',
        );
        expect(refused('float')).toBe(
            'Type the float as an amount, 0 or more.',
        );
        expect(refused('notes')).toBe('Type how many notes, 0 or more.');
        expect(refused('something_new')).toBe(
            'The shift couldn’t be saved on this PC. Try again.',
        );
    });

    it('comes back under the field the store named', () => {
        expect(
            shiftAnswerOf(
                {
                    shift: till,
                    refused: {
                        field: 'notes.500',
                        reason: 'notes',
                        holder: null,
                    },
                },
                t,
            ),
        ).toEqual({
            shift: till,
            errors: { 'notes.500': 'Type how many notes, 0 or more.' },
        });
        expect(shiftAnswerOf({ shift: till, refused: null }, t)).toEqual({
            shift: till,
            errors: null,
        });
    });
});

describe('a close saved on this PC', () => {
    it('settles on the server: no voucher here and no approving it', () => {
        expect(closedOf(closedRow)).toEqual({
            ...closedRow,
            voucher_number: null,
            may_approve_self: false,
            settles_on_server: true,
        });
    });
});

describe('the shift tools', () => {
    it('open, take over and close through the store’s commands', async () => {
        invoke.mockImplementation(async (command: string) =>
            command === 'shift_close'
                ? { shift: till, refused: null, closed: closedRow }
                : { shift: till, refused: null },
        );
        const tools = shiftToolsHere(t);

        await tools.open(SHIFT, 50_000);
        await tools.takeOver(null);
        const count = {
            id: '0194f3a0-0000-7000-8000-000000000a03',
            cash_paise: 50_000,
            upi_paise: 8_000,
            card_paise: null,
        };
        const closed = await tools.close(count);

        expect(invoke.mock.calls[0]).toEqual([
            'shift_open',
            { id: SHIFT, floatPaise: 50_000 },
        ]);
        expect(invoke.mock.calls[1]?.[0]).toBe('shift_take_over');
        expect(invoke.mock.calls[1]?.[1]).toMatchObject({
            countedPaise: null,
        });
        // A take-over is keyed by its own UUID, made here.
        expect((invoke.mock.calls[1]?.[1] as { id: string }).id).toMatch(
            /^[0-9a-f-]{36}$/,
        );
        expect(invoke.mock.calls[2]).toEqual(['shift_close', { count }]);
        expect(closed.closed?.settles_on_server).toBe(true);
    });

    it('say the shift wasn’t saved when the store can’t answer', async () => {
        invoke.mockRejectedValue('read_failed');
        const tools = shiftToolsHere(t);

        expect(await tools.open(SHIFT, 0)).toEqual({
            shift: null,
            errors: {
                counter_id:
                    'The shift couldn’t be saved on this PC. Try again.',
            },
        });
        expect(
            (
                await tools.close({
                    id: SHIFT,
                    cash_paise: 0,
                    upi_paise: null,
                    card_paise: null,
                })
            ).closed,
        ).toBeNull();
    });

    it('list the held bills, and offer nothing of A8-3b yet', async () => {
        invoke.mockResolvedValue([]);
        const tools = shiftToolsHere(t);

        expect(await tools.held?.()).toEqual([]);
        expect(invoke).toHaveBeenCalledWith('held_bills');
        await expect(tools.report(SHIFT)).rejects.toThrow();
    });
});

describe('a bill cleared unsaved', () => {
    it('is recorded with its line count and total, never its lines', () => {
        invoke.mockResolvedValue(true);

        recordCleared({
            id: '0194f3a0-0000-7000-8000-000000000a02',
            line_count: 2,
            total_paise: 11_800,
        });

        expect(invoke).toHaveBeenCalledWith('bill_cleared', {
            id: '0194f3a0-0000-7000-8000-000000000a02',
            lineCount: 2,
            totalPaise: 11_800,
        });
    });
});
