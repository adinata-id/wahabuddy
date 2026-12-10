import { Head, Link } from '@inertiajs/react';
import { CircleUserRound } from 'lucide-react';
import { PageHeader } from '@/components/page-header';
import { CapabilitiesCard } from '@/components/settings/capabilities-card';
import { ConnectionCard } from '@/components/settings/connection-card';
import { PreferencesCard } from '@/components/settings/preferences-card';
import { StorageCard } from '@/components/settings/storage-card';
import { Button } from '@/components/ui/button';
import settings from '@/routes/settings';
import { edit as editProfile } from '@/routes/profile';
import type {
    AppPreferences,
    ConnectionSettings,
    StorageSettings,
} from '@/types/wahabuddy';

export default function Settings({
    connection,
    preferences,
    storage,
    timezones,
}: {
    connection: ConnectionSettings;
    preferences: AppPreferences;
    storage: StorageSettings;
    timezones: string[];
}) {
    return (
        <>
            <Head title="Settings" />
            <div className="flex h-full flex-1 flex-col gap-6">
                <PageHeader
                    title="Settings"
                    description="WAHA connection, capabilities, and operational preferences for this installation."
                    actions={
                        <Button asChild variant="outline">
                            <Link href={editProfile()}>
                                <CircleUserRound /> Account settings
                            </Link>
                        </Button>
                    }
                />

                <div className="flex max-w-3xl flex-col gap-6">
                    <ConnectionCard connection={connection} />
                    <CapabilitiesCard capabilities={connection.capabilities} />
                    <PreferencesCard
                        preferences={preferences}
                        timezones={timezones}
                    />
                    <StorageCard storage={storage} />
                </div>
            </div>
        </>
    );
}

Settings.layout = {
    breadcrumbs: [
        {
            title: 'Settings',
            href: settings.index(),
        },
    ],
};
