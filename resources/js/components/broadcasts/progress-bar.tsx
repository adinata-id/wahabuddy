import { cn } from '@/lib/utils';

export type BroadcastCounts = {
    sent: number;
    pending: number;
    sending: number;
    failed: number;
    unknown: number;
    canceled: number;
    total: number;
};

const SEGMENTS = [
    ['sent', 'bg-success'],
    ['sending', 'bg-info'],
    ['failed', 'bg-destructive-foreground'],
    ['unknown', 'bg-warning'],
    ['canceled', 'bg-muted-foreground/40'],
] as const;

export function BroadcastProgressBar({
    counts,
    className,
}: {
    counts: BroadcastCounts;
    className?: string;
}) {
    return (
        <div
            role="img"
            aria-label={`${counts.sent} of ${counts.total} sent`}
            className={cn(
                'flex h-1.5 w-full overflow-hidden rounded-full bg-muted',
                className,
            )}
        >
            {counts.total > 0
                ? SEGMENTS.map(([key, color]) =>
                      counts[key] > 0 ? (
                          <span
                              key={key}
                              className={color}
                              style={{
                                  width: `${(counts[key] / counts.total) * 100}%`,
                              }}
                          />
                      ) : null,
                  )
                : null}
        </div>
    );
}
