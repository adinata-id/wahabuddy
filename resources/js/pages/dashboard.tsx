import { Head, Link, useForm } from '@inertiajs/react';
import {
    Activity,
    CalendarClock,
    CircleCheck,
    CircleHelp,
    CircleX,
    Clock,
    Play,
} from 'lucide-react';
import type { ReactNode } from 'react';
import { toast } from 'sonner';
import { Notice } from '@/components/notice';
import { PageHeader } from '@/components/page-header';
import { StatusBadge } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Spinner } from '@/components/ui/spinner';
import type { Tone } from '@/lib/tones';
import { toneText } from '@/lib/tones';
import { cn } from '@/lib/utils';
import { dashboard as dashboardRoute } from '@/routes';
import storiesRoutes from '@/routes/stories';
import { run as runScheduler } from '@/routes/scheduler';
import settingsRoutes from '@/routes/settings';

type Counts = {
    today_total: number;
    sent_today: number;
    sent_month: number;
    pending: number;
    sending: number;
    failed: number;
    failed_max: number;
    unknown: number;
    expired: number;
    canceled: number;
};

type UpcomingItem = {
    id: number;
    type: string;
    text: string | null;
    status: string;
    scheduled_at_display: string;
    held: boolean;
};

type ActivityItem = {
    id: number;
    story_id: number;
    event: string;
    message: string | null;
    created_at_display: string;
};

