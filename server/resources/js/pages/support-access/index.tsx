import { EmptyState } from '@local-pos/ui';
import { Form, Head, Link } from '@inertiajs/react';
import { LifeBuoy } from 'lucide-react';
import FormErrors from '@/components/form-errors';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { tk, useTrans } from '@/lib/i18n';
import {
    approve,
    deny,
    end,
    index as supportIndex,
    show,
} from '@/routes/support-access';
import {
    approve as approveWrite,
    deny as denyWrite,
    end as endWrite,
} from '@/routes/support-access/elevations';
import { formatDateTime } from '@/lib/dates';

type Status = 'requested' | 'open' | 'denied' | 'expired' | 'ended';

type Elevation = {
    id: string;
    status: Status;
    permissions: string[];
    reason: string;
    minutes: number;
    access_until: string | null;
    first_used_at: string | null;
};

type Session = {
    id: string;
    status: Status;
    requested_by: string;
    reason: string;
    minutes: number;
    requested_at: string;
    request_expires_at: string;
    approved_by: string | null;
    access_until: string | null;
    ended_at: string | null;
    denial_reason: string | null;
    end_note: string | null;
    summary: { pages: number; changes: number; denied: number };
    elevations: Elevation[];
};

function useFormat() {
    const { locale } = useTrans();

    return (iso: string | null) => formatDateTime(iso, locale);
}

/**
 * Support access to this business (ADR 0024): requests to approve or
 * deny (the owner only), sessions to end, and what was done in each.
 */
export default function SupportAccessIndex({
    sessions,
    isOwner,
}: {
    sessions: Session[];
    isOwner: boolean;
}) {
    const { t } = useTrans();

    return (
        <>
            <Head title={t('Support access')} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <Heading
                    title={t('Support access')}
                    description={t(
                        'Our support team can see your business only after the owner approves, for a limited time. Every page they open is recorded.',
                    )}
                />

                {sessions.length === 0 ? (
                    <EmptyState
                        icon={<LifeBuoy />}
                        title={t('No support access yet')}
                        description={t(
                            'When support asks to see your business, the request appears here for the owner.',
                        )}
                    />
                ) : (
                    <ul className="grid gap-4">
                        {sessions.map((session) => (
                            <SessionCard
                                key={session.id}
                                session={session}
                                isOwner={isOwner}
                            />
                        ))}
                    </ul>
                )}
            </div>
        </>
    );
}

function StatusBadge({ status }: { status: Status }) {
    const { t } = useTrans();
    const label = {
        requested: t('Waiting for the owner'),
        open: t('Open now'),
        denied: t('Denied'),
        expired: t('Expired'),
        ended: t('Ended'),
    }[status];

    return (
        <Badge variant={status === 'open' ? 'default' : 'secondary'}>
            {label}
        </Badge>
    );
}

