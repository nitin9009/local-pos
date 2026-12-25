import { Link, usePage } from '@inertiajs/react';
import type { LucideIcon } from 'lucide-react';
import {
    BookOpen,
    Boxes,
    Building2,
    CalendarDays,
    ClipboardList,
    ClipboardPen,
    TrendingDown,
    TrendingUp,
    Clock,
    Contact,
    FileCheck,
    FileUp,
    IndianRupee,
    LayoutGrid,
    LifeBuoy,
    Mail,
    Monitor,
    NotebookPen,
    Package,
    Percent,
    Receipt,
    ReceiptText,
    Ruler,
    Scale,
    Settings,
    Shield,
    Tags,
    Users,
    UsersRound,
    Warehouse,
} from 'lucide-react';
import {
    SidebarGroup,
    SidebarGroupLabel,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { useCurrentUrl } from '@/hooks/use-current-url';
import type { ServerNavItem } from '@/types';

/** Icon names the server may send (App\Http\Navigation). */
export const navIcons: Record<string, LucideIcon> = {
    'layout-grid': LayoutGrid,
    shield: Shield,
    mail: Mail,
    building: Building2,
    users: Users,
    monitor: Monitor,
    ruler: Ruler,
    package: Package,
    tags: Tags,
    contact: Contact,
    'users-round': UsersRound,
    'indian-rupee': IndianRupee,
    percent: Percent,
    'book-open': BookOpen,
    calendar: CalendarDays,
    'file-check': FileCheck,
    'notebook-pen': NotebookPen,
    scale: Scale,
    boxes: Boxes,
    warehouse: Warehouse,
    'clipboard-pen': ClipboardPen,
    'trending-down': TrendingDown,
    'trending-up': TrendingUp,
    'clipboard-list': ClipboardList,
    'file-up': FileUp,
    'life-buoy': LifeBuoy,
    settings: Settings,
    clock: Clock,
    receipt: Receipt,
    'receipt-text': ReceiptText,
};

/**
 * The sidebar, from the entries the server allowed for this user in this
 * tenant (ADR 0019). Already translated; grouped in the order sent.
 */
export function NavMain() {
    const { navigation } = usePage().props;
    const { isCurrentUrl } = useCurrentUrl();

    const groups = navigation.reduce<Record<string, ServerNavItem[]>>(
        (all, item) => ({
            ...all,
            [item.group]: [...(all[item.group] ?? []), item],
        }),
        {},
    );

    return (
        <>
            {Object.entries(groups).map(([group, items]) => (
                <SidebarGroup key={group} className="px-2 py-0">
                    <SidebarGroupLabel>{group}</SidebarGroupLabel>
                    <SidebarMenu>
                        {items.map((item) => {
                            const Icon = navIcons[item.icon];

                            return (
                                <SidebarMenuItem key={item.href}>
                                    <SidebarMenuButton
                                        asChild
                                        isActive={isCurrentUrl(item.href)}
                                        tooltip={{ children: item.title }}
                                    >
                                        <Link href={item.href} prefetch>
                                            {Icon && <Icon aria-hidden />}
                                            <span>{item.title}</span>
                                        </Link>
                                    </SidebarMenuButton>
                                </SidebarMenuItem>
                            );
                        })}
                    </SidebarMenu>
                </SidebarGroup>
            ))}
        </>
    );
}
