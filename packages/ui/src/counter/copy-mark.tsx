import { cn } from '../cn';
import { tk, useUiText } from '../text';
import type { DocumentKind } from './types';

/**
 * Which copy of a document a print is (ADR 0043, S8). CGST Rule 48(1):
 * a tax invoice for goods is made in triplicate, the original marked
 * "Original for recipient", the duplicate "Duplicate for transporter" and
 * the triplicate "Triplicate for supplier". A bill of supply or a credit
 * note has no such marking; a copy of one is marked "Copy".
 *
 * The original is printed only at the counter, when the bill is saved.
 * A copy printed later is never an original, and carries the reprint
 * band, "DUPLICATE / REPRINT" with the time the server recorded it (ADR
 * 0047 §5), at the counter and in Bills alike.
 */
export type CopyKind =
    'original' | 'duplicate_transporter' | 'triplicate_supplier' | 'copy';

export type CopyMark = {
    kind: CopyKind;
    /** When a reprint was recorded, already formatted; null for the original. */
    printed: string | null;
};

export const COPY_LABELS: Record<CopyKind, string> = {
    original: tk('Original for recipient'),
    duplicate_transporter: tk('Duplicate for transporter'),
    triplicate_supplier: tk('Triplicate for supplier'),
    copy: tk('Copy'),
};

/** The copies Rule 48 names, for a tax invoice or an invoice-cum-bill of supply. */
export const INVOICE_COPIES: CopyKind[] = [
    'duplicate_transporter',
    'triplicate_supplier',
    'copy',
];

/**
 * The marking of a bill printed at the counter when saved: "Original for
 * recipient" on a tax invoice or an invoice-cum-bill of supply (Rule 48,
 * goods); none on a bill of supply.
 */
export function originalFor(kind: DocumentKind): CopyMark | undefined {
    return kind === 'bill_of_supply'
        ? undefined
        : { kind: 'original', printed: null };
}

/** The marking under a document's title, and the reprint band. */
export function CopyMarking({
    copy,
    className,
}: {
    copy: CopyMark;
    className?: string;
}) {
    const { t } = useUiText();

    return (
        <div className={cn('space-y-0.5', className)}>
            <p className="font-semibold tracking-wide uppercase">
                {t(COPY_LABELS[copy.kind])}
            </p>
            {copy.printed !== null && (
                <p className="inline-block border border-foreground px-1 font-semibold">
                    {t('DUPLICATE / REPRINT · printed :when', {
                        when: copy.printed,
                    })}
                </p>
            )}
        </div>
    );
}

/** Said where an older document's shop details are today's, not as issued. */
export function TodaysDetails({ className }: { className?: string }) {
    const { t } = useUiText();

    return (
        <p className={cn('italic', className)}>
            {t('Shop details as they are today')}
        </p>
    );
}
