import { useUiText } from '@local-pos/ui';
import {
    createContext,
    useContext,
    useEffect,
    useEffectEvent,
    useId,
    useRef,
} from 'react';
import type { ReactNode, RefObject } from 'react';
import { createPortal } from 'react-dom';

/**
 * The counter app's one screen (ADR 0047 §17): a top bar, the work below it,
 * and Setup in a side panel. Nothing scrolls the window: the bill's lists
 * scroll inside it. Parts that live in the top bar or in Setup but belong to
 * a screen below (the cashier's menu, the shop's details) are sent there
 * through `InSlot`; without the shell, as in a screen's own tests, they show
 * where they are.
 */

export type Slots = {
    /** The top bar's place for the signed-in cashier. */
    cashier: HTMLElement | null;
    /** Setup's place for the shop's details on the bill. */
    shop: HTMLElement | null;
    /** True while Setup is open: the screens below take no keys. */
    setupOpen: boolean;
};

const SlotContext = createContext<Slots | null>(null);

export const SlotProvider = SlotContext.Provider;

/** Whether Setup is open, so the sale screen leaves the keys alone. */
export function useSetupOpen(): boolean {
    return useContext(SlotContext)?.setupOpen ?? false;
}

/** Shows its children in the shell's slot, or here without a shell. */
export function InSlot({
    slot,
    children,
}: {
    slot: 'cashier' | 'shop';
    children: ReactNode;
}) {
    const slots = useContext(SlotContext);

    if (slots === null) {
        return <>{children}</>;
    }

    const target = slots[slot];

    return target === null ? null : createPortal(children, target);
}

const button =
    'inline-flex h-11 shrink-0 items-center justify-center gap-2 rounded-md border border-input bg-background px-4 text-sm font-medium outline-none hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring';

/** The Setup button, with its gear. */
export function SetupButton({
    open,
    onOpen,
    buttonRef,
}: {
    open: boolean;
    onOpen: () => void;
    buttonRef: RefObject<HTMLButtonElement | null>;
}) {
    const { t } = useUiText();

    return (
        <button
            ref={buttonRef}
            type="button"
            className={button}
            aria-expanded={open}
            aria-haspopup="dialog"
            onClick={onOpen}
        >
            <svg
                aria-hidden="true"
                className="size-5"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                strokeWidth="2"
                strokeLinecap="round"
                strokeLinejoin="round"
            >
                <circle cx="12" cy="12" r="3" />
                <path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z" />
            </svg>
            {t('Setup')}
        </button>
    );
}

/**
 * Setup, a panel at the side: the printer, updates, the PC's details, the
 * shop's details and the item search check. Always in the page, so each
 * part keeps its state; hidden while closed. Esc or Close shuts it, and
 * focus goes back to the Setup button.
 */
export function SetupPanel({
    open,
    onClose,
    children,
}: {
    open: boolean;
    onClose: () => void;
    children: ReactNode;
}) {
    const { t } = useUiText();
    const id = useId();
    const closeRef = useRef<HTMLButtonElement>(null);

    useEffect(() => {
        if (open) {
            closeRef.current?.focus();
        }
    }, [open]);

    // Esc closes Setup, before any screen below sees the key.
    const close = useEffectEvent(onClose);
    useEffect(() => {
        if (!open) {
            return;
        }
        const onKey = (event: KeyboardEvent) => {
            if (event.key === 'Escape') {
                event.preventDefault();
                event.stopPropagation();
                close();
            }
        };
        window.addEventListener('keydown', onKey, true);

        return () => window.removeEventListener('keydown', onKey, true);
    }, [open]);

    return (
        <div hidden={!open} className="fixed inset-0 z-40 print:hidden">
            {/* The page behind, dimmed; a click on it closes Setup. */}
            <div
                aria-hidden="true"
                className="absolute inset-0 bg-foreground/40"
                onClick={onClose}
            />
            <div
                role="dialog"
                aria-modal="true"
                aria-labelledby={`${id}-title`}
                className="absolute inset-y-0 right-0 flex w-full max-w-lg flex-col bg-background shadow-xl"
            >
                <div className="flex h-16 shrink-0 items-center gap-3 border-b border-border px-5">
                    <h2
                        id={`${id}-title`}
                        className="mr-auto text-xl font-bold"
                    >
                        {t('Setup')}
                    </h2>
                    <button
                        ref={closeRef}
                        type="button"
                        className={button}
                        onClick={onClose}
                    >
                        {t('Close')}
                        <kbd
                            aria-hidden="true"
                            className="rounded border border-border bg-muted px-1.5 font-sans text-xs font-semibold text-foreground"
                        >
                            Esc
                        </kbd>
                    </button>
                </div>
                <div className="flex flex-1 flex-col gap-5 overflow-y-auto px-5 py-4">
                    {children}
                </div>
            </div>
        </div>
    );
}
