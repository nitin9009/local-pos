import { Form, Head } from '@inertiajs/react';
import FormErrors from '@/components/form-errors';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { tk, useTrans } from '@/lib/i18n';
import { logout } from '@/routes';
import { send } from '@/routes/verification';

export default function VerifyEmail({ status }: { status?: string }) {
    const { t } = useTrans();

    return (
        <>
            <Head title={t('Email verification')} />

            {status === 'verification-link-sent' && (
                <div
                    role="status"
                    className="mb-4 text-center text-sm font-medium text-green-700 dark:text-green-400"
                >
                    {t(
                        'A new verification link has been sent to your email address.',
                    )}
                </div>
            )}

            <Form noValidate {...send.form()} className="space-y-6 text-center">
                {({ processing }) => (
                    <>
                        <FormErrors />
                        <Button disabled={processing} variant="secondary">
                            {processing && <Spinner />}
                            {t('Resend verification email')}
                        </Button>

                        <TextLink
                            href={logout()}
                            className="mx-auto block text-sm"
                        >
                            {t('Log out')}
                        </TextLink>
                    </>
                )}
            </Form>
        </>
    );
}

VerifyEmail.layout = {
    title: tk('Email verification'),
    description: tk(
        'Please verify your email address by clicking on the link we just emailed to you.',
    ),
};
