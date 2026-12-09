import { Form, Head } from '@inertiajs/react';
import FormErrors from '@/components/form-errors';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { StepUpForm } from '@/components/support-banner';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { tk, useTrans } from '@/lib/i18n';
import { enter, store } from '@/routes/platform/support';
import { index as tenantsIndex } from '@/routes/platform/tenants';
import { formatDateTime } from '@/lib/dates';

type Session = {
    id: string;
    status: 'requested' | 'open' | 'denied' | 'expired' | 'ended';
    reason: string;
    minutes: number;
    requested_at: string;
    access_until: string | null;
    approved_by: string | null;
    denial_reason: string | null;
    end_note: string | null;
};

/**
 * The Super Admin's support access to one business (ADR 0024): ask the
 * owner, then enter within the approved window after confirming password
 * and code.
 */
export default function PlatformSupport({
    business,
    ended,
    sessions,
    minutes,
    steppedUp,
    inSupportHere,
}: {
    business: { id: string; name: string; active: boolean };
    ended: string | null;
    sessions: Session[];
    minutes: { default: number; max: number };
    steppedUp: boolean;
    inSupportHere: boolean;
}) {
    const { t, locale } = useTrans();
    const format = (iso: string | null) => formatDateTime(iso, locale);
    const open = sessions.find((session) => session.status === 'open');
    const waiting = sessions.some((session) => session.status === 'requested');

    return (
        <>
            <Head
                title={t('Support access to :name', { name: business.name })}
            />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <Heading
                    title={t('Support access to :name', {
                        name: business.name,
                    })}
                    description={t(
                        'The owner approves each request. Read-only unless they approve write access too; every page you open is recorded in their audit log.',
                    )}
                />

                {ended && (
                    <p
                        role="status"
                        className="rounded-md border border-warning-foreground/40 bg-warning px-4 py-3 text-sm text-warning-foreground"
                    >
                        {t('Support mode has ended. :reason', {
                            reason: ended,
                        })}
                    </p>
                )}

                {open && !inSupportHere && (
                    <section className="grid gap-3 rounded-xl border p-4">
                        <h2 className="text-base font-semibold">
                            {t('Approved until :time', {
                                time: format(open.access_until),
                            })}
                        </h2>
                        {steppedUp ? (
                            <Form
                                noValidate
                                {...enter.form({
                                    tenant: business.id,
                                    session: open.id,
                                })}
                            >
                                {({ processing }) => (
                                    <>
                                        <FormErrors />
                                        <Button
                                            type="submit"
                                            disabled={processing}
                                        >
                                            {t('Enter :name in support mode', {
                                                name: business.name,
                                            })}
                                        </Button>
                                    </>
                                )}
                            </Form>
                        ) : (
                            <StepUpForm />
                        )}
                    </section>
                )}

                {!open && !waiting && business.active && (
                    <Form
                        noValidate
                        {...store.form(business.id)}
                        resetOnSuccess
                        className="grid max-w-xl gap-2 rounded-xl border p-4"
                    >
                        {({ processing, errors: formErrors }) => (
                            <fieldset className="grid gap-2">
                                <legend className="text-base font-semibold">
                                    {t('Ask the owner for access')}
                                </legend>
                                <FormErrors />
                                <Label htmlFor="support-reason">
                                    {t('Reason (the owner sees it)')}
                                </Label>
                                <Input
                                    id="support-reason"
                                    name="reason"
                                    required
                                    minLength={20}
                                    maxLength={500}
                                />
                                <InputError
                                    id="support-reason-error"
                                    message={formErrors.reason}
                                />
                                <Label htmlFor="support-minutes">
                                    {t('Minutes')}
                                </Label>
                                <Input
                                    id="support-minutes"
                                    name="minutes"
                                    type="number"
                                    min={15}
                                    max={minutes.max}
                                    defaultValue={minutes.default}
                                    required
                                    className="w-28"
                                />
                                <InputError
                                    id="support-minutes-error"
                                    message={formErrors.minutes}
                                />
                                <div>
                                    <Button type="submit" disabled={processing}>
                                        {t('Send the request')}
                                    </Button>
                                </div>
                            </fieldset>
                        )}
                    </Form>
                )}

                <ul className="grid gap-3">
                    {sessions.map((session) => (
                        <li
                            key={session.id}
                            className="grid gap-1 rounded-md border p-3 text-sm"
                        >
                            <div className="flex flex-wrap items-center gap-2">
                                <Badge variant="secondary">
                                    {
                                        {
                                            requested: t(
                                                'Waiting for the owner',
                                            ),
                                            open: t('Open now'),
                                            denied: t('Denied'),
                                            expired: t('Expired'),
                                            ended: t('Ended'),
                                        }[session.status]
                                    }
                                </Badge>
                                <span className="text-muted-foreground">
                                    {t('Asked :when for :minutes minutes', {
                                        when: format(session.requested_at),
                                        minutes: session.minutes,
                                    })}
                                </span>
                            </div>
                            <p>
                                {t('Reason: :reason', {
                                    reason: session.reason,
                                })}
                            </p>
                            {session.denial_reason && (
                                <p className="text-muted-foreground">
                                    {t('Denied: :reason', {
                                        reason: session.denial_reason,
                                    })}
                                </p>
                            )}
                            {session.end_note && (
                                <p className="text-muted-foreground">
                                    {session.end_note}
                                </p>
                            )}
                        </li>
                    ))}
                </ul>
            </div>
        </>
    );
}

PlatformSupport.layout = {
    breadcrumbs: [{ title: tk('Tenants'), href: tenantsIndex() }],
};
