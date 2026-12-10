import { useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import {
    createColumnHelper,
    flexRender,
    getCoreRowModel,
    useReactTable,
    type ColumnDef,
} from '@tanstack/react-table';
import {
    BadgeCheck,
    Images,
    Plus,
    RotateCcw,
    Trash2,
    XCircle,
} from 'lucide-react';
import { toast } from 'sonner';
import ConfirmDialog from '@/components/confirm-dialog';
import { EmptyState } from '@/components/empty-state';
import { PageHeader } from '@/components/page-header';
import { StatusBadge, statusLabel } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Spinner } from '@/components/ui/spinner';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { TablePagination } from '@/components/table-pagination';
import storiesRoutes from '@/routes/stories';
import { bulk as bulkRoute } from '@/routes/stories';
import { JsonError, postJson } from '@/lib/http';
import type {
    Pagination,
    StoryFilters,
    StoryListItem,
} from '@/types/wahabuddy';

const columnHelper = createColumnHelper<StoryListItem>();

/** Statuses an admin may set through the bulk "Update status" action. */
const SETTABLE_STATUSES = [
    'pending',
    'sent',
    'failed',
    'failed_max',
    'expired',
    'canceled',
] as const;

const CANCEL_ELIGIBLE = ['pending', 'failed', 'failed_max', 'expired'];
const RETRY_ELIGIBLE = ['failed', 'failed_max', 'expired', 'canceled'];

type BulkAction = 'cancel' | 'retry' | 'delete' | 'set_status';
type SkipReason = 'unknown' | 'sending' | 'already-target' | 'not-eligible';

/**
 * Mirrors the status rules in StoryActionsController::bulk() so the bulk
 * dialog can warn about skips before the request instead of only reporting
 * them afterwards. Media-purge rules stay server-side.
 */
function bulkSkipReason(
    status: string,
    action: BulkAction,
    target: string,
): SkipReason | null {
    if (status === 'unknown') {
        return 'unknown';
    }

    if (status === 'sending') {
        return 'sending';
    }

    if (action === 'delete') {
        return null;
    }

    if (action === 'set_status') {
        return status === target ? 'already-target' : null;
    }

    const eligible = action === 'cancel' ? CANCEL_ELIGIBLE : RETRY_ELIGIBLE;

    return eligible.includes(status) ? null : 'not-eligible';
}

function summarizeSkipReasons(
    reasons: SkipReason[],
    targetLabel: string | null,
): string {
    const counts = new Map<SkipReason, number>();

    for (const reason of reasons) {
        counts.set(reason, (counts.get(reason) ?? 0) + 1);
    }

    return [...counts.entries()]
        .map(([reason, count]) => {
            const label =
                reason === 'unknown'
                    ? 'unknown (resolve from the story detail page)'
                    : reason === 'sending'
                      ? 'currently sending'
                      : reason === 'already-target'
                        ? `already ${targetLabel ?? 'in that status'}`
                        : 'not eligible';

            return `${count} ${label}`;
        })
        .join(', ');
}

