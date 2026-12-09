import { Form, usePage } from '@inertiajs/react';
import { Check, Copy, LockKeyhole, RefreshCw } from 'lucide-react';
import FormErrors from '@/components/form-errors';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { useClipboard } from '@/hooks/use-clipboard';
import { useTrans } from '@/lib/i18n';
import { regenerateRecoveryCodes } from '@/routes/two-factor';

/**
 * Recovery codes are shown once (ADR 0017 amendment): only on the page view
 * right after two-factor sign-in is confirmed or the codes are regenerated,
 * when the server sends them as flash data. They are never fetched, and
 * flash data is gone after navigating away. Regenerating needs a password
 * confirmation from the last 5 minutes; the server asks for one if needed.
 */
export default function TwoFactorRecoveryCodes() {
    const { t } = useTrans();
    const { flash } = usePage();
    const [copied, copy] = useClipboard();
    const codes = Array.isArray(flash?.recoveryCodes)
        ? (flash.recoveryCodes as unknown[]).filter(
              (code): code is string => typeof code === 'string',
          )
        : [];
    const allCodes = codes.join('\n');

    return (
        <Card>
            <CardHeader>
                <CardTitle className="flex gap-3">
                    <LockKeyhole className="size-4" aria-hidden="true" />
                    {t('2FA recovery codes')}
                </CardTitle>
                <CardDescription>
                    {t(
                        'Recovery codes let you regain access if you lose your 2FA device. Store them in a secure password manager.',
                    )}
                </CardDescription>
            </CardHeader>
            <CardContent className="space-y-4">
                {codes.length > 0 ? (
                    <div className="space-y-3">
                        <p
                            role="status"
                            className="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-100"
                        >
                            {t(
                                'Save these codes now. They are shown only this once; if you leave this page, you can only get new ones.',
                            )}
                        </p>
                        <ul
                            aria-label={t('Recovery codes')}
                            className="grid gap-1 rounded-lg bg-muted p-4 font-mono text-sm select-text"
                        >
                            {codes.map((code) => (
                                <li key={code}>{code}</li>
                            ))}
                        </ul>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => copy(allCodes)}
                        >
                            {copied === allCodes ? (
                                <Check aria-hidden />
                            ) : (
                                <Copy aria-hidden />
                            )}
                            {copied === allCodes
                                ? t('Copied')
                                : t('Copy all codes')}
                        </Button>
                    </div>
                ) : (
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'Your codes were shown once, when they were made. If you have lost them, or think someone else has seen them, get new ones: the old codes stop working.',
                        )}
                    </p>
                )}

                <Form
                    noValidate
                    {...regenerateRecoveryCodes.form()}
                    options={{ preserveScroll: true }}
                >
                    {({ processing }) => (
                        <>
                            <FormErrors />
                            <Button
                                variant="secondary"
                                type="submit"
                                disabled={processing}
                            >
                                <RefreshCw aria-hidden />{' '}
                                {t('Regenerate codes')}
                            </Button>
                        </>
                    )}
                </Form>
            </CardContent>
        </Card>
    );
}
