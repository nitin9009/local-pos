import { Form, Head, Link } from '@inertiajs/react';
import FormErrors from '@/components/form-errors';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { tk, useTrans } from '@/lib/i18n';
import { login, logout } from '@/routes';

type Props = {
    /** register: new person; sign-in: has an account; accept: signed in as the invitee; wrong-user; invalid. */
    mode: 'register' | 'sign-in' | 'accept' | 'wrong-user' | 'invalid';
    invitation: {
        business: string | null;
        /** Null for an owner invitation. */
        role: string | null;
        email: string;
    } | null;
    /** The signed link itself: accepting posts back to it. */
    acceptUrl: string;
    passwordRules: string;
};

/**
 * Where an invitation link lands (ADR 0012, ADR 0020).
 */
export default function AcceptInvitation({
    mode,
    invitation,
    acceptUrl,
    passwordRules,
}: Props) {
    const { t } = useTrans();

    if (mode === 'invalid' || !invitation) {
        return (
            <>
                <Head title={t('Invitation')} />
                <p role="alert" className="text-center text-sm">
                    {t(
                        'This invitation link has expired, was already used, or was replaced by a newer one. Ask the person who invited you to send it again.',
                    )}
                </p>
            </>
        );
    }

    const summary = invitation.role
        ? t('You are invited to join :business as :role.', {
              business: invitation.business ?? '',
              role: invitation.role,
          })
        : t('You are invited to set up :business and be its owner.', {
              business: invitation.business ?? '',
          });

    return (
        <>
            <Head title={t('Invitation')} />

            <div className="space-y-6">
                <p className="text-center text-sm">{summary}</p>
                <p className="text-center text-sm text-muted-foreground">
                    {t('For :email', { email: invitation.email })}
                </p>

                {mode === 'wrong-user' && (
                    <div className="space-y-4 text-center text-sm">
                        <p role="alert">
                            {t(
                                'You are signed in with a different email address. Log out, then open the link again.',
                            )}
                        </p>
                        <Button asChild variant="secondary">
                            <Link href={logout()} as="button">
                                {t('Log out')}
                            </Link>
                        </Button>
                    </div>
                )}

                {mode === 'sign-in' && (
                    <div className="space-y-4 text-center text-sm">
                        <p>
                            {t(
                                'You already have an account. Log in, and you will come back here to accept.',
                            )}
                        </p>
                        <Button asChild>
                            <Link href={login()}>{t('Log in')}</Link>
                        </Button>
                    </div>
                )}

                {mode === 'accept' && (
                    <Form noValidate action={acceptUrl} method="post">
                        {({ processing }) => (
                            <>
                                <FormErrors />
                                <Button
                                    type="submit"
                                    className="w-full"
                                    disabled={processing}
                                    data-test="accept-invitation-button"
                                >
                                    {processing && <Spinner />}
                                    {t('Accept the invitation')}
                                </Button>
                            </>
                        )}
                    </Form>
                )}

                {mode === 'register' && (
                    <Form
                        noValidate
                        action={acceptUrl}
                        method="post"
                        resetOnError={['password', 'password_confirmation']}
                        className="grid gap-6"
                    >
                        {({ processing, errors: formErrors }) => (
                            <>
                                <FormErrors />
                                <div className="grid gap-2">
                                    <Label htmlFor="name">{t('Name')}</Label>
                                    <Input
                                        id="name"
                                        name="name"
                                        required
                                        autoFocus
                                        autoComplete="name"
                                        placeholder={t('Full name')}
                                    />
                                    <InputError
                                        id="name-error"
                                        message={formErrors.name}
                                    />
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="password">
                                        {t('Password')}
                                    </Label>
                                    <PasswordInput
                                        id="password"
                                        name="password"
                                        required
                                        autoComplete="new-password"
                                        placeholder={t('Password')}
                                        passwordrules={passwordRules}
                                    />
                                    <InputError
                                        id="password-error"
                                        message={formErrors.password}
                                    />
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="password_confirmation">
                                        {t('Confirm password')}
                                    </Label>
                                    <PasswordInput
                                        id="password_confirmation"
                                        name="password_confirmation"
                                        required
                                        autoComplete="new-password"
                                        placeholder={t('Confirm password')}
                                        passwordrules={passwordRules}
                                    />
                                    <InputError
                                        id="password_confirmation-error"
                                        message={
                                            formErrors.password_confirmation
                                        }
                                    />
                                </div>

                                <Button
                                    type="submit"
                                    className="w-full"
                                    disabled={processing}
                                    data-test="accept-invitation-button"
                                >
                                    {processing && <Spinner />}
                                    {t('Create my account and accept')}
                                </Button>
                            </>
                        )}
                    </Form>
                )}
            </div>
        </>
    );
}

AcceptInvitation.layout = {
    title: tk('Invitation'),
    description: tk('Accept to get access to the business.'),
};