function SessionCard({
    session,
    isOwner,
}: {
    session: Session;
    isOwner: boolean;
}) {
    const { t } = useTrans();
    const format = useFormat();

    return (
        <li className="grid gap-3 rounded-xl border p-4">
            <div className="flex flex-wrap items-center gap-2">
                <h2 className="text-base font-semibold">
                    {session.requested_by}
                </h2>
                <StatusBadge status={session.status} />
                <span className="text-sm text-muted-foreground">
                    {t('Asked :when for :minutes minutes', {
                        when: format(session.requested_at),
                        minutes: session.minutes,
                    })}
                </span>
            </div>
            <p className="text-sm">
                {t('Reason: :reason', { reason: session.reason })}
            </p>
            {session.status === 'open' && (
                <p className="text-sm">
                    {t('Approved by :name; open until :time.', {
                        name: session.approved_by ?? '',
                        time: format(session.access_until),
                    })}
                </p>
            )}
            {session.denial_reason && (
                <p className="text-sm text-muted-foreground">
                    {t('Denied: :reason', { reason: session.denial_reason })}
                </p>
            )}
            {session.end_note && (
                <p className="text-sm text-muted-foreground">
                    {session.end_note}
                </p>
            )}
            {session.approved_by !== null && (
                <p className="text-sm">
                    {t(
                        ':pages pages viewed, :changes changes made, :denied actions refused.',
                        {
                            pages: session.summary.pages,
                            changes: session.summary.changes,
                            denied: session.summary.denied,
                        },
                    )}{' '}
                    <Link
                        href={show(session.id)}
                        className="underline underline-offset-4"
                    >
                        {t('See everything recorded')}
                    </Link>
                </p>
            )}

            {session.status === 'requested' && isOwner && (
                <Decide
                    approveForm={approve.form(session.id)}
                    denyForm={deny.form(session.id)}
                    id={session.id}
                    approveLabel={t('Approve support access')}
                />
            )}
            {(session.status === 'open' || session.status === 'requested') && (
                <Form
                    noValidate
                    {...end.form(session.id)}
                    options={{ preserveScroll: true }}
                >
                    {({ processing }) => (
                        <>
                            <FormErrors />
                            <Button
                                type="submit"
                                size="sm"
                                variant="destructive"
                                disabled={processing}
                            >
                                {session.status === 'open'
                                    ? t('End now')
                                    : t('Cancel the request')}
                            </Button>
                        </>
                    )}
                </Form>
            )}

            {session.elevations.length > 0 && (
                <section
                    aria-label={t('Write access')}
                    className="grid gap-2 rounded-md border p-3"
                >
                    <h3 className="text-sm font-medium">{t('Write access')}</h3>
                    {session.elevations.map((elevation) => (
                        <div key={elevation.id} className="grid gap-2">
                            <div className="flex flex-wrap items-center gap-2 text-sm">
                                <StatusBadge status={elevation.status} />
                                <span>{elevation.permissions.join(', ')}</span>
                            </div>
                            <p className="text-sm">
                                {t('Reason: :reason', {
                                    reason: elevation.reason,
                                })}
                            </p>
                            {elevation.first_used_at && (
                                <p className="text-sm text-muted-foreground">
                                    {t('First used :when', {
                                        when: format(elevation.first_used_at),
                                    })}
                                </p>
                            )}
                            {elevation.status === 'requested' && isOwner && (
                                <Decide
                                    approveForm={approveWrite.form(
                                        elevation.id,
                                    )}
                                    denyForm={denyWrite.form(elevation.id)}
                                    id={elevation.id}
                                    approveLabel={t('Approve write access')}
                                />
                            )}
                            {elevation.status === 'open' && (
                                <Form
                                    noValidate
                                    {...endWrite.form(elevation.id)}
                                    options={{ preserveScroll: true }}
                                >
                                    {({ processing }) => (
                                        <>
                                            <FormErrors />
                                            <Button
                                                type="submit"
                                                size="sm"
                                                variant="destructive"
                                                disabled={processing}
                                            >
                                                {t('End write access')}
                                            </Button>
                                        </>
                                    )}
                                </Form>
                            )}
                        </div>
                    ))}
                </section>
            )}
        </li>
    );
}

function Decide({
    approveForm,
    denyForm,
    id,
    approveLabel,
}: {
    approveForm: ReturnType<typeof approve.form>;
    denyForm: ReturnType<typeof deny.form>;
    id: string;
    approveLabel: string;
}) {
    const { t } = useTrans();

    return (
        <div className="grid gap-3 md:grid-cols-2">
            <Form
                noValidate
                {...approveForm}
                options={{ preserveScroll: true }}
            >
                {({ processing }) => (
                    <div className="grid gap-1">
                        <FormErrors />
                        <p className="text-sm text-muted-foreground">
                            {t('You’ll be asked for your password first.')}
                        </p>
                        <div>
                            <Button
                                type="submit"
                                size="sm"
                                disabled={processing}
                            >
                                {approveLabel}
                            </Button>
                        </div>
                    </div>
                )}
            </Form>
            <Form
                noValidate
                {...denyForm}
                options={{ preserveScroll: true }}
                resetOnSuccess
                className="grid gap-2"
            >
                {({ processing, errors }) => (
                    <>
                        <FormErrors />
                        <Label htmlFor={`deny-${id}`}>
                            {t('Reason for denying')}
                        </Label>
                        <Input
                            id={`deny-${id}`}
                            name="reason"
                            required
                            maxLength={500}
                        />
                        <InputError
                            id={`deny-${id}-error`}
                            message={errors.reason}
                        />
                        <div>
                            <Button
                                type="submit"
                                size="sm"
                                variant="secondary"
                                disabled={processing}
                            >
                                {t('Deny')}
                            </Button>
                        </div>
                    </>
                )}
            </Form>
        </div>
    );
}

SupportAccessIndex.layout = {
    breadcrumbs: [{ title: tk('Support access'), href: supportIndex() }],
};
