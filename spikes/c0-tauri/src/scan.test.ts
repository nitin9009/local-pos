import { describe, expect, it } from 'vitest';
import { ScanDetector } from './scan';
import type { ScanDecision } from './scan';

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
        const decision = run(new ScanDetector(), '8901000000018', 4);

        expect(decision).toMatchObject({
            kind: 'scan',
            code: '8901000000018',
            totalMs: 52,
        });
    });

    it('takes a slow scanner at 30 ms a key as a scan', () => {
        expect(run(new ScanDetector(), '89010000', 30)?.kind).toBe('scan');
    });

    it('takes typing at 120 ms a key as typing', () => {
        expect(run(new ScanDetector(), 'shampoo', 120)).toMatchObject({
            kind: 'typing',
            reason: 'too short',
        });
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

    it('waits for the terminator: a burst with a late Enter is typing', () => {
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
        run(detector, '890100', 4);
        detector.feed({ key: '8', at: 2_000 });
        detector.feed({ key: 'v', at: 2_004, modifier: true });

        expect(detector.feed({ key: 'Enter', at: 2_008 })?.kind).toBe('typing');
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
});
