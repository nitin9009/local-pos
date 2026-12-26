import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import type { ComponentProps } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { jsonCall } from '@/lib/json';
import CreditNoteView from '@/pages/bills/credit-note';
import { around, settle, shirtNote, violations } from './fixtures';

vi.mock('@inertiajs/react', () => import('@/test/inertia'));
vi.mock('@/lib/json', () => ({ jsonCall: vi.fn() }));

/*
 * One credit note (S8, ADR 0043): as it printed, the bill it was
 * against, and copies marked "Copy" only.
 */

afterEach(() => {
    cleanup();
    vi.mocked(jsonCall).mockReset();
    vi.restoreAllMocks();
});

type Document = ComponentProps<typeof CreditNoteView>['document'];

function note(more: Partial<Document> = {}): Document {
    return {
        ...around({
            id: 'n-1',
            number: 'WEB1/R2627/0001',
            // A return's voucher takes the note's own number.
            voucher: {
                id: 'v-2',
                number: 'WEB1/R2627/0001',
                posting_date: '2026-12-23',
                reported_late: false,
                link: true,
            },
        }),
        note: shirtNote,
        levy: 'SGST',
        invoice_id: 'i-1',
        kind: 'gst_reduced',
        settled_bill: null,
        copies: ['copy'],
        device_figures: null,
        ...more,
    };
}

describe('CreditNoteView', () => {
    it('shows the note and its bill, with no accessibility violations', async () => {
        render(<CreditNoteView document={note()} />);

        expect(
            screen.getByRole('heading', {
                name: 'Credit note WEB1/R2627/0001',
            }),
        ).toBeTruthy();
        expect(document.body.textContent).toContain('A return');
        expect(
            screen
                .getByRole('link', { name: 'WEB1/2627/00001' })
                .getAttribute('href'),
        ).toBe('/bills/invoices/i-1');
        expect(document.body.textContent).toContain('Marked: Copy');
        expect(screen.queryAllByRole('radio')).toHaveLength(0);
        expect(await violations()).toEqual([]);
    });

    it('says what the note does for GST', () => {
        render(<CreditNoteView document={note({ kind: 'no_gst' })} />);
        expect(document.body.textContent).toContain('No GST to reduce');
        cleanup();

        render(<CreditNoteView document={note()} />);
        expect(document.body.textContent).toContain('Reduces GST');
    });

    it('shows where a counter app’s note and the server part: GST not reduced after the cutoff (S7b-2)', () => {
        render(
            <CreditNoteView
                document={note({
                    kind: 'after_cutoff',
                    device_figures: {
                        printed_total_paise: 79_900,
                        server_total_paise: 79_900,
                        difference_paise: 3_804,
                        reason: 'recomputed',
                        lines: [
                            {
                                line_no: 1,
                                field: 'cgst_paise',
                                printed: 1_902,
                                server: 0,
                            },
                            {
                                line_no: 1,
                                field: 'sgst_paise',
                                printed: 1_902,
                                server: 0,
                            },
                            {
                                line_no: 0,
                                field: 'gst_reduced',
                                printed: 'yes',
                                server: 'no',
                            },
                        ],
                    },
                })}
            />,
        );

        expect(
            screen.getByRole('heading', {
                name: 'The server’s figures differ',
            }),
        ).toBeTruthy();
        expect(document.body.textContent).toContain(
            'except that it reduces GST only where the server allows',
        );
        const row = screen
            .getByText('Reduces GST')
            .closest('tr') as HTMLElement;
        expect(row.textContent).toBe('Credit noteReduces GSTYesNo');
    });

    it('links an exchange’s new bill', () => {
        render(
            <CreditNoteView
                document={note({
                    settled_bill: { id: 'i-6', number: 'WEB1/2627/00006' },
                })}
            />,
        );

        expect(document.body.textContent).toContain('An exchange');
        expect(
            screen
                .getByRole('link', { name: 'WEB1/2627/00006' })
                .getAttribute('href'),
        ).toBe('/bills/invoices/i-6');
    });

    it('records a copy, then prints it marked "Copy" with the reprint band', async () => {
        const print = vi.spyOn(window, 'print').mockImplementation(() => {});
        vi.mocked(jsonCall).mockResolvedValue({
            status: 200,
            data: {
                printed_at: '2026-12-24T10:15:00+05:30',
                printed: { count: 1, last: '2026-12-24T10:15:00+05:30' },
            },
        });
        render(<CreditNoteView document={note()} />);

        fireEvent.change(screen.getByLabelText('Paper'), {
            target: { value: 'a5' },
        });
        fireEvent.click(screen.getByRole('button', { name: 'Print' }));
        await settle();

        expect(jsonCall).toHaveBeenCalledWith(
            '/bills/credit-notes/n-1/copies',
            {
                method: 'POST',
                body: { copy: 'copy', paper: 'a5' },
                accept: [422],
            },
        );
        expect(print).toHaveBeenCalledTimes(1);
        const area = document.querySelector('[data-print-area]');
        expect(area?.textContent).toContain('Copy');
        // In the browser's own time zone: 10:15 am in India, 4:45 am in CI's UTC.
        expect(area?.textContent).toMatch(
            /DUPLICATE \/ REPRINT · printed 24 Dec 2026, \d{1,2}:\d{2} [ap]m/,
        );
        // Shown on screen until the page is left, not only for the printer.
        expect(
            screen.getByRole('region', { name: 'The copy as printed' }),
        ).toBeTruthy();
        expect(area?.closest('.hidden')).toBeNull();
    });
});
