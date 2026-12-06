import { Link, router, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import {
    Archive,
    ArrowRight,
    CalendarClock,
    Camera,
    Check,
    ChevronDown,
    ChevronUp,
    Clock,
    FilePenLine,
    Flag,
    Inbox,
    Info,
    LogOut,
    Mail,
    Mails,
    MessagesSquare,
    Pencil,
    Plus,
    Send,
    ShieldCheck,
    SlidersHorizontal,
    Star,
    Tag,
    Trash2,
    TriangleAlert,
    UserPlus,
    Users,
    type LucideIcon,
} from 'lucide-react';
import { useCompose } from '@/components/webmail/compose';
import { PhotoThemeGrid } from '@/components/webmail/photo-themes';
import { ProfilePhotoDialog } from '@/components/webmail/profile-photo';
import { Avatar, Sheet } from '@/components/webmail/ui';
import {
    byteText,
    type MailLabel,
    type Mailbox,
    type Preferences,
} from '@/lib/mail';
import { useMailPreferences } from '@/lib/mail-preferences';
import { mailThemes } from '@/lib/mail-themes';
import { forgetPushDevice } from '@/lib/web-push';

export type MailShellData = {
    mailbox: Mailbox | null;
    mailboxes: Mailbox[];
    counts: Record<string, number>;
    labels: MailLabel[];
    simulation: boolean;
};

type Folder = readonly [string, string, LucideIcon];

export const primaryFolders: readonly Folder[] = [
    ['inbox', 'Inbox', Inbox],
    ['starred', 'Starred', Star],
    ['snoozed', 'Snoozed', Clock],
    ['sent', 'Sent', Send],
    ['drafts', 'Drafts', FilePenLine],
];
export const moreFolders: readonly Folder[] = [
    ['important', 'Important', Flag],
    ['scheduled', 'Scheduled', CalendarClock],
    ['archive', 'Archive', Archive],
    ['all', 'All mail', Mails],
    ['spam', 'Spam', TriangleAlert],
    ['trash', 'Trash', Trash2],
];

export const inboxCategories: readonly Folder[] = [
    ['primary', 'Primary', Inbox],
    ['promotions', 'Promotions', Tag],
    ['social', 'Social', Users],
    ['updates', 'Updates', Info],
    ['forums', 'Forums', MessagesSquare],
];

const MORE_KEY = 'webmail.nav.more';

function useMoreFolders(activeFolder: string | null | undefined) {
    const [expanded, setExpanded] = useState(() => {
        try {
            return localStorage.getItem(MORE_KEY) === 'open';
        } catch {
            return false;
        }
    });
    const activeInMore =
        activeFolder === 'categories' ||
        moreFolders.some(([key]) => key === activeFolder);
    useEffect(() => {
        if (activeInMore) setExpanded(true);
    }, [activeInMore]);
    const toggle = () =>
        setExpanded((value) => {
            try {
                localStorage.setItem(MORE_KEY, value ? 'closed' : 'open');
            } catch {
                // Storage can be unavailable in private modes; the toggle still works.
            }
            return !value;
        });
    return [expanded || activeInMore, toggle] as const;
}

export function MailSidebar({
    mailbox,
    counts,
    labels,
    simulation,
    activeFolder = null,
    activeLabel = null,
    activeCategory = null,
    showAllFolders = false,
    onNavigate,
    onLeave,
}: {
    mailbox: Mailbox | null;
    counts: Record<string, number>;
    labels: MailLabel[];
    simulation: boolean;
    activeFolder?: string | null;
    activeLabel?: number | null;
    activeCategory?: string | null;
    showAllFolders?: boolean;
    onNavigate?: () => void;
    onLeave?: () => void;
}) {
    const user = usePage().props.auth.user;
    const compose = useCompose();
    const { preferences } = useMailPreferences();
    const tabbed =
        !activeCategory ||
        activeCategory === 'primary' ||
        preferences.inbox_categories.includes(
            activeCategory as (typeof preferences.inbox_categories)[number],
        );
    const [moreOpen, toggleMore] = useMoreFolders(
        tabbed ? activeFolder : 'categories',
    );
    const base = `/mail/${mailbox?.id ?? ''}`;
    const organizationUrl = `/settings/organization/${mailbox?.id ?? ''}`;
    const count = (key: string) =>
        (key === 'inbox' ? counts.unread : counts[key]) ?? 0;
    const folderLink = ([key, name, Icon]: Folder) => {
        const active =
            activeFolder === key && !activeLabel && (key !== 'inbox' || tabbed);
        // Like Gmail, only Inbox (unread), Drafts and Scheduled show a number.
        const total = ['inbox', 'drafts', 'scheduled'].includes(key)
            ? count(key)
            : 0;
        return (
            <Link
                key={key}
                title={name}
                href={`${base}?folder=${key}`}
                preserveState
                preserveScroll
                className={`nav-item ${active ? 'active' : ''} ${key === 'inbox' && total > 0 ? 'has-unread' : ''}`}
                onClick={onNavigate}
                aria-current={active ? 'page' : undefined}
            >
                <Icon size={20} strokeWidth={active ? 2 : 1.7} />
                <span>{name}</span>
                {total > 0 && <span className="nav-count">{total}</span>}
            </Link>
        );
    };
    const expanded = showAllFolders || moreOpen;
    return (
        <>
            <div className="nav-compose">
                <button
                    className="compose-button"
                    aria-label="Compose"
                    disabled={!mailbox}
                    onClick={() => mailbox && void compose.open(mailbox.id)}
                >
                    <Pencil size={22} />
                    <span>Compose</span>
                </button>
            </div>
            <nav aria-label="Mail folders">
                {primaryFolders.map(folderLink)}
                {expanded && moreFolders.map(folderLink)}
                {!showAllFolders && (
                    <button
                        type="button"
                        className="nav-item nav-more"
                        aria-expanded={moreOpen}
                        title={moreOpen ? 'Less' : 'More'}
                        onClick={toggleMore}
                    >
                        {moreOpen ? (
                            <ChevronUp size={20} strokeWidth={1.7} />
                        ) : (
                            <ChevronDown size={20} strokeWidth={1.7} />
                        )}
                        <span>{moreOpen ? 'Less' : 'More'}</span>
                    </button>
                )}
                {expanded && (
                    <>
                        <span className="nav-subheading">Categories</span>
                        {inboxCategories
                            .filter(([key]) => key !== 'primary')
                            .map(([key, name, Icon]) => {
                                const active =
                                    activeFolder === 'inbox' &&
                                    activeCategory === key &&
                                    !tabbed;
                                return (
                                    <Link
                                        key={key}
                                        href={`${base}?folder=inbox&category=${key}`}
                                        preserveState
                                        preserveScroll
                                        className={`nav-item ${active ? 'active' : ''}`}
                                        aria-current={
                                            active ? 'page' : undefined
                                        }
                                        onClick={onNavigate}
                                        title={name}
                                    >
                                        <Icon size={20} strokeWidth={1.7} />
                                        <span>{name}</span>
                                    </Link>
                                );
                            })}
                    </>
                )}
                {expanded && (
                    <Link
                        className="nav-item manage-labels"
                        href={organizationUrl}
                        onClick={onLeave}
                    >
                        <SlidersHorizontal size={20} strokeWidth={1.7} />
                        <span>Labels & filters</span>
                    </Link>
                )}
            </nav>
            <div className="nav-label-heading">
                <span>Labels</span>
                <Link
                    href={organizationUrl}
                    aria-label="Manage labels and filters"
                    onClick={onLeave}
                >
                    <Plus size={18} />
                </Link>
            </div>
            <nav aria-label="Labels">
                {labels.map((item) => (
                    <Link
                        key={item.id}
                        href={`${base}?folder=all&label=${item.id}`}
                        preserveState
                        preserveScroll
                        onClick={onNavigate}
                        className={`nav-item ${activeLabel === item.id ? 'active' : ''}`}
                        aria-current={
                            activeLabel === item.id ? 'page' : undefined
                        }
                        title={item.name}
                    >
                        <Tag size={18} style={{ color: item.color }} />
                        <span className="ellipsis">{item.name}</span>
                    </Link>
                ))}
            </nav>
            <div className="nav-separator" />
            <div className="nav-secondary">
                {['owner', 'admin'].includes(String(user.role)) && (
                    <Link href="/admin" className="nav-item" onClick={onLeave}>
                        <ShieldCheck size={20} strokeWidth={1.7} />
                        <span>Administration</span>
                    </Link>
                )}
            </div>
            <div className="sidebar-bottom">
                {mailbox && (
                    <>
                        <div className="storage-line">
                            <span>Mailbox storage</span>
                            <span>
                                {mailbox.used_bytes / mailbox.quota_bytes < 0.01
                                    ? '<1%'
                                    : `${Math.round((mailbox.used_bytes / mailbox.quota_bytes) * 100)}%`}
                            </span>
                        </div>
                        <progress
                            max={mailbox.quota_bytes}
                            value={mailbox.used_bytes}
                            aria-label="Mailbox storage"
                        />
                        <p>
                            {byteText(mailbox.used_bytes)} of{' '}
                            {byteText(mailbox.quota_bytes)}
                            <br />
                            Locally measured content
                        </p>
                    </>
                )}
                <span className="pilot-label">
                    <ShieldCheck size={13} />
                    {simulation
                        ? 'Local pilot · fictional mail'
                        : 'Strict-free pilot'}
                </span>
            </div>
        </>
    );
}

export function AccountSheet({
    open,
    onClose,
    mailbox,
    mailboxes,
    onLeave,
}: {
    open: boolean;
    onClose: () => void;
    mailbox: Mailbox | null;
    mailboxes: Mailbox[];
    onLeave?: () => void;
}) {
    const page = usePage();
    const user = page.props.auth.user;
    const compose = useCompose();
    const accounts = (
        (
            page.props.auth as {
                accounts?: {
                    id: number;
                    name: string;
                    email: string;
                    avatar_url: string | null;
                }[];
            }
        ).accounts ?? []
    ).filter((item) => item.id !== user.id);
    const leaveAccount = (url: string) => {
        void compose.close().then(async (ok) => {
            if (!ok) return;
            if (url === '/logout') await forgetPushDevice().catch(() => {});
            router.clearHistory();
            router.post(
                url,
                {},
                {
                    onSuccess: () => {
                        new BroadcastChannel('webmail-account').postMessage(
                            'changed',
                        );
                        window.location.assign(
                            url === '/logout' || url === '/accounts/add'
                                ? '/login'
                                : '/mail',
                        );
                    },
                },
            );
        });
    };
    const [photo, setPhoto] = useState(false);
    const firstName = user.name.trim().split(/\s+/)[0] || user.name;
    const avatarUrl = user.avatar_url as string | null | undefined;
    return (
        <>
            <Sheet
                open={open}
                onClose={onClose}
                title={user.email}
                closeLabel="Close account menu"
                side="popover"
            >
                <div className="account-hero">
                    <button
                        type="button"
                        className="account-photo-button"
                        onClick={() => {
                            onClose();
                            setPhoto(true);
                        }}
                    >
                        <Avatar name={user.name} src={avatarUrl} size={80} />
                        <span className="sr-only">
                            {avatarUrl
                                ? 'Change profile picture'
                                : 'Add profile picture'}
                        </span>
                        <span className="camera-badge" aria-hidden="true">
                            <Camera size={14} />
                        </span>
                    </button>
                    <p className="account-greeting">Hi, {firstName}!</p>
                    <Link
                        href="/settings/profile"
                        className="secondary account-manage"
                        onClick={onLeave}
                    >
                        Manage your account
                    </Link>
                </div>
                <div className="account-card">
                    {mailboxes.length > 1 && (
                        <>
                            <h3>Mailboxes</h3>
                            {mailboxes.map((box) => (
                                <Link
                                    className="mailbox-option"
                                    key={box.id}
                                    href={`/mail/${box.id}`}
                                    onClick={onClose}
                                >
                                    <Mail size={19} />
                                    <span>
                                        {box.name}
                                        <small>{box.email}</small>
                                    </span>
                                    {box.id === mailbox?.id && (
                                        <Check size={17} />
                                    )}
                                </Link>
                            ))}
                        </>
                    )}
                    {accounts.map((item) => (
                        <button
                            type="button"
                            className="mailbox-option account-option"
                            key={item.id}
                            onClick={() =>
                                leaveAccount(`/accounts/${item.id}/switch`)
                            }
                        >
                            <Avatar
                                name={item.name}
                                src={item.avatar_url}
                                size={32}
                            />
                            <span>
                                {item.name}
                                <small>{item.email}</small>
                            </span>
                        </button>
                    ))}
                    <button
                        type="button"
                        className="mailbox-option account-option"
                        onClick={() => leaveAccount('/accounts/add')}
                    >
                        <span className="account-add-icon">
                            <UserPlus size={18} />
                        </span>
                        <span>Add another account</span>
                    </button>
                    <button
                        type="button"
                        className="mailbox-option account-option"
                        onClick={() => leaveAccount('/logout')}
                    >
                        <span className="account-add-icon">
                            <LogOut size={18} />
                        </span>
                        <span>
                            {accounts.length
                                ? 'Sign out of all accounts'
                                : 'Sign out'}
                        </span>
                    </button>
                </div>
                <div className="account-links">
                    <Link href="/settings/mail" onClick={onLeave}>
                        Mail settings
                    </Link>
                    <Link href="/settings/security" onClick={onLeave}>
                        Password & two-factor authentication
                    </Link>
                    {['owner', 'admin'].includes(String(user.role)) && (
                        <Link href="/admin" onClick={onLeave}>
                            Administration
                        </Link>
                    )}
                </div>
            </Sheet>
            <ProfilePhotoDialog open={photo} onClose={() => setPhoto(false)} />
        </>
    );
}

export function QuickSettingsSheet({
    open,
    onClose,
    onLeave,
    onPreference,
}: {
    open: boolean;
    onClose: () => void;
    onLeave?: () => void;
    onPreference: (patch: Partial<Preferences>) => void;
}) {
    const { preferences: prefs } = useMailPreferences();
    const leave = () => {
        onLeave?.();
        onClose();
    };
    return (
        <Sheet
            open={open}
            onClose={onClose}
            title="Quick settings"
            scrim={false}
        >
            <Link
                href="/settings/mail"
                className="secondary all-settings-link"
                onClick={leave}
            >
                See all settings <ArrowRight size={17} />
            </Link>
            <fieldset>
                <legend>Appearance</legend>
                <div className="theme-options">
                    {(['light', 'dark', 'system'] as const).map((theme) => (
                        <button
                            key={theme}
                            className={`theme-option ${prefs.theme === theme ? 'chosen' : ''}`}
                            aria-pressed={prefs.theme === theme}
                            onClick={() => onPreference({ theme })}
                        >
                            <span className={`theme-preview theme-${theme}`}>
                                <i />
                                <i />
                                <i />
                            </span>
                            {theme[0].toUpperCase() + theme.slice(1)}
                            {prefs.theme === theme && <Check size={14} />}
                        </button>
                    ))}
                </div>
            </fieldset>
            <fieldset>
                <legend>Theme</legend>
                <PhotoThemeGrid
                    compact
                    onChoose={(background) => onPreference({ background })}
                />
                <p className="theme-sublegend">Color</p>
                <div className="palette-swatches">
                    {mailThemes.map(({ value, name }) => (
                        <button
                            key={value}
                            type="button"
                            className="palette-swatch"
                            aria-label={`${name} theme`}
                            title={name}
                            aria-pressed={prefs.palette === value}
                            onClick={() => onPreference({ palette: value })}
                        >
                            <span
                                className="palette-preview"
                                data-palette={value}
                                aria-hidden="true"
                            >
                                {prefs.palette === value && <Check size={17} />}
                            </span>
                        </button>
                    ))}
                </div>
                <Link
                    href="/settings/themes"
                    className="theme-gallery-link"
                    onClick={leave}
                >
                    View all themes <ArrowRight size={16} />
                </Link>
            </fieldset>
            <fieldset>
                <legend>Density</legend>
                {(['default', 'comfortable', 'compact'] as const).map(
                    (density) => (
                        <label className="radio-row" key={density}>
                            <input
                                type="radio"
                                name="density"
                                checked={prefs.density === density}
                                onChange={() => onPreference({ density })}
                            />
                            <span>
                                {density === 'default'
                                    ? 'Default'
                                    : density === 'comfortable'
                                      ? 'Comfortable'
                                      : 'Compact'}
                                <small>
                                    {density === 'default'
                                        ? 'Most space between messages'
                                        : density === 'comfortable'
                                          ? 'Less space between messages'
                                          : 'Fits the most messages'}
                                </small>
                            </span>
                        </label>
                    ),
                )}
            </fieldset>
            <fieldset>
                <legend>Reading pane</legend>
                {(['none', 'right', 'bottom'] as const).map((pane) => (
                    <label className="radio-row" key={pane}>
                        <input
                            type="radio"
                            name="pane"
                            checked={prefs.pane === pane}
                            onChange={() => onPreference({ pane })}
                        />
                        <span>
                            {pane === 'none'
                                ? 'No split'
                                : pane === 'right'
                                  ? 'Right of inbox'
                                  : 'Below inbox'}
                        </span>
                    </label>
                ))}
                <p className="field-help">
                    On smaller screens, conversations always open full-screen.
                </p>
            </fieldset>
            <fieldset>
                <legend>Inbox order</legend>
                <label className="stacked-label">
                    Show first
                    <select
                        value={prefs.inbox_order}
                        onChange={(event) =>
                            onPreference({
                                inbox_order: event.target
                                    .value as Preferences['inbox_order'],
                            })
                        }
                    >
                        <option value="newest">Newest messages</option>
                        <option value="unread">Unread messages</option>
                        <option value="starred">Starred messages</option>
                        <option value="important">Important messages</option>
                    </select>
                </label>
            </fieldset>
            <fieldset>
                <legend>Swipe actions</legend>
                {(['swipe_left', 'swipe_right'] as const).map((direction) => (
                    <label className="stacked-label" key={direction}>
                        {direction === 'swipe_left'
                            ? 'Swipe left'
                            : 'Swipe right'}
                        <select
                            value={prefs[direction]}
                            onChange={(e) =>
                                onPreference({ [direction]: e.target.value })
                            }
                        >
                            <option value="archive">Archive</option>
                            <option value="read">Mark read / unread</option>
                            <option value="none">Off</option>
                        </select>
                    </label>
                ))}
            </fieldset>
        </Sheet>
    );
}
