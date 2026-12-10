import { CircleAlert, CircleCheck, Info, TriangleAlert } from 'lucide-react';
import type { ReactNode } from 'react';
import type { NoticeTone } from '@/lib/tones';
import { toneNotice } from '@/lib/tones';
import { cn } from '@/lib/utils';

const ICONS = {
    success: CircleCheck,
    warning: TriangleAlert,
    danger: CircleAlert,
    info: Info,
} as const;

export function Notice({
    tone = 'warning',
    className,
    children,
}: {
    tone?: NoticeTone;
    className?: string;
    children: ReactNode;
}) {
    const Icon = ICONS[tone];

    return (
        <div
            role={tone === 'danger' ? 'alert' : 'status'}
            className={cn(
                'flex items-start gap-2.5 rounded-lg border px-3.5 py-3 text-sm',
                toneNotice[tone],
                className,
            )}
        >
            <Icon className="mt-0.5 size-4 shrink-0" aria-hidden />
            <div className="min-w-0 text-pretty">{children}</div>
        </div>
    );
}
