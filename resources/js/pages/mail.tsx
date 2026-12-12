import { Head, Link, router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import {
    Archive,
    CalendarClock,
    Printer,
    Info,
    FileText,
    Filter,
    ExternalLink,
    Ban,
    ArrowLeft,
    ArrowRight,
    Check,
    ChevronDown,
    ChevronLeft,
    ChevronRight,
    Download,
    Clock,
    Flag,
    FolderInput,
    Paperclip,
    CircleHelp,
    FilePenLine,
    Inbox,
    Mail,
    MoreHorizontal,
    MailOpen,
    Menu,
    MoreVertical,
    Pencil,
    RefreshCw,
    Reply,
    ReplyAll,
    Search,
    Settings,
    Settings2,
    SlidersHorizontal,
    Star,
    Tag,
    Trash2,
    TriangleAlert,
    X,
} from 'lucide-react';
import {
    api,
    initials,
    isScheduled,
    type MailProps,
    type Message,
    type Preferences,
    type MailLabel,
} from '@/lib/mail';
import {
    Avatar,
    avatarTone,
    Brand,
    IconButton,
    Menu as ActionMenu,
    MenuCheck,
    MenuItem,
    MenuLabel,
    MenuSeparator,
    SenderPhoto,
    Sheet,
} from '@/components/webmail/ui';
import { useCompose } from '@/components/webmail/compose';
import { MessageAttachments } from '@/components/webmail/attachments';
import { findQuotedHtml, splitQuotedText } from '@/lib/mail-quotes';
import { SearchOptions } from '@/components/webmail/search-options';
import { adaptEmailToDark } from '@/lib/email-dark';
import { useMailNavigation } from '@/lib/mail-navigation';
import { useMailPreferences } from '@/lib/mail-preferences';
import { pushLinked, refreshPush } from '@/lib/web-push';
import {
    AccountSheet,
    MailSidebar,
    QuickSettingsSheet,
    inboxCategories,
    moreFolders,
    primaryFolders,
} from '@/components/webmail/mail-shell';
const folders = [...primaryFolders, ...moreFolders];
const categories = [
    ['primary', 'Primary'],
    ['promotions', 'Promotions'],
    ['social', 'Social'],
    ['updates', 'Updates'],
    ['forums', 'Forums'],
] as const;
const relative = new Intl.RelativeTimeFormat(undefined, { numeric: 'auto' });
const ago = (value: string) => {
    const minutes = Math.round(
        (Date.now() - new Date(value).getTime()) / 60000,
    );
    if (minutes < 60) return relative.format(-Math.max(minutes, 0), 'minute');
    if (minutes < 60 * 24)
        return relative.format(-Math.round(minutes / 60), 'hour');
    if (minutes < 60 * 24 * 30)
        return relative.format(-Math.round(minutes / 1440), 'day');
    return null;
};
const fullDate = (value: string) => {
    const date = new Intl.DateTimeFormat(undefined, {
        weekday: 'short',
        month: 'short',
        day: 'numeric',
        hour: 'numeric',
        minute: '2-digit',
    }).format(new Date(value));
    const since = ago(value);
    return since ? `${date} (${since})` : date;
};
const shortDate = (value: string) => {
    const date = new Date(value);
    return date.toDateString() === new Date().toDateString()
        ? new Intl.DateTimeFormat(undefined, {
              hour: 'numeric',
              minute: '2-digit',
          }).format(date)
        : dates(value);
};
const printMessages = (messageId: number | null) => {
    const body = document.body;
    const target =
        messageId === null
            ? null
            : document.querySelector(`[data-message-id="${messageId}"]`);
    if (target) {
        body.dataset.printMessage = '';
        target.classList.add('print-target');
    }
    const done = () => {
        delete body.dataset.printMessage;
        target?.classList.remove('print-target');
        window.removeEventListener('afterprint', done);
    };
    window.addEventListener('afterprint', done);
    window.print();
};
const dates = (value: string) =>
    new Intl.DateTimeFormat(undefined, {
        month: 'short',
        day: 'numeric',
    }).format(new Date(value));
export default function MailPage(props: MailProps) {
    const {
        mailbox,
        mailboxes,
        messages,
        thread,
        drafts,
        counts,
        filters,
        pagination,
        simulation,
    } = props;
    const page = usePage();
    const user = page.props.auth.user;
    const compose = useCompose();
    const { preferences: prefs, updatePreferences } = useMailPreferences();
    const navigationState = useMailNavigation();
    const [drawer, setDrawer] = useState(false),
        [settings, setSettings] = useState(false),
        [account, setAccount] = useState(false),
        [help, setHelp] = useState(false),
        [searchOptions, setSearchOptions] = useState(false),
        [mobileSearch, setMobileSearch] = useState(false);
    const [purgeIds, setPurgeIds] = useState<number[]>([]);
    const [purgeConfirmation, setPurgeConfirmation] = useState('');
    const [purgeError, setPurgeError] = useState('');
    const [snooze, setSnooze] = useState(false);
    const [snoozeDate, setSnoozeDate] = useState('');
    const [labelId, setLabelId] = useState('');
    const [categoryTarget, setCategoryTarget] = useState('primary');
    useEffect(() => {
        const syncSearch = () =>
            setMobileSearch(
                new URLSearchParams(location.search).get('view') === 'search',
            );
        syncSearch();
        const stop = router.on('navigate', syncSearch);
        window.addEventListener('popstate', syncSearch);
        return () => {
            stop();
            window.removeEventListener('popstate', syncSearch);
        };
    }, []);
    const [navigating, setNavigating] = useState(false);
    const [query, setQuery] = useState(filters.q ?? ''),
        [selected, setSelected] = useState<number[]>([]);
    const [toast, setToast] = useState<{
            message: string;
            operation?: string;
            error?: boolean;
        } | null>(null),
        [busy, setBusy] = useState(false),
        [more, setMore] = useState(false),
        [detail, setDetail] = useState<Message | null>(null),
        [plainView, setPlainView] = useState<Record<number, boolean>>({}),
        [openMessages, setOpenMessages] = useState<Record<number, boolean>>({}),
        [olderShown, setOlderShown] = useState<string | null>(null);
    const scroll = useRef<HTMLDivElement>(null),
        listPosition = useRef(0),
        focusRow = useRef<number | null>(null),
        mutating = useRef(false);
    const base = `/mail/${mailbox?.id ?? ''}`;
    const listUrl = (
        updates: Record<string, string | boolean | number> = {},
    ) => {
        const params = new URLSearchParams();
        const values = {
            folder: filters.folder ?? 'inbox',
            q: filters.q ?? '',
            unread: filters.unread ? '1' : '',
            label: filters.label ?? '',
            category: filters.category ?? '',
            page: filters.page ?? 1,
            ...updates,
        };
        for (const [key, value] of Object.entries(values))
            if (value !== '') params.set(key, String(value));
        return `${base}?${params}`;
    };
    const visit = (url: string) => {
        setNavigating(true);
        router.get(
            url,
            {},
            {
                preserveState: true,
                preserveScroll: true,
                onFinish: () => setNavigating(false),
            },
        );
    };
    const back = () => visit(listUrl());
    useEffect(() => {
        const channel = new BroadcastChannel('webmail-account');
        channel.onmessage = () =>
            setToast({
                message:
                    'You switched accounts or signed out in another tab. Reload this tab to continue.',
                error: true,
            });
        return () => channel.close();
    }, []);
    useEffect(() => {
        void refreshPush(user.id).catch(() => {});
    }, [user.id]);
    const lastSync = useRef(0);
    const newestSeen = useRef({
        mailbox: mailbox?.id,
        id: props.newest_message_id ?? 0,
    });
    useEffect(() => {
        const id = props.newest_message_id ?? 0;
        newestSeen.current =
            newestSeen.current.mailbox === mailbox?.id
                ? {
                      ...newestSeen.current,
                      id: Math.max(newestSeen.current.id, id),
                  }
                : { mailbox: mailbox?.id, id };
    }, [mailbox?.id, props.newest_message_id]);
    const syncMail = async (mode: 'manual' | 'auto') => {
        if (mode === 'manual') setBusy(true);
        lastSync.current = Date.now();
        try {
            const result = await api<{
                imported: number;
                held: number;
                simulated: boolean;
                newest?: number;
                new?: number;
            }>(
                '/sync',
                'POST',
                mailbox
                    ? { mailbox_id: mailbox.id, since: newestSeen.current.id }
                    : {},
            );
            // The Worker's wake-up usually imports new mail before this poll, so count what is new to this page.
            const arrived = result.new ?? result.imported;
            if (result.newest !== undefined)
                newestSeen.current = {
                    mailbox: mailbox?.id,
                    id: Math.max(newestSeen.current.id, result.newest),
                };
            if (mode === 'manual' || arrived > 0)
                router.reload({
                    only: [
                        'messages',
                        'counts',
                        'mailbox',
                        'newest_message_id',
                    ],
                });
            if (
                mode === 'auto' &&
                arrived > 0 &&
                prefs.desktop_notifications &&
                !pushLinked(user.id) &&
                !document.hasFocus() &&
                typeof Notification !== 'undefined' &&
                Notification.permission === 'granted'
            )
                new Notification('WebMail', {
                    body:
                        arrived === 1
                            ? '1 new message'
                            : `${arrived} new messages`,
                    tag: 'webmail-new-mail',
                    icon: '/favicon.svg?v=3',
                });
            if (mode === 'manual')
                setToast({
                    message: result.simulated
                        ? 'Local inbox refreshed. No live provider connected.'
                        : arrived === 0
                          ? 'No new mail'
                          : arrived === 1
                            ? '1 new message'
                            : `${arrived} new messages`,
                });
        } catch (cause) {
            if (mode === 'manual')
                setToast({ message: (cause as Error).message, error: true });
        } finally {
            if (mode === 'manual') setBusy(false);
        }
    };
    useEffect(() => {
        if (!mailbox) return;
        const tick = () => {
            const visible = document.visibilityState === 'visible';
            // A hidden tab polls only for people who asked for new-mail notices, and less often.
            const interval = visible ? 75_000 : 300_000;
            if (
                (visible || prefs.desktop_notifications) &&
                navigator.onLine &&
                Date.now() - lastSync.current >= interval
            )
                void syncMail('auto');
        };
        const timer = window.setInterval(tick, 15_000);
        document.addEventListener('visibilitychange', tick);
        return () => {
            window.clearInterval(timer);
            document.removeEventListener('visibilitychange', tick);
        };
    }, [mailbox?.id, prefs.desktop_notifications]);
    const rememberMail = () =>
        navigationState.remember({
            url: page.url,
            position: scroll.current?.scrollTop ?? listPosition.current,
            focus: focusRow.current,
        });
    useEffect(() => {
        setQuery(filters.q ?? '');
    }, [filters.q]);
    useEffect(() => {
        setSelected([]);
        listPosition.current = 0;
        focusRow.current = null;
        if (scroll.current) scroll.current.scrollTop = 0;
    }, [
        mailbox?.id,
        filters.folder,
        filters.q,
        filters.page,
        filters.unread,
        filters.label,
        filters.category,
    ]);
    const restoredNavigation = useRef(false);
    useEffect(() => {
        if (restoredNavigation.current) return;
        restoredNavigation.current = true;
        if (navigationState.location?.url === page.url) {
            listPosition.current = navigationState.location.position;
            focusRow.current = navigationState.location.focus;
        }
    }, [navigationState.location, page.url]);
    useEffect(() => {
        if (!thread && !navigating) {
            requestAnimationFrame(() => {
                if (scroll.current)
                    scroll.current.scrollTop = listPosition.current;
                if (focusRow.current)
                    document
                        .getElementById(`open-${focusRow.current}`)
                        ?.focus({ preventScroll: true });
            });
        }
    }, [thread?.id, navigating]);
    const preference = async (patch: Partial<Preferences>) => {
        try {
            await updatePreferences(patch);
            if (patch.inbox_order || patch.page_size)
                visit(listUrl({ page: 1 }));
        } catch (e) {
            setToast({ message: (e as Error).message, error: true });
        }
    };
    const archivedLabel = (ids: number[]) => {
        const count = thread
            ? 1
            : messages.filter((message) =>
                  (message.thread_ids ?? [message.id]).some((id) =>
                      ids.includes(id),
                  ),
              ).length;
        return count > 1
            ? `${count} conversations archived`
            : 'Conversation archived';
    };
    const mutate = async (
        action: string,
        ids = selected,
        extra: Record<string, unknown> = {},
    ) => {
        if (!mailbox || !ids.length || mutating.current) return;
        mutating.current = true;
        setBusy(true);
        try {
            const result = await api<{ operation: string }>(
                `${base}/actions`,
                'POST',
                { action, ids, ...extra },
            );
            setToast({
                message:
                    action === 'archive'
                        ? archivedLabel(ids)
                        : action === 'trash'
                          ? 'Moved to Trash'
                          : 'Messages updated',
                operation: result.operation,
            });
            setSelected([]);
            setMore(false);
            setSnooze(false);
            if (
                thread &&
                ['archive', 'trash', 'spam', 'unread', 'snooze'].includes(
                    action,
                )
            ) {
                const currentIndex = messages.findIndex(
                    (message) => message.thread_id === thread.id,
                );
                const next =
                    currentIndex < 0
                        ? undefined
                        : (prefs.auto_advance === 'previous'
                              ? messages.slice(0, currentIndex).reverse()
                              : messages.slice(currentIndex + 1)
                          ).find((message) => message.thread_id !== thread.id);
                if (
                    prefs.auto_advance !== 'list' &&
                    next &&
                    next.thread_id !== thread.id
                )
                    openThread(next);
                else back();
            } else
                router.reload({
                    only: [
                        'messages',
                        'thread',
                        'counts',
                        'labels',
                        'pagination',
                    ],
                });
        } catch (e) {
            setToast({ message: (e as Error).message, error: true });
        } finally {
            mutating.current = false;
            setBusy(false);
        }
    };
    const undo = async () => {
        if (!toast?.operation || mutating.current) return;
        mutating.current = true;
        try {
            await api(`/operations/${toast.operation}/undo`, 'POST');
            setToast({ message: 'Change undone' });
            router.reload({
                only: ['messages', 'thread', 'counts', 'pagination', 'labels'],
            });
        } catch (e) {
            setToast({ message: (e as Error).message, error: true });
        } finally {
            mutating.current = false;
        }
    };
    const ownAddresses = new Set(
        [...(props.identities ?? []), mailbox?.email ?? '']
            .filter(Boolean)
            .map((email) => email.toLowerCase()),
    );
    const rowSender = (message: Message) => {
        if (filters.folder === 'sent' && message.folder === 'sent')
            return `To: ${message.to.join(', ') || '(no recipient)'}`;
        const people = message.thread_participants ?? [];
        if (people.length > 1) {
            const names = people.map((person) =>
                person.sent || ownAddresses.has(person.email.toLowerCase())
                    ? 'me'
                    : person.name.trim().split(/\s+/)[0] ||
                      person.email.split('@')[0],
            );
            return Array.from(new Set(names)).slice(0, 3).join(', ');
        }
        return message.folder === 'sent' ||
            ownAddresses.has(message.from_email.toLowerCase())
            ? 'me'
            : message.from_name || message.from_email;
    };
    const scheduledDrafts = drafts.filter((d) => isScheduled(d.status));
    const editableDrafts = drafts.filter((d) => !isScheduled(d.status));
    const cancelSchedule = async (draft: (typeof drafts)[number]) => {
        try {
            await api(`/drafts/${draft.id}/schedule`, 'DELETE');
            setToast({
                message: 'Scheduled send cancelled. The message is in Drafts.',
            });
            router.reload({ only: ['drafts', 'counts'] });
        } catch (cause) {
            setToast({ message: (cause as Error).message, error: true });
        }
    };
    const endVacation = async () => {
        if (!mailbox) return;
        try {
            await api(`/mail/${mailbox.id}/vacation`, 'PUT', {
                enabled: false,
            });
            setToast({ message: 'Vacation responder turned off.' });
            router.reload({ only: ['vacation'] });
        } catch (cause) {
            setToast({ message: (cause as Error).message, error: true });
        }
    };
    const blockSender = async (message: Message) => {
        if (!mailbox) return;
        try {
            await api(`${base}/blocked-senders`, 'POST', {
                email: message.from_email,
            });
            setToast({
                message: `Blocked ${message.from_email}. Future messages from this sender go to Spam.`,
            });
        } catch (cause) {
            setToast({ message: (cause as Error).message, error: true });
        }
    };
    const openThread = (message: Message) => {
        listPosition.current = scroll.current?.scrollTop ?? 0;
        focusRow.current = message.id;
        const suffix = listUrl().split('?')[1];
        visit(
            `${base}/thread/${encodeURIComponent(message.thread_id)}?${suffix}`,
        );
    };
    const threadIds = Array.from(
        new Set(messages.map((message) => message.thread_id)),
    );
    const threadIndex = thread ? threadIds.indexOf(thread.id) : -1;
    const openThreadId = (id: string | undefined) => {
        const target = messages.find((message) => message.thread_id === id);
        if (target) openThread(target);
    };
    const search = () => {
        setMobileSearch(false);
        visit(
            listUrl({
                q: query,
                folder: query.trim() ? 'all' : 'inbox',
                label: '',
                category: '',
                page: 1,
            }),
        );
    };
    const navigation = (
        <MailSidebar
            mailbox={mailbox}
            counts={counts}
            labels={props.labels ?? []}
            simulation={simulation}
            activeFolder={filters.folder}
            activeLabel={filters.label}
            activeCategory={filters.category}
            onNavigate={() => setDrawer(false)}
            onLeave={rememberMail}
        />
    );
    const drawerNavigation = (
        <MailSidebar
            mailbox={mailbox}
            counts={counts}
            labels={props.labels ?? []}
            simulation={simulation}
            activeFolder={filters.folder}
            activeLabel={filters.label}
            activeCategory={filters.category}
            showAllFolders
            onNavigate={() => setDrawer(false)}
            onLeave={rememberMail}
        />
    );
    const conversationIds = (ids: number[]) =>
        Array.from(
            new Set(
                ids.flatMap(
                    (id) =>
                        messages.find((message) => message.id === id)
                            ?.thread_ids ?? [id],
                ),
            ),
        );
    const actions = thread
        ? thread.messages.map((m) => m.id)
        : conversationIds(selected);
    const actionMessages = thread
        ? thread.messages
        : messages.filter((message) => selected.includes(message.id));
    const anyUnread = actionMessages.some((message) => !message.is_read);
    const allImportant =
        actionMessages.length > 0 &&
        actionMessages.every((message) => message.important);
    const canSnooze =
        actionMessages.length > 0 &&
        actionMessages.every((message) =>
            ['inbox', 'archive', 'snoozed'].includes(message.folder),
        );
    const canUnsnooze =
        actionMessages.length > 0 &&
        actionMessages.every((message) => message.folder === 'snoozed');
    const canPurge =
        actions.length > 0 &&
        (thread
            ? thread.messages.every((message) => message.folder === 'trash')
            : filters.folder === 'trash');
    const confirmPurge = () => {
        setPurgeIds([...actions]);
        setPurgeConfirmation('');
        setPurgeError('');
        setMore(false);
    };
    useEffect(() => {
        if (!prefs.keyboard_shortcuts) return;
        const shortcut = (event: KeyboardEvent) => {
            const target =
                event.target instanceof HTMLElement ? event.target : null;
            if (
                event.isComposing ||
                event.repeat ||
                event.ctrlKey ||
                event.metaKey ||
                event.altKey ||
                target?.closest(
                    'input, textarea, select, [contenteditable="true"]',
                ) ||
                document.querySelector('[role="dialog"]')
            )
                return;
            const focused = Number(
                document.activeElement?.id.replace('open-', ''),
            );
            const index = messages.findIndex(
                (message) => message.id === focused,
            );
            const currentMessage = messages[index];
            if (event.key === 'c' && mailbox) {
                event.preventDefault();
                void compose.open(mailbox.id);
            } else if (event.key === '/') {
                event.preventDefault();
                document
                    .querySelector<HTMLInputElement>('.search-bar input')
                    ?.focus();
            } else if (event.key === '?') {
                event.preventDefault();
                setHelp(true);
            } else if (!thread && (event.key === 'j' || event.key === 'k')) {
                event.preventDefault();
                const next =
                    messages[
                        Math.max(
                            0,
                            Math.min(
                                messages.length - 1,
                                index + (event.key === 'j' ? 1 : -1),
                            ),
                        )
                    ];
                if (next) document.getElementById(`open-${next.id}`)?.focus();
            } else if (!thread && event.key === 'x' && currentMessage) {
                event.preventDefault();
                setSelected((previous) =>
                    previous.includes(focused)
                        ? previous.filter((id) => id !== focused)
                        : [...previous, focused],
                );
            } else if (
                event.key === 'e' &&
                (actions.length || currentMessage)
            ) {
                event.preventDefault();
                void mutate(
                    'archive',
                    actions.length ? actions : conversationIds([focused]),
                );
            } else if (event.key === 's' && currentMessage) {
                event.preventDefault();
                void mutate(currentMessage.starred ? 'unstar' : 'star', [
                    focused,
                ]);
            }
        };
        window.addEventListener('keydown', shortcut);
        return () => window.removeEventListener('keydown', shortcut);
    });
    const list = (
        <div className="message-list" ref={scroll} {...{ 'scroll-region': '' }}>
            {props.vacation && (
                <div className="vacation-banner" role="status">
                    <span>
                        <strong>Vacation responder is on</strong>
                        {props.vacation.subject
                            ? `: ${props.vacation.subject}`
                            : ''}
                        {props.vacation.ends_on
                            ? ` · Ends ${new Date(`${props.vacation.ends_on}T00:00`).toLocaleDateString(undefined, { month: 'short', day: 'numeric' })}`
                            : ''}
                    </span>
                    <button type="button" onClick={() => void endVacation()}>
                        End now
                    </button>
                    <Link href="/settings/mail#vacation" onClick={rememberMail}>
                        Vacation settings
                    </Link>
                </div>
            )}
            <div
                className={`list-title ${filters.folder === 'inbox' && !filters.q && !filters.label ? 'list-title-inbox' : ''}`}
            >
                <h1>
                    {filters.folder === 'inbox' &&
                    !filters.q &&
                    !filters.label &&
                    filters.category &&
                    filters.category !== 'primary'
                        ? (categories.find(
                              ([key]) => key === filters.category,
                          )?.[1] ?? 'Inbox')
                        : filters.label
                          ? (props.labels?.find(
                                (item) => item.id === filters.label,
                            )?.name ?? 'Label')
                          : filters.q
                            ? 'Search results'
                            : (folders.find(
                                  (f) => f[0] === filters.folder,
                              )?.[1] ?? 'All mail')}
                </h1>
                {filters.folder !== 'inbox' || filters.q ? (
                    <span>
                        {filters.q
                            ? `Results for “${filters.q}”`
                            : filters.folder === 'drafts'
                              ? `${editableDrafts.length} drafts`
                              : filters.folder === 'scheduled'
                                ? `${scheduledDrafts.length} scheduled`
                                : `${pagination?.total ?? 0} messages`}
                    </span>
                ) : null}
            </div>
            {(props.search_error || page.props.errors.q) && (
                <p className="mail-search-error" role="alert">
                    {props.search_error || page.props.errors.q}
                </p>
            )}
            {filters.folder === 'snoozed' && (
                <p className="mail-view-note">
                    Snoozed messages return to your inbox when you next open or
                    refresh WebMail after the chosen time.
                </p>
            )}
            {filters.folder === 'inbox' &&
                !filters.q &&
                !filters.label &&
                Object.keys(props.category_counts ?? {}).length > 0 && (
                    <nav
                        className="category-tabs"
                        aria-label="Inbox categories"
                    >
                        {inboxCategories
                            .filter(
                                ([key]) => key in (props.category_counts ?? {}),
                            )
                            .map(([key, name, Icon]) => {
                                const info = props.category_counts?.[key];
                                const active =
                                    (filters.category ?? 'primary') === key;
                                const fresh =
                                    key !== 'primary' &&
                                    (info?.unread ?? 0) > 0;
                                return (
                                    <button
                                        key={key}
                                        className={`category-tab ${active ? 'active' : ''}`}
                                        aria-pressed={active}
                                        onClick={() =>
                                            visit(
                                                listUrl({
                                                    category: key,
                                                    page: 1,
                                                }),
                                            )
                                        }
                                    >
                                        <Icon
                                            size={20}
                                            strokeWidth={active ? 2 : 1.7}
                                            aria-hidden="true"
                                        />
                                        <span className="category-tab-text">
                                            <span className="category-tab-name">
                                                {name}
                                                {fresh && (
                                                    <span
                                                        className={`category-new category-new-${key}`}
                                                    >
                                                        {info?.unread} new
                                                    </span>
                                                )}
                                            </span>
                                            {fresh &&
                                                !active &&
                                                !!info?.senders?.length && (
                                                    <span className="category-senders">
                                                        {info.senders.join(
                                                            ', ',
                                                        )}
                                                    </span>
                                                )}
                                        </span>
                                    </button>
                                );
                            })}
                    </nav>
                )}
            {filters.folder === 'inbox' &&
                !filters.q &&
                !filters.label &&
                (filters.category ?? 'primary') === 'primary' &&
                inboxCategories.some(
                    ([key]) =>
                        key !== 'primary' &&
                        (props.category_counts?.[key]?.unread ?? 0) > 0,
                ) && (
                    <ul
                        className="category-bundles"
                        aria-label="New in other categories"
                    >
                        {inboxCategories
                            .filter(
                                ([key]) =>
                                    key !== 'primary' &&
                                    (props.category_counts?.[key]?.unread ??
                                        0) > 0,
                            )
                            .map(([key, name, Icon]) => {
                                const info = props.category_counts?.[key];
                                return (
                                    <li key={key}>
                                        <button
                                            type="button"
                                            className="category-bundle"
                                            onClick={() =>
                                                visit(
                                                    listUrl({
                                                        category: key,
                                                        page: 1,
                                                    }),
                                                )
                                            }
                                        >
                                            <span
                                                className={`category-bundle-icon bundle-${key}`}
                                                aria-hidden="true"
                                            >
                                                <Icon size={20} />
                                            </span>
                                            <span className="category-bundle-text">
                                                <strong>
                                                    {name}
                                                    <span
                                                        className={`category-new category-new-${key}`}
                                                    >
                                                        {info?.unread} new
                                                    </span>
                                                </strong>
                                                <small>
                                                    {info?.senders?.join(', ')}
                                                </small>
                                            </span>
                                        </button>
                                    </li>
                                );
                            })}
                    </ul>
                )}
            {filters.folder === 'scheduled' ? (
                <div>
                    {scheduledDrafts.length === 0 ? (
                        <Empty
                            title="Nothing scheduled"
                            description="Use the arrow next to Send to choose when a message goes out."
                        />
                    ) : (
                        scheduledDrafts.map((d) => (
                            <div className="draft-row scheduled-row" key={d.id}>
                                <CalendarClock size={22} />
                                <span>
                                    <strong>
                                        {d.subject || 'Untitled message'}
                                    </strong>
                                    <small>
                                        To {d.to.join(', ')} · Sends{' '}
                                        {d.send_at
                                            ? fullDate(d.send_at).split(' (')[0]
                                            : ''}
                                    </small>
                                </span>
                                <button
                                    type="button"
                                    className="secondary"
                                    onClick={() => void cancelSchedule(d)}
                                >
                                    Cancel send
                                </button>
                            </div>
                        ))
                    )}
                </div>
            ) : filters.folder === 'drafts' ? (
                <div>
                    {editableDrafts.length === 0 ? (
                        <Empty
                            title="No saved drafts"
                            description="Start a message. Your draft will be saved here as you write."
                        />
                    ) : (
                        editableDrafts.map((d) => (
                            <button
                                className="draft-row"
                                key={d.id}
                                aria-label={`Resume draft: ${d.subject || 'Untitled'}`}
                                onClick={() => compose.resume(d)}
                            >
                                <FilePenLine size={22} />
                                <span>
                                    <strong>
                                        {d.subject || 'Untitled draft'}
                                    </strong>
                                    <small>
                                        {d.to.join(', ') || 'No recipients yet'}{' '}
                                        · {d.status}
                                    </small>
                                    {d.schedule_error && (
                                        <small className="schedule-error">
                                            {d.schedule_error}
                                        </small>
                                    )}
                                </span>
                                <time>{dates(d.updated_at)}</time>
                                <ChevronRight size={17} />
                            </button>
                        ))
                    )}
                </div>
            ) : messages.length === 0 ? (
                <Empty
                    title={
                        !mailbox
                            ? 'No mailbox yet'
                            : filters.q
                              ? 'No messages found'
                              : 'All clear in here'
                    }
                    description={
                        !mailbox
                            ? ['owner', 'admin'].includes(String(user.role))
                                ? 'Open Administration → Mailboxes and select Create my mailbox. Administration asks for two-step sign-in first.'
                                : 'Ask an administrator to give you access to a mailbox.'
                            : filters.q
                              ? 'Try another sender or subject, or clear your search.'
                              : 'Messages in this folder will appear here.'
                    }
                />
            ) : (
                <ul className="rows" aria-label="Messages">
                    {messages.map((message) => (
                        <MessageRow
                            key={message.id}
                            disabled={navigating}
                            message={message}
                            selected={selected.includes(message.id)}
                            preferences={prefs}
                            labels={props.labels ?? []}
                            sender={rowSender(message)}
                            inboxChip={
                                filters.folder !== 'inbox' &&
                                message.folder === 'inbox'
                            }
                            onSelect={() =>
                                setSelected(
                                    selected.includes(message.id)
                                        ? selected.filter(
                                              (id) => id !== message.id,
                                          )
                                        : [...selected, message.id],
                                )
                            }
                            onOpen={() => openThread(message)}
                            onAction={(action) => {
                                if (action === 'snooze') {
                                    setSelected([message.id]);
                                    setSnooze(true);
                                } else
                                    void mutate(
                                        action,
                                        ['star', 'unstar'].includes(action)
                                            ? [message.id]
                                            : conversationIds([message.id]),
                                    );
                            }}
                        />
                    ))}
                </ul>
            )}
            {pagination && (pagination.next || pagination.prev) && (
                <nav className="mobile-pagination" aria-label="Message pages">
                    <IconButton
                        icon={ChevronLeft}
                        label="Previous page"
                        disabled={!pagination.prev}
                        onClick={() =>
                            pagination.prev && visit(pagination.prev)
                        }
                    />
                    <span>
                        {pagination.from}–{pagination.to} of {pagination.total}
                    </span>
                    <IconButton
                        icon={ChevronRight}
                        label="Next page"
                        disabled={!pagination.next}
                        onClick={() =>
                            pagination.next && visit(pagination.next)
                        }
                    />
                </nav>
            )}
            <div className="list-end">
                {simulation
                    ? 'Fictional local mail · no live provider connected'
                    : 'Private correspondence, in one place.'}
            </div>
        </div>
    );
    const openedUnread =
        thread?.messages.filter(
            (message) =>
                message.opened_unread && openMessages[message.id] === undefined,
        ) ?? [];
    if (openedUnread.length)
        setOpenMessages((previous) => ({
            ...previous,
            ...Object.fromEntries(
                openedUnread.map((message) => [message.id, true]),
            ),
        }));
    const isMessageOpen = (message: Message) =>
        openMessages[message.id] ?? message.id === thread?.messages.at(-1)?.id;
    const setMessageOpen = (id: number, open: boolean) =>
        setOpenMessages((previous) => ({ ...previous, [id]: open }));
    const olderMessages =
        thread && thread.messages.length >= 5 && olderShown !== thread.id
            ? thread.messages.slice(1, -2)
            : [];
    const hiddenOlder = olderMessages.every(
        (message) => !isMessageOpen(message),
    )
        ? olderMessages.map((message) => message.id)
        : [];
    const printConversation = () => {
        if (!thread) return;
        setOlderShown(thread.id);
        setOpenMessages((previous) => ({
            ...previous,
            ...Object.fromEntries(
                thread.messages.map((message) => [message.id, true]),
            ),
        }));
        window.setTimeout(() => {
            const frames = Array.from(
                document.querySelectorAll<HTMLIFrameElement>(
                    '.conversation iframe.safe-email',
                ),
            );
            const loaded = frames.map((frame) =>
                frame.contentDocument?.readyState === 'complete' &&
                frame.contentDocument.URL !== 'about:blank'
                    ? Promise.resolve()
                    : new Promise<void>((resolve) =>
                          frame.addEventListener('load', () => resolve(), {
                              once: true,
                          }),
                      ),
            );
            void Promise.race([
                Promise.all(loaded),
                new Promise((resolve) => window.setTimeout(resolve, 4000)),
            ]).then(() => requestAnimationFrame(() => printMessages(null)));
        }, 50);
    };
    const reader = thread && (
        <article className="conversation" {...{ 'scroll-region': '' }}>
            {thread.pagination.total > 30 && (
                <nav
                    className="thread-pagination"
                    aria-label="Conversation pages"
                >
                    <button
                        className="secondary"
                        disabled={!thread.pagination.older}
                        onClick={() =>
                            thread.pagination.older &&
                            visit(thread.pagination.older)
                        }
                    >
                        <ChevronLeft size={18} />
                        Older messages
                    </button>
                    <span>
                        {thread.messages.length} of {thread.pagination.total}{' '}
                        messages. Actions affect this page.
                    </span>
                    <button
                        className="secondary"
                        disabled={!thread.pagination.newer}
                        onClick={() =>
                            thread.pagination.newer &&
                            visit(thread.pagination.newer)
                        }
                    >
                        Newer messages
                        <ChevronRight size={18} />
                    </button>
                </nav>
            )}
            <div className="conversation-subject">
                <h1>{thread.subject || '(No subject)'}</h1>
                <span className="folder-badge">
                    {folders.find(
                        ([key]) => key === thread.messages[0]?.folder,
                    )?.[1] ?? thread.messages[0]?.folder}
                </span>
                <span className="conversation-tools">
                    <IconButton
                        icon={Printer}
                        label="Print all"
                        onClick={printConversation}
                    />
                    <IconButton
                        icon={ExternalLink}
                        label="Open in new window"
                        onClick={() =>
                            window.open(
                                window.location.href,
                                '_blank',
                                'noopener',
                            )
                        }
                    />
                </span>
            </div>
            {thread.messages.map((message) =>
                hiddenOlder.includes(message.id) ? (
                    message.id === hiddenOlder[0] && (
                        <button
                            key="older"
                            type="button"
                            className="conversation-older"
                            onClick={() => setOlderShown(thread.id)}
                        >
                            <span
                                className="conversation-older-count"
                                aria-hidden="true"
                            >
                                {hiddenOlder.length}
                            </span>
                            {hiddenOlder.length} older messages
                        </button>
                    )
                ) : !isMessageOpen(message) ? (
                    <section
                        className="conversation-message collapsed"
                        key={message.id}
                        data-message-id={message.id}
                    >
                        <button
                            type="button"
                            className="message-summary"
                            aria-expanded={false}
                            onClick={() => setMessageOpen(message.id, true)}
                        >
                            <span className="sender-avatar" aria-hidden="true">
                                {initials(
                                    message.from_name || message.from_email,
                                )}
                                {message.folder !== 'sent' && (
                                    <SenderPhoto
                                        key={message.id}
                                        messageId={message.id}
                                    />
                                )}
                            </span>
                            <strong className="summary-sender">
                                {message.folder === 'sent' ||
                                ownAddresses.has(
                                    message.from_email.toLowerCase(),
                                )
                                    ? 'me'
                                    : message.from_name || message.from_email}
                            </strong>
                            <span className="summary-snippet">
                                {splitQuotedText(message.body_text)
                                    .visible.replace(/\s+/g, ' ')
                                    .trim()
                                    .slice(0, 200)}
                            </span>
                            <time
                                className="summary-time"
                                dateTime={message.created_at}
                                title={new Date(
                                    message.created_at,
                                ).toLocaleString()}
                            >
                                {shortDate(message.created_at)}
                            </time>
                        </button>
                    </section>
                ) : (
                    <section
                        className="conversation-message"
                        key={message.id}
                        data-message-id={message.id}
                    >
                        <header
                            className="sender-header"
                            onClick={(event) => {
                                if (
                                    thread.messages.length < 2 ||
                                    window.getSelection()?.toString() ||
                                    (event.target as HTMLElement).closest(
                                        'button, a, input, [role="menu"], [role="dialog"]',
                                    )
                                )
                                    return;
                                setMessageOpen(message.id, false);
                            }}
                        >
                            <span className="sender-avatar">
                                {initials(
                                    message.from_name || message.from_email,
                                )}
                                {message.folder !== 'sent' && (
                                    <SenderPhoto
                                        key={message.id}
                                        messageId={message.id}
                                    />
                                )}
                            </span>
                            <div className="sender-identity">
                                <strong>
                                    {message.from_name || message.from_email}
                                </strong>
                                <span className="sender-address">
                                    &lt;{message.from_email}&gt;
                                </span>
                                <button
                                    className="recipient-disclosure"
                                    onClick={() => setDetail(message)}
                                >
                                    to{' '}
                                    {message.to.includes(mailbox?.email ?? '')
                                        ? 'me'
                                        : message.to.join(', ')}{' '}
                                    <ChevronDown size={13} />
                                </button>
                            </div>
                            <time
                                className="message-time"
                                dateTime={message.created_at}
                                title={new Date(
                                    message.created_at,
                                ).toLocaleString()}
                            >
                                <span className="time-full">
                                    {fullDate(message.created_at)}
                                </span>
                                <span className="time-short">
                                    {shortDate(message.created_at)}
                                </span>
                            </time>
                            <IconButton
                                icon={Star}
                                label={
                                    message.starred
                                        ? 'Unstar message'
                                        : 'Star message'
                                }
                                className={`icon-button ${message.starred ? 'starred' : ''}`}
                                onClick={() =>
                                    void mutate(
                                        message.starred ? 'unstar' : 'star',
                                        [message.id],
                                    )
                                }
                            />
                            <IconButton
                                icon={
                                    prefs.default_reply === 'reply-all'
                                        ? ReplyAll
                                        : Reply
                                }
                                label={
                                    prefs.default_reply === 'reply-all'
                                        ? 'Reply all'
                                        : 'Reply'
                                }
                                onClick={() =>
                                    mailbox &&
                                    void compose.open(
                                        mailbox.id,
                                        message.id,
                                        prefs.default_reply,
                                    )
                                }
                            />
                            <ActionMenu
                                icon={MoreVertical}
                                label="Message options"
                            >
                                <MenuItem
                                    icon={Reply}
                                    onSelect={() =>
                                        mailbox &&
                                        void compose.open(
                                            mailbox.id,
                                            message.id,
                                            'reply',
                                        )
                                    }
                                >
                                    Reply
                                </MenuItem>
                                <MenuItem
                                    icon={ReplyAll}
                                    onSelect={() =>
                                        mailbox &&
                                        void compose.open(
                                            mailbox.id,
                                            message.id,
                                            'reply-all',
                                        )
                                    }
                                >
                                    Reply all
                                </MenuItem>
                                <MenuItem
                                    icon={ArrowRight}
                                    onSelect={() =>
                                        mailbox &&
                                        void compose.open(
                                            mailbox.id,
                                            message.id,
                                            'forward',
                                        )
                                    }
                                >
                                    Forward
                                </MenuItem>
                                <MenuSeparator />
                                <MenuItem
                                    icon={Filter}
                                    onSelect={() => {
                                        rememberMail();
                                        router.visit(
                                            `/settings/organization/${mailbox?.id ?? ''}?filter_from=${encodeURIComponent(message.from_email)}`,
                                        );
                                    }}
                                >
                                    Filter messages like this
                                </MenuItem>
                                <MenuItem
                                    icon={Printer}
                                    onSelect={() => printMessages(message.id)}
                                >
                                    Print
                                </MenuItem>
                                <MenuItem
                                    icon={Trash2}
                                    onSelect={() =>
                                        void mutate('trash', [message.id])
                                    }
                                >
                                    Delete this message
                                </MenuItem>
                                {message.folder !== 'sent' && (
                                    <>
                                        <MenuItem
                                            icon={Ban}
                                            onSelect={() =>
                                                void blockSender(message)
                                            }
                                        >
                                            Block “
                                            {message.from_name ||
                                                message.from_email}
                                            ”
                                        </MenuItem>
                                        <MenuItem
                                            icon={TriangleAlert}
                                            onSelect={() =>
                                                void mutate('spam', [
                                                    message.id,
                                                ])
                                            }
                                        >
                                            Report spam
                                        </MenuItem>
                                    </>
                                )}
                                <MenuSeparator />
                                <MenuItem
                                    icon={Info}
                                    onSelect={() => setDetail(message)}
                                >
                                    Message details
                                </MenuItem>
                                {message.has_html && (
                                    <MenuItem
                                        icon={FileText}
                                        onSelect={() =>
                                            setPlainView({
                                                ...plainView,
                                                [message.id]:
                                                    !plainView[message.id],
                                            })
                                        }
                                    >
                                        {plainView[message.id]
                                            ? 'Show formatted message'
                                            : 'Show plain text'}
                                    </MenuItem>
                                )}
                                <MenuItem
                                    icon={Download}
                                    onSelect={() =>
                                        window.location.assign(
                                            `/messages/${message.id}/original`,
                                        )
                                    }
                                >
                                    Download original (.eml)
                                </MenuItem>
                                <MenuItem
                                    icon={Mail}
                                    onSelect={() => {
                                        const from = thread.messages.findIndex(
                                            (item) => item.id === message.id,
                                        );
                                        void mutate(
                                            'unread',
                                            thread.messages
                                                .slice(from)
                                                .map((item) => item.id),
                                        ).then(back);
                                    }}
                                >
                                    Mark unread from here
                                </MenuItem>
                            </ActionMenu>
                        </header>
                        {message.delivery_status && (
                            <div className="delivery-status">
                                {simulation ? 'Local simulator · ' : ''}
                                {{
                                    accepted: 'Accepted · delivery pending',
                                    delivered: 'Delivered to recipient server',
                                    uncertain: 'Delivery status uncertain',
                                    failed: 'Delivery failed',
                                    queued: 'Queued',
                                    bounced: 'Bounced',
                                }[message.delivery_status] ??
                                    message.delivery_status}
                            </div>
                        )}
                        {message.has_html && !plainView[message.id] ? (
                            <SafeEmailFrame
                                messageId={message.id}
                                title={`Email from ${message.from_name || message.from_email}`}
                            />
                        ) : (
                            <PlainMessageBody text={message.body_text} />
                        )}
                        {message.has_attachments && (
                            <MessageAttachments messageId={message.id} />
                        )}
                    </section>
                ),
            )}
            <div className="reply-actions">
                <button
                    className="secondary"
                    onClick={() =>
                        mailbox &&
                        void compose.open(
                            mailbox.id,
                            thread.messages.at(-1)?.id,
                            prefs.default_reply,
                        )
                    }
                >
                    {prefs.default_reply === 'reply-all' ? (
                        <ReplyAll size={18} />
                    ) : (
                        <Reply size={18} />
                    )}
                    {prefs.default_reply === 'reply-all'
                        ? 'Reply all'
                        : 'Reply'}
                </button>
                <button
                    className="secondary"
                    onClick={() =>
                        mailbox &&
                        void compose.open(
                            mailbox.id,
                            thread.messages.at(-1)?.id,
                            prefs.default_reply === 'reply-all'
                                ? 'reply'
                                : 'reply-all',
                        )
                    }
                >
                    {prefs.default_reply === 'reply-all' ? (
                        <Reply size={18} />
                    ) : (
                        <ReplyAll size={18} />
                    )}
                    {prefs.default_reply === 'reply-all'
                        ? 'Reply'
                        : 'Reply all'}
                </button>
                <button
                    className="secondary"
                    onClick={() =>
                        mailbox &&
                        void compose.open(
                            mailbox.id,
                            thread.messages.at(-1)?.id,
                            'forward',
                        )
                    }
                >
                    <ArrowRight size={18} />
                    Forward
                </button>
            </div>
        </article>
    );
    return (
        <div
            className={`mail-app ${prefs.collapsed ? 'nav-collapsed' : ''} density-${prefs.density} ${thread ? 'reading' : ''}`}
        >
            <Head
                title={`${prefs.unread_badge && counts.unread ? `(${counts.unread}) ` : ''}${thread?.subject || filters.folder || 'Mail'}`}
            />
            <a className="skip-link" href="#mail-main">
                Skip to mail
            </a>
            <header className="app-header">
                <div className="header-brand">
                    <IconButton
                        icon={Menu}
                        label="Open navigation"
                        size={24}
                        onClick={() => {
                            if (innerWidth < 1024) setDrawer(true);
                            else
                                void preference({
                                    collapsed: !prefs.collapsed,
                                });
                        }}
                    />
                    <Link
                        href="/mail"
                        className="brand-link"
                        aria-label="WebMail by Hookstack inbox"
                    >
                        <Brand />
                    </Link>
                </div>
                <form
                    className="search-bar"
                    onSubmit={(e) => {
                        e.preventDefault();
                        search();
                    }}
                >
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
                        onChange={(e) => setQuery(e.target.value)}
                        onFocus={() => {
                            if (innerWidth < 768) {
                                setMobileSearch(true);
                                router.push({
                                    url: (() => {
                                        const url = new URL(location.href);
                                        url.searchParams.set('view', 'search');
                                        return url.pathname + url.search;
                                    })(),
                                    preserveState: true,
                                    preserveScroll: true,
                                });
                            }
                        }}
                    />
                    {query && (
                        <IconButton
                            icon={X}
                            label="Clear search"
                            onClick={() => {
                                setQuery('');
                                visit(listUrl({ q: '', page: 1 }));
                            }}
                        />
                    )}
                    <IconButton
                        icon={SlidersHorizontal}
                        label="Search options"
                        onClick={() => setSearchOptions(true)}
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
                    <IconButton
                        icon={CircleHelp}
                        label="Help and installation"
                        size={24}
                        onClick={() => setHelp(true)}
                    />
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
            <aside className="mail-sidebar">{navigation}</aside>
            <main id="mail-main" className="mail-surface" tabIndex={-1}>
                <div
                    className={`mail-toolbar ${selected.length && !thread ? 'selection-active' : ''} ${!thread && !selected.length ? 'list-toolbar' : ''}`}
                >
                    {thread ? (
                        <IconButton
                            icon={ArrowLeft}
                            label="Back to messages"
                            onClick={back}
                        />
                    ) : selected.length > 0 ? (
                        <IconButton
                            icon={X}
                            label="Clear selection"
                            onClick={() => {
                                const firstSelected = selected[0];
                                setSelected([]);
                                requestAnimationFrame(() => {
                                    (
                                        document.getElementById(
                                            `open-${firstSelected}`,
                                        ) ??
                                        document.getElementById('mail-main')
                                    )?.focus({ preventScroll: true });
                                });
                            }}
                            disabled={busy}
                        />
                    ) : (
                        <span className="select-control">
                            <label className="select-all-box">
                                <input
                                    type="checkbox"
                                    aria-label="Select current page"
                                    checked={
                                        messages.length > 0 &&
                                        messages.every((message) =>
                                            selected.includes(message.id),
                                        )
                                    }
                                    onChange={() =>
                                        setSelected(
                                            messages.every((message) =>
                                                selected.includes(message.id),
                                            )
                                                ? []
                                                : messages.map((m) => m.id),
                                        )
                                    }
                                />
                            </label>
                            <ActionMenu
                                icon={ChevronDown}
                                label="Select messages"
                            >
                                {(
                                    [
                                        ['All', () => true],
                                        ['None', () => false],
                                        ['Read', (m: Message) => m.is_read],
                                        ['Unread', (m: Message) => !m.is_read],
                                        ['Starred', (m: Message) => m.starred],
                                        [
                                            'Unstarred',
                                            (m: Message) => !m.starred,
                                        ],
                                    ] as const
                                ).map(([name, matches]) => (
                                    <MenuItem
                                        key={name}
                                        onSelect={() =>
                                            setSelected(
                                                messages
                                                    .filter(matches)
                                                    .map((m) => m.id),
                                            )
                                        }
                                    >
                                        {name}
                                    </MenuItem>
                                ))}
                            </ActionMenu>
                        </span>
                    )}
                    {actions.length > 0 ? (
                        <>
                            <span className="selection-scope">
                                {!thread && (
                                    <>
                                        <span>{selected.length} selected</span>
                                        <small>on this page</small>
                                    </>
                                )}
                            </span>
                            <IconButton
                                icon={Archive}
                                label={
                                    thread
                                        ? thread.pagination.total > 30
                                            ? 'Archive visible messages'
                                            : 'Archive conversation'
                                        : 'Archive selected'
                                }
                                onClick={() => void mutate('archive', actions)}
                                disabled={busy}
                            />
                            <IconButton
                                icon={Trash2}
                                label={
                                    canPurge
                                        ? 'Delete selected permanently'
                                        : thread
                                          ? thread.pagination.total > 30
                                              ? 'Trash visible messages'
                                              : 'Trash conversation'
                                          : 'Trash selected'
                                }
                                onClick={() =>
                                    canPurge
                                        ? confirmPurge()
                                        : void mutate('trash', actions)
                                }
                                disabled={busy}
                            />
                            {filters.folder === 'spam' ? (
                                <IconButton
                                    icon={Inbox}
                                    label="Not spam"
                                    onClick={() =>
                                        void mutate('inbox', actions)
                                    }
                                    disabled={busy}
                                />
                            ) : (
                                <IconButton
                                    icon={TriangleAlert}
                                    label="Report spam"
                                    onClick={() => void mutate('spam', actions)}
                                    disabled={busy}
                                />
                            )}
                            <span className="toolbar-divider" />
                            {anyUnread ? (
                                <IconButton
                                    icon={MailOpen}
                                    label="Mark as read"
                                    onClick={() => void mutate('read', actions)}
                                    disabled={busy}
                                />
                            ) : (
                                <IconButton
                                    icon={Mail}
                                    label="Mark as unread"
                                    onClick={() =>
                                        void mutate('unread', actions)
                                    }
                                    disabled={busy}
                                />
                            )}
                            <span className="desktop-actions">
                                {canSnooze && (
                                    <IconButton
                                        icon={Clock}
                                        label="Snooze"
                                        onClick={() => setSnooze(true)}
                                        disabled={busy}
                                    />
                                )}
                                <ActionMenu
                                    icon={FolderInput}
                                    label="Move to"
                                    disabled={busy}
                                >
                                    <MenuLabel>Move to</MenuLabel>
                                    {!actionMessages.every(
                                        (m) => m.folder === 'inbox',
                                    ) && (
                                        <MenuItem
                                            icon={Inbox}
                                            onSelect={() =>
                                                void mutate('inbox', actions)
                                            }
                                        >
                                            Inbox
                                        </MenuItem>
                                    )}
                                    <MenuItem
                                        icon={TriangleAlert}
                                        onSelect={() =>
                                            void mutate('spam', actions)
                                        }
                                    >
                                        Spam
                                    </MenuItem>
                                    <MenuItem
                                        icon={Trash2}
                                        onSelect={() =>
                                            void mutate('trash', actions)
                                        }
                                    >
                                        Trash
                                    </MenuItem>
                                    <MenuSeparator />
                                    <MenuLabel>Inbox tab</MenuLabel>
                                    {categories.map(([value, name]) => (
                                        <MenuItem
                                            key={value}
                                            onSelect={() =>
                                                void mutate(
                                                    'category',
                                                    actions,
                                                    {
                                                        category: value,
                                                    },
                                                )
                                            }
                                        >
                                            {name}
                                        </MenuItem>
                                    ))}
                                </ActionMenu>
                                <ActionMenu
                                    icon={Tag}
                                    label="Labels"
                                    disabled={busy}
                                >
                                    <MenuLabel>Label as</MenuLabel>
                                    {(props.labels ?? []).map((item) => {
                                        const count = actionMessages.filter(
                                            (m) =>
                                                (m.labels ?? []).includes(
                                                    item.name,
                                                ),
                                        ).length;
                                        return (
                                            <MenuCheck
                                                key={item.id}
                                                checked={
                                                    count === 0
                                                        ? false
                                                        : count ===
                                                            actionMessages.length
                                                          ? true
                                                          : 'indeterminate'
                                                }
                                                onChange={(checked) =>
                                                    void mutate(
                                                        checked
                                                            ? 'label'
                                                            : 'remove-label',
                                                        actions,
                                                        { label_id: item.id },
                                                    )
                                                }
                                            >
                                                {item.name}
                                            </MenuCheck>
                                        );
                                    })}
                                    {(props.labels ?? []).length > 0 && (
                                        <MenuSeparator />
                                    )}
                                    <MenuItem
                                        icon={Settings2}
                                        onSelect={() => {
                                            rememberMail();
                                            router.visit(
                                                `/settings/organization/${mailbox?.id ?? ''}`,
                                            );
                                        }}
                                    >
                                        Create or manage labels
                                    </MenuItem>
                                </ActionMenu>
                                <ActionMenu
                                    icon={MoreVertical}
                                    label="More"
                                    disabled={busy}
                                >
                                    {allImportant ? (
                                        <MenuItem
                                            icon={Flag}
                                            onSelect={() =>
                                                void mutate(
                                                    'unimportant',
                                                    actions,
                                                )
                                            }
                                        >
                                            Mark as not important
                                        </MenuItem>
                                    ) : (
                                        <MenuItem
                                            icon={Flag}
                                            onSelect={() =>
                                                void mutate(
                                                    'important',
                                                    actions,
                                                )
                                            }
                                        >
                                            Mark as important
                                        </MenuItem>
                                    )}
                                    {anyUnread ? (
                                        <MenuItem
                                            icon={Mail}
                                            onSelect={() =>
                                                void mutate('unread', actions)
                                            }
                                        >
                                            Mark as unread
                                        </MenuItem>
                                    ) : (
                                        <MenuItem
                                            icon={MailOpen}
                                            onSelect={() =>
                                                void mutate('read', actions)
                                            }
                                        >
                                            Mark as read
                                        </MenuItem>
                                    )}
                                    {canUnsnooze && (
                                        <MenuItem
                                            icon={Inbox}
                                            onSelect={() =>
                                                void mutate('unsnooze', actions)
                                            }
                                        >
                                            Return to Inbox now
                                        </MenuItem>
                                    )}
                                    {canPurge && (
                                        <MenuItem
                                            icon={Trash2}
                                            danger
                                            onSelect={confirmPurge}
                                        >
                                            Delete forever
                                        </MenuItem>
                                    )}
                                </ActionMenu>
                            </span>
                            <span className="mobile-actions">
                                <IconButton
                                    icon={MoreVertical}
                                    label="More message actions"
                                    onClick={() => setMore(true)}
                                />
                            </span>
                        </>
                    ) : (
                        <>
                            <IconButton
                                icon={RefreshCw}
                                label="Refresh mail"
                                disabled={busy}
                                onClick={() => void syncMail('manual')}
                            />
                            <span className="desktop-actions">
                                <ActionMenu
                                    icon={MoreVertical}
                                    label="More email options"
                                >
                                    <MenuItem
                                        icon={MailOpen}
                                        disabled={
                                            !messages.some((m) => !m.is_read)
                                        }
                                        onSelect={() =>
                                            void mutate(
                                                'read',
                                                messages
                                                    .filter((m) => !m.is_read)
                                                    .map((m) => m.id),
                                            )
                                        }
                                    >
                                        Mark all as read
                                    </MenuItem>
                                </ActionMenu>
                            </span>
                        </>
                    )}
                    <div className="toolbar-right">
                        {thread && threadIndex >= 0 ? (
                            <>
                                <span>
                                    {(pagination?.from ?? 1) + threadIndex} of{' '}
                                    {pagination?.total ?? threadIds.length}
                                </span>
                                <IconButton
                                    icon={ChevronLeft}
                                    label="Newer"
                                    disabled={threadIndex === 0}
                                    onClick={() =>
                                        openThreadId(threadIds[threadIndex - 1])
                                    }
                                />
                                <IconButton
                                    icon={ChevronRight}
                                    label="Older"
                                    disabled={
                                        threadIndex >= threadIds.length - 1
                                    }
                                    onClick={() =>
                                        openThreadId(threadIds[threadIndex + 1])
                                    }
                                />
                            </>
                        ) : (
                            !thread && (
                                <>
                                    {pagination && (
                                        <span>
                                            {filters.folder === 'drafts' ||
                                            filters.folder === 'scheduled'
                                                ? `${(filters.folder === 'drafts' ? editableDrafts : scheduledDrafts).length} ${filters.folder === 'drafts' ? 'drafts' : 'scheduled'}`
                                                : pagination.total
                                                  ? `${pagination.from}–${pagination.to} of ${pagination.total}`
                                                  : '0 messages'}
                                        </span>
                                    )}
                                    <IconButton
                                        icon={ChevronLeft}
                                        label="Previous page"
                                        disabled={!pagination?.prev}
                                        onClick={() =>
                                            pagination?.prev &&
                                            visit(pagination.prev)
                                        }
                                    />
                                    <IconButton
                                        icon={ChevronRight}
                                        label="Next page"
                                        disabled={!pagination?.next}
                                        onClick={() =>
                                            pagination?.next &&
                                            visit(pagination.next)
                                        }
                                    />
                                </>
                            )
                        )}
                        <span className="mobile-settings">
                            <IconButton
                                icon={Settings}
                                label="Quick settings"
                                onClick={() => setSettings(true)}
                            />
                        </span>
                    </div>
                </div>
                <div
                    className={`mail-content ${prefs.pane !== 'none' ? 'pane-enabled' : ''} ${prefs.pane === 'bottom' ? 'pane-bottom' : ''} ${thread ? 'has-thread' : ''}`}
                >
                    {(!thread || prefs.pane !== 'none') && list}
                    {reader}
                </div>
            </main>
            <button
                className="mobile-compose compose-button"
                disabled={!mailbox}
                onClick={() => mailbox && void compose.open(mailbox.id)}
            >
                <Pencil size={22} />
                Compose
            </button>
            {toast && (
                <div
                    className={`toast ${toast.error ? 'toast-error' : ''}`}
                    role={toast.error ? 'alert' : 'status'}
                >
                    <span>{toast.message}</span>
                    {toast.operation && (
                        <button onClick={() => void undo()}>Undo</button>
                    )}
                    <IconButton
                        icon={X}
                        label="Dismiss notification"
                        onClick={() => setToast(null)}
                    />
                </div>
            )}
            <Sheet
                open={drawer}
                onClose={() => setDrawer(false)}
                title="WebMail"
                branded
                side="left"
            >
                <div className="drawer-navigation">
                    {drawerNavigation}
                    <button
                        className="nav-item"
                        onClick={() => {
                            setDrawer(false);
                            void syncMail('manual');
                        }}
                    >
                        <RefreshCw size={19} />
                        Refresh mail
                    </button>
                    <button
                        className="nav-item"
                        onClick={() => {
                            setDrawer(false);
                            setSettings(true);
                        }}
                    >
                        <Settings size={19} />
                        Settings
                    </button>
                    <button
                        className="nav-item"
                        onClick={() => {
                            setDrawer(false);
                            setHelp(true);
                        }}
                    >
                        <CircleHelp size={19} />
                        Help and installation
                    </button>
                </div>
            </Sheet>
            <QuickSettingsSheet
                open={settings}
                onClose={() => setSettings(false)}
                onLeave={rememberMail}
                onPreference={(patch) => void preference(patch)}
            />
            <AccountSheet
                open={account}
                onClose={() => setAccount(false)}
                mailbox={mailbox}
                mailboxes={mailboxes}
                onLeave={rememberMail}
            />
            <Sheet
                open={searchOptions}
                onClose={() => {
                    setSearchOptions(false);
                    if (
                        innerWidth < 768 &&
                        new URLSearchParams(location.search).get('view') ===
                            'search'
                    )
                        setMobileSearch(true);
                }}
                title="Search options"
                side="search"
            >
                <SearchOptions
                    query={query}
                    scope={query !== filters.q ? 'all' : filters.folder}
                    unread={filters.unread}
                    label={
                        props.labels.find((label) => label.id === filters.label)
                            ?.name ?? ''
                    }
                    category={filters.category ?? ''}
                    labels={props.labels.map((label) => label.name)}
                    onSearch={(text, fields, category) => {
                        setQuery(text);
                        setSearchOptions(false);
                        setMobileSearch(false);
                        visit(
                            listUrl({
                                q: text,
                                folder: fields.scope,
                                unread: fields.unread ? '1' : '',
                                label: '',
                                category,
                                page: 1,
                            }),
                        );
                    }}
                />
                <details className="search-syntax">
                    <summary>Search syntax</summary>
                    <p className="field-help">
                        Combine sender, subject, date and message state.
                        Searches stay within the current mailbox.
                    </p>
                    <dl className="search-examples">
                        <dt>From a person</dt>
                        <dd>
                            <code>from:person@example.com</code>
                        </dd>
                        <dt>Unread attachments</dt>
                        <dd>
                            <code>is:unread has:attachment</code>
                        </dd>
                        <dt>A date range</dt>
                        <dd>
                            <code>after:2026-10-01 before:2026-11-01</code>
                        </dd>
                        <dt>A label or phrase</dt>
                        <dd>
                            <code>
                                label:Projects subject:&quot;weekly notes&quot;
                            </code>
                        </dd>
                    </dl>
                </details>
            </Sheet>
            <Sheet
                open={mobileSearch}
                onClose={() => {
                    setMobileSearch(false);
                    router.replace({
                        url: listUrl(),
                        preserveState: true,
                        preserveScroll: true,
                    });
                }}
                title="Search mail"
            >
                <form
                    className="mobile-search-form"
                    onSubmit={(e) => {
                        e.preventDefault();
                        search();
                    }}
                >
                    <label>
                        Sender, recipient or subject
                        <input
                            autoFocus
                            value={query}
                            onChange={(e) => setQuery(e.target.value)}
                            placeholder="Search this mailbox"
                            maxLength={200}
                        />
                    </label>
                    <button className="primary" type="submit">
                        <Search size={18} />
                        Search
                    </button>
                </form>
                <p className="field-help">
                    Only mailboxes you belong to are searchable.
                </p>
                <button
                    className="secondary"
                    type="button"
                    onClick={(event) => {
                        event.currentTarget.focus({ preventScroll: true });
                        setMobileSearch(false);
                        setSearchOptions(true);
                    }}
                >
                    <SlidersHorizontal size={18} />
                    Search options
                </button>
            </Sheet>
            <Sheet
                open={more}
                onClose={() => setMore(false)}
                title="Message actions"
                side="bottom"
            >
                <div className="action-menu">
                    {thread && thread.pagination.total > 30 && (
                        <p className="field-help">
                            Actions affect only the {thread.messages.length}{' '}
                            messages on this conversation page.
                        </p>
                    )}
                    {anyUnread ? (
                        <button onClick={() => void mutate('read', actions)}>
                            <MailOpen size={19} />
                            Mark as read
                        </button>
                    ) : (
                        <button onClick={() => void mutate('unread', actions)}>
                            <Mail size={19} />
                            Mark as unread
                        </button>
                    )}
                    {!actionMessages.every((m) => m.folder === 'inbox') && (
                        <button onClick={() => void mutate('inbox', actions)}>
                            <Inbox size={19} />
                            Move to Inbox
                        </button>
                    )}
                    {filters.folder !== 'spam' && (
                        <button onClick={() => void mutate('spam', actions)}>
                            <TriangleAlert size={19} />
                            Report spam
                        </button>
                    )}
                    {allImportant ? (
                        <button
                            onClick={() => void mutate('unimportant', actions)}
                        >
                            <Flag size={19} />
                            Mark as not important
                        </button>
                    ) : (
                        <button
                            onClick={() => void mutate('important', actions)}
                        >
                            <Flag size={19} />
                            Mark as important
                        </button>
                    )}
                    {canSnooze && (
                        <button
                            onClick={() => {
                                setMore(false);
                                setSnooze(true);
                            }}
                        >
                            <Clock size={19} />
                            Snooze
                        </button>
                    )}
                    {canUnsnooze && (
                        <button
                            onClick={() => void mutate('unsnooze', actions)}
                        >
                            <Inbox size={19} />
                            Return snoozed to Inbox
                        </button>
                    )}
                    {canPurge && (
                        <button className="error-text" onClick={confirmPurge}>
                            <Trash2 size={19} />
                            Delete permanently
                        </button>
                    )}
                    <label>
                        Label
                        <select
                            aria-label="Label"
                            value={labelId}
                            onChange={(event) => setLabelId(event.target.value)}
                        >
                            <option value="">Choose a label</option>
                            {(props.labels ?? []).map((item) => (
                                <option key={item.id} value={item.id}>
                                    {item.name}
                                </option>
                            ))}
                        </select>
                    </label>
                    <div className="button-row">
                        <button
                            className="secondary"
                            disabled={!labelId || busy}
                            onClick={() =>
                                void mutate('label', actions, {
                                    label_id: Number(labelId),
                                })
                            }
                        >
                            <Tag size={18} />
                            Apply label
                        </button>
                        <button
                            className="secondary"
                            disabled={!labelId || busy}
                            onClick={() =>
                                void mutate('remove-label', actions, {
                                    label_id: Number(labelId),
                                })
                            }
                        >
                            Remove label
                        </button>
                    </div>
                    <Link
                        className="text-link"
                        href={`/settings/organization/${mailbox?.id ?? ''}`}
                        onClick={rememberMail}
                    >
                        Create or manage labels
                    </Link>
                    <label>
                        Category
                        <select
                            aria-label="Category"
                            value={categoryTarget}
                            onChange={(event) =>
                                setCategoryTarget(event.target.value)
                            }
                        >
                            {categories.map(([value, name]) => (
                                <option key={value} value={value}>
                                    {name}
                                </option>
                            ))}
                        </select>
                    </label>
                    <button
                        className="secondary"
                        disabled={busy}
                        onClick={() =>
                            void mutate('category', actions, {
                                category: categoryTarget,
                            })
                        }
                    >
                        Move to category
                    </button>
                </div>
            </Sheet>
            <Sheet
                open={snooze}
                onClose={() => setSnooze(false)}
                title="Snooze messages"
                side="bottom"
            >
                <p>
                    Move these messages out of the way until later. They will
                    return to your inbox when you next open or refresh WebMail
                    after the chosen time.
                </p>
                <div className="action-list">
                    <button
                        disabled={busy}
                        onClick={() =>
                            void mutate('snooze', actions, {
                                snoozed_until: new Date(
                                    Date.now() + 3_600_000,
                                ).toISOString(),
                            })
                        }
                    >
                        <Clock size={19} />
                        In one hour
                    </button>
                    <button
                        disabled={busy}
                        onClick={() => {
                            const date = new Date();
                            date.setDate(date.getDate() + 1);
                            date.setHours(9, 0, 0, 0);
                            void mutate('snooze', actions, {
                                snoozed_until: date.toISOString(),
                            });
                        }}
                    >
                        <Clock size={19} />
                        Tomorrow at 9:00 AM
                    </button>
                </div>
                <form
                    className="admin-form"
                    onSubmit={(event) => {
                        event.preventDefault();
                        const date = new Date(snoozeDate);
                        if (!Number.isNaN(date.valueOf()))
                            void mutate('snooze', actions, {
                                snoozed_until: date.toISOString(),
                            });
                    }}
                >
                    <label>
                        Choose date and time
                        <input
                            type="datetime-local"
                            required
                            value={snoozeDate}
                            onChange={(event) =>
                                setSnoozeDate(event.target.value)
                            }
                        />
                    </label>
                    <p className="field-help">
                        Your local time:{' '}
                        {Intl.DateTimeFormat().resolvedOptions().timeZone}.
                        Organization changes are shared with this mailbox’s
                        members.
                    </p>
                    <button className="primary" disabled={busy || !snoozeDate}>
                        Snooze until this time
                    </button>
                </form>
            </Sheet>
            <Sheet
                open={purgeIds.length > 0}
                onClose={() => {
                    if (!busy) setPurgeIds([]);
                }}
                title="Permanently delete these messages?"
                side="bottom"
            >
                <p>
                    The {purgeIds.length} selected Trash{' '}
                    {purgeIds.length === 1 ? 'message' : 'messages'}, including
                    original content and attachments, will be deleted. This
                    cannot be undone. Other mail and drafts are retained.
                </p>
                <form
                    className="admin-form"
                    onSubmit={async (event) => {
                        event.preventDefault();
                        if (!mailbox || busy || purgeConfirmation !== 'DELETE')
                            return;
                        setBusy(true);
                        setPurgeError('');
                        try {
                            const result = await api<{ deleted: number }>(
                                `${base}/trash`,
                                'DELETE',
                                {
                                    ids: purgeIds,
                                    confirmation: purgeConfirmation,
                                },
                            );
                            setPurgeIds([]);
                            setSelected([]);
                            setToast({
                                message: `${result.deleted} ${result.deleted === 1 ? 'message' : 'messages'} permanently deleted.`,
                            });
                            visit(listUrl());
                        } catch (cause) {
                            setPurgeError(
                                `Deletion not confirmed. Refresh Trash before trying again. ${(cause as Error).message}`,
                            );
                        } finally {
                            setBusy(false);
                        }
                    }}
                >
                    <label>
                        Type DELETE to confirm
                        <input
                            value={purgeConfirmation}
                            onChange={(event) =>
                                setPurgeConfirmation(event.target.value)
                            }
                            autoComplete="off"
                            spellCheck={false}
                            required
                            disabled={busy}
                        />
                    </label>
                    {purgeError && (
                        <p role="alert" className="error-text">
                            {purgeError}
                        </p>
                    )}
                    <div className="button-row">
                        <button
                            type="button"
                            className="secondary"
                            onClick={() => setPurgeIds([])}
                            disabled={busy}
                        >
                            Cancel
                        </button>
                        <button
                            className="danger-button"
                            disabled={busy || purgeConfirmation !== 'DELETE'}
                        >
                            {busy ? 'Deleting…' : 'Delete permanently'}
                        </button>
                    </div>
                </form>
            </Sheet>
            <Sheet
                open={!!detail}
                onClose={() => setDetail(null)}
                title="Message details"
                side="bottom"
            >
                {detail && (
                    <>
                        <dl className="message-details">
                            <dt>From</dt>
                            <dd>
                                {detail.from_name} &lt;{detail.from_email}&gt;
                            </dd>
                            <dt>To</dt>
                            <dd>{detail.to.join(', ')}</dd>
                            {detail.cc.length > 0 && (
                                <>
                                    <dt>Cc</dt>
                                    <dd>{detail.cc.join(', ')}</dd>
                                </>
                            )}
                            <dt>Date</dt>
                            <dd>
                                {new Date(detail.created_at).toLocaleString()}
                            </dd>
                            <dt>Subject</dt>
                            <dd>{detail.subject || '(No subject)'}</dd>
                        </dl>
                        <a
                            className="secondary"
                            href={`/messages/${detail.id}/original`}
                            download
                        >
                            <Download size={18} />
                            Download original (.eml)
                        </a>
                        <p className="field-help">
                            Contains the original message, including any
                            attachments. Only open files you trust.
                        </p>
                    </>
                )}
            </Sheet>
            <Sheet
                open={help}
                onClose={() => setHelp(false)}
                title="A quieter place for your mail"
            >
                <p>
                    WebMail is a private, limited free-tier pilot. Your
                    administrator creates your account and manages providers.
                </p>
                <a
                    href="/help/setup"
                    target="_blank"
                    rel="noopener noreferrer"
                    className="setup-guide-link"
                >
                    Setup guide <ArrowRight size={16} />
                    <span className="sr-only">(opens in a new tab)</span>
                </a>
                <p>
                    Step-by-step help for personal settings, accounts, your
                    domain and provider connections.
                </p>
                <h3>Install on your device</h3>
                <p>
                    Where supported, use your browser’s Install app option. On
                    iPhone Safari, use Share → Add to Home Screen. Installation
                    and standalone behavior depend on your browser.
                </p>
                <h3>When you’re offline</h3>
                <p>
                    Mail requires a connection. Unsaved drafts stay in the open
                    window only. Keep it open and reconnect before closing.
                </p>
                <h3>Sending limits</h3>
                <p>
                    The organization shares its sending allowance. Attachments
                    may total up to 128 KiB (PDF, images, and text). Complete
                    messages are limited to 256 KiB.
                </p>
                <h3>Keyboard shortcuts</h3>
                <p>
                    Enable shortcuts in{' '}
                    <Link href="/settings/mail" onClick={rememberMail}>
                        Mail settings
                    </Link>
                    . Shortcuts pause while you type or use a dialog.
                </p>
                <dl className="search-examples">
                    <dt>Compose / search</dt>
                    <dd>
                        <kbd>C</kbd> / <kbd>/</kbd>
                    </dd>
                    <dt>Next / previous message</dt>
                    <dd>
                        <kbd>J</kbd> / <kbd>K</kbd>
                    </dd>
                    <dt>Select / star</dt>
                    <dd>
                        <kbd>X</kbd> / <kbd>S</kbd>
                    </dd>
                    <dt>Archive / help</dt>
                    <dd>
                        <kbd>E</kbd> / <kbd>?</kbd>
                    </dd>
                </dl>
                {simulation && (
                    <p className="notice">
                        This local pilot uses fictional messages and a
                        deterministic provider. No real email is sent.
                    </p>
                )}
            </Sheet>
        </div>
    );
}
function Empty({ title, description }: { title: string; description: string }) {
    return (
        <div className="empty-state">
            <Inbox size={38} strokeWidth={1.2} />
            <h2>{title}</h2>
            <p>{description}</p>
        </div>
    );
}
function MessageRow({
    message,
    selected,
    preferences,
    labels,
    sender,
    inboxChip,
    onSelect,
    onOpen,
    onAction,
    disabled,
}: {
    disabled: boolean;
    message: Message;
    selected: boolean;
    preferences: Preferences;
    labels: MailLabel[];
    sender: string;
    inboxChip: boolean;
    onSelect: () => void;
    onOpen: () => void;
    onAction: (action: string) => void;
}) {
    const avatarName =
        sender === 'me' || sender.startsWith('To: ')
            ? message.from_name || message.from_email
            : (sender.split(', ').find((name) => name !== 'me') ?? sender);
    const pointer = useRef<{ x: number; y: number } | null>(null),
        [drag, setDrag] = useState(0);
    return (
        <li
            className={`message-row ${!message.is_read ? 'unread' : ''} ${selected ? 'selected' : ''} ${drag ? 'swiping' : ''}`}
            onPointerDown={(e) => {
                if (
                    e.pointerType === 'touch' &&
                    e.clientX > 24 &&
                    e.clientX < innerWidth - 24
                )
                    pointer.current = { x: e.clientX, y: e.clientY };
            }}
            onPointerMove={(e) => {
                if (!pointer.current) return;
                const x = e.clientX - pointer.current.x,
                    y = e.clientY - pointer.current.y;
                if (Math.abs(y) > 18 && Math.abs(y) > Math.abs(x)) {
                    pointer.current = null;
                    setDrag(0);
                    return;
                }
                if (Math.abs(x) > 24 && Math.abs(x) > Math.abs(y) * 1.7)
                    setDrag(Math.max(-110, Math.min(110, x)));
            }}
            onPointerCancel={() => {
                pointer.current = null;
                setDrag(0);
            }}
            onPointerUp={() => {
                if (Math.abs(drag) > 75) {
                    const action =
                        drag < 0
                            ? preferences.swipe_left
                            : preferences.swipe_right;
                    if (action !== 'none')
                        onAction(
                            action === 'read'
                                ? message.is_read
                                    ? 'unread'
                                    : 'read'
                                : action,
                        );
                }
                pointer.current = null;
                setDrag(0);
            }}
        >
            <span className="swipe-label" aria-hidden="true">
                {drag < 0
                    ? preferences.swipe_left === 'archive'
                        ? 'Archive'
                        : 'Mark read / unread'
                    : preferences.swipe_right === 'archive'
                      ? 'Archive'
                      : 'Mark read / unread'}
            </span>
            <div
                className="row-inner"
                style={
                    drag ? { transform: `translateX(${drag}px)` } : undefined
                }
            >
                <label className="row-select">
                    <input
                        type="checkbox"
                        checked={selected}
                        onChange={onSelect}
                        aria-label={`Select ${message.subject || '(No subject)'}`}
                    />
                    <span
                        className="row-avatar"
                        aria-hidden="true"
                        style={
                            selected
                                ? undefined
                                : { background: avatarTone(avatarName) }
                        }
                    >
                        {selected ? (
                            <Check size={19} />
                        ) : (
                            <>
                                {initials(avatarName).charAt(0)}
                                {message.folder !== 'sent' && (
                                    <SenderPhoto
                                        key={message.id}
                                        messageId={message.id}
                                    />
                                )}
                            </>
                        )}
                    </span>
                </label>
                <button
                    className={`row-star ${message.starred ? 'starred' : ''}`}
                    aria-label={
                        message.starred ? 'Unstar message' : 'Star message'
                    }
                    onClick={() =>
                        onAction(message.starred ? 'unstar' : 'star')
                    }
                >
                    <Star size={18} strokeWidth={1.6} />
                </button>
                <button
                    disabled={disabled}
                    className="row-open"
                    id={`open-${message.id}`}
                    onClick={() => {
                        if (Math.abs(drag) < 24) onOpen();
                    }}
                >
                    <span className="row-sender">
                        <span className="row-sender-names">{sender}</span>
                        {(message.thread_size ?? 1) > 1 && (
                            <span className="row-count">
                                <span className="sr-only">, </span>
                                {message.thread_size}
                                <span className="sr-only"> messages</span>
                            </span>
                        )}
                    </span>
                    <span className="row-content">
                        {inboxChip && (
                            <span className="message-label folder-chip">
                                Inbox
                            </span>
                        )}
                        {message.labels?.slice(0, 2).map((name) => (
                            <span
                                key={name}
                                className="message-label catalog-label"
                                style={
                                    {
                                        '--chip':
                                            labels.find(
                                                (label) => label.name === name,
                                            )?.color ?? 'var(--text-muted)',
                                    } as React.CSSProperties
                                }
                            >
                                {name}
                            </span>
                        ))}
                        {message.important && (
                            <Flag
                                size={14}
                                className="row-marker"
                                aria-label="Important"
                            />
                        )}
                        {message.has_attachments && (
                            <Paperclip
                                size={14}
                                className="row-marker"
                                aria-label="Has attachments"
                            />
                        )}
                        {message.snoozed_until && (
                            <Clock
                                size={14}
                                className="row-marker"
                                aria-label={`Snoozed until ${new Date(message.snoozed_until).toLocaleString()}`}
                            />
                        )}
                        <span
                            className="row-subject"
                            id={`subject-${message.id}`}
                        >
                            <span className="sr-only">Open conversation: </span>
                            {message.subject || '(No subject)'}
                        </span>
                        {preferences.snippets && (
                            <>
                                <span className="row-dash"> - </span>
                                <span className="row-snippet">
                                    {splitQuotedText(message.body_text)
                                        .visible.replace(/\s+/g, ' ')
                                        .slice(0, 180)}
                                </span>
                            </>
                        )}
                    </span>
                    <time title={new Date(message.created_at).toLocaleString()}>
                        {dates(message.created_at)}
                    </time>
                </button>
                {preferences.hover_actions && (
                    <div className="row-hover-actions">
                        <IconButton
                            icon={Archive}
                            label={`Archive ${message.subject || 'message'}`}
                            onClick={() => onAction('archive')}
                        />
                        <IconButton
                            icon={Trash2}
                            label={`Trash ${message.subject || 'message'}`}
                            onClick={() => onAction('trash')}
                        />
                        <IconButton
                            icon={message.is_read ? Mail : MailOpen}
                            label={
                                message.is_read
                                    ? 'Mark message unread'
                                    : 'Mark message read'
                            }
                            onClick={() =>
                                onAction(message.is_read ? 'unread' : 'read')
                            }
                        />
                        {['inbox', 'archive', 'snoozed'].includes(
                            message.folder,
                        ) && (
                            <IconButton
                                icon={Clock}
                                label={`Snooze ${message.subject || 'message'}`}
                                onClick={() => onAction('snooze')}
                            />
                        )}
                    </div>
                )}
            </div>
        </li>
    );
}

function useDarkTheme() {
    const read = () => document.documentElement.classList.contains('dark');
    const [dark, setDark] = useState(read);
    useEffect(() => {
        const observer = new MutationObserver(() => setDark(read()));
        observer.observe(document.documentElement, {
            attributes: true,
            attributeFilter: ['class'],
        });
        return () => observer.disconnect();
    }, []);
    return dark;
}

function SafeEmailFrame({
    messageId,
    title,
}: {
    messageId: number;
    title: string;
}) {
    const frame = useRef<HTMLIFrameElement>(null);
    const [height, setHeight] = useState(160);
    const [imagesHidden, setImagesHidden] = useState(false);
    const [hasQuote, setHasQuote] = useState(false);
    const [quoteShown, setQuoteShown] = useState(false);
    const quoteShownRef = useRef(quoteShown);
    const quoted = useRef<HTMLElement[]>([]);
    const refit = useRef<() => void>(() => {});
    const dark = useDarkTheme();
    useEffect(() => {
        quoteShownRef.current = quoteShown;
        for (const node of quoted.current)
            node.style.display = quoteShown ? '' : 'none';
        refit.current();
    }, [quoteShown]);
    useEffect(() => {
        const element = frame.current;
        if (!element) return;
        let lastWidth = -1;
        // Like Gmail, mail wider than the reading area is scaled down to fit instead of scrolling sideways.
        const fit = () => {
            const doc = element.contentDocument;
            const root = doc?.documentElement;
            if (!root || element.clientWidth === lastWidth) return;
            lastWidth = element.clientWidth;
            root.style.zoom = '1';
            const scale = Math.min(
                1,
                Math.max(
                    0.4,
                    element.clientWidth / Math.max(1, root.scrollWidth),
                ),
            );
            root.style.zoom = String(scale);
            setHeight(
                Math.max(60, Math.ceil(root.getBoundingClientRect().height)),
            );
        };
        refit.current = () => {
            lastWidth = -1;
            fit();
        };
        const load = () => {
            const doc = element.contentDocument;
            if (!doc) return;
            setImagesHidden(
                doc
                    .querySelector('meta[name="webmail-images"]')
                    ?.getAttribute('content') === 'hidden',
            );
            if (dark && !doc.documentElement.dataset.adapted) {
                doc.documentElement.dataset.adapted = 'dark';
                adaptEmailToDark(doc);
            }
            quoted.current = findQuotedHtml(doc).filter(
                (node): node is HTMLElement => 'style' in node,
            );
            for (const node of quoted.current)
                node.style.display = quoteShownRef.current ? '' : 'none';
            setHasQuote(quoted.current.length > 0);
            refit.current();
        };
        const observer = new ResizeObserver(fit);
        observer.observe(element);
        element.addEventListener('load', load);
        // A cached frame can finish loading before this effect attaches its listener.
        if (
            element.contentDocument?.readyState === 'complete' &&
            element.contentDocument.URL !== 'about:blank'
        )
            load();
        return () => {
            element.removeEventListener('load', load);
            observer.disconnect();
            refit.current = () => {};
        };
    }, [messageId, dark]);
    return (
        <>
            {imagesHidden && (
                <div className="reader-notice">
                    Images in this message are hidden to protect your privacy.
                </div>
            )}
            <iframe
                key={dark ? 'dark' : 'light'}
                ref={frame}
                className="safe-email"
                src={`/messages/${messageId}/html`}
                sandbox="allow-same-origin allow-popups allow-popups-to-escape-sandbox"
                referrerPolicy="no-referrer"
                title={title}
                style={{ height }}
            />
            {hasQuote && (
                <QuoteToggle
                    shown={quoteShown}
                    onToggle={() => setQuoteShown(!quoteShown)}
                />
            )}
        </>
    );
}

function QuoteToggle({
    shown,
    onToggle,
}: {
    shown: boolean;
    onToggle: () => void;
}) {
    return (
        <button
            type="button"
            className="quote-toggle"
            aria-expanded={shown}
            aria-label={shown ? 'Hide quoted text' : 'Show quoted text'}
            title={shown ? 'Hide quoted text' : 'Show quoted text'}
            onClick={onToggle}
        >
            <span className="quote-pill">
                <MoreHorizontal size={16} aria-hidden="true" />
            </span>
        </button>
    );
}

function PlainMessageBody({ text }: { text: string }) {
    const [shown, setShown] = useState(false);
    const { visible, quoted } = splitQuotedText(text);
    return (
        <>
            <div className="message-body">{visible}</div>
            {quoted && (
                <>
                    <QuoteToggle
                        shown={shown}
                        onToggle={() => setShown(!shown)}
                    />
                    {shown && (
                        <div className="message-body message-quoted">
                            {quoted}
                        </div>
                    )}
                </>
            )}
        </>
    );
}
