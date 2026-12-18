import { Form } from '@inertiajs/react';
import type { FormComponentProps } from '@inertiajs/core';
import { useEffect, useId, useRef, useState } from 'react';
import FormErrors from '@/components/form-errors';
import { Button } from '@/components/ui/button';
import { useTrans } from '@/lib/i18n';

type FormTarget = Pick<FormComponentProps, 'action' | 'method'>;

/**
 * An archive (or other weighty) action, confirmed in the page, never with a
 * browser dialog: the button opens a short panel saying what will happen,
 * with the confirming button focused and Cancel beside it. Cancel, or
 * Escape, closes it and puts focus back on the button. A refusal shows in
 * the panel (FormErrors). When it can't be done now, `disabled` keeps the
 * button shut; point `describedBy` at the sentence that says why.
 */
export function ConfirmAction({
    form,
    label,
    title,
    description,
    confirmLabel,
    describedBy,
    size = 'sm',
    disabled = false,
}: {
    form: FormTarget;
    label: string;
    title: string;
    description: string;
    confirmLabel: string;
    describedBy?: string;
    size?: 'sm' | 'default';
    disabled?: boolean;
}) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const trigger = useRef<HTMLButtonElement>(null);
    const confirm = useRef<HTMLButtonElement>(null);
    const returnFocus = useRef(false);
    const titleId = useId();

    useEffect(() => {
        if (open) {
            confirm.current?.focus();
        } else if (returnFocus.current) {
            returnFocus.current = false;
            trigger.current?.focus();
        }
    }, [open]);

    const close = () => {
        returnFocus.current = true;
        setOpen(false);
    };

    if (!open) {
        return (
            <Button
                ref={trigger}
                type="button"
                size={size}
                variant="secondary"
                disabled={disabled}
                aria-describedby={describedBy}
                onClick={() => setOpen(true)}
            >
                {label}
            </Button>
        );
    }

    return (
        <Form
            noValidate
            {...form}
            options={{ preserveScroll: true }}
            onSuccess={() => setOpen(false)}
            role="group"
            aria-labelledby={titleId}
            className="grid gap-3 rounded-lg border border-destructive-foreground/40 p-3"
            onKeyDown={(event: React.KeyboardEvent) => {
                if (event.key === 'Escape') {
                    close();
                }
            }}
        >
            {({ processing, errors }) => (
                <>
                    <FormErrors errors={errors} />
                    <p id={titleId} className="text-sm font-semibold">
                        {title}
                    </p>
                    <p className="text-sm text-muted-foreground">
                        {description}
                    </p>
                    <div className="flex flex-wrap gap-2">
                        <Button
                            ref={confirm}
                            type="submit"
                            size="sm"
                            variant="destructive"
                            disabled={processing}
                        >
                            {confirmLabel}
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            variant="secondary"
                            onClick={close}
                        >
                            {t('Cancel')}
                        </Button>
                    </div>
                </>
            )}
        </Form>
    );
}

/**
 * A one-button form that needs no confirmation, such as Restore, which can
 * be undone by archiving again. A refusal shows above the button.
 */
export function ActionButton({
    form,
    label,
    describedBy,
    size = 'sm',
}: {
    form: FormTarget;
    label: string;
    describedBy?: string;
    size?: 'sm' | 'default';
}) {
    return (
        <Form
            noValidate
            {...form}
            options={{ preserveScroll: true }}
            className="grid gap-2"
        >
            {({ processing, errors }) => (
                <>
                    <FormErrors errors={errors} />
                    <div>
                        <Button
                            type="submit"
                            size={size}
                            variant="secondary"
                            disabled={processing}
                            aria-describedby={describedBy}
                        >
                            {label}
                        </Button>
                    </div>
                </>
            )}
        </Form>
    );
}
