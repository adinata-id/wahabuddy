import { Head, Link } from '@inertiajs/react';
import { ArrowRight, Images, Send, Users } from 'lucide-react';
import AppLogo from '@/components/app-logo';
import { Button } from '@/components/ui/button';
import { dashboard, login } from '@/routes';
import type { Auth } from '@/types';

const FEATURES = [
    {
        icon: Images,
        title: 'Stories',
        text: 'Text, image and video status updates, posted at the time you schedule in your display timezone.',
    },
    {
        icon: Send,
        title: 'Broadcasts',
        text: 'Text or image campaigns to opted-in contacts and groups, paced by delay and batch size.',
    },
    {
        icon: Users,
        title: 'Contacts',
        text: 'Synced from your WAHA session. Opt-in is recorded per recipient.',
    },
] as const;

export default function Welcome({ auth }: { auth: { user: Auth['user'] } }) {
    return (
        <>
            <Head title="Welcome" />
            <div className="flex min-h-svh flex-col bg-background text-foreground">
                <header className="mx-auto flex w-full max-w-5xl items-center justify-between px-4 py-5 sm:px-6">
                    <Link
                        href={auth.user ? dashboard() : login()}
                        className="flex items-center gap-2"
                    >
                        <AppLogo />
                    </Link>
                    <Button asChild variant="ghost" size="sm">
                        <a
                            href="https://waha.devlike.pro/docs/"
                            target="_blank"
                            rel="noopener noreferrer"
                        >
                            WAHA documentation
                        </a>
                    </Button>
                </header>
                <main className="mx-auto grid w-full max-w-5xl flex-1 animate-in items-center gap-10 px-4 py-10 duration-500 fade-in slide-in-from-bottom-2 motion-reduce:animate-none sm:px-6 lg:grid-cols-[1.1fr_1fr] lg:gap-16">
                    <div className="space-y-6">
                        <h1 className="text-4xl font-semibold tracking-tight sm:text-5xl">
                            Schedule WhatsApp Status and paced broadcasts from
                            your own WAHA server.
                        </h1>
                        <p className="max-w-prose text-base text-pretty text-muted-foreground">
                            WahaBuddy is a self-hosted admin panel. It posts
                            stories at the time you set and sends broadcasts
                            with a delay between messages, through the WAHA
                            session you connect.
                        </p>
                        <Button asChild size="lg" className="w-full sm:w-auto">
                            <Link href={auth.user ? dashboard() : login()}>
                                {auth.user
                                    ? 'Open dashboard'
                                    : 'Log in to the panel'}
                                <ArrowRight />
                            </Link>
                        </Button>
                    </div>
                    <ul className="divide-y rounded-xl border bg-card shadow-xs">
                        {FEATURES.map(({ icon: Icon, title, text }) => (
                            <li key={title} className="flex gap-4 p-5">
                                <span className="flex size-9 shrink-0 items-center justify-center rounded-lg bg-accent text-accent-foreground">
                                    <Icon className="size-4" aria-hidden />
                                </span>
                                <div className="space-y-1">
                                    <h2 className="text-sm font-semibold">
                                        {title}
                                    </h2>
                                    <p className="text-sm text-pretty text-muted-foreground">
                                        {text}
                                    </p>
                                </div>
                            </li>
                        ))}
                    </ul>
                </main>
            </div>
        </>
    );
}
