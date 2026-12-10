import { usePage } from '@inertiajs/react';
import type { Tone } from '@/lib/tones';
import { toneBadge, toneDot } from '@/lib/tones';
import { cn } from '@/lib/utils';

/**
 * Top-bar connection summary driven by shared props: never a live probe, only
 * the last known configuration/test state.
 */
export function ConnectionStatusBadge() {
    const waha = usePage().props.waha;

    if (!waha) {
        return null;
    }

    let tone: Tone = 'neutral';
    let label = 'Not configured';

    if (waha.configured) {
        if (waha.lastTestStatus === 'working') {
            tone = 'success';
            label = waha.sessionName;
        } else if (waha.lastTestStatus === 'failing') {
            tone = 'danger';
            label = `${waha.sessionName} · unreachable`;
        } else {
            tone = 'warning';
            label = `${waha.sessionName} · untested`;
        }
    }

    return (
        <span
            className={cn(
                'inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-medium',
                toneBadge[tone],
            )}
            title={
                waha.lastTestAt
                    ? `Last connection test: ${waha.lastTestAt}`
                    : 'No connection test has been run yet'
            }
        >
            <span
                className={cn('size-1.5 rounded-full', toneDot[tone])}
                aria-hidden
            />
            <span className="max-w-[16ch] truncate">{label}</span>
        </span>
    );
}
