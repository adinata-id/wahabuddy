export type Tone =
    | 'success'
    | 'warning'
    | 'danger'
    | 'info'
    | 'neutral'
    | 'muted';

export const toneBadge: Record<Tone, string> = {
    success: 'border-transparent bg-success/12 text-success',
    warning: 'border-transparent bg-warning/15 text-warning',
    danger: 'border-transparent bg-destructive-foreground/12 text-destructive-foreground',
    info: 'border-transparent bg-info/12 text-info',
    neutral: 'border-transparent bg-muted text-foreground/80',
    muted: 'border-border bg-transparent text-muted-foreground',
};

export const toneText: Record<Tone, string> = {
    success: 'text-success',
    warning: 'text-warning',
    danger: 'text-destructive-foreground',
    info: 'text-info',
    neutral: 'text-foreground',
    muted: 'text-muted-foreground',
};

export const toneDot: Record<Tone, string> = {
    success: 'bg-success',
    warning: 'bg-warning',
    danger: 'bg-destructive-foreground',
    info: 'bg-info',
    neutral: 'bg-muted-foreground/60',
    muted: 'bg-muted-foreground/40',
};

export type NoticeTone = 'success' | 'warning' | 'danger' | 'info';

export const toneNotice: Record<NoticeTone, string> = {
    success: 'border-success/30 bg-success/8 text-success',
    warning: 'border-warning/35 bg-warning/10 text-warning',
    danger: 'border-destructive-foreground/30 bg-destructive-foreground/8 text-destructive-foreground',
    info: 'border-info/30 bg-info/8 text-info',
};
