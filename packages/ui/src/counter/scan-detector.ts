/**
 * Telling a keyboard-mode scanner from typing (C0, ADR 0046 §10, ADR 0047).
 *
 * A scanner in keyboard (HID wedge) mode "types" the whole code in a burst,
 * a few milliseconds a key, and ends with Enter. A person types 80 to 250
 * ms a key. So a scan is: at least `minLength` printable keys, every gap
 * between them (and before the terminator) at most `maxGapMs`, no
 * auto-repeat, no Ctrl, Alt or Meta, ending with `terminator`.
 *
 * The longest gap is the counter setting `counter.scan_max_gap_ms`: 35 ms
 * by default, from 20 to 80 (SCAN_GAP_MS, checked against
 * config/settings.php by ScanGapSettingTest). C0 measured simulated
 * scanners at 4 to 15 ms a key; a slow or Bluetooth scanner may need more.
 *
 * Pure: it takes keys with their timestamps and decides on the terminator.
 * The app feeds it from a window-level, capture-phase keydown listener, so
 * a scan is caught wherever the focus is.
 */

/** The setting's default and bounds, in ms (config/settings.php). */
export const SCAN_GAP_MS = { default: 35, min: 20, max: 80 } as const;

export type ScanSettings = {
    /** Longest gap between keys of one scan, in ms. */
    maxGapMs: number;
    /** Fewest characters in a scan (EAN-8 is 8; short SKUs may be 6). */
    minLength: number;
    /** The key the scanner sends last: Enter by default, Tab on some. */
    terminator: string;
};

export const DEFAULT_SCAN: ScanSettings = {
    maxGapMs: SCAN_GAP_MS.default,
    minLength: 6,
    terminator: 'Enter',
};

export type ScanKey = {
    key: string;
    /** event.timeStamp, in ms. */
    at: number;
    repeat?: boolean;
    /** Ctrl, Alt or Meta held. */
    modifier?: boolean;
};

export type ScanDecision =
    | {
          kind: 'scan';
          code: string;
          startedAt: number;
          totalMs: number;
          maxGapMs: number;
      }
    | {
          kind: 'typing';
          text: string;
          reason: 'too short' | 'slow terminator' | 'nothing';
          maxGapMs: number;
      };

/** The setting's value, kept within its bounds whatever was stored. */
export function scanGapMs(value: unknown): number {
    if (value === null || value === undefined || value === '') {
        return SCAN_GAP_MS.default;
    }

    const gap = typeof value === 'number' ? value : Number(value);

    if (!Number.isInteger(gap)) {
        return SCAN_GAP_MS.default;
    }

    return Math.min(SCAN_GAP_MS.max, Math.max(SCAN_GAP_MS.min, gap));
}

export class ScanDetector {
    private keys: ScanKey[] = [];
    private longestGap = 0;

    constructor(private readonly settings: ScanSettings = DEFAULT_SCAN) {}

    /** True when `key` would start a new burst: snapshot the focus then. */
    startsBurst(key: ScanKey): boolean {
        const last = this.keys.at(-1);

        return (
            printable(key) &&
            (last === undefined || key.at - last.at > this.settings.maxGapMs)
        );
    }

    /** Feeds one keydown; a decision comes back only on the terminator. */
    feed(key: ScanKey): ScanDecision | null {
        if (key.key === this.settings.terminator) {
            const decision = this.decide(key.at);
            this.reset();

            return decision;
        }

        // Auto-repeat, chords and non-printing keys end any burst.
        if (!printable(key)) {
            this.reset();

            return null;
        }

        const last = this.keys.at(-1);

        if (last !== undefined) {
            const gap = key.at - last.at;

            if (gap > this.settings.maxGapMs) {
                // A slow key: what came before was typed. Start again here,
                // so typing followed by a scan still finds the scan.
                this.reset();
            } else {
                this.longestGap = Math.max(this.longestGap, gap);
            }
        }

        this.keys.push(key);

        return null;
    }

    reset(): void {
        this.keys = [];
        this.longestGap = 0;
    }

    private decide(at: number): ScanDecision {
        const text = this.keys.map((k) => k.key).join('');
        const first = this.keys[0];
        const last = this.keys.at(-1);

        if (first === undefined || last === undefined) {
            return { kind: 'typing', text, reason: 'nothing', maxGapMs: 0 };
        }

        const terminatorGap = at - last.at;
        const maxGapMs = Math.max(this.longestGap, terminatorGap);

        if (this.keys.length < this.settings.minLength) {
            return { kind: 'typing', text, reason: 'too short', maxGapMs };
        }

        if (terminatorGap > this.settings.maxGapMs) {
            return {
                kind: 'typing',
                text,
                reason: 'slow terminator',
                maxGapMs,
            };
        }

        return {
            kind: 'scan',
            code: text,
            startedAt: first.at,
            totalMs: at - first.at,
            maxGapMs,
        };
    }
}

function printable(key: ScanKey): boolean {
    return key.key.length === 1 && key.repeat !== true && key.modifier !== true;
}
