import type { ReactNode } from 'react';

export function PageHeader({
    title,
    description,
    badge,
    actions,
}: {
    title: string;
    description?: ReactNode;
    badge?: ReactNode;
    actions?: ReactNode;
}) {
    return (
        <header className="flex flex-wrap items-start justify-between gap-x-6 gap-y-4">
            <div className="min-w-0 space-y-1">
                <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
                    <h1 className="truncate text-2xl font-semibold tracking-tight">
                        {title}
                    </h1>
                    {badge}
                </div>
                {description ? (
                    <p className="max-w-2xl text-sm text-pretty text-muted-foreground">
                        {description}
                    </p>
                ) : null}
            </div>
            {actions ? (
                <div className="flex flex-wrap items-center gap-2">
                    {actions}
                </div>
            ) : null}
        </header>
    );
}