export default function Dashboard({
    counts,
    upcoming,
    activity,
    scheduler,
    worker,
    connection_warning: warning,
}: {
    counts: Counts;
    upcoming: UpcomingItem[];
    activity: ActivityItem[];
    scheduler: {
        last_run_at_display: string | null;
        status: string | null;
        last_error: string | null;
    };
    worker: { heartbeat_at: string | null; stale: boolean };
    connection_warning: {
        untested: boolean;
        unconfigured: boolean;
        held_stories: number;
        revision: number;
    };
}) {
    const runForm = useForm({});

    return (
        <>
            <Head title="Dashboard" />
            <div className="flex h-full flex-1 flex-col gap-6">
                <PageHeader
                    title="Dashboard"
                    description="Story scheduling health at a glance."
                    actions={
                        <Button
                            disabled={runForm.processing}
                            onClick={() =>
                                runForm.post(runScheduler.url(), {
                                    onSuccess: () =>
                                        toast.success(
                                            'Scheduler run queued; results appear on the next run.',
                                        ),
                                })
                            }
                        >
                            {runForm.processing ? (
                                <Spinner />
                            ) : (
                                <Play className="size-4" />
                            )}
                            Run scheduler now
                        </Button>
                    }
                />

                {warning.unconfigured ? (
                    <Notice tone="warning">
                        The WAHA connection is not configured. Open{' '}
                        <Link
                            className="underline"
                            href={settingsRoutes.index()}
                        >
                            Settings
                        </Link>{' '}
                        to connect your instance — nothing will be sent until
                        then.
                    </Notice>
                ) : warning.untested ? (
                    <Notice tone="warning">
                        The last connection test did not pass. Sends are held
                        until a{' '}
                        <Link
                            className="underline"
                            href={settingsRoutes.index()}
                        >
                            successful connection test
                        </Link>
                        .
                    </Notice>
                ) : null}

                {warning.held_stories > 0 ? (
                    <Notice tone="warning">
                        {warning.held_stories} scheduled item(s) target WAHA
                        revision {warning.revision - 1} and are held until you
                        confirm the new target (retry them from their detail
                        page).
                    </Notice>
                ) : null}

                {worker.stale ? (
                    <Notice tone="warning">
                        The queue worker heartbeat is stale — stories will not
                        send until a worker runs{' '}
                        <code className="rounded bg-warning/15 px-1 font-mono text-[0.8125rem]">
                            php artisan queue:work --tries=1 --timeout=180
                        </code>
                        .
                    </Notice>
                ) : null}

                <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    <StatTile
                        icon={CalendarClock}
                        label="Scheduled today"
                        value={counts.today_total}
                        hint={`${counts.sent_today} sent today`}
                    />
                    <StatTile
                        icon={Clock}
                        label="Pending"
                        value={counts.pending}
                        hint={
                            counts.sending > 0
                                ? `${counts.sending} sending now`
                                : undefined
                        }
                    />
                    <StatTile
                        icon={CircleCheck}
                        label="Sent this month"
                        value={counts.sent_month}
                    />
                    <StatTile
                        icon={CircleX}
                        label="Failed"
                        value={counts.failed}
                        tone="danger"
                        hint={
                            counts.failed_max > 0
                                ? `${counts.failed_max} reached max attempts`
                                : undefined
                        }
                    />
                    <StatTile
                        icon={CircleHelp}
                        label="Unknown"
                        value={counts.unknown}
                        tone="warning"
                        hint="Needs manual resolution"
                    />
                    <StatTile
                        icon={Clock}
                        label="Expired"
                        value={counts.expired}
                    />
                    <StatTile
                        icon={CircleX}
                        label="Canceled"
                        value={counts.canceled}
                    />
                    <Tile>
                        <span className="flex items-center gap-1.5 text-xs font-medium text-muted-foreground">
                            <Activity
                                className="size-3.5 shrink-0"
                                aria-hidden
                            />
                            <span className="truncate">Scheduler</span>
                        </span>
                        <span
                            className={cn(
                                'text-xl font-semibold capitalize',
                                scheduler.status === 'failed'
                                    ? toneText.danger
                                    : undefined,
                            )}
                        >
                            {scheduler.status ?? '—'}
                        </span>
                        <span className="min-h-4 text-xs text-muted-foreground">
                            {scheduler.last_run_at_display
                                ? `last run ${scheduler.last_run_at_display}`
                                : 'no runs recorded'}
                        </span>
                        {scheduler.status === 'failed' &&
                        scheduler.last_error ? (
                            <span className="text-xs break-words text-destructive-foreground">
                                {scheduler.last_error}
                            </span>
                        ) : null}
                    </Tile>
                </div>

                <div className="grid gap-4 lg:grid-cols-2">
                    <Card className="min-w-0">
                        <CardHeader>
                            <CardTitle>Upcoming</CardTitle>
                            <CardDescription>
                                Next scheduled and retryable stories
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="-mx-2 space-y-0.5">
                            {upcoming.length === 0 ? (
                                <p className="px-2 text-sm text-muted-foreground">
                                    Nothing scheduled.{' '}
                                    <Link
                                        className="underline"
                                        href={storiesRoutes.create()}
                                    >
                                        Schedule a story
                                    </Link>
                                    .
                                </p>
                            ) : (
                                upcoming.map((item) => (
                                    <Link
                                        key={item.id}
                                        href={storiesRoutes.show({
                                            story: item.id,
                                        })}
                                        className="flex items-center justify-between gap-3 rounded-lg px-2 py-2.5 text-sm transition-colors hover:bg-accent"
                                    >
                                        <span className="flex min-w-0 items-center gap-2">
                                            <StatusBadge status={item.status} />
                                            <span className="truncate">
                                                {item.text ?? `#${item.id}`}
                                            </span>
                                        </span>
                                        <span className="shrink-0 font-mono text-xs text-muted-foreground tabular-nums">
                                            {item.scheduled_at_display}
                                            {item.held ? ' · held' : ''}
                                        </span>
                                    </Link>
                                ))
                            )}
                        </CardContent>
                    </Card>

                    <Card className="min-w-0">
                        <CardHeader>
                            <CardTitle>Recent activity</CardTitle>
                            <CardDescription>
                                Latest story events across the installation
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="-mx-2 space-y-0.5">
                            {activity.length === 0 ? (
                                <p className="px-2 text-sm text-muted-foreground">
                                    No activity yet.
                                </p>
                            ) : (
                                activity.map((item) => (
                                    <Link
                                        key={item.id}
                                        href={storiesRoutes.show({
                                            story: item.story_id,
                                        })}
                                        className="flex items-start justify-between gap-3 rounded-lg px-2 py-2.5 text-sm transition-colors hover:bg-accent"
                                    >
                                        <span className="min-w-0">
                                            <span className="font-mono text-xs text-muted-foreground">
                                                {item.event}
                                            </span>
                                            <span className="block truncate">
                                                {item.message ??
                                                    `Story #${item.story_id}`}
                                            </span>
                                        </span>
                                        <span className="shrink-0 font-mono text-xs text-muted-foreground tabular-nums">
                                            {item.created_at_display}
                                        </span>
                                    </Link>
                                ))
                            )}
                        </CardContent>
                    </Card>
                </div>
            </div>
        </>
    );
}

Dashboard.layout = {
    breadcrumbs: [
        {
            title: 'Dashboard',
            href: dashboardRoute(),
        },
    ],
};

function Tile({ children }: { children: ReactNode }) {
    return (
        <div className="flex min-w-0 flex-col gap-2 rounded-xl border bg-card p-4 shadow-xs">
            {children}
        </div>
    );
}

function StatTile({
    icon: Icon,
    label,
    value,
    hint,
    tone,
}: {
    icon: typeof Clock;
    label: string;
    value: number;
    hint?: string;
    tone?: Tone;
}) {
    return (
        <Tile>
            <span className="flex items-center gap-1.5 text-xs font-medium text-muted-foreground">
                <Icon className="size-3.5 shrink-0" aria-hidden />
                <span className="truncate">{label}</span>
            </span>
            <span
                className={cn(
                    'font-mono text-3xl font-medium tracking-tight tabular-nums',
                    value > 0 && tone ? toneText[tone] : undefined,
                )}
            >
                {value}
            </span>
            <span className="min-h-4 text-xs text-muted-foreground">
                {hint}
            </span>
        </Tile>
    );
}
