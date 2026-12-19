import { Badge } from '@/components/ui/badge';
import { formatDateTime } from '@/lib/dates';
import { tk, useTrans } from '@/lib/i18n';

const labels: Record<string, string> = {
    // Saved; the email goes from the queue in a moment (ADR 0020).
    sending: tk('Sending'),
    pending: tk('Pending'),
    accepted: tk('Accepted'),
    revoked: tk('Revoked'),
    expired: tk('Expired'),
};

/** The status of an invitation, in words (never colour alone). */
export function InvitationStatus({ status }: { status: string }) {
    const { t } = useTrans();

    return (
        <Badge variant={status === 'pending' ? 'default' : 'secondary'}>
            {t(labels[status] ?? status)}
        </Badge>
    );
}

/**
 * What happened to the link, with when: accepted, revoked, expired, when
 * it will expire, or that it is still being sent.
 */
export function InvitationWhen({
    invitation,
}: {
    invitation: {
        status: string;
        expires_at: string | null;
        accepted_at: string | null;
        revoked_at: string | null;
    };
}) {
    const { t, locale } = useTrans();
    const at = (iso: string | null) => formatDateTime(iso, locale, '—');

    switch (invitation.status) {
        case 'accepted':
            return (
                <>
                    {t('Accepted on :date', {
                        date: at(invitation.accepted_at),
                    })}
                </>
            );
        case 'revoked':
            return (
                <>
                    {t('Revoked on :date', { date: at(invitation.revoked_at) })}
                </>
            );
        case 'sending':
            return (
                <>
                    {t(
                        'Being sent. If it hasn’t arrived in a few minutes, send it again.',
                    )}
                </>
            );
        case 'expired':
            return (
                <>
                    {t('Expired on :date', { date: at(invitation.expires_at) })}
                </>
            );
        default:
            return (
                <>
                    {t('Expires on :date', { date: at(invitation.expires_at) })}
                </>
            );
    }
}
