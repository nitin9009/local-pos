import { UiTextProvider } from '@local-pos/ui';
import {
    act,
    cleanup,
    fireEvent,
    render,
    screen,
    within,
} from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { textFor } from './i18n';
import type { LastBill } from './printer';

const invoke = vi.fn();
vi.mock('@tauri-apps/api/core', () => ({
    invoke: (...args: unknown[]) => invoke(...args),
}));

const { LastBillStrip, useReceiptPrinter } = await import('./bill-printing');

const BILL = '0194f3a0-0000-7000-8000-000000000301';

type Answer = (args: Record<string, unknown>) => unknown;

/** Rust's answers by command; a thrown `{ refused }` is a refusal. */
function rust(answers: Record<string, Answer>) {
    let started = 0;
    invoke.mockImplementation(
        async (command: string, args: Record<string, unknown> = {}) => {
            if (command === 'begin_print') {
                started += 1;

                return `t-${String(args.purpose)}-${started}`;
            }
            const answer = answers[command];
            if (answer === undefined) {
                throw new Error(`unexpected command ${command}`);
            }

            return answer(args);
        },
    );
}

function Strip({ last, after }: { last: LastBill; after: () => void }) {
    const printer = useReceiptPrinter(after);

    return <LastBillStrip last={last} printer={printer} />;
}

async function show(last: LastBill, after = vi.fn()) {
    render(
        <UiTextProvider text={textFor('en')}>
            <Strip last={last} after={after} />
        </UiTextProvider>,
    );
    await act(async () => {});

    return after;
}

const calls = (command: string) =>
    invoke.mock.calls.filter(([name]) => name === command);

describe('the last bill on this PC', () => {
    afterEach(cleanup);
    beforeEach(() => {
        invoke.mockReset();
    });

    it('prints a bill that hasn’t printed, says why when it can’t, and reads the bill again after', async () => {
        rust({
            bill_print: () => {
                throw { refused: 'paper_out' };
            },
        });
        const after = await show({
            id: BILL,
            number: 'DEV1/2627/00008',
            prints: 0,
            printable: true,
        });

        expect(
            screen.getByRole('heading', {
                name: 'Last bill on this PC: DEV1/2627/00008',
            }),
        ).toBeTruthy();
        // It stays off a printed copy.
        expect(
            screen
                .getByRole('heading', {
                    name: 'Last bill on this PC: DEV1/2627/00008',
                })
                .closest('section')?.className,
        ).toContain('print:hidden');
        await act(async () => {
            fireEvent.click(
                screen.getByRole('button', { name: 'Print the bill' }),
            );
        });

        expect(calls('begin_print')[0]?.[1]).toEqual({
            purpose: 'print',
            document: BILL,
        });
        expect(calls('bill_print')[0]?.[1]).toEqual({
            token: 't-print-1',
            purpose: 'print',
            id: BILL,
            format: 'receipt',
            nothingCameOut: false,
        });
        expect(screen.getByRole('status').textContent).toBe(
            'The receipt printer is out of paper. Load a roll, then print again.',
        );
        expect(after).toHaveBeenCalledTimes(1);
    });

    it('asks before printing again, records that nothing came out, and says it printed', async () => {
        rust({
            bill_print: () => ({
                prints: 2,
                printed: '29 Dec 2026, 10:05 am',
                drawer: false,
            }),
        });
        await show({
            id: BILL,
            number: 'DEV1/2627/00008',
            prints: 1,
            printable: true,
        });

        fireEvent.click(screen.getByRole('button', { name: 'Print again' }));
        // Started as the question opens, so the confirm waits a moment.
        expect(calls('begin_print')[0]?.[1]).toEqual({
            purpose: 'reprint',
            document: BILL,
        });
        const ask = screen.getByRole('alertdialog', { name: 'Print again?' });
        expect(ask.textContent).toContain('This bill has printed 1 time.');
        await act(async () => {
            fireEvent.click(
                within(ask).getByRole('button', {
                    name: 'Nothing came out: print again',
                }),
            );
        });

        expect(calls('bill_print')[0]?.[1]).toEqual({
            token: 't-reprint-1',
            purpose: 'reprint',
            id: BILL,
            format: 'receipt',
            nothingCameOut: true,
        });
        expect(screen.queryByRole('alertdialog')).toBeNull();
        // Said on the screen, not only by the printer (#206).
        expect(screen.getByRole('status').textContent).toBe('Printed again.');
    });

    it('sends a bill saved before printing came to the back office, and offers no print', async () => {
        rust({});
        await show({
            id: BILL,
            number: 'DEV1/2627/00007',
            prints: 0,
            printable: false,
        });

        expect(
            screen.getByText(
                'This bill was saved before printing came. Reprint it from the back office once it reaches the server.',
            ),
        ).toBeTruthy();
        expect(screen.queryByRole('button')).toBeNull();
        expect(invoke).not.toHaveBeenCalled();
    });
});
