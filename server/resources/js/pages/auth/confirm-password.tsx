import { Form, Head } from '@inertiajs/react';
import FormErrors from '@/components/form-errors';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { tk, useTrans } from '@/lib/i18n';
import { store } from '@/routes/password/confirm';

export default function ConfirmPassword({ status }: { status?: string }) {
    const { t } = useTrans();

    return (
        <>
            <Head title={t('Confirm password')} />

            {status && (
                <p
                    role="status"
                    className="mb-4 text-center text-sm font-medium text-green-700 dark:text-green-400"
                >
                    {status}
                </p>
            )}

            <Form noValidate {...store.form()} resetOnSuccess={['password']}>
                {({ processing, errors }) => (
                    <div className="space-y-6">
                        <FormErrors />
                        <div className="grid gap-2">
                            <Label htmlFor="password">{t('Password')}</Label>
                            <PasswordInput
                                id="password"
                                name="password"
                                placeholder={t('Password')}
                                autoComplete="current-password"
                                autoFocus
                            />

                            <InputError
                                id="password-error"
                                message={errors.password}
                            />
                        </div>

                        <div className="flex items-center">
                            <Button
                                className="w-full"
                                disabled={processing}
                                data-test="confirm-password-button"
                            >
                                {processing && <Spinner />}
                                {t('Confirm password')}
                            </Button>
                        </div>
                    </div>
                )}
            </Form>
        </>
    );
}

ConfirmPassword.layout = {
    title: tk('Confirm password'),
    description: tk(
        'This is a secure area of the application. Please confirm your password before continuing.',
    ),
};
