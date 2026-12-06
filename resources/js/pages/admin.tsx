import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import {
    Activity,
    ArrowLeft,
    ChevronDown,
    CircleAlert,
    CircleCheck,
    CircleDashed,
    Copy,
    Globe,
    HardDrive,
    House,
    Inbox,
    Plug,
    ShieldCheck,
    Users,
    X,
} from 'lucide-react';
import { Brand, IconButton, Sheet } from '@/components/webmail/ui';
import { api } from '@/lib/mail';
import { useMailNavigation } from '@/lib/mail-navigation';
import {
    ImportIncidents,
    type ImportIncidentSummary,
} from '@/components/webmail/admin-import-incidents';
import {
    DomainsSection,
    type DomainState,
} from '@/components/webmail/admin-domains';
import {
    DomainSuffix,
    ProviderConnections,
    type AdminAddress,
    type AdminLimits,
    type AdminMailbox,
    type AdminPerson,
    type DirectoryState,
} from '@/components/webmail/admin-controls';
import {
    DirectoryBanner,
    SharedMailboxesSection,
    UsersSection,
    sizeText,
} from '@/components/webmail/admin-users';

type Meter = {
    provider: string;
    resource: string;
    scope: string;
    used: number | null;
    limit: number | null;
    reserved: number | null;
    unit: string;
    accuracy: string;
    status: string;
    observed_at: string | null;
    resets_at: string | null;
    last_error: string | null;
};
type Delivery = {
    id: string;
    status: string;
    recipients: number;
    last_error: string | null;
    created_at: string;
};
type Setup = {
    domain: string;
    domains: DomainState[];
    receiving: boolean;
    sending_key: boolean;
    sending_enabled: boolean;
    organization_bytes: number;
};
type Props = {
    people: AdminPerson[];
    mailboxes: AdminMailbox[];
    addresses: AdminAddress[];
    limits: AdminLimits;
    directory: DirectoryState;
    meters: Meter[];
    deliveries: Delivery[];
    importIncidents: ImportIncidentSummary;
    audits: {
        id: number;
        action: string;
        target: string;
        created_at: string;
    }[];
    simulation: boolean;
    setup: Setup;
    returnMailbox: number | null;
};

const sections = [
    { key: 'Overview', label: 'Home', icon: House },
    { key: 'Users', label: 'Users', icon: Users },
    { key: 'Shared', label: 'Shared mailboxes', icon: Inbox },
    { key: 'Domains', label: 'Domains', icon: Globe },
    { key: 'Connections', label: 'Email setup', icon: Plug },
    { key: 'Delivery', label: 'Mail activity', icon: Activity },
    { key: 'Usage', label: 'Storage & limits', icon: HardDrive },
    { key: 'Security', label: 'Security log', icon: ShieldCheck },
] as const;
type SectionKey = (typeof sections)[number]['key'];
const legacySections: Record<string, SectionKey> = {
    People: 'Users',
    Mailboxes: 'Users',
};
const sectionHref = (key: SectionKey) =>
    key === 'Connections'
        ? '/admin/connection-settings'
        : `/admin?section=${key}`;

const deliveryText: Record<string, string> = {
    queued: 'Waiting to send',
    dispatching: 'Sending',
    accepted: 'Sent · waiting for the delivery report',
    delivered: 'Delivered',
    partially_delivered: 'Delivered to some recipients',
    deferred: 'Delayed by the recipient’s mail server',
    bounced: 'Bounced',
    complained: 'Marked as spam by a recipient',
    failed: 'Not sent',
    delivery_failed: 'Not delivered',
    uncertain: 'Not sure it was sent. Don’t send it again until it’s checked.',
    held: 'Held: the sending limit was reached',
};
const problemStatuses = [
    'bounced',
    'complained',
    'failed',
    'delivery_failed',
    'uncertain',
];

