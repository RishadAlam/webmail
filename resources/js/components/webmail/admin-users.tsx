import { Link, router } from '@inertiajs/react';
import {
    ChevronRight,
    Inbox,
    Plus,
    RefreshCw,
    ShieldCheck,
    TriangleAlert,
} from 'lucide-react';
import { useState } from 'react';
import {
    MailboxEditor,
    NewMailbox,
    OwnMailbox,
    type AdminAddress,
    type AdminLimits,
    type AdminMailbox,
    type AdminPerson,
    type DirectoryState,
} from '@/components/webmail/admin-controls';
import { Sheet } from '@/components/webmail/ui';
import { api, initials } from '@/lib/mail';

export const sizeText = (bytes: number) =>
    bytes >= 1024 ** 3
        ? `${(bytes / 1024 ** 3).toFixed(1)} GB`
        : bytes >= 1024 ** 2
          ? `${(bytes / 1024 ** 2).toFixed(1)} MB`
          : `${Math.max(0, Math.round(bytes / 1024))} KB`;

const roleText = (role: string) =>
    role === 'owner' ? 'Owner' : role === 'admin' ? 'Administrator' : 'Member';

export const personalMailbox = (person: AdminPerson, boxes: AdminMailbox[]) =>
    boxes.find((box) => box.email.toLowerCase() === person.email.toLowerCase());

export function DirectoryBanner({ directory }: { directory: DirectoryState }) {
    const [busy, setBusy] = useState(false);
    if (directory.status !== 'failed' && directory.status !== 'pending')
        return null;
    return (
        <div className="admin-banner" role="status">
            <TriangleAlert size={20} aria-hidden="true" />
            <div>
                <strong>Some addresses can’t receive mail yet</strong>
                <p>
                    {directory.status === 'failed'
                        ? `WebMail couldn’t update the receiving service.${directory.last_error ? ` ${directory.last_error}` : ''}`
                        : 'Recent address changes haven’t reached the receiving service.'}
                </p>
            </div>
            <button
                className="secondary"
                disabled={busy}
                onClick={async () => {
                    setBusy(true);
                    try {
                        await api('/admin/directory/sync', 'POST', {});
                    } catch {
                        // The reloaded directory status shows the outcome.
                    } finally {
                        setBusy(false);
                        router.reload();
                    }
                }}
            >
                <RefreshCw size={16} />
                {busy ? 'Updating…' : 'Update now'}
            </button>
        </div>
    );
}

export function UsersSection({
    people,
    boxes,
    addresses,
    limits,
    actor,
    onAdd,
}: {
    people: AdminPerson[];
    boxes: AdminMailbox[];
    addresses: AdminAddress[];
    limits: AdminLimits;
    actor: number;
    onAdd: () => void;
}) {
    const [selected, setSelected] = useState<number | null>(null);
    const person = people.find((item) => item.id === selected);
    const me = people.find((item) => item.id === actor);
    const needsOwnMailbox =
        me !== undefined &&
        limits.domains.some((domain) =>
            me.email.toLowerCase().endsWith(`@${domain}`),
        ) &&
        !boxes.some((box) =>
            box.members.some((member) => member.id === actor),
        ) &&
        boxes.length < limits.max_mailboxes;
    return (
        <>
            {needsOwnMailbox && <OwnMailbox person={me} limits={limits} />}
            <div className="section-actions">
                <p>
                    {people.length} of {limits.max_users} people. Each person
                    gets their own{' '}
                    {limits.domains.length > 1
                        ? 'address on one of your domains'
                        : `@${limits.domain} address`}
                    .
                </p>
                <button
                    className="primary"
                    onClick={onAdd}
                    disabled={people.length >= limits.max_users}
                >
                    <Plus size={17} />
                    Add person
                </button>
            </div>
            <ul className="user-list">
                {people.map((item) => {
                    const box = personalMailbox(item, boxes);
                    return (
                        <li key={item.id}>
                            <button
                                className="user-row"
                                onClick={() => setSelected(item.id)}
                            >
                                <span
                                    className="sender-avatar"
                                    aria-hidden="true"
                                >
                                    {initials(item.name)}
                                </span>
                                <span className="user-identity">
                                    <strong>
                                        {item.name}
                                        {item.id === actor && ' (you)'}
                                    </strong>
                                    <small>{item.email}</small>
                                </span>
                                <span className="user-facts">
                                    <span>{roleText(item.role)}</span>
                                    <span
                                        className={
                                            item.active ? '' : 'user-warning'
                                        }
                                    >
                                        {item.active ? 'Active' : 'Suspended'}
                                    </span>
                                    <span>
                                        {box
                                            ? `${sizeText(box.used_bytes)} of ${sizeText(box.quota_bytes)}`
                                            : 'No mailbox'}
                                    </span>
                                </span>
                                <ChevronRight size={18} aria-hidden="true" />
                            </button>
                        </li>
                    );
                })}
            </ul>
            {person && (
                <UserSheet
                    key={person.id}
                    person={person}
                    box={personalMailbox(person, boxes)}
                    boxes={boxes}
                    addresses={addresses}
                    people={people}
                    limits={limits}
                    actor={actor}
                    onClose={() => setSelected(null)}
                />
            )}
        </>
    );
}

