/**
 * A stand-in for @inertiajs/react in front-end tests (vi.mock): pages
 * render on their own, without a server or a layout.
 *
 *  - usePage() returns `page`: English with no translations, no signed-in
 *    user and no flash.
 *    Tests may change it before rendering.
 *  - <Form> renders a plain <form> and gives its children, and
 *    useFormContext(), `formState.errors` as the form's errors.
 *  - <Link> is an <a>; <Head> renders nothing; router calls do nothing,
 *    and usePoll() never polls.
 */
import { createContext, useContext } from 'react';
import type { ReactNode } from 'react';

type Href = string | { url: string };

export const page: {
    props: Record<string, unknown>;
    flash: Record<string, unknown>;
    url: string;
} = {
    props: { translations: {}, locale: 'en', errors: {}, auth: { user: null } },
    flash: {},
    url: '/',
};

export const formState: { errors: Record<string, string> } = { errors: {} };

export function usePage() {
    return page;
}

function slot() {
    const noop = () => {};

    return {
        errors: formState.errors,
        hasErrors: Object.keys(formState.errors).length > 0,
        processing: false,
        progress: null,
        wasSuccessful: false,
        recentlySuccessful: false,
        isDirty: false,
        validating: false,
        clearErrors: noop,
        resetAndClearErrors: noop,
        setError: noop,
        reset: noop,
        submit: noop,
        defaults: noop,
        getData: () => ({}),
        getFormData: () => new FormData(),
        touch: noop,
        touched: () => false,
        valid: () => false,
        invalid: () => false,
        validate: noop,
    };
}

const FormContext = createContext<ReturnType<typeof slot> | undefined>(
    undefined,
);

export function useFormContext() {
    return useContext(FormContext);
}

export function Form({
    children,
    action,
    method,
    className,
    id,
    noValidate,
}: {
    children: ReactNode | ((state: ReturnType<typeof slot>) => ReactNode);
    action?: Href;
    method?: string;
    className?: string;
    id?: string;
    noValidate?: boolean;
    [other: string]: unknown;
}) {
    const state = slot();

    return (
        <FormContext.Provider value={state}>
            <form
                action={typeof action === 'object' ? action.url : action}
                method={method === 'get' ? 'get' : 'post'}
                className={className}
                id={id}
                noValidate={noValidate}
                onSubmit={(event) => event.preventDefault()}
            >
                {typeof children === 'function' ? children(state) : children}
            </form>
        </FormContext.Provider>
    );
}

export function Link({
    href,
    children,
    className,
    ...rest
}: {
    href: Href;
    children?: ReactNode;
    className?: string;
    [other: string]: unknown;
}) {
    const aria = Object.fromEntries(
        Object.entries(rest).filter(([key]) => key.startsWith('aria-')),
    );

    return (
        <a
            href={typeof href === 'object' ? href.url : href}
            className={className}
            {...aria}
        >
            {children}
        </a>
    );
}

export function Head() {
    return null;
}

export function setLayoutProps() {}

export function usePoll() {
    return { start: () => {}, stop: () => {}, polling: false };
}

const noop = () => {};

export const router = {
    get: noop,
    post: noop,
    put: noop,
    patch: noop,
    delete: noop,
    visit: noop,
    reload: noop,
};
