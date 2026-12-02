import { Link, usePage } from '@inertiajs/react';
import { Bell } from 'lucide-react';
import { Breadcrumbs } from '@/components/breadcrumbs';
import { CommandPalette } from '@/components/command-palette';
import { SidebarTrigger } from '@/components/ui/sidebar';
import { useTrans } from '@/lib/i18n';
import { index as noticesIndex } from '@/routes/notices';
import type { BreadcrumbItem as BreadcrumbItemType } from '@/types';

export function AppSidebarHeader({
    breadcrumbs = [],
}: {
    breadcrumbs?: BreadcrumbItemType[];
}) {
    return (
        <header className="flex h-16 shrink-0 items-center gap-2 border-b border-sidebar-border/50 px-6 transition-[width,height] ease-linear group-has-data-[collapsible=icon]/sidebar-wrapper:h-12 md:px-4">
            <div className="flex min-w-0 items-center gap-2">
                <SidebarTrigger className="-ml-1" />
                <Breadcrumbs breadcrumbs={breadcrumbs} />
            </div>
            <div className="ml-auto flex items-center gap-2">
                <NoticesBell />
                <CommandPalette />
            </div>
        </header>
    );
}

/**
 * The member's in-app notices (ADR 0023 amendment), inside a business only.
 * The count is a deferred prop: nothing shows until it arrives.
 */
function NoticesBell() {
    const { t } = useTrans();
    const notices = usePage().props.noticeBell;

    if (notices === null || notices === undefined) {
        return null;
    }

    const label =
        notices.unread > 0
            ? t('Notices, :count unread', { count: notices.unread })
            : t('Notices');

    return (
        <Link
            href={noticesIndex()}
            aria-label={label}
            title={label}
            className="relative inline-flex size-9 items-center justify-center rounded-md hover:bg-accent focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none"
        >
            <Bell className="size-4" aria-hidden="true" />
            {notices.unread > 0 && (
                <span
                    aria-hidden="true"
                    className="absolute -top-0.5 -right-0.5 min-w-4 rounded-full bg-destructive px-1 text-center text-[10px] leading-4 font-semibold text-white"
                >
                    {notices.unread > 99 ? '99+' : notices.unread}
                </span>
            )}
        </Link>
    );
}
