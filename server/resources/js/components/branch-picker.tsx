import { Link } from '@inertiajs/react';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';

export type BranchOption = { id: string; name: string };

/**
 * Which branch a stock page shows (ADR 0032): each has its own godowns.
 * Nothing when there is only one.
 */
export default function BranchPicker({
    branches,
    current,
    href,
}: {
    branches: BranchOption[];
    current: string | null;
    href: (branch: string) => string;
}) {
    const { t } = useTrans();

    if (branches.length < 2) {
        return null;
    }

    return (
        <nav aria-label={t('Branch')}>
            <ul className="flex flex-wrap gap-2">
                {branches.map((branch) => (
                    <li key={branch.id}>
                        <Link
                            href={href(branch.id)}
                            aria-current={
                                branch.id === current ? 'page' : undefined
                            }
                            className={cn(
                                'inline-block rounded-md border px-3 py-1.5 text-sm hover:bg-accent focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none',
                                branch.id === current &&
                                    'border-primary font-semibold',
                            )}
                        >
                            {branch.name}
                        </Link>
                    </li>
                ))}
            </ul>
        </nav>
    );
}
