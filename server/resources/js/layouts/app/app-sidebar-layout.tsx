import { AppContent } from '@/components/app-content';
import { AppShell } from '@/components/app-shell';
import { AppSidebar } from '@/components/app-sidebar';
import { AppSidebarHeader } from '@/components/app-sidebar-header';
import { SkipLink } from '@/components/skip-link';
import {
    SupportActivityBanner,
    SupportBanner,
} from '@/components/support-banner';
import { TwoFactorPrompt } from '@/components/two-factor-prompt';
import { Toaster } from '@/components/ui/sonner';
import type { AppLayoutProps } from '@/types';

export default function AppSidebarLayout({
    children,
    breadcrumbs = [],
}: AppLayoutProps) {
    return (
        <AppShell variant="sidebar">
            <SkipLink />
            <AppSidebar />
            <AppContent variant="sidebar" className="min-w-0 overflow-x-clip">
                <SupportBanner />
                <SupportActivityBanner />
                <TwoFactorPrompt />
                <AppSidebarHeader breadcrumbs={breadcrumbs} />
                <div
                    id="main-content"
                    tabIndex={-1}
                    className="flex flex-1 flex-col outline-none"
                >
                    {children}
                </div>
            </AppContent>
            <Toaster />
        </AppShell>
    );
}