export default function StoriesIndex({
    stories,
    filters,
}: {
    stories: Pagination<StoryListItem>;
    filters: StoryFilters;
}) {
    const [draft, setDraft] = useState({
        status: filters.status ?? 'all',
        type: filters.type ?? 'all',
        from: filters.from ?? '',
        to: filters.to ?? '',
    });
    const [selected, setSelected] = useState<number[]>([]);
    const [statusTarget, setStatusTarget] = useState<string>('');
    const [running, setRunning] = useState<
        'cancel' | 'retry' | 'delete' | 'set_status' | null
    >(null);
    const [pendingBulk, setPendingBulk] = useState<{
        action: BulkAction;
        ids: number[];
        status: string;
    } | null>(null);
    const [bulkError, setBulkError] = useState<string | null>(null);

    // Pre-check the skip rules against the rows visible on this page so the
    // dialog can warn before the request. Rows selected on other pages can
    // only be judged by the server.
    const visibleSelected = pendingBulk
        ? stories.data.filter((story) => pendingBulk.ids.includes(story.id))
        : [];
    const notVisibleCount = pendingBulk
        ? pendingBulk.ids.length - visibleSelected.length
        : 0;
    const skipReasons = visibleSelected
        .map((story) =>
            pendingBulk
                ? bulkSkipReason(
                      story.status,
                      pendingBulk.action,
                      pendingBulk.status,
                  )
                : null,
        )
        .filter((reason): reason is SkipReason => reason !== null);
    const skipWarning =
        skipReasons.length > 0
            ? `${skipReasons.length} of ${visibleSelected.length} selected on this page will be skipped: ${summarizeSkipReasons(
                  skipReasons,
                  pendingBulk?.action === 'set_status'
                      ? statusLabel(pendingBulk.status)
                      : null,
              )}.`
            : null;
    const nothingChanges =
        pendingBulk !== null &&
        visibleSelected.length > 0 &&
        skipReasons.length === visibleSelected.length &&
        notVisibleCount === 0;

    const pageIds = stories.data.map((story) => story.id);
    const allOnPageSelected =
        pageIds.length > 0 && pageIds.every((id) => selected.includes(id));
    const someOnPageSelected = selected.length > 0 && !allOnPageSelected;

    const toggleRow = (id: number, checked: boolean) => {
        setSelected((current) =>
            checked
                ? [...current, id]
                : current.filter((selectedId) => selectedId !== id),
        );
    };

    const togglePage = () => {
        setSelected((current) =>
            allOnPageSelected
                ? current.filter((id) => !pageIds.includes(id))
                : [...new Set([...current, ...pageIds])],
        );
    };

    // Snapshot the selection when the dialog opens so changes made while it
    // is open cannot alter what gets submitted.
    const requestBulk = (
        action: 'cancel' | 'retry' | 'delete' | 'set_status',
    ) => {
        setBulkError(null);
        setPendingBulk({ action, ids: selected, status: statusTarget });
    };

    const executeBulk = async () => {
        if (!pendingBulk) {
            return;
        }

        const { action, ids, status } = pendingBulk;

        setRunning(action);

        try {
            const result = await postJson<{
                updated: number;
                skipped: number;
                summary: string;
            }>(bulkRoute.url(), {
                action,
                ids,
                ...(action === 'set_status' ? { status } : {}),
            });

            toast.success(result.summary);
            setPendingBulk(null);
            setSelected([]);
            setStatusTarget('');
            router.reload({ only: ['stories'] });
        } catch (error) {
            if (error instanceof JsonError) {
                const payload = error.data as {
                    message?: string;
                    errors?: Record<string, string[]>;
                } | null;

                setBulkError(
                    payload?.errors
                        ? Object.values(payload.errors).flat().join(' ')
                        : (payload?.message ??
                              'The bulk action could not be completed.'),
                );
            } else {
                setBulkError('The bulk action could not be completed.');
            }
        } finally {
            setRunning(null);
        }
    };

    const applyFilters = () => {
        const query: Record<string, string> = {};
        if (draft.status !== 'all') query.status = draft.status;
        if (draft.type !== 'all') query.type = draft.type;
        if (draft.from) query.from = draft.from;
        if (draft.to) query.to = draft.to;

        router.get(storiesRoutes.index(), query, { preserveState: true });
    };

    const columns = [
        columnHelper.display({
            id: 'select',
            header: () => (
                <Checkbox
                    checked={
                        allOnPageSelected
                            ? true
                            : someOnPageSelected
                              ? 'indeterminate'
                              : false
                    }
                    onCheckedChange={() => togglePage()}
                    aria-label="Select all stories on this page"
                />
            ),
            cell: ({ row }) => (
                <Checkbox
                    checked={selected.includes(row.original.id)}
                    onCheckedChange={(checked) =>
                        toggleRow(row.original.id, checked === true)
                    }
                    aria-label={`Select story ${row.original.id}`}
                    onClick={(event) => event.stopPropagation()}
                />
            ),
        }),
        columnHelper.display({
            id: 'preview',
            header: 'Preview',
            cell: ({ row }) =>
                row.original.thumbnail_url ? (
                    <img
                        src={row.original.thumbnail_url}
                        alt=""
                        className="size-10 rounded-md border object-cover"
                    />
                ) : (
                    <span className="flex size-10 items-center justify-center rounded-md border text-xs text-muted-foreground uppercase">
                        {row.original.type === 'text' ? 'T' : row.original.type}
                    </span>
                ),
        }),
        columnHelper.accessor('text', {
            header: 'Content',
            cell: ({ row }) => (
                <Link
                    href={storiesRoutes.show({ story: row.original.id })}
                    className="line-clamp-2 max-w-72 text-sm font-medium hover:underline"
                >
                    {row.original.text ?? (
                        <span className="text-muted-foreground">—</span>
                    )}
                </Link>
            ),
        }),
        columnHelper.accessor('type', {
            header: 'Type',
            cell: ({ row }) => (
                <span className="text-sm capitalize">{row.original.type}</span>
            ),
        }),
        columnHelper.accessor('scheduled_at_display', {
            header: 'Scheduled',
            cell: ({ row }) => (
                <div className="text-sm">
                    {row.original.scheduled_at_display}
                    <span className="block text-xs text-muted-foreground">
                        {row.original.display_timezone}
                    </span>
                </div>
            ),
        }),
        columnHelper.accessor('status', {
            header: 'Status',
            cell: ({ row }) => <StatusBadge status={row.original.status} />,
        }),
        columnHelper.accessor('attempts', {
            header: 'Attempts',
            cell: ({ row }) => row.original.attempts,
        }),
        columnHelper.accessor('last_error', {
            header: 'Last error',
            cell: ({ row }) =>
                row.original.last_error ? (
                    <span
                        className="line-clamp-2 max-w-64 text-xs text-destructive-foreground"
                        title={row.original.last_error}
                    >
                        {row.original.last_error}
                    </span>
                ) : (
                    <span className="text-muted-foreground">—</span>
                ),
        }),
    ];

    const table = useReactTable({
        data: stories.data,
        columns: columns as ColumnDef<StoryListItem, unknown>[],
        getCoreRowModel: getCoreRowModel(),
        manualPagination: true,
    });

    return (
        <>
            <Head title="Stories" />
            <div className="flex h-full flex-1 flex-col gap-6">
                <PageHeader
                    title="Stories"
                    description="Scheduled WhatsApp status updates via your WAHA session."
                    actions={
                        <Button asChild>
                            <Link href={storiesRoutes.create()}>
                                <Plus className="size-4" /> Schedule story
                            </Link>
                        </Button>
                    }
                />

                <Card className="py-0">
                    <CardContent className="grid grid-cols-2 gap-3 py-4 sm:flex sm:flex-wrap sm:items-end">
                        <div className="grid gap-1.5">
                            <Label
                                htmlFor="stories-filter-status"
                                className="text-xs text-muted-foreground"
                            >
                                Status
                            </Label>
                            <Select
                                value={draft.status}
                                onValueChange={(value) =>
                                    setDraft((d) => ({ ...d, status: value }))
                                }
                            >
                                <SelectTrigger
                                    id="stories-filter-status"
                                    className="w-full capitalize sm:w-36"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {[
                                        'all',
                                        'pending',
                                        'sending',
                                        'sent',
                                        'failed',
                                        'failed_max',
                                        'unknown',
                                        'expired',
                                        'canceled',
                                    ].map((status) => (
                                        <SelectItem
                                            key={status}
                                            value={status}
                                            className="capitalize"
                                        >
                                            {status === 'all'
                                                ? 'all'
                                                : statusLabel(status)}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                        <div className="grid gap-1.5">
                            <Label
                                htmlFor="stories-filter-type"
                                className="text-xs text-muted-foreground"
                            >
                                Type
                            </Label>
                            <Select
                                value={draft.type}
                                onValueChange={(value) =>
                                    setDraft((d) => ({ ...d, type: value }))
                                }
                            >
                                <SelectTrigger
                                    id="stories-filter-type"
                                    className="w-full capitalize sm:w-28"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {['all', 'text', 'image', 'video'].map(
                                        (type) => (
                                            <SelectItem
                                                key={type}
                                                value={type}
                                                className="capitalize"
                                            >
                                                {type}
                                            </SelectItem>
                                        ),
                                    )}
                                </SelectContent>
                            </Select>
                        </div>
                        <div className="grid gap-1.5">
                            <Label
                                htmlFor="stories-filter-from"
                                className="text-xs text-muted-foreground"
                            >
                                From
                            </Label>
                            <Input
                                id="stories-filter-from"
                                type="date"
                                value={draft.from}
                                onChange={(e) =>
                                    setDraft((d) => ({
                                        ...d,
                                        from: e.target.value,
                                    }))
                                }
                                className="w-full sm:w-40"
                            />
                        </div>
                        <div className="grid gap-1.5">
                            <Label
                                htmlFor="stories-filter-to"
                                className="text-xs text-muted-foreground"
                            >
                                To
                            </Label>
                            <Input
                                id="stories-filter-to"
                                type="date"
                                value={draft.to}
                                onChange={(e) =>
                                    setDraft((d) => ({
                                        ...d,
                                        to: e.target.value,
                                    }))
                                }
                                className="w-full sm:w-40"
                            />
                        </div>
                        <Button
                            variant="secondary"
                            className="col-span-2 sm:col-span-1"
                            onClick={applyFilters}
                            type="button"
                        >
                            Apply
                        </Button>
                    </CardContent>
                </Card>

                {selected.length > 0 ? (
                    <Card className="border-primary/30 bg-primary/5 py-0">
                        <CardContent className="flex flex-wrap items-center gap-2 py-3">
                            <span className="text-sm font-medium">
                                {selected.length} selected
                            </span>
                            <span className="flex flex-wrap gap-2">
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="secondary"
                                    disabled={running !== null}
                                    onClick={() => requestBulk('cancel')}
                                >
                                    {running === 'cancel' ? (
                                        <Spinner />
                                    ) : (
                                        <XCircle className="size-4" />
                                    )}
                                    Cancel selected
                                </Button>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="secondary"
                                    disabled={running !== null}
                                    onClick={() => requestBulk('retry')}
                                >
                                    {running === 'retry' ? (
                                        <Spinner />
                                    ) : (
                                        <RotateCcw className="size-4" />
                                    )}
                                    Retry selected
                                </Button>
                                <Select
                                    value={statusTarget}
                                    onValueChange={setStatusTarget}
                                >
                                    <SelectTrigger
                                        className="h-8 w-36"
                                        aria-label="Target status"
                                    >
                                        <SelectValue placeholder="Set status…" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {SETTABLE_STATUSES.map((status) => (
                                            <SelectItem
                                                key={status}
                                                value={status}
                                            >
                                                {statusLabel(status)}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="secondary"
                                    disabled={
                                        running !== null || statusTarget === ''
                                    }
                                    onClick={() => requestBulk('set_status')}
                                >
                                    {running === 'set_status' ? (
                                        <Spinner />
                                    ) : (
                                        <BadgeCheck className="size-4" />
                                    )}
                                    Update status
                                </Button>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="destructive-ghost"
                                    disabled={running !== null}
                                    onClick={() => requestBulk('delete')}
                                >
                                    {running === 'delete' ? (
                                        <Spinner />
                                    ) : (
                                        <Trash2 className="size-4" />
                                    )}
                                    Delete selected
                                </Button>
                            </span>
                            <Button
                                type="button"
                                size="sm"
                                variant="ghost"
                                className="ml-auto"
                                onClick={() => setSelected([])}
                            >
                                Clear selection
                            </Button>
                        </CardContent>
                    </Card>
                ) : null}

                <ConfirmDialog
                    open={pendingBulk !== null}
                    onOpenChange={(open) => {
                        if (!open) {
                            setPendingBulk(null);
                            setBulkError(null);
                        }
                    }}
                    title={`${
                        pendingBulk?.action === 'set_status'
                            ? 'Set status of'
                            : pendingBulk?.action === 'delete'
                              ? 'Delete'
                              : pendingBulk?.action === 'cancel'
                                ? 'Cancel'
                                : 'Retry'
                    } ${pendingBulk?.ids.length ?? 0} selected stor${
                        (pendingBulk?.ids.length ?? 0) === 1 ? 'y' : 'ies'
                    }?`}
                    description={
                        pendingBulk?.action === 'set_status' ? (
                            <>
                                Rows already{' '}
                                <StatusBadge status={pendingBulk.status} />,
                                currently <StatusBadge status="sending" />, or{' '}
                                <StatusBadge status="unknown" /> are skipped.
                            </>
                        ) : pendingBulk?.action === 'delete' ? (
                            <>
                                Records still <StatusBadge status="sending" />{' '}
                                or in <StatusBadge status="unknown" /> state are
                                kept.
                            </>
                        ) : (
                            'Stories not eligible for this action are skipped.'
                        )
                    }
                    confirmLabel={
                        pendingBulk?.action === 'set_status'
                            ? `Set to ${statusLabel(pendingBulk.status)}`
                            : pendingBulk?.action === 'delete'
                              ? 'Delete stories'
                              : pendingBulk?.action === 'cancel'
                                ? 'Cancel stories'
                                : 'Retry stories'
                    }
                    destructive={pendingBulk?.action === 'delete'}
                    processing={running !== null}
                    confirmDisabled={nothingChanges}
                    warning={skipWarning}
                    error={
                        bulkError ??
                        (nothingChanges
                            ? 'Nothing will change — every selected story will be skipped.'
                            : null)
                    }
                    onConfirm={() => void executeBulk()}
                />

                {stories.data.length === 0 ? (
                    <EmptyState
                        icon={Images}
                        title="No stories match"
                        description="Schedule your first status story or adjust the filters above."
                    />
                ) : (
                    <Card className="gap-0 overflow-hidden py-0">
                        <Table>
                            <TableHeader>
                                {table.getHeaderGroups().map((group) => (
                                    <TableRow key={group.id}>
                                        {group.headers.map((header) => (
                                            <TableHead key={header.id}>
                                                {flexRender(
                                                    header.column.columnDef
                                                        .header,
                                                    header.getContext(),
                                                )}
                                            </TableHead>
                                        ))}
                                    </TableRow>
                                ))}
                            </TableHeader>
                            <TableBody>
                                {table.getRowModel().rows.map((row) => (
                                    <TableRow
                                        key={row.id}
                                        data-state={
                                            selected.includes(row.original.id)
                                                ? 'selected'
                                                : undefined
                                        }
                                    >
                                        {row.getVisibleCells().map((cell) => (
                                            <TableCell key={cell.id}>
                                                {flexRender(
                                                    cell.column.columnDef.cell,
                                                    cell.getContext(),
                                                )}
                                            </TableCell>
                                        ))}
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                        <TablePagination
                            summary={`${stories.total} ${stories.total === 1 ? 'story' : 'stories'}`}
                            currentPage={stories.current_page}
                            lastPage={stories.last_page}
                            onPageChange={(page) =>
                                router.get(
                                    storiesRoutes.index(),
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

StoriesIndex.layout = {
    breadcrumbs: [
        {
            title: 'Stories',
            href: storiesRoutes.index(),
        },
    ],
};
