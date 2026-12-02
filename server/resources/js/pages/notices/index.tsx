import { EmptyState } from '@local-pos/ui';
import { Form, Head, Link } from '@inertiajs/react';
import { Bell } from 'lucide-react';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { tk, useTrans } from '@/lib/i18n';
import { index as noticesIndex, read, readAll } from '@/routes/notices';
import { index as peopleIndex } from '@/routes/people';

type Notice = {
    id: string;
    kind: string;
    data: Record<string, string | number | boolean | null>;
    read: boolean;
    created_at: string;
};

/**
 * The member's own notices in this business (ADR 0023 amendment). Each is
 * written in the reader's language from its kind and data.
 */
export default function NoticesIndex({ notices }: { notices: Notice[] }) {
    const { t } = useTrans();
    const unread = notices.some((notice) => !notice.read);

    return (
        <>
            <Head title={t('Notices')} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <Heading
                    title={t('Notices')}
                    description={t(
                        'Things in this business that need your attention.',
                    )}
                />

                {unread && (
                    <Form
                        {...readAll.form()}
                        options={{ preserveScroll: true }}
                    >
                        {({ processing }) => (
                            <Button
                                type="submit"
                                size="sm"
                                variant="secondary"
                                disabled={processing}
                            >
                                {t('Mark all as read')}
                            </Button>
                        )}
                    </Form>
                )}

                {notices.length === 0 ? (
                    <EmptyState
                        icon={<Bell />}
                        title={t('No notices')}
                        description={t('You’re all caught up.')}
                    />
                ) : (
                    <ul className="grid gap-3">
                        {notices.map((notice) => (
                            <NoticeItem key={notice.id} notice={notice} />
                        ))}
                    </ul>
                )}
            </div>
        </>
    );
}

function NoticeItem({ notice }: { notice: Notice }) {
    const { t, locale } = useTrans();

    return (
        <li className="grid gap-2 rounded-xl border p-4">
            <div className="flex flex-wrap items-center gap-2">
                {!notice.read && <Badge>{t('New')}</Badge>}
                <time
                    dateTime={notice.created_at}
                    className="text-sm text-muted-foreground"
                >
                    {new Intl.DateTimeFormat(`${locale}-IN`, {
                        dateStyle: 'medium',
                        timeStyle: 'short',
                    }).format(new Date(notice.created_at))}
                </time>
            </div>
            <NoticeText notice={notice} />
            {!notice.read && (
                <Form
                    {...read.form(notice.id)}
                    options={{ preserveScroll: true }}
                >
                    {({ processing }) => (
                        <Button
                            type="submit"
                            size="sm"
                            variant="ghost"
                            disabled={processing}
                        >
                            {t('Mark as read')}
                        </Button>
                    )}
                </Form>
            )}
        </li>
    );
}

function NoticeText({ notice }: { notice: Notice }) {
    const { t } = useTrans();

    if (notice.kind === 'cashier.pin_lockouts') {
        return (
            <p className="text-sm">
                {t(
                    ':name was locked out of their counter PIN :count times in 24 hours. Check who is trying it, then unlock or reset it on the People page.',
                    {
                        name: String(notice.data.name ?? ''),
                        count: Number(notice.data.locks ?? 0),
                    },
                )}{' '}
                <Link
                    href={peopleIndex()}
                    className="underline underline-offset-4"
                >
                    {t('Open People')}
                </Link>
            </p>
        );
    }

    return (
        <p className="text-sm">
            {t('A notice of a kind this page can’t show.')}
        </p>
    );
}

NoticesIndex.layout = {
    breadcrumbs: [
        {
            title: tk('Notices'),
            href: noticesIndex(),
        },
    ],
};
