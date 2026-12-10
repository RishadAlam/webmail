import { useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/components/ui/button';

type Guide = {
    id: string;
    label: string;
    steps: (url: string) => ReactNode[];
    code?: (url: string) => { label: string; text: string };
    note?: string;
};

const menu = (path: string) => <strong className="font-medium">{path}</strong>;

const guides: Guide[] = [
    {
        id: 'claude',
        label: 'Claude',
        steps: () => [
            <>Open Claude on the web or the desktop app.</>,
            <>
                Go to {menu('Settings → Connectors')} (in newer versions{' '}
                {menu('Customize → Connectors')}) and choose{' '}
                {menu('Add custom connector')}.
            </>,
            <>
                Name it WebMail, paste the address above, and choose{' '}
                {menu('Add')}.
            </>,
            <>
                Choose {menu('Connect')}. WebMail opens: sign in and choose{' '}
                {menu('Allow')}.
            </>,
        ],
        note: 'Connectors added on the web also work in the Claude mobile apps. The Free plan allows one custom connector. On Team and Enterprise plans an owner adds it first in Organization settings → Connectors.',
    },
    {
        id: 'claude-code',
        label: 'Claude Code',
        steps: () => [
            <>Run this in a terminal:</>,
            <>
                In Claude Code, run {menu('/mcp')}, pick webmail and choose{' '}
                {menu('Authenticate')}. Sign in to WebMail in the browser and
                choose {menu('Allow')}.
            </>,
        ],
        code: (url) => ({
            label: 'Command',
            text: `claude mcp add --transport http webmail ${url}`,
        }),
    },
    {
        id: 'chatgpt',
        label: 'ChatGPT',
        steps: () => [
            <>
                In ChatGPT on the web, go to{' '}
                {menu('Settings → Apps → Advanced settings')} and turn on{' '}
                {menu('Developer mode')}.
            </>,
            <>
                Choose {menu('Create app')}. Name it WebMail, paste the address
                above as the MCP server URL, and choose {menu('OAuth')} for
                authentication.
            </>,
            <>
                Connect the app. WebMail opens: sign in and choose{' '}
                {menu('Allow')}.
            </>,
        ],
        note: 'Developer mode depends on your ChatGPT plan, and OpenAI moves its menus from time to time. In Business and Enterprise workspaces only an admin can turn it on.',
    },
    {
        id: 'codex',
        label: 'Codex',
        steps: () => [
            <>Add WebMail, then sign in:</>,
            <>
                A browser opens WebMail: sign in and choose {menu('Allow')}. The
                Codex CLI and IDE extension share this setting.
            </>,
        ],
        code: (url) => ({
            label: 'Commands',
            text: `codex mcp add webmail --url ${url}\ncodex mcp login webmail`,
        }),
    },
    {
        id: 'gemini',
        label: 'Gemini',
        steps: () => [
            <>Open gemini.google.com on a computer.</>,
            <>
                Go to {menu('Settings → Connected Apps')} and, under Custom
                apps, choose {menu('Add a custom app')}.
            </>,
            <>
                Paste the address above. WebMail opens: sign in and choose{' '}
                {menu('Allow')}.
            </>,
            <>In a chat, type @ and pick WebMail to use it.</>,
        ],
        note: 'Google offers custom apps only on the web, in English, for adults in some countries. Once added, WebMail also appears in the Gemini mobile app.',
    },
    {
        id: 'gemini-cli',
        label: 'Gemini CLI',
        steps: () => [
            <>Run this in a terminal:</>,
            <>
                In Gemini CLI, run {menu('/mcp auth webmail')}. Sign in to
                WebMail in the browser and choose {menu('Allow')}.
            </>,
        ],
        code: (url) => ({
            label: 'Command',
            text: `gemini mcp add --transport http webmail ${url}`,
        }),
        note: 'Gemini CLI receives the sign-in on http://localhost:7777, so keep that port free while you connect.',
    },
    {
        id: 'vscode',
        label: 'VS Code',
        steps: () => [
            <>
                Add this to {menu('.vscode/mcp.json')}, or run{' '}
                {menu('MCP: Add Server')} and choose HTTP:
            </>,
            <>
                Start the server from the file or the MCP list. VS Code asks you
                to sign in: choose {menu('Allow')} in WebMail.
            </>,
        ],
        code: (url) => ({
            label: 'mcp.json',
            text: JSON.stringify(
                { servers: { webmail: { type: 'http', url } } },
                null,
                2,
            ),
        }),
    },
    {
        id: 'cursor',
        label: 'Cursor',
        steps: () => [
            <>Add this to {menu('~/.cursor/mcp.json')}:</>,
            <>
                In {menu('Cursor Settings → MCP')}, choose {menu('Connect')}{' '}
                next to webmail. Sign in to WebMail and choose {menu('Allow')}.
            </>,
        ],
        code: (url) => ({
            label: 'mcp.json',
            text: JSON.stringify({ mcpServers: { webmail: { url } } }, null, 2),
        }),
    },
    {
        id: 'other',
        label: 'Other app',
        steps: () => [
            <>
                Add the address above as a remote MCP server using Streamable
                HTTP.
            </>,
            <>
                The app must sign in with OAuth 2.1 and register itself (dynamic
                client registration). WebMail opens so you can sign in and
                choose {menu('Allow')}.
            </>,
        ],
        note: 'WebMail accepts sign-in returns to Claude, ChatGPT, Gemini, VS Code, Cursor and apps on your own computer. If another app is refused, ask your administrator to add its return site.',
    },
];

// Each line keeps its own indent when it wraps, with a two-character hanging indent for the continuation.
function CodeLine({ line }: { line: string }) {
    const indent = line.length - line.trimStart().length;

    return (
        <span
            className="block"
            style={{
                paddingLeft: `${indent + 2}ch`,
                textIndent: '-2ch',
            }}
        >
            {line.trimStart() || '\u00a0'}
        </span>
    );
}

export function McpSetupGuide({ serverUrl }: { serverUrl: string }) {
    const [selected, setSelected] = useState(guides[0].id);
    const [copied, setCopied] = useState<string | null>(null);
    const [copyError, setCopyError] = useState(false);
    const guide = guides.find((item) => item.id === selected) ?? guides[0];
    const code = guide.code?.(serverUrl);

    const copy = async (key: string, text: string) => {
        try {
            await navigator.clipboard.writeText(text);
            setCopyError(false);
            setCopied(key);
            window.setTimeout(
                () =>
                    setCopied((current) => (current === key ? null : current)),
                2000,
            );
        } catch {
            setCopyError(true);
        }
    };

    return (
        <div className="space-y-6">
            <div className="flex flex-wrap items-center gap-3">
                <input
                    readOnly
                    value={serverUrl}
                    aria-label="MCP server address"
                    onFocus={(event) => event.currentTarget.select()}
                    className="h-10 min-w-0 flex-1 basis-64 rounded-md border bg-transparent px-3 font-mono text-sm"
                />
                <Button
                    variant="secondary"
                    onClick={() => copy('address', serverUrl)}
                >
                    {copied === 'address' ? 'Copied' : 'Copy address'}
                </Button>
            </div>

            <fieldset className="space-y-3">
                <legend className="mb-3 text-sm font-medium">
                    Steps for your app
                </legend>
                <div className="flex flex-wrap gap-2">
                    {guides.map((item) => (
                        <label key={item.id} className="relative">
                            <input
                                type="radio"
                                name="mcp-client"
                                value={item.id}
                                checked={selected === item.id}
                                onChange={() => setSelected(item.id)}
                                className="peer sr-only"
                            />
                            <span className="inline-flex min-h-10 cursor-pointer items-center rounded-full border px-4 text-sm transition-colors peer-checked:border-[var(--brand-accent)] peer-checked:bg-[var(--selected)] peer-checked:font-medium peer-focus-visible:outline-2 peer-focus-visible:outline-offset-2 peer-focus-visible:outline-[var(--brand-accent)] hover:bg-[var(--hover)]">
                                {item.label}
                            </span>
                        </label>
                    ))}
                </div>
            </fieldset>

            <div className="space-y-4 rounded-md border p-4">
                <h3 className="text-sm font-medium">
                    Connect{' '}
                    {guide.label === 'Other app' ? 'another app' : guide.label}
                </h3>
                <ol className="list-decimal space-y-3 pl-5 text-sm leading-6">
                    {guide.steps(serverUrl).map((step, index) => (
                        <li key={index}>
                            {step}
                            {index === 0 && code && (
                                <div className="mt-2 space-y-2">
                                    <pre className="rounded-md bg-[var(--hover)] p-3 font-mono text-[0.8125rem] leading-5 [overflow-wrap:anywhere] whitespace-pre-wrap">
                                        <code>
                                            {code.text
                                                .split('\n')
                                                .map((line, row) => (
                                                    <CodeLine
                                                        key={row}
                                                        line={line}
                                                    />
                                                ))}
                                        </code>
                                    </pre>
                                    <Button
                                        variant="secondary"
                                        size="sm"
                                        onClick={() =>
                                            copy(guide.id, code.text)
                                        }
                                    >
                                        {copied === guide.id
                                            ? 'Copied'
                                            : `Copy ${code.label.toLowerCase()}`}
                                    </Button>
                                </div>
                            )}
                        </li>
                    ))}
                </ol>
                {guide.note && (
                    <p className="max-w-[72ch] text-sm text-muted-foreground">
                        {guide.note}
                    </p>
                )}
            </div>
            <span className="sr-only" aria-live="polite">
                {copied ? 'Copied to the clipboard' : ''}
            </span>
            {copyError && (
                <p className="text-sm text-destructive" role="alert">
                    Copy failed. Select the text and copy it yourself.
                </p>
            )}
        </div>
    );
}
