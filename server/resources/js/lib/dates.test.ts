import { describe, expect, it } from 'vitest';
import { formatCalendarDate, formatDate, formatDateTime } from '@/lib/dates';

describe('dates', () => {
    it('writes every month in three letters, September included', () => {
        const months = Array.from({ length: 12 }, (_, month) =>
            formatCalendarDate(
                `2025-${String(month + 1).padStart(2, '0')}-22`,
                'en',
            ),
        );

        expect(months).toEqual([
            '22 Jan 2025',
            '22 Feb 2025',
            '22 Mar 2025',
            '22 Apr 2025',
            '22 May 2025',
            '22 Jun 2025',
            '22 Jul 2025',
            '22 Aug 2025',
            '22 Sep 2025',
            '22 Oct 2025',
            '22 Nov 2025',
            '22 Dec 2025',
        ]);
        expect(formatCalendarDate('2017-07-01', 'en')).toBe('1 Jul 2017');
    });

    it('uses the same style for dates with a time', () => {
        expect(formatDate('2025-09-22T06:30:00Z', 'en')).toMatch(
            /^2[12] Sep 2025$/,
        );
        expect(formatDateTime('2025-09-22T06:30:00Z', 'en')).toMatch(
            /^2[12] Sep 2025, \d{1,2}:\d{2} (am|pm)$/,
        );
    });

    it('leaves Hindi to the Indian calendar names', () => {
        expect(formatCalendarDate('2025-09-22', 'hi')).toContain('2025');
        expect(formatCalendarDate('2025-09-22', 'hi')).not.toContain('Sep');
    });

    it('shows the fallback for a missing date', () => {
        expect(formatCalendarDate(null, 'en', '—')).toBe('—');
    });
});
