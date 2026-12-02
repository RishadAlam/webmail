import { Link, router, usePage } from '@inertiajs/react';
import { useState, type FormEvent, type ReactNode } from 'react';
import { CircleHelp, Menu, Search, Settings } from 'lucide-react';
import { toast } from 'sonner';
import {
    AccountSheet,
    MailSidebar,
    QuickSettingsSheet,
    type MailShellData,
} from '@/components/webmail/mail-shell';
import { Avatar, Brand, IconButton, Sheet } from '@/components/webmail/ui';
import { initials, type Preferences } from '@/lib/mail';
import { useMailPreferences } from '@/lib/mail-preferences';

const emptyShell: MailShellData = {
    mailbox: null,
    mailboxes: [],
    counts: {},
    labels: [],
    simulation: false,
};

export default function MailShellLayout({ children }: { children: ReactNode }) {
    const page = usePage();
    const user = page.props.auth.user;
    const shell =
        (page.props.mail_shell as MailShellData | null | undefined) ??
        emptyShell;
    const { preferences: prefs, updatePreferences } = useMailPreferences();
    const [drawer, setDrawer] = useState(false),
        [settings, setSettings] = useState(false),
        [account, setAccount] = useState(false),
        [query, setQuery] = useState('');
    const mailboxUrl = `/mail/${shell.mailbox?.id ?? ''}`;
    const preference = (patch: Partial<Preferences>) =>
        void updatePreferences(patch).catch((error: Error) =>
            toast.error(error.message),
        );
    const search = (event: FormEvent) => {
        event.preventDefault();
        const q = query.trim();
        router.visit(
            q
                ? `${mailboxUrl}?folder=all&q=${encodeURIComponent(q)}`
                : mailboxUrl,
        );
    };
    const openNavigation = () => {
        if (innerWidth < 1024) setDrawer(true);
        else preference({ collapsed: !prefs.collapsed });
    };
    return (
        <div
            className={`mail-app settings-shell ${prefs.collapsed ? 'nav-collapsed' : ''}`}
        >
            <a className="skip-link" href="#settings-main">
                Skip to settings
            </a>
            <header className="app-header">
                <div className="header-brand">
                    <IconButton
                        icon={Menu}
                        label="Open navigation"
                        size={24}
                        onClick={openNavigation}
                    />
                    <Link
                        href={mailboxUrl}
                        className="brand-link"
                        aria-label="WebMail by Hookstack inbox"
                    >
                        <Brand />
                    </Link>
                </div>
                <form className="search-bar" role="search" onSubmit={search}>
                    <span className="search-desktop">
                        <Search size={21} />
                    </span>
                    <button
                        className="search-mobile icon-button"
                        type="button"
                        aria-label="Open navigation"
                        onClick={() => setDrawer(true)}
                    >
                        <Menu size={22} />
                    </button>
                    <input
                        placeholder="Search mail"
                        maxLength={200}
                        aria-label="Search mail"
                        value={query}
                        onChange={(event) => setQuery(event.target.value)}
                    />
                    <button
                        className="account-avatar mobile-avatar"
                        type="button"
                        aria-label={`${initials(user.name)} · Account and mailboxes`}
                        onClick={() => setAccount(true)}
                    >
                        <Avatar
                            name={user.name}
                            src={user.avatar_url as string | null | undefined}
                            size={32}
                        />
                    </button>
                </form>
                <div className="header-actions">
                    <a
                        className="icon-button"
                        href="/help/setup"
                        target="_blank"
                        rel="noopener noreferrer"
                        aria-label="Help and installation (opens in a new tab)"
                        title="Help and installation"
                    >
                        <CircleHelp size={24} strokeWidth={1.7} />
                    </a>
                    <IconButton
                        icon={Settings}
                        label="Quick settings"
                        size={24}
                        onClick={() => setSettings(true)}
                    />
                    <button
                        className="account-avatar"
                        aria-label={`${initials(user.name)} · Account and mailboxes`}
                        onClick={() => setAccount(true)}
                    >
                        <Avatar
                            name={user.name}
                            src={user.avatar_url as string | null | undefined}
                            size={32}
                        />
                    </button>
                </div>
            </header>
            <aside className="mail-sidebar">
                <MailSidebar
                    mailbox={shell.mailbox}
                    counts={shell.counts}
                    labels={shell.labels}
                    simulation={shell.simulation}
                />
            </aside>
            <main
                id="settings-main"
                className="mail-surface settings-surface account-settings"
                tabIndex={-1}
            >
                {children}
            </main>
            <Sheet
                open={drawer}
                onClose={() => setDrawer(false)}
                title="WebMail"
                branded
                side="left"
            >
                <div className="drawer-navigation">
                    <MailSidebar
                        mailbox={shell.mailbox}
                        counts={shell.counts}
                        labels={shell.labels}
                        simulation={shell.simulation}
                        showAllFolders
                        onNavigate={() => setDrawer(false)}
                        onLeave={() => setDrawer(false)}
                    />
                </div>
            </Sheet>
            <QuickSettingsSheet
                open={settings}
                onClose={() => setSettings(false)}
                onPreference={preference}
            />
            <AccountSheet
                open={account}
                onClose={() => setAccount(false)}
                mailbox={shell.mailbox}
                mailboxes={shell.mailboxes}
            />
        </div>
    );
}
