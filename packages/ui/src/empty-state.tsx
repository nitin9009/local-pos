import type { ReactNode } from 'react';
import { cn } from './cn';

type EmptyStateProps = {
    /** A decorative icon; hidden from screen readers. */
    icon?: ReactNode;
    /** Already translated. */
    title: string;
    /** Already translated. */
    description?: string;
    /** A button or link for the next step. */
    action?: ReactNode;
    className?: string;
};

/**
 * What a page shows when it has nothing yet: what is missing, and the next
 * step. Shared by the back office, the counter and the PWA (ADR 0019).
 */
export function EmptyState({
    icon,
    title,
    description,
    action,
    className,
}: EmptyStateProps) {
    return (
        <section
            className={cn(
                'flex flex-col items-center justify-center gap-3 rounded-xl border border-dashed border-border px-6 py-12 text-center',
                className,
            )}
        >
            {icon && (
                <div
                    aria-hidden="true"
                    className="flex size-12 items-center justify-center rounded-full bg-muted text-muted-foreground [&_svg]:size-6"
                >
                    {icon}
                </div>
            )}
            <h2 className="text-base font-semibold text-foreground">{title}</h2>
            {description && (
                <p className="max-w-md text-sm text-muted-foreground">
                    {description}
                </p>
            )}
            {action && <div className="mt-2">{action}</div>}
        </section>
    );
}
