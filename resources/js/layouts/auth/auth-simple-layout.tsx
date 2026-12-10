import { Link } from '@inertiajs/react';
import AppLogo from '@/components/app-logo';
import { home } from '@/routes';
import type { AuthLayoutProps } from '@/types';

export default function AuthSimpleLayout({
    children,
    title,
    description,
}: AuthLayoutProps) {
    return (
        <div className="flex min-h-svh flex-col items-center justify-center bg-muted/40 p-4 sm:p-6">
            <div className="w-full max-w-sm space-y-6">
                <Link
                    href={home()}
                    className="mx-auto flex w-fit items-center gap-2"
                >
                    <AppLogo />
                </Link>
                <div className="rounded-xl border bg-card p-6 shadow-xs sm:p-8">
                    <div className="mb-6 space-y-1.5 text-center">
                        <h1 className="text-xl font-semibold tracking-tight">
                            {title}
                        </h1>
                        <p className="text-sm text-pretty text-muted-foreground">
                            {description}
                        </p>
                    </div>
                    {children}
                </div>
            </div>
        </div>
    );
}
