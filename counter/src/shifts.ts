import { uuid7 } from '@local-pos/ui';
import type {
    ClosedShift,
    HeldWaiting,
    ShiftAnswer,
    ShiftCountRequest,
    ShiftExpected,
    ShiftTools,
    TillShift,
    Translate,
} from '@local-pos/ui';
import { invoke } from '@tauri-apps/api/core';

/**
 * Shifts at the counter app (A8-3a, ADR 0047 §19): packages/ui's
 * ShiftGate with its tools backed by the counter's own database
 * (`src-tauri/src/shifts.rs`), offline too. Cash moves, pay-outs and the
 * X and Z reports come with A8-3b; until then their tools are never
 * offered.
 */

/** A refusal as the store gives it: the field it shows by and why. */
export type ShiftRefusal = {
    field: string;
    reason: string;
    holder: string | null;
};

type Answer = { shift: TillShift | null; refused: ShiftRefusal | null };

type ClosedRow = {
    shift_id: string;
    cash_paise: number;
    upi_paise: number | null;
    card_paise: number | null;
    expected: ShiftExpected;
    difference_paise: number;
    needs_approval: boolean;
};

/** Why a shift change was refused, in the reader's words. */
export function shiftRefusalText(refusal: ShiftRefusal, t: Translate): string {
    switch (refusal.reason) {
        case 'not_allowed':
            return t('You can’t open, take over or close shifts here.');
        case 'clock_behind':
            return t(
                'This PC’s clock is behind a time it has already seen. Correct the PC’s date and time, and connect to the internet.',
            );
        case 'lease_expired':
            return t(
                'This counter hasn’t reached the server for 7 days. Connect to the internet, then try again.',
            );
        case 'already_open':
            return t('A shift is open here already, held by :name.', {
                name: refusal.holder ?? '',
            });
        case 'no_shift':
            return t('No shift is open here. Open one first.');
        case 'not_holder':
            return t('Only :name, who holds the shift, can close it.', {
                name: refusal.holder ?? '',
            });
        case 'open_bill':
            return t('Finish or clear the open bill first.');
        case 'float':
            return t('Type the float as an amount, 0 or more.');
        case 'counted':
        case 'cash':
            return t('Type the cash counted as an amount, 0 or more.');
        case 'notes':
            return t('Type how many notes, 0 or more.');
        case 'coins':
            return t('Type the coins as an amount, 0 or more.');
        case 'upi':
        case 'card':
            return t(
                'Type the machine’s total as an amount, 0 or more, or leave it empty.',
            );
        default:
            return t('The shift couldn’t be saved on this PC. Try again.');
    }
}

/** What a shift command answered, as the shift screens take it. */
export function shiftAnswerOf(answer: Answer, t: Translate): ShiftAnswer {
    return {
        shift: answer.shift,
        errors:
            answer.refused === null
                ? null
                : {
                      [answer.refused.field]: shiftRefusalText(
                          answer.refused,
                          t,
                      ),
                  },
    };
}

/** A close the store saved, as the closed view shows it. */
export function closedOf(row: ClosedRow): ClosedShift {
    return {
        ...row,
        voucher_number: null,
        may_approve_self: false,
        settles_on_server: true,
    };
}

function failed(t: Translate): ShiftAnswer {
    return {
        shift: null,
        errors: {
            counter_id: t('The shift couldn’t be saved on this PC. Try again.'),
        },
    };
}

const notYet = () =>
    Promise.reject(new Error('Not on the counter app until A8-3b'));

/** The shift screens' tools on this PC. */
export function shiftToolsHere(t: Translate): ShiftTools {
    const asked = (command: string, args: Record<string, unknown>) =>
        invoke<Answer>(command, args)
            .then((answer) => shiftAnswerOf(answer, t))
            .catch(() => failed(t));

    return {
        open: (id, floatPaise) => asked('shift_open', { id, floatPaise }),
        takeOver: (countedPaise) =>
            asked('shift_take_over', { id: uuid7(), countedPaise }),
        close: (request: ShiftCountRequest) =>
            invoke<Answer & { closed: ClosedRow | null }>('shift_close', {
                count: request,
            })
                .then((answer) => ({
                    ...shiftAnswerOf(answer, t),
                    closed:
                        answer.closed === null ? null : closedOf(answer.closed),
                }))
                .catch(() => ({ ...failed(t), closed: null })),
        refresh: () =>
            invoke<TillShift>('shift_state').then((shift) => ({
                shift,
                errors: null,
            })),
        held: () => invoke<HeldWaiting[]>('held_bills'),
        moveCash: notYet,
        approve: notYet,
        pay: notYet,
        undo: notYet,
        report: notYet,
    };
}

/** Records a bill with lines cleared unsaved in the open shift. */
export function recordCleared(cleared: {
    id: string;
    line_count: number;
    total_paise: number;
}): void {
    // Counted on the shift's report; a lost one loses only the count.
    void invoke('bill_cleared', {
        id: cleared.id,
        lineCount: cleared.line_count,
        totalPaise: cleared.total_paise,
    }).catch(() => undefined);
}

/** The counter's shift as the signed-in cashier sees it. */
export function shiftHere(): Promise<TillShift> {
    return invoke<TillShift>('shift_state');
}
