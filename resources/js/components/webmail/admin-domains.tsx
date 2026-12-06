import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { CircleAlert, CircleCheck, CircleDashed } from 'lucide-react';
import { api } from '@/lib/mail';

export type DomainState = {
    id: number | null;
    name: string;
    primary: boolean;
    addresses: number;
    cloudflare: string;
    resend: string;
};

const cloudflareText: Record<string, string> = {
    readable: 'Cloudflare can read its DNS',
    not_found: 'Not in your Cloudflare account',
    unreadable: 'Cloudflare token can’t read its DNS',
    unchecked: 'Cloudflare not checked yet',
    not_configured: 'No Cloudflare token saved',
    unknown: 'Cloudflare status unknown',
};
const resendText: Record<string, string> = {
    verified: 'verified in Resend',
    pending: 'Resend is verifying it',
    not_started: 'Resend DNS records not added yet',
    partially_verified: 'partly verified in Resend',
    partially_failed: 'Resend verification partly failed',
    failed: 'Resend verification failed',
    temporary_failure: 'Resend had a temporary failure and will retry',
    not_found: 'not added to Resend',
    unchecked: 'Resend not checked yet',
    not_configured: 'no Resend management key saved',
    unknown: 'Resend status unknown',
};
const unchecked = ['unchecked', 'not_configured', 'unknown'];

type DomainCheck = 'done' | 'attention' | 'todo' | 'practice';

const domainCheck = (domain: DomainState, simulation: boolean): DomainCheck =>
    simulation
        ? 'practice'
        : domain.cloudflare === 'readable' && domain.resend === 'verified'
          ? 'done'
          : unchecked.includes(domain.cloudflare) &&
              unchecked.includes(domain.resend)
            ? 'todo'
            : 'attention';

const stateText: Record<DomainCheck, string> = {
    done: 'Ready',
    attention: 'Needs setup',
    todo: 'Not checked',
    practice: 'Practice mode',
};

export function DomainsSection({
    domains,
    simulation,
    checksHref,
}: {
    domains: DomainState[];
    simulation: boolean;
    checksHref: string;
}) {
    const [name, setName] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [message, setMessage] = useState('');
    const send = async (url: string, method: string, body?: unknown) => {
        setBusy(true);
        setError('');
        setMessage('');
        try {
            const result = await api<{ message: string }>(url, method, body);
            setMessage(result.message);
            router.reload();
            return true;
        } catch (cause) {
            setError((cause as Error).message);
            return false;
        } finally {
            setBusy(false);
        }
    };

    return (
        <>
            <div className="section-actions">
                <p>
                    Mail sent to any address on these domains arrives in
                    WebMail. WebMail doesn’t limit how many domains you add;
                    your Cloudflare and Resend plans may.
                </p>
            </div>
            <ul className="setup-checks">
                {domains.map((domain) => {
                    const state = domainCheck(domain, simulation);
                    return (
                        <li key={domain.name} className="setup-check">
                            {state === 'done' ? (
                                <CircleCheck
                                    className="check-done"
                                    size={22}
                                    aria-hidden="true"
                                />
                            ) : state === 'attention' ? (
                                <CircleAlert
                                    className="check-attention"
                                    size={22}
                                    aria-hidden="true"
                                />
                            ) : (
                                <CircleDashed
                                    className="check-todo"
                                    size={22}
                                    aria-hidden="true"
                                />
                            )}
                            <div>
                                <strong>{domain.name}</strong>
                                <p>
                                    {domain.primary && 'Main domain · '}
                                    {domain.addresses}{' '}
                                    {domain.addresses === 1
                                        ? 'address'
                                        : 'addresses'}
                                    {simulation
                                        ? ' · Practice mode: no provider is checked.'
                                        : ` · ${cloudflareText[domain.cloudflare] ?? cloudflareText.unknown}; ${resendText[domain.resend] ?? resendText.unknown}.`}
                                </p>
                            </div>
                            <span className="setup-state">
                                {stateText[state]}
                            </span>
                            {domain.id !== null && domain.addresses === 0 ? (
                                <button
                                    className="text-button"
                                    disabled={busy}
                                    onClick={() =>
                                        void send(
                                            `/admin/domains/${domain.id}`,
                                            'DELETE',
                                        )
                                    }
                                >
                                    Remove
                                    <span className="sr-only">
                                        {' '}
                                        {domain.name}
                                    </span>
                                </button>
                            ) : (
                                <span aria-hidden="true" />
                            )}
                        </li>
                    );
                })}
            </ul>
            {!simulation && (
                <p className="field-help">
                    Statuses come from the last read-only check.{' '}
                    <Link className="inline-link" href={checksHref}>
                        Check Cloudflare and Resend again in Email setup
                    </Link>
                </p>
            )}
            {message && (
                <p role="status" className="notice">
                    {message}
                </p>
            )}
            <section className="admin-subsection">
                <h2>Add a domain</h2>
                <form
                    className="admin-form"
                    onSubmit={async (event) => {
                        event.preventDefault();
                        if (
                            await send('/admin/domains', 'POST', {
                                name,
                            })
                        )
                            setName('');
                    }}
                >
                    <label>
                        Domain name
                        <input
                            value={name}
                            onChange={(event) =>
                                setName(event.target.value.trim().toLowerCase())
                            }
                            required
                            maxLength={253}
                            autoComplete="off"
                            spellCheck={false}
                            inputMode="url"
                            placeholder="yourcompany.org"
                            aria-describedby="new-domain-help"
                        />
                        <small id="new-domain-help">
                            The part after the @, without https://.
                        </small>
                    </label>
                    {error && (
                        <p role="alert" className="error-text">
                            {error}
                        </p>
                    )}
                    <button className="primary" disabled={busy}>
                        {busy ? 'Saving…' : 'Add domain'}
                    </button>
                </form>
                <details className="connection-help">
                    <summary>What else a new domain needs</summary>
                    <ol>
                        <li>
                            Add the domain to the same Cloudflare account as
                            your other domains. Cloudflare’s Free plan is
                            enough.
                        </li>
                        <li>
                            In Cloudflare, turn on Email Routing for it and send
                            its catch-all address to the WebMail Worker. Keep
                            the MX records Cloudflare adds.
                        </li>
                        <li>
                            Give your Cloudflare check token read access to the
                            new zone as well.
                        </li>
                        <li>
                            In Resend, add the domain and add its DNS records in
                            Cloudflare. Keep one SPF record per name: merge
                            Resend’s value into an existing one.
                        </li>
                        <li>
                            Run both checks again in Email setup, then add
                            addresses on the domain under Users or Shared
                            mailboxes.
                        </li>
                    </ol>
                    <a
                        className="inline-link"
                        href="/help/setup#connect-your-own-domain-start-here"
                    >
                        Open the setup guide
                    </a>
                </details>
            </section>
        </>
    );
}
