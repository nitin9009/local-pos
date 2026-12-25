/**
 * Telling a keyboard-mode scanner from typing (C0 spike).
 *
 * A scanner in keyboard (HID wedge) mode "types" the whole code in a burst,
 * a few milliseconds a key, and ends with Enter. A person types 80 to 250
 * ms a key, and a fast typist rarely holds under 50 ms for six keys in a
 * row. So a scan is: at least `minLength` printable keys, every gap
 * between them (and before the Enter) at most `maxGapMs`, no auto-repeat,
 * no modifier, ending with `terminator`.
 *
 * Pure: it takes keys with their timestamps and returns a decision on the
 * terminator. The app feeds it from a window-level, capture-phase keydown
 * listener, so a scan is caught wherever the focus is.
 */

export type ScanSettings = {
    /** Longest gap between keys of one scan, in ms. */
    maxGapMs: number;
    /** Fewest characters in a scan (EAN-8 is 8; short SKUs may be 6). */
    minLength: number;
    /** The key the scanner sends last: Enter by default, Tab on some. */
    terminator: string;
};

export const DEFAULT_SCAN: ScanSettings = {
    maxGapMs: 35,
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
          /** When the burst's first key came: the focus and value before it. */
          startedAt: number;
          totalMs: number;
          maxGapMs: number;
      }
    | {
          kind: 'typing';
          text: string;
          reason: 'too short' | 'too slow' | 'slow terminator' | 'nothing';
          maxGapMs: number;
      };

export class ScanDetector {
    private keys: ScanKey[] = [];
    private longestGap = 0;

    constructor(private readonly settings: ScanSettings = DEFAULT_SCAN) {}

    /** True while a burst may be under way: the app snapshots focus then. */
    get bursting(): boolean {
        return this.keys.length > 0;
    }

    get firstAt(): number | null {
        return this.keys[0]?.at ?? null;
    }

    /** Feeds one keydown; a decision comes back only on the terminator. */
    feed(key: ScanKey): ScanDecision | null {
        if (key.key === this.settings.terminator) {
            const decision = this.decide(key.at);
            this.reset();

            return decision;
        }

        // Auto-repeat, chords and non-printing keys end any burst.
        if (key.repeat || key.modifier || key.key.length !== 1) {
            this.reset();

            return null;
        }

        const last = this.keys.at(-1);

        if (last !== undefined) {
            const gap = key.at - last.at;

            if (gap > this.settings.maxGapMs) {
                // A slow key: what came before was typed. Start again here,
                // so typing followed by a scan still finds the scan.
                this.keys = [];
                this.longestGap = 0;
            } else {
                this.longestGap = Math.max(this.longestGap, gap);
            }
        }

        this.keys.push(key);

        return null;
    }

    /** True when `key` would start a new burst: snapshot the focus then. */
    startsBurst(key: ScanKey): boolean {
        const last = this.keys.at(-1);

        return (
            key.key.length === 1 &&
            !key.repeat &&
            !key.modifier &&
            (last === undefined || key.at - last.at > this.settings.maxGapMs)
        );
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

        const enterGap = at - last.at;
        const maxGapMs = Math.max(this.longestGap, enterGap);

        if (this.keys.length < this.settings.minLength) {
            return { kind: 'typing', text, reason: 'too short', maxGapMs };
        }

        if (enterGap > this.settings.maxGapMs) {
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
