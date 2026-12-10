import { Head } from '@inertiajs/react';
import { FilePen, FolderInput, Search, Send } from 'lucide-react';
import { useState } from 'react';
import { AuthCard } from '@/components/webmail/auth-card';

type Props = {
    client: { id: string; name: string; destination: string | null };
    account: { name: string; email: string };
    authorization: {
        auth_token: string;
        state: string;
        client_id: string;
        csrf_token: string;
        url: string;
    };
};

const abilities = [
    { icon: Search, text: 'Read and search mail in your mailboxes' },
    {
        icon: FolderInput,
        text: 'Archive, label, star, and move messages to Spam or Trash',
    },
    { icon: FilePen, text: 'Write, change, and delete your drafts' },
];

export default function Authorize({ client, account, authorization }: Props) {
    const [choice, setChoice] = useState<'allow' | 'deny' | null>(null);
    const hidden = (
        <>
            <input
                type="hidden"
                name="_token"
                value={authorization.csrf_token}
            />
            <input
                type="hidden"
                name="auth_token"
                value={authorization.auth_token}
            />
            <input type="hidden" name="state" value={authorization.state} />
            <input
                type="hidden"
                name="client_id"
                value={authorization.client_id}
            />
        </>
    );

    return (
        <AuthCard
            title={`Allow ${client.name} to use your mail?`}
            account={account.email}
            description={
                <>
                    This request will return to{' '}
                    <strong>{client.destination ?? 'an unknown app'}</strong>.
                    Continue only if you just started connecting an app there.
                </>
            }
        >
            <Head title="Allow app access" />
            <div className="consent-scope">
                <p className="consent-scope-title">This app will be able to</p>
                <ul>
                    {abilities.map(({ icon: Icon, text }) => (
                        <li key={text}>
                            <Icon
                                size={20}
                                strokeWidth={1.7}
                                aria-hidden="true"
                            />
                            {text}
                        </li>
                    ))}
                    <li className="consent-scope-off">
                        <Send size={20} strokeWidth={1.7} aria-hidden="true" />
                        <span>
                            Send email as you{' '}
                            <span className="consent-scope-hint">
                                Off until you turn it on in Settings, Connected
                                apps
                            </span>
                        </span>
                    </li>
                </ul>
            </div>
            <p className="signin-status">
                Only allow apps you trust. The app can read everything in your
                mailboxes, including messages from strangers that may try to
                mislead it. You can disconnect it at any time in Settings.
            </p>
            <div className="signin-actions">
                <form
                    method="post"
                    action={authorization.url}
                    className="signin-secondary"
                    onSubmit={() => setChoice('deny')}
                >
                    {hidden}
                    <input type="hidden" name="_method" value="DELETE" />
                    <button
                        type="submit"
                        className="signin-text-button"
                        disabled={choice !== null}
                    >
                        Cancel
                    </button>
                </form>
                <form
                    method="post"
                    action={authorization.url}
                    onSubmit={() => setChoice('allow')}
                >
                    {hidden}
                    <button
                        type="submit"
                        className="signin-next"
                        disabled={choice !== null}
                        aria-busy={choice === 'allow'}
                    >
                        Allow
                    </button>
                </form>
            </div>
        </AuthCard>
    );
}
