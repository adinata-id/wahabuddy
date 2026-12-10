import { useEffect, useMemo, useState } from 'react';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { Pause, Play, XCircle } from 'lucide-react';
import { toast } from 'sonner';
import type { BroadcastCounts } from '@/components/broadcasts/progress-bar';
import { BroadcastProgressBar } from '@/components/broadcasts/progress-bar';
import ConfirmDialog from '@/components/confirm-dialog';
import { PageHeader } from '@/components/page-header';
import { StatusBadge, statusLabel } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { Textarea } from '@/components/ui/textarea';
import { toneText } from '@/lib/tones';
import broadcastsRoutes from '@/routes/broadcasts';
import type { Pagination } from '@/types/wahabuddy';

type BroadcastDetail = {
    id: number;
    name: string;
    type: string;
    template_text: string;
    status: string;
    editable: boolean;
    pausable: boolean;
    resumable: boolean;
    cancellable: boolean;
    counts: BroadcastCounts;
    media: { url: string | null; original_name: string } | null;
    started_at_display: string | null;
    finished_at_display: string | null;
};

type RecipientRow = {
    id: number;
    chat_id: string;
    name: string | null;
    rendered_text: string;
    status: string;
    attempts: number;
    last_error: string | null;
    sent_at_display: string | null;
};

type LogRow = {
    id: number;
    event: string;
    message: string | null;
    created_at_display: string | null;
};

