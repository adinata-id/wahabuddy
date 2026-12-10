import { usePage } from '@inertiajs/react';
import { Breadcrumbs } from '@/components/breadcrumbs';
import { ConnectionStatusBadge } from '@/components/connection-status-badge';
import { SidebarTrigger } from '@/components/ui/sidebar';
import type { BreadcrumbItem as BreadcrumbItemType } from '@/types';

export function AppSidebarHeader({
    breadcrumbs = [],
}: {
    breadcrumbs?: BreadcrumbItemType[];
}) {
    const waha = usePage().props.waha;

    return (
        <header className="flex h-14 shrink-0 items-center justify-between gap-3 border-b px-4 md:px-6">
            <div className="flex min-w-0 items-center gap-2">
                <SidebarTrigger className="-ml-1" />
                <Breadcrumbs breadcrumbs={breadcrumbs} />
            </div>
            <div className="flex shrink-0 items-center gap-3">
                <span className="hidden font-mono text-xs text-muted-foreground sm:inline">
                    {waha?.displayTimezone}
                </span>
                <ConnectionStatusBadge />
            </div>
        </header>
    );
}
