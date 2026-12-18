import { usePage } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
import type { ReactNode } from 'react';

/**
 * What a save wants checked, such as a price above the MRP. The save went
 * through, so there is a toast too, but the list is what matters: it is
 * scrolled to and focused, wherever on the page the save was.
 *
 * `from` is the flash key it comes from; nothing shows when it is empty.
 */
export default function SaveWarnings<Warning>({
    from,
    title,
    children,
}: {
    from: string;
    title: string;
    children: (warning: Warning) => ReactNode;
}) {
    const { flash } = usePage();
    const box = useRef<HTMLDivElement>(null);
    const found = flash?.[from];
    const warnings = Array.isArray(found) ? (found as Warning[]) : [];

    // Again after each save: every response brings its own flash object.
    useEffect(() => {
        box.current?.focus({ preventScroll: true });
        box.current?.scrollIntoView({ block: 'center' });
    }, [found]);

    if (warnings.length === 0) {
        return null;
    }

    return (
        <div
            ref={box}
            role="status"
            tabIndex={-1}
            className="grid gap-2 rounded-md border px-4 py-3 text-sm focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none"
        >
            <p className="font-semibold">{title}</p>
            <ul className="list-inside list-disc">
                {warnings.map((warning, number) => (
                    <li key={number}>{children(warning)}</li>
                ))}
            </ul>
        </div>
    );
}