const auditText: Record<string, string> = {
    'user.created': 'Added a person',
    'user.suspended': 'Suspended an account',
    'user.reinstated': 'Reinstated an account',
    'user.sessions_revoked': 'Signed a person out everywhere',
    'user.password_reset': 'Reset a password',
    'user.password_recovered': 'Password reset with a recovery code',
    'user.recovery_email_set': 'Set a recovery email',
    'user.recovery_email_removed': 'Removed a recovery email',
    'mailbox.created': 'Created a mailbox',
    'mailbox.quota_changed': 'Changed a storage limit',
    'address.created': 'Added an address',
    'address.enabled': 'Turned an address on',
    'address.disabled': 'Turned an address off',
    'mailbox.membership_changed': 'Changed who can use a mailbox',
    'connection.updated': 'Changed email setup',
    'connection.cleared': 'Removed an email setup value',
    'connection.checked': 'Checked a connection',
    'domain.added': 'Added a domain',
    'domain.removed': 'Removed a domain',
    'message.exported': 'Downloaded an original message',
    'messages.permanently_deleted': 'Emptied the trash',
};

export default function Admin(props: Props) {
    const navigation = useMailNavigation();
    const page = usePage();
    const actor = page.props.auth.user;
    const requested = page.url.startsWith('/admin/connection-settings')
        ? 'Connections'
        : (new URL(page.url, location.origin).searchParams.get('section') ??
          'Overview');
    const section: SectionKey =
        legacySections[requested] ??
        (sections.some((item) => item.key === requested)
            ? (requested as SectionKey)
            : 'Overview');
    const current = sections.find((item) => item.key === section)!;
    const [navigationOpen, setNavigationOpen] = useState(false);
    const [create, setCreate] = useState(false);
    const [message, setMessage] = useState('');

    const sectionNavigation = sections.map(({ key, label, icon: Icon }) => (
        <Link
            key={key}
            href={sectionHref(key)}
            preserveState={key !== 'Connections'}
            aria-current={section === key ? 'page' : undefined}
            className={`nav-item ${section === key ? 'active' : ''}`}
            onClick={() => setNavigationOpen(false)}
        >
            <Icon size={19} aria-hidden="true" />
            {label}
        </Link>
    ));

    return (
        <div className="admin-app">
            <Head title={`Admin · ${current.label}`} />
            <header className="admin-header">
                <Brand />
                <span className="admin-mode">Administration</span>
                <Link
                    className="secondary"
                    href={
                        navigation.location?.url ??
                        (props.returnMailbox
                            ? `/mail/${props.returnMailbox}`
                            : '/mail')
                    }
                >
                    <ArrowLeft size={17} />
                    <span>Back to mail</span>
                </Link>
            </header>
            <button
                className="admin-menu-toggle"
                aria-label={`${current.label}. Choose another section`}
                onClick={() => setNavigationOpen(true)}
            >
                <current.icon size={20} aria-hidden="true" />
                {current.label}
                <ChevronDown size={18} aria-hidden="true" />
            </button>
            <div className="admin-grid">
                <nav className="admin-nav" aria-label="Administration sections">
                    {sectionNavigation}
                </nav>
                <main className="admin-main" tabIndex={-1}>
                    <div className="admin-title">
                        <h1>{current.label}</h1>
                    </div>
                    {section !== 'Connections' && section !== 'Overview' && (
                        <DirectoryBanner directory={props.directory} />
                    )}
                    {message && (
                        <div className="notice" role="status">
                            {message}
                            <IconButton
                                icon={X}
                                label="Dismiss message"
                                onClick={() => setMessage('')}
                            />
                        </div>
                    )}
                    {section === 'Overview' && (
                        <Home {...props} onAddPerson={() => setCreate(true)} />
                    )}
                    {section === 'Users' && (
                        <UsersSection
                            people={props.people}
                            boxes={props.mailboxes}
                            addresses={props.addresses}
                            limits={props.limits}
                            actor={actor.id}
                            onAdd={() => setCreate(true)}
                        />
                    )}
                    {section === 'Shared' && (
                        <SharedMailboxesSection
                            people={props.people}
                            boxes={props.mailboxes}
                            addresses={props.addresses}
                            limits={props.limits}
                            actor={actor.id}
                        />
                    )}
                    {section === 'Domains' && (
                        <DomainsSection
                            domains={props.setup.domains}
                            simulation={props.simulation}
                            checksHref={sectionHref('Connections')}
                        />
                    )}
                    {section === 'Connections' && (
                        <ProviderConnections owner={actor.role === 'owner'} />
                    )}
                    {section === 'Delivery' && (
                        <>
                            <ImportIncidents summary={props.importIncidents} />
                            <h2>Sent mail</h2>
                            {props.deliveries.length === 0 ? (
                                <p className="admin-empty">
                                    Nothing sent yet. Messages people send
                                    appear here with their delivery result.
                                </p>
                            ) : (
                                props.deliveries.map((delivery) => (
                                    <div
                                        className="delivery-row"
                                        key={delivery.id}
                                    >
                                        <div>
                                            <strong
                                                className={
                                                    problemStatuses.includes(
                                                        delivery.status,
                                                    )
                                                        ? 'error-text'
                                                        : undefined
                                                }
                                            >
                                                {deliveryText[
                                                    delivery.status
                                                ] ?? delivery.status}
                                            </strong>
                                            <p>
                                                To {delivery.recipients}{' '}
                                                {delivery.recipients === 1
                                                    ? 'recipient'
                                                    : 'recipients'}{' '}
                                                ·{' '}
                                                {new Date(
                                                    delivery.created_at,
                                                ).toLocaleString()}
                                            </p>
                                            {delivery.last_error && (
                                                <p className="error-text">
                                                    {delivery.last_error}
                                                </p>
                                            )}
                                        </div>
                                    </div>
                                ))
                            )}
                        </>
                    )}
                    {section === 'Usage' && <Usage meters={props.meters} />}
                    {section === 'Security' && (
                        <SecurityLog
                            audits={props.audits}
                            people={props.people}
                        />
                    )}
                </main>
            </div>
            <Sheet
                open={navigationOpen}
                onClose={() => setNavigationOpen(false)}
                title="Administration"
                side="left"
            >
                <nav
                    className="admin-drawer-nav"
                    aria-label="Administration sections"
                >
                    {sectionNavigation}
                </nav>
            </Sheet>
            {create && (
                <AddPerson
                    domains={props.limits.domains}
                    onClose={() => setCreate(false)}
                    onCreated={(text) => setMessage(text)}
                />
            )}
        </div>
    );
}