function UserSheet({
    person,
    box,
    boxes,
    addresses,
    people,
    limits,
    actor,
    onClose,
}: {
    person: AdminPerson;
    box: AdminMailbox | undefined;
    boxes: AdminMailbox[];
    addresses: AdminAddress[];
    people: AdminPerson[];
    limits: AdminLimits;
    actor: number;
    onClose: () => void;
}) {
    const [editing, setEditing] = useState(false);
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState('');
    const [confirmSuspend, setConfirmSuspend] = useState(false);
    const [adminPassword, setAdminPassword] = useState('');
    const manageable = person.role === 'member' && person.id !== actor;
    const shared = boxes.filter(
        (item) =>
            item.id !== box?.id &&
            item.members.some((member) => member.id === person.id),
    );
    const run = async (action: () => Promise<string>) => {
        setBusy(true);
        setMessage('');
        try {
            setMessage(await action());
            router.reload();
            return true;
        } catch (cause) {
            setMessage((cause as Error).message);
            return false;
        } finally {
            setBusy(false);
        }
    };

    if (editing && box)
        return (
            <MailboxEditor
                box={box}
                addresses={addresses.filter(
                    (address) => address.mailbox_id === box.id,
                )}
                people={people}
                actor={actor}
                limits={limits}
                onClose={() => setEditing(false)}
            />
        );

    return (
        <Sheet open onClose={onClose} title={person.name}>
            <div className="user-sheet-summary">
                <span className="sender-avatar" aria-hidden="true">
                    {initials(person.name)}
                </span>
                <div>
                    <p className="break-anywhere">{person.email}</p>
                    <small>
                        {roleText(person.role)} ·{' '}
                        {person.active ? 'Active' : 'Suspended'} ·{' '}
                        {person.two_factor_confirmed_at
                            ? '2-Step Verification on'
                            : '2-Step Verification off'}
                    </small>
                </div>
            </div>
            {message && (
                <p className="notice" role="status">
                    {message}
                </p>
            )}

            <section className="admin-subsection">
                <h3>Mailbox</h3>
                {box ? (
                    <>
                        <p>
                            {sizeText(box.used_bytes)} of{' '}
                            {sizeText(box.quota_bytes)} used
                        </p>
                        <progress
                            value={box.used_bytes}
                            max={box.quota_bytes}
                            aria-label={`${person.name} storage`}
                        />
                        <button
                            className="secondary"
                            onClick={() => setEditing(true)}
                        >
                            Storage limit and extra addresses
                        </button>
                    </>
                ) : (
                    <p>No personal mailbox.</p>
                )}
                {shared.length > 0 && (
                    <p className="field-help">
                        Also reads:{' '}
                        {shared.map((item) => item.email).join(', ')}
                    </p>
                )}
            </section>

            {person.id === actor && (
                <section className="admin-subsection">
                    <h3>Your sign-in</h3>
                    <p>
                        Change your own password, recovery email and 2-Step
                        Verification in Settings.
                    </p>
                    <Link className="secondary" href="/settings/security">
                        <ShieldCheck size={16} />
                        Open security settings
                    </Link>
                </section>
            )}

            {manageable && (
                <>
                    <section className="admin-subsection admin-form">
                        <h3>Account</h3>
                        <label>
                            Your password
                            <input
                                type="password"
                                value={adminPassword}
                                onChange={(event) =>
                                    setAdminPassword(event.target.value)
                                }
                                autoComplete="current-password"
                            />
                            <small>
                                Needed once to change this person’s password or
                                recovery email.
                            </small>
                        </label>
                    </section>
                    <form
                        className="admin-form admin-subsection"
                        onSubmit={async (event) => {
                            event.preventDefault();
                            const form = event.currentTarget;
                            const data = new FormData(form);
                            if (
                                await run(async () => {
                                    await api(
                                        `/admin/people/${person.id}/password`,
                                        'PUT',
                                        {
                                            current_password: adminPassword,
                                            password: data.get('password'),
                                            password_confirmation: data.get(
                                                'password_confirmation',
                                            ),
                                        },
                                    );
                                    return 'Password changed and every device signed out. Share the new password privately. 2-Step Verification is still required.';
                                })
                            )
                                form.reset();
                        }}
                    >
                        <h4>Reset password</h4>
                        <label>
                            New password
                            <input
                                name="password"
                                type="password"
                                autoComplete="new-password"
                                minLength={8}
                                maxLength={128}
                                required
                            />
                        </label>
                        <label>
                            Confirm new password
                            <input
                                name="password_confirmation"
                                type="password"
                                autoComplete="new-password"
                                minLength={8}
                                maxLength={128}
                                required
                            />
                        </label>
                        <button
                            className="primary"
                            disabled={busy || !adminPassword}
                        >
                            Reset password
                        </button>
                    </form>
                    <form
                        className="admin-form admin-subsection"
                        onSubmit={async (event) => {
                            event.preventDefault();
                            const form = event.currentTarget;
                            const email = new FormData(form).get(
                                'recovery_email',
                            );
                            if (
                                await run(async () => {
                                    const result = await api<{
                                        message: string;
                                    }>(
                                        `/admin/people/${person.id}/recovery-email`,
                                        'PUT',
                                        {
                                            email,
                                            current_password: adminPassword,
                                        },
                                    );
                                    return result.message;
                                })
                            )
                                form.reset();
                        }}
                    >
                        <h4>Recovery email</h4>
                        <p className="field-help">
                            {person.recovery_email_verified_at
                                ? 'Set. “Forgot password?” sends a code there.'
                                : 'Not set. Without one, you have to reset their password for them.'}
                        </p>
                        <label>
                            Personal email, such as their Gmail
                            <input
                                name="recovery_email"
                                type="email"
                                autoComplete="off"
                                maxLength={254}
                                required
                            />
                        </label>
                        <button
                            className="secondary"
                            disabled={busy || !adminPassword}
                        >
                            Save recovery email
                        </button>
                    </form>
                    <section className="admin-subsection">
                        <h4>Sign out everywhere</h4>
                        <p className="field-help">
                            Ends every session and trusted device. Their mail
                            and password stay the same.
                        </p>
                        <button
                            className="secondary"
                            disabled={busy}
                            onClick={() =>
                                run(async () => {
                                    await api(
                                        `/admin/people/${person.id}/revoke-sessions`,
                                        'POST',
                                        {},
                                    );
                                    return `${person.name} is signed out everywhere.`;
                                })
                            }
                        >
                            Sign out everywhere
                        </button>
                    </section>
                    <section className="admin-subsection danger-zone">
                        <h3>
                            {person.active
                                ? 'Suspend account'
                                : 'Reinstate account'}
                        </h3>
                        <p className="field-help">
                            {person.active
                                ? 'They can’t sign in or receive new mail until you reinstate them. Their mail is kept.'
                                : 'They can sign in and receive mail again.'}
                        </p>
                        {confirmSuspend ? (
                            <div className="button-row">
                                <button
                                    className="secondary"
                                    onClick={() => setConfirmSuspend(false)}
                                >
                                    Cancel
                                </button>
                                <button
                                    className={
                                        person.active
                                            ? 'danger-button'
                                            : 'primary'
                                    }
                                    disabled={busy}
                                    onClick={() =>
                                        run(async () => {
                                            await api(
                                                `/admin/people/${person.id}`,
                                                'PATCH',
                                                { active: !person.active },
                                            );
                                            setConfirmSuspend(false);
                                            return person.active
                                                ? `${person.name} is suspended.`
                                                : `${person.name} is active again.`;
                                        })
                                    }
                                >
                                    {person.active
                                        ? `Suspend ${person.name}`
                                        : `Reinstate ${person.name}`}
                                </button>
                            </div>
                        ) : (
                            <button
                                className="secondary"
                                onClick={() => setConfirmSuspend(true)}
                            >
                                {person.active ? 'Suspend…' : 'Reinstate…'}
                            </button>
                        )}
                    </section>
                </>
            )}
            {!manageable && person.id !== actor && (
                <p className="field-help">
                    Owners and administrators manage their own sign-in. Ask them
                    to use Settings → Security.
                </p>
            )}
        </Sheet>
    );
}

