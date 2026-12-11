import { Link } from '@inertiajs/react';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';

export type CompanyOption = { id: string; name: string };

/**
 * Which company's books a page shows: each company keeps its own. Nothing
 * for a business with one company.
 */
export default function CompanyPicker({
    companies,
    current,
    href,
}: {
    companies: CompanyOption[];
    current: string | null;
    href: (company: string) => string;
}) {
    const { t } = useTrans();

    if (companies.length < 2) {
        return null;
    }

    return (
        <nav aria-label={t('Company')}>
            <ul className="flex flex-wrap gap-2">
                {companies.map((company) => (
                    <li key={company.id}>
                        <Link
                            href={href(company.id)}
                            aria-current={
                                company.id === current ? 'page' : undefined
                            }
                            className={cn(
                                'inline-block rounded-md border px-3 py-1.5 text-sm hover:bg-accent focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none',
                                company.id === current &&
                                    'border-primary font-semibold',
                            )}
                        >
                            {company.name}
                        </Link>
                    </li>
                ))}
            </ul>
        </nav>
    );
}