type CheckState = 'done' | 'todo' | 'attention' | 'practice';

function Home(props: Props & { onAddPerson: () => void }) {
    const { setup, directory, simulation } = props;
    const receivingWorks = ['synced', 'simulated'].includes(directory.status);
    const [publishing, setPublishing] = useState(false);
    const publish = async () => {
        setPublishing(true);
        try {
            await api('/admin/directory/sync', 'POST', {});
        } catch {
            // The reloaded directory status shows the result.
        } finally {
            setPublishing(false);
            router.reload();
        }
    };
    const problems =
        props.importIncidents.unresolved +
        props.deliveries.filter((item) => problemStatuses.includes(item.status))
            .length;
    const used = props.mailboxes.reduce((sum, box) => sum + box.used_bytes, 0);
    const checks: {
        title: string;
        state: CheckState;
        detail: string;
        action?: { label: string; href?: string; onClick?: () => void };
    }[] = [
        {
            title: 'Receiving mail',
            state:
                !simulation && !setup.receiving
                    ? 'todo'
                    : !receivingWorks
                      ? 'attention'
                      : simulation
                        ? 'practice'
                        : 'done',
            detail:
                !simulation && !setup.receiving
                    ? `Connect the receiving service so mail sent to @${setup.domain} arrives here.`
                    : !receivingWorks
                      ? 'Some addresses aren’t active on the receiving service yet.'
                      : simulation
                        ? 'Practice mode: only fictional mail appears.'
                        : `Working for ${directory.count} ${directory.count === 1 ? 'address' : 'addresses'} ${setup.domains.length > 1 ? `on ${setup.domains.length} domains` : `at @${setup.domain}`}.`,
            action:
                !simulation && !setup.receiving
                    ? {
                          label: 'Set up receiving',
                          href: sectionHref('Connections'),
                      }
                    : !receivingWorks
                      ? {
                            label: publishing
                                ? 'Updating…'
                                : 'Update addresses',
                            onClick: () => void publish(),
                        }
                      : undefined,
        },
        {
            title: 'Sending mail',
            state: simulation
                ? 'practice'
                : !setup.sending_key
                  ? 'todo'
                  : setup.sending_enabled
                    ? 'done'
                    : 'attention',
            detail: simulation
                ? 'Practice mode: nothing leaves WebMail.'
                : !setup.sending_key
                  ? 'Connect Resend so people can send mail.'
                  : setup.sending_enabled
                    ? 'On. Each message shows its delivery result.'
                    : 'Sending is turned off on the server. Ask your technical contact to turn it on.',
            action:
                !simulation && !setup.sending_key
                    ? {
                          label: 'Set up sending',
                          href: sectionHref('Connections'),
                      }
                    : undefined,
        },
        {
            title: 'People',
            state: props.people.length > 1 ? 'done' : 'todo',
            detail: `${props.people.length} of ${props.limits.max_users} people can sign in.`,
            action: { label: 'Add person', onClick: props.onAddPerson },
        },
        {
            title: 'Problems',
            state: problems === 0 ? 'done' : 'attention',
            detail:
                problems === 0
                    ? 'Nothing needs attention.'
                    : `${problems} ${problems === 1 ? 'item needs' : 'items need'} attention.`,
            action:
                problems === 0
                    ? undefined
                    : { label: 'Review', href: sectionHref('Delivery') },
        },
        {
            title: 'Storage',
            state:
                setup.organization_bytes > 0 &&
                used / setup.organization_bytes >= 0.85
                    ? 'attention'
                    : 'done',
            detail: `${sizeText(used)} of ${sizeText(setup.organization_bytes)} used by all mailboxes.`,
            action: { label: 'Details', href: sectionHref('Usage') },
        },
    ];
    const next = checks.find(
        (check) => check.state === 'todo' || check.state === 'attention',
    );
    const icon = (state: CheckState) =>
        state === 'done' ? (
            <CircleCheck className="check-done" size={22} aria-hidden="true" />
        ) : state === 'attention' ? (
            <CircleAlert
                className="check-attention"
                size={22}
                aria-hidden="true"
            />
        ) : (
            <CircleDashed className="check-todo" size={22} aria-hidden="true" />
        );
    const stateText: Record<CheckState, string> = {
        done: 'Done',
        todo: 'Not set up',
        attention: 'Needs attention',
        practice: 'Practice mode',
    };
    return (
        <>
            {next ? (
                <div className="admin-next">
                    <p>
                        <strong>Next step:</strong> {next.detail}
                    </p>
                    {next.action &&
                        (next.action.href ? (
                            <Link className="primary" href={next.action.href}>
                                {next.action.label}
                            </Link>
                        ) : (
                            <button
                                className="primary"
                                onClick={next.action.onClick}
                            >
                                {next.action.label}
                            </button>
                        ))}
                </div>
            ) : (
                <div className="admin-next admin-next-done">
                    <p>
                        <strong>Everything is set up.</strong> Mail is arriving
                        and sending normally.
                    </p>
                </div>
            )}
            <ul className="setup-checks">
                {checks.map((check) => (
                    <li key={check.title} className="setup-check">
                        {icon(check.state)}
                        <div>
                            <strong>{check.title}</strong>
                            <p>{check.detail}</p>
                        </div>
                        <span className="setup-state">
                            {stateText[check.state]}
                        </span>
                        {check.action &&
                            (check.action.href ? (
                                <Link
                                    className="text-button"
                                    href={check.action.href}
                                >
                                    {check.action.label}
                                </Link>
                            ) : (
                                <button
                                    className="text-button"
                                    onClick={check.action.onClick}
                                >
                                    {check.action.label}
                                </button>
                            ))}
                    </li>
                ))}
            </ul>
            <details className="admin-details">
                <summary>Technical details</summary>
                <p>
                    Incoming mail: Cloudflare Email Routing → WebMail’s
                    Cloudflare Worker, which keeps each message until WebMail
                    has saved it. Outgoing mail: Resend. Free tiers only; paid
                    services and automatic upgrades are off, so availability
                    depends on each provider’s free capacity.
                </p>
            </details>
        </>
    );
}