export function SharedMailboxesSection({
    people,
    boxes,
    addresses,
    limits,
    actor,
}: {
    people: AdminPerson[];
    boxes: AdminMailbox[];
    addresses: AdminAddress[];
    limits: AdminLimits;
    actor: number;
}) {
    const [selected, setSelected] = useState<number | null>(null);
    const [creating, setCreating] = useState(false);
    const shared = boxes.filter(
        (box) =>
            !people.some(
                (person) =>
                    person.email.toLowerCase() === box.email.toLowerCase(),
            ),
    );
    const box = shared.find((item) => item.id === selected);
    const members = people.filter(
        (person) =>
            person.role === 'member' && person.active && person.id !== actor,
    );
    return (
        <>
            <div className="section-actions">
                <p>
                    A shared mailbox, such as support@{limits.domain}, can be
                    read by several people. Choose who can read and who can
                    send.
                </p>
                <button
                    className="primary"
                    onClick={() => setCreating(true)}
                    disabled={boxes.length >= limits.max_mailboxes}
                >
                    <Plus size={17} />
                    Add shared mailbox
                </button>
            </div>
            {shared.length === 0 ? (
                <p className="admin-empty">
                    No shared mailboxes yet. Personal mailboxes are under Users.
                </p>
            ) : (
                <ul className="user-list">
                    {shared.map((item) => (
                        <li key={item.id}>
                            <button
                                className="user-row"
                                onClick={() => setSelected(item.id)}
                            >
                                <span
                                    className="sender-avatar"
                                    aria-hidden="true"
                                >
                                    <Inbox size={18} />
                                </span>
                                <span className="user-identity">
                                    <strong>{item.name}</strong>
                                    <small>{item.email}</small>
                                </span>
                                <span className="user-facts">
                                    <span>
                                        {item.members.length}{' '}
                                        {item.members.length === 1
                                            ? 'person'
                                            : 'people'}
                                    </span>
                                    <span>
                                        {sizeText(item.used_bytes)} of{' '}
                                        {sizeText(item.quota_bytes)}
                                    </span>
                                </span>
                                <ChevronRight size={18} aria-hidden="true" />
                            </button>
                        </li>
                    ))}
                </ul>
            )}
            {box && (
                <MailboxEditor
                    key={box.id}
                    box={box}
                    addresses={addresses.filter(
                        (address) => address.mailbox_id === box.id,
                    )}
                    people={people}
                    actor={actor}
                    limits={limits}
                    onClose={() => setSelected(null)}
                />
            )}
            {creating && (
                <NewMailbox
                    people={members}
                    limits={limits}
                    onClose={() => setCreating(false)}
                />
            )}
        </>
    );
}
