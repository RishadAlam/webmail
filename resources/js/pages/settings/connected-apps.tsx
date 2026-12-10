import { Head, router } from '@inertiajs/react';
import { useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { McpSetupGuide } from '@/components/webmail/mcp-setup-guide';
import { Button } from '@/components/ui/button';

type ConnectedApp = {
    id: string;
    name: string;
    destination: string | null;
    connected_at: string;
    last_authorized_at: string;
    can_send: boolean;
};

type Props = {
    apps: ConnectedApp[];
    server_url: string;
};

const dateText = (value: string) =>
    new Date(
        value.replace(' ', 'T') + (value.includes('T') ? '' : 'Z'),
    ).toLocaleDateString(undefined, {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
    });

export default function ConnectedApps({ apps, server_url }: Props) {
    const [busy, setBusy] = useState<string | null>(null);
    const [error, setError] = useState('');

    const finish = {
        preserveScroll: true,
        onError: (errors: Record<string, string>) =>
            setError(
                Object.values(errors)[0] ??
                    'The change was not saved. Try again.',
            ),
        onFinish: () => setBusy(null),
    };

    const setSending = (app: ConnectedApp, allowed: boolean) => {
        setBusy(app.id);
        setError('');
        router.put(
            `/settings/connected-apps/${app.id}`,
            { can_send: allowed },
            finish,
        );
    };

    const disconnect = (app: ConnectedApp) => {
        setBusy(app.id);
        setError('');
        router.delete(`/settings/connected-apps/${app.id}`, finish);
    };

    return (
        <>
            <Head title="Connected apps" />
            <h1 className="sr-only">Connected apps settings</h1>

            <section className="space-y-6">
                <Heading
                    variant="small"
                    title="Connected apps"
                    description="AI apps you allowed to use your mail. Each one acts as you, with the same mailboxes and limits you have here."
                />
                {apps.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        No apps are connected.
                    </p>
                ) : (
                    <ul className="divide-y rounded-md border">
                        {apps.map((app) => (
                            <li key={app.id} className="grid gap-3 p-4">
                                <div className="flex items-start justify-between gap-3">
                                    <div className="min-w-0 flex-1">
                                        <p className="text-sm font-medium break-words">
                                            {app.name}
                                        </p>
                                        <p className="text-sm text-muted-foreground">
                                            {app.destination
                                                ? `Returns to ${app.destination} · `
                                                : ''}
                                            Connected{' '}
                                            {dateText(app.connected_at)}
                                        </p>
                                    </div>
                                    <Button
                                        variant="ghost"
                                        className="-mt-1 -mr-2 shrink-0"
                                        disabled={busy !== null}
                                        onClick={() => disconnect(app)}
                                        aria-label={`Disconnect ${app.name}`}
                                    >
                                        Disconnect
                                    </Button>
                                </div>
                                <label className="flex min-h-12 cursor-pointer items-start gap-3 py-1">
                                    <input
                                        type="checkbox"
                                        className="mt-0.5 size-4 min-h-0! shrink-0 accent-[var(--brand-accent)]"
                                        checked={app.can_send}
                                        disabled={busy !== null}
                                        onChange={(event) =>
                                            setSending(
                                                app,
                                                event.target.checked,
                                            )
                                        }
                                    />
                                    <span className="text-sm">
                                        <span className="block font-medium">
                                            Allow sending email
                                        </span>
                                        <span className="block text-muted-foreground">
                                            {app.can_send
                                                ? 'This app can send your drafts. Sending cannot be undone.'
                                                : 'Off. The app can read, organize, and write drafts, but you send them yourself.'}
                                        </span>
                                    </span>
                                </label>
                            </li>
                        ))}
                    </ul>
                )}
                <InputError message={error} />
            </section>

            <section className="space-y-6">
                <Heading
                    variant="small"
                    title="Connect an app"
                    description="Add this address to your AI app as a custom connector or MCP server. The app then opens WebMail so you can sign in and approve it."
                />
                <McpSetupGuide serverUrl={server_url} />
                <p className="text-sm text-muted-foreground">
                    Only connect apps you trust. Messages from strangers can
                    contain text written to mislead an AI app, so review
                    anything it wants to send.
                </p>
            </section>
        </>
    );
}
