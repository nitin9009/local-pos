import { Head } from '@inertiajs/react';
import Heading from '@/components/heading';
import { tk, useTrans } from '@/lib/i18n';
import { index as supportIndex } from '@/routes/support-access';

type Entry = {
    seq: number;
    occurred_at: string;
    action: string;
    subject: string | null;
    route: string | null;
    method: string | null;
};

/**
 * One support session's trail in this business's audit log (ADR 0024 §5):
 * every page opened and every change made, in order.
 */
export default function SupportAccessShow({
    session,
    entries,
}: {
    session: {
        id: string;
        requested_by: string;
        reason: string;
        status: string;
    };
    entries: Entry[];
}) {
    const { t, locale } = useTrans();
    const format = (iso: string) =>
        new Intl.DateTimeFormat(`${locale}-IN`, {
            dateStyle: 'medium',
            timeStyle: 'medium',
        }).format(new Date(iso));

    return (
        <>
            <Head title={t('Support session')} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <Heading
                    title={t('Support session of :name', {
                        name: session.requested_by,
                    })}
                    description={t('Reason: :reason', {
                        reason: session.reason,
                    })}
                />
                {entries.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        {t('Nothing has been recorded for this session.')}
                    </p>
                ) : (
                    <table className="w-full text-sm">
                        <caption className="sr-only">
                            {t('Everything recorded in this support session')}
                        </caption>
                        <thead>
                            <tr className="text-left">
                                <th scope="col" className="py-1 font-medium">
                                    {t('When')}
                                </th>
                                <th scope="col" className="py-1 font-medium">
                                    {t('What')}
                                </th>
                                <th scope="col" className="py-1 font-medium">
                                    {t('Page')}
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {entries.map((entry) => (
                                <tr key={entry.seq} className="border-t">
                                    <td className="py-1 whitespace-nowrap">
                                        {format(entry.occurred_at)}
                                    </td>
                                    <td className="py-1 font-mono">
                                        {entry.action}
                                    </td>
                                    <td className="py-1 font-mono">
                                        {entry.method && entry.route
                                            ? `${entry.method} ${entry.route}`
                                            : (entry.subject ?? '')}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                )}
            </div>
        </>
    );
}

SupportAccessShow.layout = {
    breadcrumbs: [{ title: tk('Support access'), href: supportIndex() }],
};
