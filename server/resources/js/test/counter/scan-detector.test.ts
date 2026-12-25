import { ScanDetector, scanGapMs, SCAN_GAP_MS } from '@local-pos/ui';
import type { ScanDecision } from '@local-pos/ui';
import { describe, expect, it } from 'vitest';

/*
 * A keyboard-mode scanner told from typing by timing (ADR 0046 §10,
 * ADR 0047). The figures are C0's: injected scans came 4 to 15 ms a key.
 */

/** Types `text` then Enter, `gap` ms a key, from `start`. */
function run(
    detector: ScanDetector,
    text: string,
    gap: number,
    start = 1_000,
    enterGap = gap,
): ScanDecision | null {
    let at = start;

    for (const key of text) {
        detector.feed({ key, at });
        at += gap;
    }

    return detector.feed({ key: 'Enter', at: at - gap + enterGap });
}

describe('ScanDetector', () => {
    it('takes a 13-digit burst at 4 ms a key as a scan', () => {
        expect(run(new ScanDetector(), '8901000000018', 4)).toMatchObject({
            kind: 'scan',
            code: '8901000000018',
            totalMs: 52,
            maxGapMs: 4,
        });
    });

    it('takes a slow scanner at 30 ms a key as a scan', () => {
        expect(run(new ScanDetector(), '89010000', 30)?.kind).toBe('scan');
    });

    it('takes typing at 120 ms a key as typing', () => {
        expect(run(new ScanDetector(), 'shampoo', 120)?.kind).toBe('typing');
    });

    it('takes a fast typist at 60 ms a key as typing', () => {
        expect(run(new ScanDetector(), '8901000000018', 60)?.kind).toBe(
            'typing',
        );
    });

    it('takes a short code as typing', () => {
        expect(run(new ScanDetector(), '12345', 3)).toMatchObject({
            kind: 'typing',
            reason: 'too short',
        });
    });

    it('takes a burst with a late Enter as typing', () => {
        expect(
            run(new ScanDetector(), '8901000000018', 4, 0, 400),
        ).toMatchObject({ kind: 'typing', reason: 'slow terminator' });
    });

    it('finds a scan that follows typing', () => {
        const detector = new ScanDetector();
        detector.feed({ key: 's', at: 0 });
        detector.feed({ key: 'h', at: 150 });

        expect(run(detector, '8901000000018', 5, 600)).toMatchObject({
            kind: 'scan',
            code: '8901000000018',
        });
    });

    it('ignores auto-repeat from a held key', () => {
        const detector = new ScanDetector();

        for (let i = 0; i < 10; i++) {
            detector.feed({ key: 'a', at: i * 30, repeat: i > 0 });
        }

        expect(detector.feed({ key: 'Enter', at: 310 })?.kind).toBe('typing');
    });

    it('ends a burst on a chord', () => {
        const detector = new ScanDetector();
        detector.feed({ key: '8', at: 0 });
        detector.feed({ key: 'v', at: 4, modifier: true });

        expect(run(detector, '90100', 4, 8)?.kind).toBe('typing');
    });

    it('takes Tab as the terminator when the scanner sends it', () => {
        const detector = new ScanDetector({
            maxGapMs: 35,
            minLength: 6,
            terminator: 'Tab',
        });
        let at = 0;

        for (const key of 'SKU-012345') {
            detector.feed({ key, at });
            at += 3;
        }

        expect(detector.feed({ key: 'Tab', at })?.kind).toBe('scan');
    });

    it('follows the setting: 50 ms a key is a scan at 80, typing at 35', () => {
        const slow = new ScanDetector({
            maxGapMs: 80,
            minLength: 6,
            terminator: 'Enter',
        });

        expect(run(slow, '8901000000018', 50)?.kind).toBe('scan');
        expect(run(new ScanDetector(), '8901000000018', 50)?.kind).toBe(
            'typing',
        );
    });

    it('says when a key starts a new burst', () => {
        const detector = new ScanDetector();

        expect(detector.startsBurst({ key: '8', at: 0 })).toBe(true);
        detector.feed({ key: '8', at: 0 });
        expect(detector.startsBurst({ key: '9', at: 5 })).toBe(false);
        expect(detector.startsBurst({ key: '9', at: 500 })).toBe(true);
        expect(detector.startsBurst({ key: 'Shift', at: 600 })).toBe(false);
    });
});

describe('scanGapMs', () => {
    it('keeps the setting within 20 to 80 ms', () => {
        expect(SCAN_GAP_MS).toEqual({ default: 35, min: 20, max: 80 });
        expect(scanGapMs(50)).toBe(50);
        expect(scanGapMs(5)).toBe(20);
        expect(scanGapMs(500)).toBe(80);
        expect(scanGapMs('40')).toBe(40);
        expect(scanGapMs(null)).toBe(35);
        expect(scanGapMs(30.5)).toBe(35);
    });
});
