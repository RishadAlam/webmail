export type Mailbox = {
    id: number;
    name: string;
    email: string;
    used_bytes: number;
    quota_bytes: number;
};
export type Message = {
    id: number;
    thread_id: string;
    message_id: string | null;
    from_name: string;
    from_email: string;
    to: string[];
    cc: string[];
    subject: string;
    body_text: string;
    is_read: boolean;
    starred: boolean;
    important: boolean;
    snoozed_until: string | null;
    category: string;
    folder: string;
    labels: string[] | null;
    created_at: string;
    has_html?: boolean;
    has_attachments: boolean;
    delivery_status: string | null;
    opened_unread?: boolean;
    thread_ids?: number[];
    thread_size?: number;
    thread_participants?: { name: string; email: string; sent: boolean }[];
};
export type Draft = {
    id: string;
    mailbox_id: number;
    version: number;
    from_email: string;
    to: string[];
    cc: string[];
    bcc: string[];
    subject: string;
    body: string;
    status: string;
    updated_at: string;
    attachments: MailAttachment[];
    kind?: string;
    send_at?: string | null;
    schedule_error?: string | null;
};
export type MailAttachment = {
    id: string;
    name: string;
    type: string;
    size: number;
    url: string;
};
export type MailBackground =
    | 'none'
    | 'lake'
    | 'forest'
    | 'coast'
    | 'dunes'
    | 'leaves'
    | 'clouds'
    | 'peaks'
    | 'meadow'
    | 'custom';
export type InboxTab = 'promotions' | 'social' | 'updates' | 'forums';
export type Preferences = {
    theme: 'light' | 'dark' | 'system';
    palette:
        | 'default'
        | 'ocean'
        | 'forest'
        | 'terracotta'
        | 'plum'
        | 'graphite';
    background: MailBackground;
    text_background: 'light' | 'dark';
    vignette: number;
    blur: number;
    transparency: number;
    density: 'default' | 'comfortable' | 'compact';
    pane: 'none' | 'right' | 'bottom';
    collapsed: boolean;
    swipe_left: 'archive' | 'read' | 'none';
    swipe_right: 'archive' | 'read' | 'none';
    page_size: 10 | 30 | 50 | 100;
    inbox_order: 'newest' | 'unread' | 'starred' | 'important';
    default_reply: 'reply' | 'reply-all';
    snippets: boolean;
    hover_actions: boolean;
    spellcheck: boolean;
    keyboard_shortcuts: boolean;
    unread_badge: boolean;
    auto_advance: 'list' | 'next' | 'previous';
    undo_send: 0 | 5 | 10 | 20 | 30;
    desktop_notifications: boolean;
    inbox_categories: InboxTab[];
};
export type MailLabel = { id: number; name: string; color: string };
export type Contact = { id: number; name: string; email: string };
export type MailTemplate = {
    id: number;
    name: string;
    subject: string;
    body: string;
};
export type WritingTools = {
    contacts: Contact[];
    templates: MailTemplate[];
    signature: { body: string };
};
export type MailProps = {
    mailbox: Mailbox | null;
    mailboxes: Mailbox[];
    messages: Message[];
    thread: {
        id: string;
        subject: string;
        messages: Message[];
        pagination: {
            total: number;
            older: string | null;
            newer: string | null;
        };
    } | null;
    drafts: Draft[];
    identities: string[];
    counts: Record<string, number>;
    vacation?: { subject: string | null; ends_on: string | null } | null;
    newest_message_id?: number;
    category_counts?: Record<
        string,
        { total: number; unread: number; senders?: string[] }
    >;
    labels: MailLabel[];
    search_error?: string | null;
    filters: {
        folder: string;
        q: string;
        unread: boolean;
        page: number;
        label?: number | null;
        category?: string | null;
    };
    pagination: {
        from: number | null;
        to: number | null;
        total: number;
        next: string | null;
        prev: string | null;
    } | null;
    simulation: boolean;
};
export const isScheduled = (status: string) =>
    status === 'scheduled' || status === 'sending_scheduled';

/** First letters of the first two words that start with a letter or digit, so "SEO | Debutify" gives "SD". */
export const initials = (name: string) =>
    Array.from(name.matchAll(/([\p{L}\p{N}])\S*/gu), (word) => word[1])
        .slice(0, 2)
        .join('')
        .toUpperCase() || '?';
export const byteText = (n: number) =>
    n < 1024 * 1024
        ? `${(n / 1024).toFixed(1)} KiB`
        : `${(n / 1024 / 1024).toFixed(1)} MiB`;
export async function api<T>(
    url: string,
    method = 'GET',
    body?: unknown,
): Promise<T> {
    const token = document.cookie
        .split('; ')
        .find((row) => row.startsWith('XSRF-TOKEN='))
        ?.split('=')
        .slice(1)
        .join('=');
    let response: Response;
    try {
        response = await fetch(url, {
            method,
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                ...(body instanceof FormData
                    ? {}
                    : { 'Content-Type': 'application/json' }),
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': decodeURIComponent(token ?? ''),
            },
            ...(method !== 'GET' && method !== 'HEAD' && body !== undefined
                ? {
                      body:
                          body instanceof FormData
                              ? body
                              : JSON.stringify(body),
                  }
                : {}),
        });
    } catch {
        throw new Error(
            'Connection lost. Your changes are still here. Reconnect and try again.',
        );
    }
    const data = await response.json().catch(() => ({
        message: 'The host is unavailable. Please try again.',
    }));
    if (!response.ok)
        throw new Error(
            data.error ?? data.message ?? 'The request could not be completed.',
        );
    return data as T;
}
export const defaultPreferences: Preferences = {
    theme: 'light',
    palette: 'default',
    background: 'none',
    text_background: 'light',
    vignette: 0,
    blur: 0,
    transparency: 55,
    density: 'comfortable',
    pane: 'none',
    collapsed: false,
    swipe_left: 'archive',
    swipe_right: 'read',
    page_size: 30,
    inbox_order: 'newest',
    default_reply: 'reply',
    snippets: true,
    hover_actions: true,
    spellcheck: true,
    keyboard_shortcuts: false,
    unread_badge: false,
    auto_advance: 'list',
    undo_send: 5,
    desktop_notifications: false,
    inbox_categories: ['promotions', 'social', 'updates'],
};
