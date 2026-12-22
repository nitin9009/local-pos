import { Link } from '@inertiajs/react';
import { useTrans } from '@/lib/i18n';
import { index as devicesIndex } from '@/routes/devices';

export type CounterBills = {
    waiting: number;
    held: number;
    held_link: boolean;
};

/**
 * Counter bills the books don't show yet (ADR 0039): received and waiting
 * to post, and held for an Admin. Every report on the books shows it
 * whenever any exist, so nobody reads a total as complete when it isn't.
 */
export default function CounterBillsNotice({
    bills,
}: {
    bills: CounterBills | null;
}) {
    const { tc, t } = useTrans();

    if (bills === null || bills.waiting + bills.held === 0) {
        return null;
    }

    return (
        <div
            role="status"
            className="rounded-md border border-border px-3 py-2 text-sm"
        >
            {bills.waiting > 0 && (
                <p>
                    {tc(
                        ':count counter bill received, not yet posted. These totals don’t include it yet.|:count counter bills received, not yet posted. These totals don’t include them yet.',
                        bills.waiting,
                    )}
                </p>
            )}
            {bills.held > 0 && (
                <p>
                    {tc(
                        ':count counter bill held for review.|:count counter bills held for review.',
                        bills.held,
                    )}{' '}
                    {bills.held_link && (
                        <Link
                            href={devicesIndex()}
                            className="underline underline-offset-4"
                        >
                            {t('Review them on Counters and devices')}
                        </Link>
                    )}
                </p>
            )}
        </div>
    );
}
