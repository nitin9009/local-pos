import { Badge } from '@/components/ui/badge';
import { tk, useTrans } from '@/lib/i18n';

const labels: Record<string, string> = {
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
