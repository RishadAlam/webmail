import { useEffect, useRef, useState } from 'react';
import { Check, Link2, Smile } from 'lucide-react';
import type { TiptapEditor } from './editor';
import { Menu, MenuItem } from './ui';

const emoji: [string, string][] = [
    ['😀', 'Grinning face'],
    ['😊', 'Smiling face'],
    ['😂', 'Tears of joy'],
    ['🙂', 'Slight smile'],
    ['😉', 'Winking face'],
    ['😍', 'Heart eyes'],
    ['🤔', 'Thinking face'],
    ['😅', 'Sweat smile'],
    ['😮', 'Surprised face'],
    ['😢', 'Crying face'],
    ['🙏', 'Folded hands'],
    ['👍', 'Thumbs up'],
    ['👎', 'Thumbs down'],
    ['👏', 'Clapping hands'],
    ['🙌', 'Raised hands'],
    ['👋', 'Waving hand'],
    ['🤝', 'Handshake'],
    ['💪', 'Flexed biceps'],
    ['❤️', 'Red heart'],
    ['🎉', 'Party popper'],
    ['✨', 'Sparkles'],
    ['🔥', 'Fire'],
    ['✅', 'Check mark'],
    ['❌', 'Cross mark'],
    ['⭐', 'Star'],
    ['📎', 'Paperclip'],
    ['📅', 'Calendar'],
    ['📌', 'Pushpin'],
    ['☕', 'Hot beverage'],
    ['🌟', 'Glowing star'],
    ['🚀', 'Rocket'],
    ['💡', 'Light bulb'],
];

const escapeHtml = (text: string) =>
    text
        .replaceAll('&', '&amp;')
        .replaceAll('<', '&lt;')
        .replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;');

export function insertSignature(editor: TiptapEditor | null, body: string) {
    if (!editor || !body.trim()) return;
    editor
        .chain()
        .focus()
        .insertContent(
            `<p>${escapeHtml(body).replaceAll(/\r?\n/g, '<br>')}</p>`,
        )
        .run();
}

export function EmojiMenu({
    editor,
    disabled,
}: {
    editor: TiptapEditor | null;
    disabled: boolean;
}) {
    return (
        <Menu icon={Smile} label="Insert emoji" disabled={disabled || !editor}>
            <div className="emoji-grid" role="group" aria-label="Emoji">
                {emoji.map(([char, name]) => (
                    <MenuItem
                        key={name}
                        onSelect={() =>
                            editor?.chain().focus().insertContent(char).run()
                        }
                    >
                        <span role="img" aria-label={name}>
                            {char}
                        </span>
                    </MenuItem>
                ))}
            </div>
        </Menu>
    );
}

export function normalizeLink(value: string): string | null {
    const raw = value.trim();
    if (!raw) return null;
    const withScheme = /^[a-z][a-z0-9+.-]*:/i.test(raw)
        ? raw
        : raw.includes('@') && !raw.includes('/')
          ? `mailto:${raw}`
          : `https://${raw}`;
    try {
        const url = new URL(withScheme);
        return ['http:', 'https:', 'mailto:'].includes(url.protocol)
            ? url.href
            : null;
    } catch {
        return null;
    }
}

export function LinkBar({
    editor,
    onClose,
}: {
    editor: TiptapEditor | null;
    onClose: () => void;
}) {
    const selected = editor
        ? editor.state.doc.textBetween(
              editor.state.selection.from,
              editor.state.selection.to,
              ' ',
          )
        : '';
    const [text, setText] = useState(selected);
    const [address, setAddress] = useState(
        (editor?.getAttributes('link').href as string | undefined) ?? '',
    );
    const [error, setError] = useState('');
    const field = useRef<HTMLInputElement>(null);
    useEffect(() => field.current?.focus(), []);
    const apply = () => {
        const href = normalizeLink(address);
        if (!href) {
            setError('Enter a web address or an email address.');
            return;
        }
        if (!editor) return;
        const label = text.trim() || href.replace(/^mailto:/, '');
        if (selected && label === selected)
            editor
                .chain()
                .focus()
                .extendMarkRange('link')
                .setLink({ href })
                .run();
        else
            editor
                .chain()
                .focus()
                .insertContent({
                    type: 'text',
                    text: label,
                    marks: [{ type: 'link', attrs: { href } }],
                })
                .insertContent(' ')
                .run();
        onClose();
    };
    return (
        <form
            className="link-bar"
            aria-label="Insert link"
            onSubmit={(event) => {
                event.preventDefault();
                apply();
            }}
            onKeyDown={(event) => {
                if (event.key === 'Escape') {
                    event.stopPropagation();
                    onClose();
                }
            }}
        >
            <Link2 size={18} aria-hidden="true" />
            <label>
                <span className="sr-only">Text to display</span>
                <input
                    placeholder="Text to display"
                    value={text}
                    maxLength={200}
                    onChange={(event) => setText(event.target.value)}
                />
            </label>
            <label>
                <span className="sr-only">Web address or email</span>
                <input
                    ref={field}
                    placeholder="Web address or email"
                    value={address}
                    maxLength={2000}
                    inputMode="url"
                    onChange={(event) => {
                        setAddress(event.target.value);
                        setError('');
                    }}
                    aria-invalid={!!error}
                    aria-describedby={error ? 'link-error' : undefined}
                />
            </label>
            <button type="submit" className="secondary">
                <Check size={16} />
                Insert
            </button>
            <button type="button" className="secondary" onClick={onClose}>
                Cancel
            </button>
            {error && (
                <p id="link-error" className="form-error" role="alert">
                    {error}
                </p>
            )}
        </form>
    );
}
