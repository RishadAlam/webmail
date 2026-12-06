import { router } from '@inertiajs/react';
import { useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { api } from '@/lib/mail';

export type TrustedDevice = {
    id: number;
    label: string;
    current: boolean;
    last_used_at: string | null;
    expires_at: string;
};

const dateText = (value: string | null) =>
    value
        ? new Date(value).toLocaleDateString(undefined, {
              day: 'numeric',
              month: 'short',
              year: 'numeric',
          })
        : 'Not used yet';

const reload = () =>
    router.reload({ only: ['recoveryEmail', 'trustedDevices'] });

export function RecoveryEmail({
    recoveryEmail,
    webmailDomains,
}: {
    recoveryEmail: string | null;
    webmailDomains: string[];
}) {
    const [editing, setEditing] = useState(!recoveryEmail);
    const [email, setEmail] = useState('');
    const [code, setCode] = useState('');
    const [sentTo, setSentTo] = useState<string | null>(null);
    const [error, setError] = useState('');
    const [status, setStatus] = useState('');
    const [busy, setBusy] = useState(false);

    const run = async (action: () => Promise<void>) => {
        setBusy(true);
        setError('');
        try {
            await action();
        } catch (cause) {
            setError((cause as Error).message);
        } finally {
            setBusy(false);
        }
    };

    return (
        <section className="space-y-6">
            <Heading
                variant="small"
                title="Recovery email"
                description={`Where we send a code if you forget your password. Use an address outside ${webmailDomains.map((domain) => `@${domain}`).join(', ') || 'WebMail'}, such as your Gmail.`}
            />
            {status && (
                <p role="status" className="text-sm text-muted-foreground">
                    {status}
                </p>
            )}
            {!editing && recoveryEmail ? (
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <p className="text-sm font-medium break-all">
                        {recoveryEmail}
                    </p>
                    <div className="flex gap-2">
                        <Button
                            variant="secondary"
                            onClick={() => {
                                setStatus('');
                                setEditing(true);
                            }}
                        >
                            Change
                        </Button>
                        <Button
                            variant="ghost"
                            disabled={busy}
                            onClick={() =>
                                run(async () => {
                                    await api(
                                        '/settings/recovery-email',
                                        'DELETE',
                                    );
                                    setStatus(
                                        'Recovery email removed. You can’t reset a forgotten password yourself until you add one.',
                                    );
                                    setEditing(true);
                                    reload();
                                })
                            }
                        >
                            Remove
                        </Button>
                    </div>
                </div>
            ) : sentTo ? (
                <form
                    className="grid gap-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        void run(async () => {
                            await api(
                                '/settings/recovery-email/verify',
                                'POST',
                                {
                                    code,
                                },
                            );
                            setStatus(`Recovery email set to ${sentTo}.`);
                            setSentTo(null);
                            setCode('');
                            setEmail('');
                            setEditing(false);
                            reload();
                        });
                    }}
                >
                    <div className="grid gap-2">
                        <Label htmlFor="recovery-email-code">
                            Code sent to {sentTo}
                        </Label>
                        <Input
                            id="recovery-email-code"
                            inputMode="numeric"
                            autoComplete="one-time-code"
                            maxLength={6}
                            value={code}
                            onChange={(event) =>
                                setCode(event.target.value.replace(/\D/g, ''))
                            }
                            aria-invalid={Boolean(error)}
                            aria-describedby={
                                error ? 'recovery-email-error' : undefined
                            }
                            required
                            autoFocus
                        />
                        <InputError id="recovery-email-error" message={error} />
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <Button disabled={busy || code.length !== 6}>
                            Verify
                        </Button>
                        <Button
                            type="button"
                            variant="ghost"
                            onClick={() => {
                                setSentTo(null);
                                setError('');
                            }}
                        >
                            Use a different address
                        </Button>
                    </div>
                </form>
            ) : (
                <form
                    className="grid gap-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        void run(async () => {
                            await api('/settings/recovery-email', 'POST', {
                                email,
                            });
                            setSentTo(email.trim().toLowerCase());
                        });
                    }}
                >
                    <div className="grid gap-2">
                        <Label htmlFor="recovery-email">Email address</Label>
                        <Input
                            id="recovery-email"
                            type="email"
                            inputMode="email"
                            autoComplete="email"
                            value={email}
                            onChange={(event) => setEmail(event.target.value)}
                            aria-invalid={Boolean(error)}
                            aria-describedby={
                                error ? 'recovery-email-error' : undefined
                            }
                            required
                        />
                        <InputError id="recovery-email-error" message={error} />
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <Button disabled={busy || !email.trim()}>
                            {busy ? 'Sending…' : 'Send code'}
                        </Button>
                        {recoveryEmail && (
                            <Button
                                type="button"
                                variant="ghost"
                                onClick={() => {
                                    setEditing(false);
                                    setError('');
                                }}
                            >
                                Cancel
                            </Button>
                        )}
                    </div>
                </form>
            )}
        </section>
    );
}

export function TrustedDevices({ devices }: { devices: TrustedDevice[] }) {
    const [error, setError] = useState('');
    const [busy, setBusy] = useState(false);
    const remove = async (url: string) => {
        setBusy(true);
        setError('');
        try {
            await api(url, 'DELETE');
            reload();
        } catch (cause) {
            setError((cause as Error).message);
        } finally {
            setBusy(false);
        }
    };
    return (
        <section className="space-y-6">
            <Heading
                variant="small"
                title="Devices you trust"
                description="These devices skip the 6-digit code for 30 days after you chose “Don’t ask again on this device”. Remove any you no longer use."
            />
            {devices.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    No trusted devices. Every sign-in asks for a code.
                </p>
            ) : (
                <ul className="divide-y rounded-md border">
                    {devices.map((device) => (
                        <li
                            key={device.id}
                            className="flex flex-wrap items-center justify-between gap-3 p-4"
                        >
                            <div className="min-w-0">
                                <p className="text-sm font-medium">
                                    {device.label}
                                    {device.current && ' · This device'}
                                </p>
                                <p className="text-sm text-muted-foreground">
                                    Last used {dateText(device.last_used_at)} ·
                                    Trusted until {dateText(device.expires_at)}
                                </p>
                            </div>
                            <Button
                                variant="ghost"
                                disabled={busy}
                                onClick={() =>
                                    remove(
                                        `/settings/trusted-devices/${device.id}`,
                                    )
                                }
                                aria-label={`Remove ${device.label}`}
                            >
                                Remove
                            </Button>
                        </li>
                    ))}
                </ul>
            )}
            {devices.length > 1 && (
                <Button
                    variant="secondary"
                    disabled={busy}
                    onClick={() => remove('/settings/trusted-devices')}
                >
                    Remove all devices
                </Button>
            )}
            <InputError message={error} />
        </section>
    );
}