const meterTitle = (resource: string) =>
    resource === 'Outgoing email · daily'
        ? 'Emails sent in the last 24 hours'
        : resource === 'Outgoing email · monthly'
          ? 'Emails sent this month'
          : resource === 'Database footprint'
            ? 'Mail storage'
            : resource;

function Usage({ meters }: { meters: Meter[] }) {
    const main = meters.filter((meter) => meter.status !== 'unavailable');
    const other = meters.filter((meter) => meter.status === 'unavailable');
    return (
        <>
            <p className="section-intro">
                Sending pauses at 95% of a limit, so messages already on their
                way are never cut off. Your drafts are kept.
            </p>
            <div className="usage-list">
                {main.map((meter) => (
                    <UsageMeter key={meter.resource} meter={meter} />
                ))}
            </div>
            {other.length > 0 && (
                <details className="admin-details">
                    <summary>Hosting details</summary>
                    <p>
                        WebMail can’t measure these. Check them in each
                        provider’s dashboard:{' '}
                        {other.map((meter) => meter.resource).join(', ')}.
                    </p>
                </details>
            )}
        </>
    );
}

export function UsageMeter({ meter }: { meter: Meter }) {
    const percentage =
        meter.used !== null && meter.limit !== null && meter.limit > 0
            ? (meter.used / meter.limit) * 100
            : null;
    const severity =
        percentage === null
            ? null
            : percentage >= 100
              ? 'Full'
              : percentage >= 95
                ? 'Sending paused'
                : percentage >= 85
                  ? 'Almost full'
                  : percentage >= 70
                    ? 'Getting close'
                    : 'Fine';
    const amount = (value: number) =>
        meter.unit === 'bytes' ? sizeText(value) : value.toLocaleString();
    const unit = meter.unit === 'bytes' ? '' : ' emails';
    return (
        <section className="usage-meter">
            <div className="meter-heading">
                <div>
                    <h2>{meterTitle(meter.resource)}</h2>
                    <p>
                        {meter.accuracy === 'provider_reported'
                            ? `Reported by ${meter.provider}`
                            : meter.accuracy === 'locally_measured'
                              ? 'Measured by WebMail'
                              : 'Not available'}
                        {meter.status === 'stale' && ' · may be out of date'}
                    </p>
                </div>
                <span
                    className={`status-pill ${percentage !== null && percentage >= 70 ? 'warning' : ''}`}
                >
                    {meter.status === 'stale'
                        ? 'Out of date'
                        : (severity ?? 'Not available')}
                </span>
            </div>
            {percentage !== null ? (
                <>
                    <div className="meter-values">
                        <strong>
                            {amount(meter.used!)}
                            <span>
                                {' '}
                                of {amount(meter.limit!)}
                                {unit}
                            </span>
                        </strong>
                        <span>
                            {percentage > 0 && percentage < 1
                                ? '<1'
                                : percentage.toFixed(0)}
                            %
                        </span>
                    </div>
                    <progress
                        value={Math.min(meter.used!, meter.limit!)}
                        max={meter.limit!}
                        aria-label={`${meterTitle(meter.resource)}`}
                    />
                    <p>
                        {amount(Math.max(0, meter.limit! - meter.used!))}
                        {unit} left
                        {meter.reserved
                            ? ` · ${meter.reserved} still being sent`
                            : ''}
                        {meter.resets_at
                            ? ` · resets ${new Date(meter.resets_at).toLocaleString()}`
                            : ''}
                    </p>
                </>
            ) : (
                <p className="unavailable-value">
                    No measurement yet. Unknown isn’t the same as zero.
                </p>
            )}
            {meter.unit === 'bytes' && meter.last_error && (
                <details className="admin-details">
                    <summary>About this limit</summary>
                    <p>{meter.last_error}</p>
                </details>
            )}
            {meter.unit !== 'bytes' && meter.last_error && (
                <p className="field-help">{meter.last_error}</p>
            )}
        </section>
    );
}

