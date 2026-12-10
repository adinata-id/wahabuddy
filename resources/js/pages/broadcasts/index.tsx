import { Head, Link, router } from '@inertiajs/react';
import { Plus, Send } from 'lucide-react';
import type { BroadcastCounts } from '@/components/broadcasts/progress-bar';
import { BroadcastProgressBar } from '@/components/broadcasts/progress-bar';
import { EmptyState } from '@/components/empty-state';
import { PageHeader } from '@/components/page-header';
import { StatusBadge } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { TablePagination } from '@/components/table-pagination';
import broadcastsRoutes from '@/routes/broadcasts';
import type { Pagination } from '@/types/wahabuddy';

export type BroadcastListItem = {
    id: number;
    name: string;
    type: string;
    status: string;
    created_at_display: string;
    started_at_display: string | null;
    finished_at_display: string | null;
    counts: BroadcastCounts;
};

export default function BroadcastsIndex({
    broadcasts,
}: {
    broadcasts: Pagination<BroadcastListItem>;
}) {
    return (
        <>
            <Head title="Broadcasts" />
            <div className="flex h-full flex-1 flex-col gap-6">
                <PageHeader
                    title="Broadcasts"
                    description="Paced campaigns to your opted-in contacts and groups."
                    actions={
                        <Button asChild>
                            <Link href={broadcastsRoutes.create()}>
                                <Plus className="size-4" /> New broadcast
                            </Link>
                        </Button>
                    }
                />

                {broadcasts.data.length === 0 ? (
                    <EmptyState
                        icon={Send}
                        title="No broadcasts yet"
                        description="Create a broadcast to send a personalized text or image message to your opted-in contacts and groups."
                    />
                ) : (
                    <Card className="gap-0 overflow-hidden py-0">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Name</TableHead>
                                    <TableHead>Status</TableHead>
                                    <TableHead>Progress</TableHead>
                                    <TableHead>Started</TableHead>
                                    <TableHead>Finished</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {broadcasts.data.map((broadcast) => (
                                    <TableRow key={broadcast.id}>
                                        <TableCell>
                                            <Link
                                                href={broadcastsRoutes.show({
                                                    broadcast: broadcast.id,
                                                })}
                                                className="font-medium hover:underline"
                                            >
                                                {broadcast.name}
                                            </Link>
                                            <span className="block text-xs text-muted-foreground capitalize">
                                                {broadcast.type}
                                            </span>
                                        </TableCell>
                                        <TableCell>
                                            <StatusBadge
                                                status={broadcast.status}
                                            />
                                        </TableCell>
                                        <TableCell>
                                            <div className="min-w-44 space-y-1.5">
                                                <BroadcastProgressBar
                                                    counts={broadcast.counts}
                                                />
                                                <span className="block text-xs text-muted-foreground tabular-nums">
                                                    {broadcast.counts.sent} sent
                                                    ·{' '}
                                                    {broadcast.counts.pending +
                                                        broadcast.counts
                                                            .sending}{' '}
                                                    pending ·{' '}
                                                    {broadcast.counts.failed}{' '}
                                                    failed ·{' '}
                                                    {broadcast.counts.unknown}{' '}
                                                    unknown
                                                    {broadcast.counts.canceled >
                                                    0
                                                        ? ` · ${broadcast.counts.canceled} canceled`
                                                        : ''}
                                                    {' / '}
                                                    {broadcast.counts.total}
                                                </span>
                                            </div>
                                        </TableCell>
                                        <TableCell className="font-mono text-xs text-muted-foreground tabular-nums">
                                            {broadcast.started_at_display ??
                                                '—'}
                                        </TableCell>
                                        <TableCell className="font-mono text-xs text-muted-foreground tabular-nums">
                                            {broadcast.finished_at_display ??
                                                '—'}
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                        <TablePagination
                            summary={`${broadcasts.total} campaign${broadcasts.total === 1 ? '' : 's'}`}
                            currentPage={broadcasts.current_page}
                            lastPage={broadcasts.last_page}
                            onPageChange={(page) =>
                                router.get(
                                    broadcastsRoutes.index(),
                                    { page },
                                    { preserveState: true },
                                )
                            }
                        />
                    </Card>
                )}
            </div>
        </>
    );
}

BroadcastsIndex.layout = {
    breadcrumbs: [
        {
            title: 'Broadcasts',
            href: broadcastsRoutes.index(),
        },
    ],
};
