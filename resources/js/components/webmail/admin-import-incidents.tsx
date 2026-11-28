import { router } from '@inertiajs/react';
import { useState } from 'react';
import { api } from '@/lib/mail';

type Category =
    | 'mailbox_unavailable'
    | 'storage_held'
    | 'mime_invalid'
    | 'receipt_conflict'
    | 'receipt_invalid'
    | 'acknowledgement_pending'
    | 'temporary_import_failure';

export type ImportIncidentSummary = {
    unresolved: number;
    resolved: number;
    recent: {
        id: number;
        kind: 'mail' | 'event';
        category: Category;
        status: 'unresolved' | 'resolved';
        attempts: number;
        first_seen_at: string;
        last_seen_at: string;
        resolved_at: string | null;
    }[];
};

const categories: Record<Category, { title: string; guidance: string }> = {
    mailbox_unavailable: {
        title: 'No mailbox for that address',
        guidance:
            'Mail arrived for an address without an active mailbox. Add the address to a person or shared mailbox, then try again.',
    },
    storage_held: {
        title: 'Storage is full',
        guidance:
            'A mailbox or WebMail’s storage limit is reached. Free some space or raise the limit under Users, then try again.',
    },
    mime_invalid: {
        title: 'Message couldn’t be read safely',
        guidance:
            'The message is kept, but WebMail couldn’t open it safely. Ask your technical contact to check it.',
    },
    receipt_conflict: {
        title: 'Message changed after it arrived',
        guidance:
            'This copy differs from one already brought in. The message is kept; ask your technical contact to check the receiving service.',
    },
    receipt_invalid: {
        title: 'Message failed a safety check',
        guidance:
            'The message is kept, but it failed a size or integrity check. Ask your technical contact to check the receiving service.',
    },
    acknowledgement_pending: {
        title: 'Saved, waiting to confirm',
        guidance:
            'The message is already in WebMail. Try again to finish confirming it with the receiving service.',
    },
    temporary_import_failure: {
        title: 'Import could not finish',
        guidance:
            'Something interrupted the import. Try again; if it keeps happening, check Email setup.',
    },
};

export function ImportIncidents({
    summary,
}: {
    summary: ImportIncidentSummary;
}) {
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState('');
    const [error, setError] = useState('');
    const retry = async () => {
        setBusy(true);
        setMessage('');
        setError('');
        try {
            const result = await api<{
                imported: number;
                held: number;
                checked_at: string;
                simulated: boolean;
            }>('/admin/import-incidents/retry', 'POST');
            setMessage(
                result.held === 0
                    ? `Done. ${result.imported === 1 ? '1 message' : `${result.imported} messages`} brought in.`
                    : `${result.imported} brought in, ${result.held} still waiting. Try again in a few minutes.`,
            );
            router.reload({ only: ['importIncidents'] });
        } catch (e) {
            setError((e as Error).message);
        } finally {
            setBusy(false);
        }
    };

    return (
        <section aria-labelledby="import-incidents-title">
            <div className="readiness-row">
                <div>
                    <h2 id="import-incidents-title">Incoming mail problems</h2>
                    <p>
                        {summary.unresolved === 0
                            ? 'No problems. All received mail was brought in.'
                            : `${summary.unresolved} ${summary.unresolved === 1 ? 'item needs' : 'items need'} attention · ${summary.resolved} fixed`}
                    </p>
                </div>
                {summary.unresolved > 0 && (
                    <button
                        type="button"
                        className="secondary"
                        onClick={retry}
                        disabled={busy}
                    >
                        {busy ? 'Trying…' : 'Try again'}
                    </button>
                )}
            </div>
            {message && <p role="status">{message}</p>}
            {error && (
                <p className="error-text" role="alert">
                    {error}
                </p>
            )}
            {summary.recent
                .filter((incident) => incident.status === 'unresolved')
                .map((incident) => (
                    <IncidentRow key={incident.id} incident={incident} />
                ))}
            {summary.recent.some(
                (incident) => incident.status === 'resolved',
            ) && (
                <details className="admin-details">
                    <summary>Show fixed problems</summary>
                    {summary.recent
                        .filter((incident) => incident.status === 'resolved')
                        .map((incident) => (
                            <IncidentRow
                                key={incident.id}
                                incident={incident}
                            />
                        ))}
                </details>
            )}
        </section>
    );
}

function IncidentRow({
    incident,
}: {
    incident: ImportIncidentSummary['recent'][number];
}) {
    const fixed = incident.status === 'resolved';
    return (
        <div className="delivery-row">
            <div>
                <strong>
                    {fixed ? 'Fixed: ' : ''}
                    {categories[incident.category].title}
                </strong>
                <p>
                    {incident.kind === 'mail'
                        ? 'An incoming message'
                        : 'A delivery report'}{' '}
                    · since{' '}
                    <time dateTime={incident.first_seen_at}>
                        {new Date(incident.first_seen_at).toLocaleString()}
                    </time>
                    {!fixed &&
                        ` · ${incident.attempts} ${incident.attempts === 1 ? 'try' : 'tries'}`}
                </p>
                {!fixed && <p>{categories[incident.category].guidance}</p>}
            </div>
        </div>
    );
}
