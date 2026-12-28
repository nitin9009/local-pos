import { useId } from 'react';
import type { ReactNode } from 'react';

export const field =
    'h-10 w-full rounded-md border border-input bg-background px-3 text-base outline-none focus-visible:ring-2 focus-visible:ring-ring';
export const button =
    'inline-flex h-10 items-center justify-center rounded-md border border-border px-4 text-sm font-medium outline-none hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50';
export const primary =
    'inline-flex h-10 items-center justify-center rounded-md bg-primary px-4 text-sm font-medium text-primary-foreground outline-none hover:bg-primary/90 focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50';

/** A billing screen panel: a titled section beside the bill. */
export function PanelFrame({
    title,
    children,
}: {
    title: string;
    children: ReactNode;
}) {
    const id = useId();

    return (
        <section
            aria-labelledby={id}
            className="rounded-md border border-border p-3"
        >
            <h2 id={id} className="mb-2 text-sm font-medium">
                {title}
            </h2>
            {children}
        </section>
    );
}
