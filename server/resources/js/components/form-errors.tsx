import { useFormContext } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';

type Errors = Partial<Record<string, string>>;

/**
 * The control a field's error belongs to, inside its form:
 *  - an element marked data-field="key" (a checkbox beside a hidden input,
 *    or a group of option inputs);
 *  - else the visible control named like the key: "options.0.name" is the
 *    input named "options[0][name]";
 *  - else the first visible control under that name ("options" finds
 *    "options[0][name]").
 */
export function errorControl(
    form: HTMLFormElement | null,
    key: string,
): HTMLElement | null {
    if (form === null || !/^[\w.-]+$/.test(key)) {
        return null;
    }

    const name = key
        .split('.')
        .map((part, index) => (index === 0 ? part : `[${part}]`))
        .join('');
    const visible = ':not([type="hidden"])';

    return (
        form.querySelector<HTMLElement>(`[data-field="${key}"]`) ??
        form.querySelector<HTMLElement>(`[name="${name}"]${visible}`) ??
        form.querySelector<HTMLElement>(`[name^="${name}["]${visible}`)
    );
}

const MARK = 'data-form-error';

/**
 * Every error of a form, at its top, all at once (CLAUDE.md, Interface):
 *
 *  - a short summary lists each problem; a problem with a field is a link
 *    to it, one without (the form's own key, such as "items") is text;
 *  - after a refused save, focus moves to the first field in error and it
 *    scrolls into view; with no such field, to the summary;
 *  - fields in error get aria-invalid, and their message (InputError with
 *    the id "<control id>-error") is linked by aria-describedby.
 *
 * Put it first inside each <Form> (it reads that form's errors), or pass
 * errors from elsewhere, and keep an InputError under each field so its
 * message shows next to it too.
 */
export default function FormErrors({
    errors: given,
    className,
}: {
    errors?: Errors;
    className?: string;
}) {
    const { t } = useTrans();
    const form = useFormContext();
    const errors: Errors = given ?? form?.errors ?? {};
    const summary = useRef<HTMLDivElement>(null);
    // Keys with a field in this form, found after render: their messages
    // link to the field; the others are plain text.
    const [linked, setLinked] = useState<string[]>([]);
    const entries = Object.entries(errors).filter(
        (entry): entry is [string, string] =>
            typeof entry[1] === 'string' && entry[1] !== '',
    );
    const signature = JSON.stringify(entries);

    useEffect(() => {
        const form = summary.current?.closest('form') ?? null;

        if (form === null) {
            return;
        }

        form.querySelectorAll<HTMLElement>(`[${MARK}]`).forEach((control) => {
            control.removeAttribute('aria-invalid');
            const added = control.getAttribute(MARK) ?? '';
            const described = (control.getAttribute('aria-describedby') ?? '')
                .split(' ')
                .filter((id) => id !== '' && id !== added);
            if (described.length > 0) {
                control.setAttribute('aria-describedby', described.join(' '));
            } else {
                control.removeAttribute('aria-describedby');
            }
            control.removeAttribute(MARK);
        });

        const keys = (JSON.parse(signature) as [string, string][]).map(
            ([key]) => key,
        );
        let first: HTMLElement | null = null;
        const found: string[] = [];

        for (const key of keys) {
            const control = errorControl(form, key);

            if (control === null) {
                continue;
            }

            first ??= control;
            found.push(key);
            control.setAttribute('aria-invalid', 'true');
            const message = control.id === '' ? null : `${control.id}-error`;
            const described = (control.getAttribute('aria-describedby') ?? '')
                .split(' ')
                .filter((id) => id !== '');
            // A field that links its own message already (such as the
            // bills filters' selects) keeps it once: read twice otherwise.
            if (
                message !== null &&
                !described.includes(message) &&
                document.getElementById(message)
            ) {
                control.setAttribute(
                    'aria-describedby',
                    [...described, message].join(' '),
                );
                control.setAttribute(MARK, message);
            } else {
                control.setAttribute(MARK, '');
            }
        }

        setLinked(found);

        if (keys.length === 0) {
            return;
        }

        const target = first ?? summary.current;
        target?.focus({ preventScroll: true });
        target?.scrollIntoView({ block: 'center', behavior: 'smooth' });
    }, [signature]);

    return (
        <div
            ref={summary}
            tabIndex={-1}
            className={cn(
                'outline-none',
                entries.length === 0 && 'hidden',
                className,
            )}
        >
            {entries.length > 0 && (
                <div
                    role="alert"
                    className="grid gap-2 rounded-md border border-destructive-foreground/40 px-4 py-3 text-sm"
                >
                    <p className="font-semibold text-destructive-foreground">
                        {entries.length === 1
                            ? t('There is a problem')
                            : t('There are :count problems', {
                                  count: entries.length,
                              })}
                    </p>
                    <ul className="grid gap-1">
                        {entries.map(([key, message]) => (
                            <li key={key}>
                                {linked.includes(key) ? (
                                    <ErrorLink
                                        field={key}
                                        message={message}
                                        summary={summary}
                                    />
                                ) : (
                                    <span className="text-destructive-foreground">
                                        {message}
                                    </span>
                                )}
                            </li>
                        ))}
                    </ul>
                </div>
            )}
        </div>
    );
}

function ErrorLink({
    field,
    message,
    summary,
}: {
    field: string;
    message: string;
    summary: React.RefObject<HTMLDivElement | null>;
}) {
    const control = () =>
        errorControl(summary.current?.closest('form') ?? null, field);

    return (
        <button
            type="button"
            className="text-left text-destructive-foreground underline underline-offset-4"
            onClick={() => {
                const target = control();
                target?.focus({ preventScroll: true });
                target?.scrollIntoView({ block: 'center' });
            }}
        >
            {message}
        </button>
    );
}
