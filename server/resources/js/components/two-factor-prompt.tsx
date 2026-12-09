import { Form, Link, usePage } from '@inertiajs/react';
import { ShieldCheck } from 'lucide-react';
import FormErrors from '@/components/form-errors';
import { Button } from '@/components/ui/button';
import { useTrans } from '@/lib/i18n';
import { edit as securityEdit } from '@/routes/security';
import { dismiss } from '@/routes/two-factor-prompt';

/**
 * Suggests two-factor sign-in to an owner or Admin who hasn't set it up
 * (ADR 0027 amendment). Dismissing it hides it for 30 days; the server
 * decides when it shows (`twoFactorPrompt`).
 */
export function TwoFactorPrompt() {
    const { t } = useTrans();
    const { twoFactorPrompt } = usePage().props as {
        twoFactorPrompt?: boolean;
    };

    if (!twoFactorPrompt) {
        return null;
    }

    return (
        <section
            aria-label={t('Two-factor sign-in')}
            className="flex flex-wrap items-center gap-x-3 gap-y-2 border-b bg-muted px-4 py-2 text-sm"
        >
            <ShieldCheck aria-hidden="true" className="size-4 shrink-0" />
            <p className="min-w-0 flex-1">
                {t(
                    'Protect your business: turn on two-factor sign-in, so a stolen password alone can’t open your account.',
                )}
            </p>
            <span className="flex flex-wrap gap-2">
                <Button asChild size="sm">
                    <Link href={securityEdit()}>{t('Set it up')}</Link>
                </Button>
                <Form
                    noValidate
                    {...dismiss.form()}
                    options={{ preserveScroll: true }}
                >
                    {({ processing }) => (
                        <>
                            <FormErrors />
                            <Button
                                type="submit"
                                size="sm"
                                variant="ghost"
                                disabled={processing}
                            >
                                {t('Not now')}
                            </Button>
                        </>
                    )}
                </Form>
            </span>
        </section>
    );
}
