import { Link, usePage } from '@inertiajs/react';
import { ArrowLeftRight, Building2 } from 'lucide-react';
import AppLogo from '@/components/app-logo';
import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { useTrans } from '@/lib/i18n';
import { dashboard } from '@/routes';
import { select as selectTenant } from '@/routes/tenant';

/**
 * The shell's sidebar. Inside a tenant it is the Admin shell: the business
 * name and a way to switch business. A Super Admin outside any tenant gets
 * the platform shell (ADR 0019).
 */
export function AppSidebar() {
    const { tenant, auth } = usePage().props;
    const { t } = useTrans();

    return (
        <Sidebar collapsible="icon" variant="inset">
            <SidebarHeader>
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton size="lg" asChild>
                            <Link href={dashboard()} prefetch>
                                <AppLogo />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                    <SidebarMenuItem>
                        {tenant ? (
                            <SidebarMenuButton
                                asChild
                                tooltip={{
                                    children: t('Switch business'),
                                }}
                            >
                                {/* Named on the link itself, so a screen reader
                                    says it even with the sidebar collapsed to icons. */}
                                <Link
                                    href={selectTenant()}
                                    data-test="switch-tenant"
                                    aria-label={t(
                                        'Switch business (current: :name)',
                                        { name: tenant.name },
                                    )}
                                >
                                    <Building2 aria-hidden />
                                    <span className="truncate">
                                        {tenant.name}
                                    </span>
                                    <ArrowLeftRight
                                        className="ml-auto opacity-60"
                                        aria-hidden
                                    />
                                </Link>
                            </SidebarMenuButton>
                        ) : (
                            <SidebarMenuButton
                                asChild
                                tooltip={{
                                    children: auth.user?.is_super_admin
                                        ? t('Platform administration')
                                        : t('Choose a business'),
                                }}
                            >
                                <Link
                                    href={
                                        auth.user?.is_super_admin
                                            ? dashboard()
                                            : selectTenant()
                                    }
                                >
                                    <Building2 aria-hidden />
                                    <span className="truncate">
                                        {auth.user?.is_super_admin
                                            ? t('Platform administration')
                                            : t('Choose a business')}
                                    </span>
                                </Link>
                            </SidebarMenuButton>
                        )}
                    </SidebarMenuItem>
                </SidebarMenu>
            </SidebarHeader>

            <SidebarContent>
                <NavMain />
            </SidebarContent>

            <SidebarFooter>
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}
