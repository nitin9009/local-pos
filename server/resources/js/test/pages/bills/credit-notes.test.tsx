import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { NoteRow } from '@/components/bills/bill-types';
import CreditNotesPage from '@/pages/bills/credit-notes';
import { listOf, violations } from './fixtures';

vi.mock('@inertiajs/react', () => import('@/test/inertia'));
vi.mock('@/lib/json', () => ({ jsonCall: vi.fn() }));

/*
 * The Credit notes list (S8, ADR 0043): each note with the bill it was
 * against and, for an exchange, the new bill it settled.
 */

afterEach(() => {
    cleanup();
});

const rows: NoteRow[] = [
    {
        id: 'n-5',
        number: 'WEB1/R2627/0005',
        document_date: '2026-12-23',
        issued_at: '2026-12-23T12:10:00+05:30',
        counter_id: 'c-1',
        invoice: { id: 'i-4', number: 'WEB1/2627/00004' },
        buyer_name: 'QA Traders',
        buyer_gstin: '23AABCQ1234B1Z2',
        total_paise: 19_900,
        kind: 'gst_reduced',
        modes: ['exchange'],
        settled_bill: { id: 'i-6', number: 'WEB1/2627/00006' },
        flags: [{ flag: 'itc_reversal_pending', corrected_on: null }],
    },
    {
        id: 'n-1',
        number: 'WEB1/R2627/0001',
        document_date: '2026-12-23',
        issued_at: '2026-12-23T11:20:00+05:30',
        counter_id: 'c-1',
        invoice: { id: 'i-1', number: 'WEB1/2627/00001' },
        buyer_name: null,
        buyer_gstin: null,
        total_paise: 75_900,
        kind: 'gst_reduced',
        modes: ['cash'],
        settled_bill: null,
        flags: [],
    },
];

describe('CreditNotesPage', () => {
    it('labels a note with nothing taxable on it as having no GST to reduce', () => {
        render(
            <CreditNotesPage
                branches={[{ id: 'b-1', name: 'Lashkar' }]}
                list={listOf(
                    rows
                        .slice(1, 2)
                        .map((row) => ({
                            ...row,
                            id: 'n-6',
                            kind: 'no_gst' as const,
                        })),
                )}
            />,
        );

        expect(screen.getByRole('table').textContent).toContain(
            'No GST to reduce',
        );
        expect(screen.getByRole('table').textContent).not.toContain(
            'Reduces GST',
        );
        expect(screen.getByLabelText('Document').textContent).toContain(
            'No GST to reduce',
        );
    });

    it('lists the notes with their bills, with no accessibility violations', async () => {
        render(
            <CreditNotesPage
                branches={[{ id: 'b-1', name: 'Lashkar' }]}
                list={listOf(rows, { count: 2, total_paise: 95_800 })}
            />,
        );

        const table = screen.getByRole('table', {
            name: 'Credit notes, newest first',
        });
        expect(table.textContent).toContain(
            'Waiting for the buyer’s ITC reversal',
        );
        expect(table.textContent).toContain('Reduces GST');
        expect(
            screen
                .getByRole('link', { name: 'WEB1/2627/00004' })
                .getAttribute('href'),
        ).toBe('/bills/invoices/i-4');
        expect(table.textContent).toContain('Exchanged for WEB1/2627/00006');
        expect(
            screen
                .getByRole('link', { name: 'WEB1/2627/00006' })
                .getAttribute('href'),
        ).toBe('/bills/invoices/i-6');
        expect(
            screen
                .getByRole('link', { name: 'WEB1/R2627/0001' })
                .getAttribute('href'),
        ).toBe('/bills/credit-notes/n-1');
        expect(screen.getByLabelText('Review').textContent).toContain(
            'Waiting for the buyer’s ITC reversal',
        );
        expect(screen.getByLabelText('Document').textContent).toContain(
            'Against a bill of supply',
        );
        expect(await violations()).toEqual([]);
    });

    it('says when nothing is found', () => {
        render(
            <CreditNotesPage
                branches={[{ id: 'b-1', name: 'Lashkar' }]}
                list={listOf([])}
            />,
        );

        expect(document.body.textContent).toContain('No credit notes found');
    });
});
