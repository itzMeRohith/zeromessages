import { AppContent } from '@/components/app-content';
import { AppShell } from '@/components/app-shell';
import { AppSidebarHeader } from '@/components/app-sidebar-header';
import { ClientSidebar } from '@/components/client-sidebar';
import type { BreadcrumbItem } from '@/types';

export default function ClientLayout({
    children,
    breadcrumbs = [],
    flushOnMobile = false,
}: {
    children: React.ReactNode;
    breadcrumbs?: BreadcrumbItem[];
    flushOnMobile?: boolean;
}) {
    return (
        <AppShell variant="sidebar">
            <ClientSidebar />
            <AppContent
                variant="sidebar"
                className="min-w-0 [--app-header-height:3.5rem] md:[--app-header-height:6rem]"
            >
                <AppSidebarHeader breadcrumbs={breadcrumbs} />
                <div
                    className={
                        flushOnMobile
                            ? 'min-w-0 sm:px-6 sm:pb-6 md:px-8 xl:px-10'
                            : 'min-w-0 px-4 pb-6 sm:px-6 md:px-8 xl:px-10'
                    }
                >
                    {children}
                </div>
            </AppContent>
        </AppShell>
    );
}
