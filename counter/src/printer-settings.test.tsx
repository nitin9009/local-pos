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

const invoke = vi.fn();
vi.mock('@tauri-apps/api/core', () => ({
    invoke: (...args: unknown[]) => invoke(...args),
}));

const { PrinterSettings } = await import('./printer-settings');

type Answer = (args: Record<string, unknown> | undefined) => unknown;

/** Rust's answers by command; a thrown `{ refused }` is a refusal. */
function rust(answers: Record<string, Answer>) {
    invoke.mockImplementation(
        async (command: string, args?: Record<string, unknown>) => {
            const answer = answers[command];
            if (answer === undefined) {
                throw new Error(`unexpected command ${command}`);
            }

            return answer(args);
        },
    );
}

const listed = {
    printers: ['EPSON TM-T82 Receipt', 'Office laser'],
    chosen: 'EPSON TM-T82 Receipt',
    paper: '80mm',
};

async function show() {
    render(
        <UiTextProvider text={textFor('en')}>
            <PrinterSettings />
        </UiTextProvider>,
    );
    await act(async () => {});
}

async function press(name: string) {
    await act(async () => {
        fireEvent.click(screen.getByRole('button', { name }));
    });
}

describe('the receipt printer settings', () => {
    afterEach(cleanup);
    beforeEach(() => {
        invoke.mockReset();
    });

    it('lists the printers, says the default stays, and saves the choice', async () => {
        rust({
            printers: () => ({ ...listed, chosen: null }),
            save_printer: (args) => ({
                ...listed,
                chosen: args?.printer,
                paper: args?.paper,
            }),
        });
        await show();

        expect(
            screen.getByText(
                'This app prints to the printer chosen here and keeps the shop’s default printer unchanged.',
            ),
        ).toBeTruthy();
        const printer = screen.getByLabelText('Printer') as HTMLSelectElement;
        expect(
            within(printer)
                .getAllByRole('option')
                .map((option) => option.textContent),
        ).toEqual(['Choose a printer', 'EPSON TM-T82 Receipt', 'Office laser']);
        expect(
            (
                screen.getByRole('button', {
                    name: 'Print a test receipt',
                }) as HTMLButtonElement
            ).disabled,
        ).toBe(true);

        fireEvent.change(printer, {
            target: { value: 'EPSON TM-T82 Receipt' },
        });
        fireEvent.change(screen.getByLabelText('Paper'), {
            target: { value: '58mm' },
        });
        await press('Save');

        expect(invoke).toHaveBeenCalledWith('save_printer', {
            printer: 'EPSON TM-T82 Receipt',
            paper: '58mm',
        });
        expect(screen.getByRole('status').textContent).toBe(
            'The receipt printer was saved.',
        );
    });

    it('shows a refused printer under its field', async () => {
        rust({
            printers: () => listed,
            save_printer: () => {
                throw { refused: 'unknown_printer' };
            },
        });
        await show();
        await press('Save');

        const printer = screen.getByLabelText('Printer');
        const error = document.getElementById(
            printer.getAttribute('aria-describedby') ?? '',
        );
        expect(error?.textContent).toBe('Choose a printer from the list.');
    });

    it('starts the print from the click, then prints with that token', async () => {
        rust({
            printers: () => listed,
            begin_print: () => 'token-1',
            print_test: () => ({ prints: 1, printed: '25 Dec 2026, 8:25 pm' }),
        });
        await show();
        await press('Print a test receipt');

        expect(invoke).toHaveBeenCalledWith('begin_print', {
            purpose: 'print',
            document: 'test-receipt',
        });
        expect(invoke).toHaveBeenCalledWith('print_test', {
            token: 'token-1',
            purpose: 'print',
        });
        expect(screen.getByRole('status').textContent).toBe(
            'Test receipt printed.',
        );
    });

    it('says why nothing printed when Rust refuses', async () => {
        rust({
            printers: () => listed,
            begin_print: () => {
                throw { refused: 'not_in_front' };
            },
        });
        await show();
        await press('Print a test receipt');

        expect(screen.getByRole('status').textContent).toBe(
            'Nothing was printed: the counter’s window wasn’t in front.',
        );
        expect(
            screen.queryByRole('button', { name: 'Print again' }),
        ).toBeNull();
    });

    it('asks before printing again, with the count, and asks Rust for the token as the question opens', async () => {
        let prints = 1;
        let tokens = 0;
        rust({
            printers: () => listed,
            begin_print: () => `token-${++tokens}`,
            print_test: () => ({
                prints: prints++,
                printed: '25 Dec 2026, 8:25 pm',
            }),
        });
        await show();
        await press('Print a test receipt');
        await press('Print again');

        const ask = screen.getByRole('alertdialog', { name: 'Print again?' });
        expect(ask.textContent).toContain(
            'This test receipt has printed 1 time.',
        );
        expect(document.activeElement).toBe(
            within(ask).getByRole('button', { name: 'Cancel' }),
        );
        expect(invoke).toHaveBeenLastCalledWith('begin_print', {
            purpose: 'reprint',
            document: 'test-receipt',
        });

        await press('Yes, print again');
        expect(invoke).toHaveBeenLastCalledWith('print_test', {
            token: 'token-2',
            purpose: 'reprint',
        });
        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(screen.getByRole('status').textContent).toBe('Reprint printed.');

        await press('Print again');
        expect(screen.getByRole('alertdialog').textContent).toContain(
            'This test receipt has printed 2 times.',
        );
    });

    it('keeps the token when confirmed too soon, and says to press again', async () => {
        let early = true;
        rust({
            printers: () => listed,
            begin_print: (args) => `token-${String(args?.purpose)}`,
            print_test: (args) => {
                if (args?.purpose === 'reprint' && early) {
                    early = false;
                    throw { refused: 'too_soon' };
                }

                return { prints: 2, printed: '25 Dec 2026, 8:25 pm' };
            },
        });
        await show();
        await press('Print a test receipt');
        await press('Print again');
        await press('Yes, print again');

        expect(
            within(screen.getByRole('alertdialog')).getByText(
                'Press it again: a reprint waits a moment after the question opens.',
            ),
        ).toBeTruthy();

        await press('Yes, print again');
        const reprints = invoke.mock.calls.filter(
            ([command, args]) =>
                command === 'print_test' &&
                (args as { purpose: string }).purpose === 'reprint',
        );
        expect(
            reprints.map(([, args]) => (args as { token: string }).token),
        ).toEqual(['token-reprint', 'token-reprint']);
        expect(screen.queryByRole('alertdialog')).toBeNull();
    });
});
