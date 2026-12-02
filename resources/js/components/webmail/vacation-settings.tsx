import { useRef, useState } from 'react';
import { api } from '@/lib/mail';

export type VacationState = {
    mailbox_id: number;
    email: string;
    enabled: boolean;
    active: boolean;
    starts_on: string | null;
    ends_on: string | null;
    subject: string;
    body: string;
    contacts_only: boolean;
    timezone: string | null;
    recent: {
        sender_email: string;
        status: string;
        error: string | null;
        created_at: string;
    }[];
};

const today = () => {
    const now = new Date();
    return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;
};

const statusText: Record<string, string> = {
    pending: 'Waiting to send',
    processing: 'Sending',
    sent: 'Sent',
    queued: 'Waiting for the sending allowance',
    held: 'Paused: sending limit or storage full',
    failed: 'Not sent',
    skipped: 'Not sent: responder off',
    uncertain: 'Delivery uncertain',
};

export function VacationSettings({
    vacations,
}: {
    vacations: VacationState[];
}) {
    const [mailboxId, setMailboxId] = useState(vacations[0]?.mailbox_id ?? 0);
    const [saved, setSaved] = useState(vacations);
    const current = saved.find((item) => item.mailbox_id === mailboxId);
    const [form, setForm] = useState(() => toForm(current));
    const [busy, setBusy] = useState(false);
    const selected = useRef(mailboxId);
    const [message, setMessage] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    if (!current)
        return (
            <section id="vacation" className="vacation-settings">
                <h2>Vacation responder</h2>
                <p className="mail-setting-hint">
                    You need permission to send from a mailbox to set an
                    automatic reply.
                </p>
            </section>
        );
    const pick = (id: number) => {
        selected.current = id;
        setMailboxId(id);
        setForm(toForm(saved.find((item) => item.mailbox_id === id)));
        setErrors({});
        setMessage('');
    };
    const save = async () => {
        setBusy(true);
        setErrors({});
        setMessage('');
        try {
            const result = await api<VacationState>(
                `/mail/${current.mailbox_id}/vacation`,
                'PUT',
                {
                    ...form,
                    ends_on: form.has_end ? form.ends_on : null,
                    timezone: Intl.DateTimeFormat().resolvedOptions().timeZone,
                },
            );
            setSaved((list) =>
                list.map((item) =>
                    item.mailbox_id === result.mailbox_id ? result : item,
                ),
            );
            if (selected.current !== result.mailbox_id) return;
            setForm(toForm(result));
            setMessage(
                result.active
                    ? 'Saved. Automatic replies are on.'
                    : result.enabled
                      ? 'Saved. Automatic replies start on the first day.'
                      : 'Saved. Automatic replies are off.',
            );
        } catch (cause) {
            setErrors({ form: (cause as Error).message });
        } finally {
            setBusy(false);
        }
    };
    const set = (patch: Partial<ReturnType<typeof toForm>>) =>
        setForm((value) => ({ ...value, ...patch }));
    return (
        <section
            id="vacation"
            className="vacation-settings"
            aria-labelledby="vacation-title"
        >
            <h2 id="vacation-title">Vacation responder</h2>
            <p className="mail-setting-hint">
                Sends an automatic reply to people who write to this mailbox
                while you are away. Each person gets at most one reply every 4
                days, and at most 25 replies go out a day. Mailing lists,
                newsletters, automated mail and spam never get a reply. Replies
                count toward the shared sending allowance and appear in Sent.
            </p>
            {saved.length > 1 && (
                <label className="stacked-label">
                    Mailbox
                    <select
                        value={mailboxId}
                        disabled={busy}
                        onChange={(event) => pick(Number(event.target.value))}
                    >
                        {saved.map((item) => (
                            <option
                                key={item.mailbox_id}
                                value={item.mailbox_id}
                            >
                                {item.email}
                            </option>
                        ))}
                    </select>
                </label>
            )}
            <fieldset className="vacation-toggle">
                <legend className="sr-only">Vacation responder</legend>
                <label>
                    <input
                        type="radio"
                        name="vacation-enabled"
                        checked={!form.enabled}
                        disabled={busy}
                        onChange={() => set({ enabled: false })}
                    />
                    Vacation responder off
                </label>
                <label>
                    <input
                        type="radio"
                        name="vacation-enabled"
                        checked={form.enabled}
                        disabled={busy}
                        onChange={() =>
                            set({
                                enabled: true,
                                starts_on: form.starts_on || today(),
                            })
                        }
                    />
                    Vacation responder on
                </label>
            </fieldset>
            <div
                className="vacation-fields"
                aria-disabled={busy || !form.enabled}
            >
                <div className="vacation-dates">
                    <label className="stacked-label">
                        First day
                        <input
                            type="date"
                            value={form.starts_on}
                            disabled={busy || !form.enabled}
                            onChange={(event) =>
                                set({ starts_on: event.target.value })
                            }
                        />
                    </label>
                    <label className="vacation-end-toggle">
                        <input
                            type="checkbox"
                            checked={form.has_end}
                            disabled={busy || !form.enabled}
                            onChange={(event) =>
                                set({ has_end: event.target.checked })
                            }
                        />
                        Last day
                    </label>
                    <label className="stacked-label">
                        <span className="sr-only">Last day</span>
                        <input
                            type="date"
                            value={form.ends_on}
                            min={form.starts_on || undefined}
                            disabled={busy || !form.enabled || !form.has_end}
                            onChange={(event) =>
                                set({ ends_on: event.target.value })
                            }
                        />
                    </label>
                </div>
                <label className="stacked-label">
                    Subject
                    <input
                        value={form.subject}
                        maxLength={200}
                        disabled={busy || !form.enabled}
                        placeholder="Leave empty to reply with “Re: ” and their subject"
                        onChange={(event) =>
                            set({ subject: event.target.value })
                        }
                    />
                </label>
                <label className="stacked-label">
                    Message
                    <textarea
                        value={form.body}
                        maxLength={4000}
                        rows={6}
                        disabled={busy || !form.enabled}
                        onChange={(event) => set({ body: event.target.value })}
                    />
                </label>
                <label className="vacation-contacts">
                    <input
                        type="checkbox"
                        checked={form.contacts_only}
                        disabled={busy || !form.enabled}
                        onChange={(event) =>
                            set({ contacts_only: event.target.checked })
                        }
                    />
                    Only send a response to people in my Contacts
                </label>
            </div>
            <p className="field-help">
                Dates follow your current time zone (
                {Intl.DateTimeFormat().resolvedOptions().timeZone}).
            </p>
            {errors.form && (
                <p className="form-error" role="alert">
                    {errors.form}
                </p>
            )}
            {message && <p role="status">{message}</p>}
            <div className="button-row vacation-actions">
                <button
                    type="button"
                    className="primary"
                    disabled={busy}
                    onClick={() => void save()}
                >
                    {busy ? 'Saving…' : 'Save vacation responder'}
                </button>
            </div>
            {current.recent.length > 0 && (
                <details className="vacation-recent">
                    <summary>Recent automatic replies</summary>
                    <ul>
                        {current.recent.map((item, index) => (
                            <li key={index}>
                                <span>{item.sender_email}</span>
                                <span>
                                    {statusText[item.status] ?? item.status}
                                </span>
                                <time dateTime={item.created_at}>
                                    {new Date(item.created_at).toLocaleString()}
                                </time>
                                {item.error && <small>{item.error}</small>}
                            </li>
                        ))}
                    </ul>
                </details>
            )}
        </section>
    );
}

function toForm(state?: VacationState) {
    return {
        enabled: state?.enabled ?? false,
        starts_on: state?.starts_on ?? '',
        ends_on: state?.ends_on ?? '',
        has_end: !!state?.ends_on,
        subject: state?.subject ?? '',
        body: state?.body ?? '',
        contacts_only: state?.contacts_only ?? false,
    };
}