export default function BroadcastsShow({
    broadcast,
    recipients,
    logs,
    filter_status: filterStatus,
}: {
    broadcast: BroadcastDetail;
    recipients: Pagination<RecipientRow>;
    logs: LogRow[];
    filter_status: string | null;
}) {
    // The cancel endpoint reports rejections under the "broadcast" error key.
    const actionForm = useForm<Record<string, string>>({});
    const [confirmingCancel, setConfirmingCancel] = useState(false);
    const [resolveFor, setResolveFor] = useState<RecipientRow | null>(null);
    const resolveForm = useForm<{
        decision: 'mark_sent' | 'retry';
        note: string;
    }>({
        decision: 'mark_sent',
        note: '',
    });

    const running =
        broadcast.status === 'running' || broadcast.status === 'queued';

    // Light polling while work is in flight (spec J).
    useEffect(() => {
        if (!running) {
            return;
        }

        const interval = setInterval(() => {
            router.reload({ only: ['broadcast', 'recipients', 'logs'] });
        }, 10_000);

        return () => clearInterval(interval);
    }, [running]);

    const reviewed = useMemo(
        () =>
            broadcast.counts.sent +
                broadcast.counts.pending +
                broadcast.counts.sending +
                broadcast.counts.failed +
                broadcast.counts.unknown +
                broadcast.counts.canceled ===
            broadcast.counts.total,
        [broadcast.counts],
    );

    return (
        <>
            <Head title={`Broadcast · ${broadcast.name}`} />
            <div className="flex h-full flex-1 flex-col gap-6">
                <PageHeader
                    title={broadcast.name}
                    badge={<StatusBadge status={broadcast.status} />}
                    description={`${broadcast.type} · ${broadcast.counts.total} recipient(s)${
                        broadcast.started_at_display
                            ? ` · started ${broadcast.started_at_display}`
                            : ''
                    }${
                        broadcast.finished_at_display
                            ? ` · finished ${broadcast.finished_at_display}`
                            : ''
                    }`}
                    actions={
                        <>
                            {broadcast.editable ? (
                                <Button asChild variant="secondary">
                                    <Link
                                        href={broadcastsRoutes.edit({
                                            broadcast: broadcast.id,
                                        })}
                                    >
                                        Edit draft
                                    </Link>
                                </Button>
                            ) : null}

                            {broadcast.pausable ? (
                                <Button
                                    variant="secondary"
                                    disabled={actionForm.processing}
                                    onClick={() =>
                                        actionForm.post(
                                            broadcastsRoutes.pause.url({
                                                broadcast: broadcast.id,
                                            }),
                                            {
                                                onSuccess: () =>
                                                    toast.success('Paused.'),
                                            },
                                        )
                                    }
                                >
                                    <Pause className="size-4" /> Pause
                                </Button>
                            ) : null}

                            {broadcast.resumable ? (
                                <Button
                                    variant="secondary"
                                    disabled={actionForm.processing}
                                    onClick={() =>
                                        actionForm.post(
                                            broadcastsRoutes.resume.url({
                                                broadcast: broadcast.id,
                                            }),
                                            {
                                                onSuccess: () =>
                                                    toast.success('Resumed.'),
                                            },
                                        )
                                    }
                                >
                                    <Play className="size-4" /> Resume
                                </Button>
                            ) : null}

                            {broadcast.cancellable ? (
                                <Button
                                    variant="destructive-ghost"
                                    disabled={actionForm.processing}
                                    onClick={() => setConfirmingCancel(true)}
                                >
                                    <XCircle className="size-4" /> Cancel
                                </Button>
                            ) : null}
                        </>
                    }
                />

                <Card>
                    <CardHeader>
                        <CardTitle>Progress</CardTitle>
                        <CardDescription>
                            Counts derive from recipient tracking, so they
                            cannot drift from reality.
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="space-y-3">
                        <BroadcastProgressBar
                            counts={broadcast.counts}
                            className="h-2"
                        />
                        <div className="flex flex-wrap gap-2 text-sm">
                            {(
                                [
                                    ['sent', toneText.success],
                                    ['pending', toneText.neutral],
                                    ['sending', toneText.info],
                                    ['failed', toneText.danger],
                                    ['unknown', toneText.warning],
                                    ['canceled', toneText.muted],
                                ] as const
                            ).map(([key, tone]) => (
                                <span
                                    key={key}
                                    className={`rounded-lg border px-3 py-1.5 tabular-nums ${tone}`}
                                >
                                    {broadcast.counts[key] ?? 0} {key}
                                </span>
                            ))}
                            <span className="rounded-lg border px-3 py-1.5 text-muted-foreground tabular-nums">
                                total {broadcast.counts.total}
                            </span>
                        </div>
                        {!reviewed ? null : null}
                    </CardContent>
                </Card>

                {broadcast.editable ? (
                    <DraftRecipientsCard
                        broadcastId={broadcast.id}
                        templateText={broadcast.template_text}
                    />
                ) : null}

                {resolveFor ? (
                    <Card>
                        <CardHeader>
                            <CardTitle>
                                Resolve unknown · {resolveFor.chat_id}
                            </CardTitle>
                            <CardDescription>
                                Marking sent never invents a WAHA id; retrying
                                accepts the risk of a duplicate. The campaign
                                stays paused until you resume it explicitly.
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="space-y-3">
                            <div className="flex flex-wrap gap-2">
                                {(['mark_sent', 'retry'] as const).map(
                                    (option) => (
                                        <Button
                                            key={option}
                                            type="button"
                                            size="sm"
                                            variant={
                                                resolveForm.data.decision ===
                                                option
                                                    ? 'default'
                                                    : 'outline'
                                            }
                                            onClick={() =>
                                                resolveForm.setData(
                                                    'decision',
                                                    option,
                                                )
                                            }
                                        >
                                            {option === 'mark_sent'
                                                ? 'It was sent'
                                                : 'Resend (duplicate risk)'}
                                        </Button>
                                    ),
                                )}
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="recipient-note">
                                    Note (required, audited)
                                </Label>
                                <Textarea
                                    id="recipient-note"
                                    rows={2}
                                    value={resolveForm.data.note}
                                    onChange={(event) =>
                                        resolveForm.setData(
                                            'note',
                                            event.target.value,
                                        )
                                    }
                                />
                            </div>
                            <div className="flex gap-2">
                                <Button
                                    disabled={
                                        resolveForm.processing ||
                                        resolveForm.data.note.trim().length < 3
                                    }
                                    onClick={() =>
                                        resolveForm.post(
                                            broadcastsRoutes.recipients.resolve.url(
                                                {
                                                    broadcast: broadcast.id,
                                                    recipient: resolveFor.id,
                                                },
                                            ),
                                            {
                                                onSuccess: () => {
                                                    setResolveFor(null);
                                                    resolveForm.reset();
                                                    toast.success(
                                                        'Outcome resolved.',
                                                    );
                                                },
                                            },
                                        )
                                    }
                                >
                                    {resolveForm.processing && <Spinner />}
                                    Confirm
                                </Button>
                                <Button
                                    variant="ghost"
                                    onClick={() => setResolveFor(null)}
                                >
                                    Close
                                </Button>
                            </div>
                        </CardContent>
                    </Card>
                ) : null}

                <Card className="gap-4 overflow-hidden pb-0">
                    <CardHeader>
                        <CardTitle>Recipients</CardTitle>
                        <CardDescription>
                            {recipients.total} shown row(s)
                            {filterStatus ? ` (filtered: ${filterStatus})` : ''}
                        </CardDescription>
                    </CardHeader>
                    <div className="px-6">
                        <Select
                            value={filterStatus ?? 'all'}
                            onValueChange={(value) =>
                                router.get(
                                    broadcastsRoutes.show({
                                        broadcast: broadcast.id,
                                    }),
                                    value === 'all' ? {} : { status: value },
                                    { preserveState: true },
                                )
                            }
                        >
                            <SelectTrigger className="w-44 capitalize">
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
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Recipient</TableHead>
                                <TableHead>Message</TableHead>
                                <TableHead>Status</TableHead>
                                <TableHead>Attempts</TableHead>
                                <TableHead>Detail</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {recipients.data.map((recipient) => (
                                <TableRow key={recipient.id}>
                                    <TableCell>
                                        <span className="text-sm">
                                            {recipient.name ?? '—'}
                                        </span>
                                        <span className="block font-mono text-xs text-muted-foreground">
                                            {recipient.chat_id}
                                        </span>
                                    </TableCell>
                                    <TableCell className="max-w-72 truncate text-sm">
                                        {recipient.rendered_text}
                                    </TableCell>
                                    <TableCell>
                                        <StatusBadge
                                            status={recipient.status}
                                        />
                                    </TableCell>
                                    <TableCell>{recipient.attempts}</TableCell>
                                    <TableCell className="max-w-64">
                                        {recipient.status === 'unknown' ? (
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                onClick={() => {
                                                    setResolveFor(recipient);
                                                    resolveForm.reset();
                                                }}
                                            >
                                                Resolve…
                                            </Button>
                                        ) : recipient.last_error ? (
                                            <span
                                                className="line-clamp-2 text-xs text-destructive-foreground"
                                                title={recipient.last_error}
                                            >
                                                {recipient.last_error}
                                            </span>
                                        ) : (
                                            <span className="text-xs text-muted-foreground">
                                                {recipient.sent_at_display ??
                                                    '—'}
                                            </span>
                                        )}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>Event log</CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-1">
                        {logs.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                No events yet.
                            </p>
                        ) : (
                            logs.map((log) => (
                                <div
                                    key={log.id}
                                    className="flex justify-between gap-3 text-xs"
                                >
                                    <span>
                                        <span className="font-mono text-muted-foreground">
                                            {log.event}
                                        </span>{' '}
                                        {log.message}
                                    </span>
                                    <span className="shrink-0 font-mono text-muted-foreground tabular-nums">
                                        {log.created_at_display}
                                    </span>
                                </div>
                            ))
                        )}
                    </CardContent>
                </Card>

                <ConfirmDialog
                    open={confirmingCancel}
                    onOpenChange={setConfirmingCancel}
                    title="Cancel this campaign?"
                    description="Recipients that have not started yet will be canceled. In-flight sends may still complete."
                    confirmLabel="Cancel campaign"
                    destructive
                    processing={actionForm.processing}
                    error={actionForm.errors.broadcast ?? null}
                    onConfirm={() =>
                        actionForm.post(
                            broadcastsRoutes.cancel.url({
                                broadcast: broadcast.id,
                            }),
                            {
                                onSuccess: () => {
                                    setConfirmingCancel(false);
                                    toast.success('Canceled.');
                                },
                            },
                        )
                    }
                />
            </div>
        </>
    );
}

type OptedInContact = {
    id: number;
    chat_id: string;
    name: string | null;
    type: string;
};

type DraftRecipient = { chat_id: string; name: string | null };

/**
 * Draft step: choose opted-in contacts/groups and/or paste international
 * numbers, review the rendered snapshot, then queue. Consent is explicit:
 * only opted-in contacts are offered, pasted numbers are your responsibility.
 */
function DraftRecipientsCard({
    broadcastId,
    templateText,
}: {
    broadcastId: number;
    templateText: string;
}) {
    const [contacts, setContacts] = useState<OptedInContact[]>([]);
    const [selected, setSelected] = useState<DraftRecipient[]>([]);
    const [search, setSearch] = useState('');
    const [pasted, setPasted] = useState('');
    const [queueOpen, setQueueOpen] = useState(false);
    const [queueSnapshot, setQueueSnapshot] = useState<DraftRecipient[]>([]);
    // The queue endpoint reports rejections under "recipients" or "broadcast".
    const queueForm = useForm<{
        recipients: DraftRecipient[];
        broadcast?: string;
    }>({ recipients: [] });

    useEffect(() => {
        const controller = new AbortController();
        fetch(`/contacts/opted-in?search=${encodeURIComponent(search)}`, {
            signal: controller.signal,
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
        })
            .then((response) => (response.ok ? response.json() : { data: [] }))
            .then((payload) => setContacts(payload.data ?? []))
            .catch(() => undefined);

        return () => controller.abort();
    }, [search]);

    const pastedRecipients: DraftRecipient[] = pasted
        .split(/[\r\n;,]+/)
        .map((line) => line.trim())
        .filter((line) => line !== '')
        .map((line) => {
            const match = /^\+?[\d\s()-]{8,}$/.test(line)
                ? line.replace(/\D/g, '') + '@c.us'
                : line;
            const known = contacts.find((c) => c.chat_id === match);

            return { chat_id: match, name: known?.name ?? null };
        });

    const allRecipients = [...selected, ...pastedRecipients].filter(
        (recipient, index, list) =>
            list.findIndex((r) => r.chat_id === recipient.chat_id) === index,
    );

    const preview = (name: string | null) =>
        templateText.replaceAll('{name}', name?.trim() || 'there');

    // Snapshot the recipients when the dialog opens so later edits to the
    // selection while it is open cannot change what gets queued.
    const openQueueConfirm = () => {
        setQueueSnapshot(allRecipients);
        setQueueOpen(true);
    };

    return (
        <Card>
            <CardHeader>
                <CardTitle>Recipients &amp; review</CardTitle>
                <CardDescription>
                    Only opted-in contacts are listed. Pasted numbers must be
                    international format — local numbers are rejected by the
                    server.
                </CardDescription>
            </CardHeader>
            <CardContent className="space-y-4">
                <div className="grid gap-2 md:max-w-sm">
                    <Label htmlFor="contact-search">
                        Search opted-in contacts
                    </Label>
                    <Input
                        id="contact-search"
                        value={search}
                        onChange={(event) => setSearch(event.target.value)}
                        placeholder="Name or number…"
                    />
                    <div className="max-h-56 space-y-1 overflow-y-auto rounded-lg border p-2">
                        {contacts.length === 0 ? (
                            <p className="p-2 text-sm text-muted-foreground">
                                No opted-in contacts. Sync and grant consent on
                                the Contacts page first.
                            </p>
                        ) : (
                            contacts.map((contact) => {
                                const isSelected = selected.some(
                                    (r) => r.chat_id === contact.chat_id,
                                );

                                return (
                                    <label
                                        key={contact.id}
                                        className="flex cursor-pointer items-center justify-between gap-2 rounded-md px-2 py-2 text-sm hover:bg-accent"
                                    >
                                        <span className="flex items-center gap-2">
                                            <input
                                                type="checkbox"
                                                checked={isSelected}
                                                onChange={(event) =>
                                                    setSelected((current) =>
                                                        event.target.checked
                                                            ? [
                                                                  ...current,
                                                                  {
                                                                      chat_id:
                                                                          contact.chat_id,
                                                                      name: contact.name,
                                                                  },
                                                              ]
                                                            : current.filter(
                                                                  (r) =>
                                                                      r.chat_id !==
                                                                      contact.chat_id,
                                                              ),
                                                    )
                                                }
                                                className="size-4"
                                            />
                                            {contact.name ?? contact.chat_id}
                                            <span className="text-xs text-muted-foreground">
                                                {contact.type}
                                            </span>
                                        </span>
                                        <span className="font-mono text-xs text-muted-foreground">
                                            {contact.chat_id}
                                        </span>
                                    </label>
                                );
                            })
                        )}
                    </div>
                </div>

                <div className="grid gap-2">
                    <Label htmlFor="paste-numbers">
                        Or paste numbers (one per line, international format)
                    </Label>
                    <Textarea
                        id="paste-numbers"
                        rows={3}
                        value={pasted}
                        onChange={(event) => setPasted(event.target.value)}
                        placeholder={
                            '+62 811-1111-111\n628222222222\n120363…@g.us'
                        }
                    />
                </div>

                <div className="rounded-lg border">
                    <div className="border-b px-3 py-2 text-sm font-medium">
                        Review ({allRecipients.length} recipient(s))
                    </div>
                    <div className="max-h-56 overflow-y-auto p-2">
                        {allRecipients.length === 0 ? (
                            <p className="p-2 text-sm text-muted-foreground">
                                Nothing selected yet.
                            </p>
                        ) : (
                            allRecipients.map((recipient) => (
                                <div
                                    key={recipient.chat_id}
                                    className="flex justify-between gap-3 px-2 py-1 text-xs"
                                >
                                    <span className="font-mono text-muted-foreground">
                                        {recipient.chat_id}
                                    </span>
                                    <span className="max-w-72 truncate">
                                        {preview(recipient.name)}
                                    </span>
                                </div>
                            ))
                        )}
                    </div>
                </div>

                <Button
                    onClick={openQueueConfirm}
                    disabled={
                        queueForm.processing || allRecipients.length === 0
                    }
                >
                    {queueForm.processing && <Spinner />}
                    Queue broadcast ({allRecipients.length})
                </Button>

                <ConfirmDialog
                    open={queueOpen}
                    onOpenChange={setQueueOpen}
                    title={`Queue this broadcast to ${queueSnapshot.length} recipient(s)?`}
                    description="Sends are paced and can be paused."
                    confirmLabel="Queue broadcast"
                    processing={queueForm.processing}
                    error={
                        queueForm.errors.recipients ??
                        queueForm.errors.broadcast ??
                        null
                    }
                    onConfirm={() => {
                        queueForm.setData('recipients', queueSnapshot);
                        queueForm.post(
                            broadcastsRoutes.queue.url({
                                broadcast: broadcastId,
                            }),
                            {
                                onSuccess: () => {
                                    setQueueOpen(false);
                                    toast.success('Campaign queued.');
                                },
                            },
                        );
                    }}
                />
            </CardContent>
        </Card>
    );
}

BroadcastsShow.layout = {
    breadcrumbs: [
        {
            title: 'Broadcasts',
            href: broadcastsRoutes.index(),
        },
        { title: 'Detail' },
    ],
};
