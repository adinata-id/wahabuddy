import { Badge } from '@/components/ui/badge';
import type { Tone } from '@/lib/tones';
import { toneBadge, toneDot } from '@/lib/tones';
import { cn } from '@/lib/utils';

const STATUS_TONE: Record<string, Tone> = {
    pending: 'neutral',
    draft: 'neutral',
    queued: 'info',
    sending: 'info',
    running: 'info',
    sent: 'success',
    completed: 'success',
    failed: 'danger',
    failed_max: 'danger',
    unknown: 'warning',
    paused: 'warning',
    expired: 'muted',
    canceled: 'muted',
};

const LABELS: Record<string, string> = {
    failed_max: 'failed (max)',
    pending: 'pending',
    sending: 'sending',
    sent: 'sent',
    failed: 'failed',
    unknown: 'unknown',
    expired: 'expired',
    canceled: 'canceled',
    running: 'running',
    paused: 'paused',
    completed: 'completed',
    queued: 'queued',
    draft: 'draft',
};

export function StatusBadge({ status }: { status: string }) {
    const tone = STATUS_TONE[status] ?? 'neutral';

    return (
        <Badge className={toneBadge[tone]}>
            <span
                className={cn('size-1.5 rounded-full', toneDot[tone])}
                aria-hidden
            />
            {LABELS[status] ?? status}
        </Badge>
    );
}

export function statusLabel(status: string): string {
    return LABELS[status] ?? status;
}