function SecurityLog({
    audits,
    people,
}: {
    audits: Props['audits'];
    people: AdminPerson[];
}) {
    const who = (action: string, target: string) =>
        action.startsWith('user.')
            ? people.find((person) => String(person.id) === target)?.name
            : undefined;
    return (
        <>
            <div className="readiness-row">
                <div>
                    <strong>2-Step Verification is required here</strong>
                    <p>
                        Administration only opens after a password and a code,
                        or on a device you trusted.
                    </p>
                </div>
                <Link className="secondary" href="/settings/security">
                    Your security settings
                </Link>
            </div>
            <h2>Recent changes</h2>
            {audits.length === 0 ? (
                <p className="admin-empty">No changes yet.</p>
            ) : (
                <ul className="audit-list">
                    {audits.map((audit) => (
                        <li key={audit.id} className="readiness-row">
                            <span>
                                {auditText[audit.action] ?? audit.action}
                                {who(audit.action, audit.target) && (
                                    <small>
                                        {who(audit.action, audit.target)}
                                    </small>
                                )}
                            </span>
                            <time dateTime={audit.created_at}>
                                {new Date(audit.created_at).toLocaleString()}
                            </time>
                        </li>
                    ))}
                </ul>
            )}
        </>
    );
}

function AddPerson({
    domains,
    onClose,
    onCreated,
}: {
    domains: string[];
    onClose: () => void;
    onCreated: (message: string) => void;
}) {
    const [name, setName] = useState('');
    const [address, setAddress] = useState('');
    const [domain, setDomain] = useState(domains[0] ?? '');
    const [password, setPassword] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [created, setCreated] = useState<string | null>(null);
    const [copied, setCopied] = useState(false);
    const generate = () => {
        const alphabet =
            'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789';
        const bytes = crypto.getRandomValues(new Uint8Array(14));
        setPassword(
            Array.from(bytes, (byte) => alphabet[byte % alphabet.length]).join(
                '',
            ),
        );
    };
    const details = `WebMail: ${location.origin}\nEmail: ${address}@${domain}\nPassword: ${password}`;
    return (
        <Sheet open onClose={onClose} title="Add a person">
            {created ? (
                <div className="admin-form">
                    <p role="status">
                        {created} Share these sign-in details privately, for
                        example in person or by phone.
                    </p>
                    <pre className="signin-details">{details}</pre>
                    <button
                        className="primary"
                        onClick={async () => {
                            await navigator.clipboard.writeText(details);
                            setCopied(true);
                        }}
                    >
                        <Copy size={16} />
                        {copied ? 'Copied' : 'Copy sign-in details'}
                    </button>
                    <button className="secondary" onClick={onClose}>
                        Done
                    </button>
                </div>
            ) : (
                <form
                    className="admin-form"
                    onSubmit={async (event) => {
                        event.preventDefault();
                        setBusy(true);
                        setError('');
                        try {
                            const result = await api<{ message: string }>(
                                '/admin/people',
                                'POST',
                                { name, address, domain, password },
                            );
                            setCreated(result.message);
                            onCreated(`${name} was added.`);
                            router.reload();
                        } catch (cause) {
                            setError((cause as Error).message);
                        } finally {
                            setBusy(false);
                        }
                    }}
                >
                    <label>
                        Full name
                        <input
                            value={name}
                            onChange={(event) => setName(event.target.value)}
                            required
                            maxLength={80}
                            autoComplete="off"
                        />
                    </label>
                    <label>
                        Email address
                        <span className="address-input">
                            <input
                                value={address}
                                onChange={(event) =>
                                    setAddress(event.target.value.toLowerCase())
                                }
                                required
                                pattern="[a-z0-9][a-z0-9._\-]{0,63}"
                                maxLength={64}
                                autoComplete="off"
                                placeholder="sam"
                                aria-describedby="new-person-domain"
                            />
                            <DomainSuffix
                                id="new-person-domain"
                                domains={domains}
                                value={domain}
                                onChange={setDomain}
                            />
                        </span>
                    </label>
                    <label>
                        First password
                        <span className="address-input">
                            <input
                                value={password}
                                onChange={(event) =>
                                    setPassword(event.target.value)
                                }
                                required
                                minLength={8}
                                maxLength={128}
                                autoComplete="off"
                                spellCheck={false}
                            />
                            <button
                                type="button"
                                className="text-button"
                                onClick={generate}
                            >
                                Generate
                            </button>
                        </span>
                        <small>
                            8 or more characters. They can change it after
                            signing in.
                        </small>
                    </label>
                    {error && (
                        <p role="alert" className="error-text">
                            {error}
                        </p>
                    )}
                    <button className="primary" disabled={busy}>
                        {busy ? 'Adding…' : 'Add person'}
                    </button>
                </form>
            )}
        </Sheet>
    );
}
