import { router, usePage } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { Check, ImagePlus, Trash2 } from 'lucide-react';
import { api, type MailBackground, type Preferences } from '@/lib/mail';
import { useMailPreferences } from '@/lib/mail-preferences';
import { photoThemeImage, photoThemes } from '@/lib/mail-themes';

const MAX_SIDE = 2560;
const MAX_UPLOAD = 1536 * 1024;
const MAX_FILE = 25 * 1024 * 1024;

function Tile({
    label,
    chosen,
    image,
    credit,
    onChoose,
}: {
    label: string;
    credit?: string;
    chosen: boolean;
    image: string | null;
    onChoose: () => void;
}) {
    return (
        <button
            type="button"
            className={`photo-theme ${chosen ? 'chosen' : ''}`}
            aria-pressed={chosen}
            aria-label={`${label} theme`}
            title={credit ? `${label} · Photo: ${credit}` : label}
            onClick={onChoose}
        >
            <span
                className={`photo-theme-image ${image ? '' : 'photo-theme-plain'}`}
                style={
                    image ? { backgroundImage: `url("${image}")` } : undefined
                }
                aria-hidden="true"
            >
                {chosen && <Check size={18} />}
            </span>
        </button>
    );
}

export function PhotoThemeGrid({
    onChoose,
    compact = false,
}: {
    onChoose: (background: MailBackground) => void;
    compact?: boolean;
}) {
    const { preferences } = useMailPreferences();
    const customUrl = usePage().props.auth.user?.background_url as
        | string
        | null
        | undefined;
    return (
        <div className={`photo-theme-grid ${compact ? 'compact' : ''}`}>
            <Tile
                label="No photo"
                image={null}
                chosen={preferences.background === 'none'}
                onChoose={() => onChoose('none')}
            />
            {photoThemes.map(({ value, name, credit }) => (
                <Tile
                    key={value}
                    label={name}
                    credit={credit}
                    image={photoThemeImage(value, 'thumb')}
                    chosen={preferences.background === value}
                    onChoose={() => onChoose(value)}
                />
            ))}
            {customUrl && (
                <Tile
                    label="My photo"
                    image={customUrl}
                    chosen={preferences.background === 'custom'}
                    onChoose={() => onChoose('custom')}
                />
            )}
        </div>
    );
}

async function shrink(file: File): Promise<Blob> {
    const bitmap = await createImageBitmap(file).catch(() => {
        throw new Error(
            "This photo format can't be opened. Choose a JPEG, PNG or WebP photo.",
        );
    });
    const scale = Math.min(1, MAX_SIDE / Math.max(bitmap.width, bitmap.height));
    const canvas = document.createElement('canvas');
    canvas.width = Math.round(bitmap.width * scale);
    canvas.height = Math.round(bitmap.height * scale);
    if (Math.min(canvas.width, canvas.height) < 320)
        throw new Error('Choose a photo at least 320 pixels on each side.');
    canvas
        .getContext('2d')
        ?.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
    bitmap.close();
    for (const quality of [0.85, 0.75, 0.65, 0.55]) {
        const blob = await new Promise<Blob | null>((resolve) =>
            canvas.toBlob(resolve, 'image/jpeg', quality),
        );
        if (blob && blob.size <= MAX_UPLOAD) return blob;
    }
    throw new Error('This photo is too detailed to save. Try another photo.');
}

export function CustomPhotoControls() {
    const input = useRef<HTMLInputElement>(null);
    const customUrl = usePage().props.auth.user?.background_url as
        | string
        | null
        | undefined;
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const run = async (work: () => Promise<unknown>) => {
        setBusy(true);
        setError('');
        try {
            await work();
            router.reload({ only: ['auth'] });
        } catch (cause) {
            setError((cause as Error).message);
        } finally {
            setBusy(false);
        }
    };
    const upload = (file: File | undefined) => {
        if (!file) return;
        if (!file.type.startsWith('image/') || file.size > MAX_FILE) {
            setError('Choose a JPEG, PNG or WebP photo up to 25 MB.');
            return;
        }
        void run(async () => {
            const body = new FormData();
            body.append('photo', await shrink(file), 'theme.jpg');
            await api('/settings/themes/photo', 'POST', body);
        });
    };
    return (
        <div className="custom-photo-controls">
            <input
                ref={input}
                type="file"
                accept="image/jpeg,image/png,image/webp"
                className="sr-only"
                tabIndex={-1}
                aria-hidden="true"
                onChange={(event) => {
                    upload(event.target.files?.[0]);
                    event.target.value = '';
                }}
            />
            <button
                type="button"
                className="secondary"
                disabled={busy}
                onClick={() => input.current?.click()}
            >
                <ImagePlus size={17} />
                {busy
                    ? 'Saving…'
                    : customUrl
                      ? 'Replace my photo'
                      : 'Use my own photo'}
            </button>
            {customUrl && (
                <button
                    type="button"
                    className="secondary"
                    disabled={busy}
                    onClick={() =>
                        void run(() => api('/settings/themes/photo', 'DELETE'))
                    }
                >
                    <Trash2 size={17} />
                    Remove my photo
                </button>
            )}
            {error && (
                <p className="form-error" role="alert">
                    {error}
                </p>
            )}
        </div>
    );
}

function RangeSetting({
    name,
    label,
    value,
    disabled,
    preview,
    onCommit,
}: {
    name: 'transparency' | 'vignette' | 'blur';
    label: string;
    value: number;
    disabled: boolean;
    preview: (value: number) => void;
    onCommit: (value: number) => void;
}) {
    const [draft, setDraft] = useState<number | null>(null);
    const commit = () => {
        if (draft !== null && draft !== value) onCommit(draft);
        setDraft(null);
    };
    return (
        <label className="theme-range">
            <span>{label}</span>
            <input
                type="range"
                name={name}
                min={0}
                max={100}
                step={5}
                disabled={disabled}
                value={draft ?? value}
                onChange={(event) => {
                    const next = Number(event.target.value);
                    setDraft(next);
                    preview(next);
                }}
                onPointerUp={commit}
                onKeyUp={commit}
                onBlur={commit}
            />
        </label>
    );
}

export function PhotoAdjustments({
    onPreference,
}: {
    onPreference: (patch: Partial<Preferences>) => void;
}) {
    const { preferences } = useMailPreferences();
    const off = preferences.background === 'none';
    const root = () => document.documentElement.style;
    return (
        <div className="photo-adjustments" aria-disabled={off}>
            <fieldset className="photo-text-background" disabled={off}>
                <legend>Text background</legend>
                {(['light', 'dark'] as const).map((tone) => (
                    <label className="radio-row" key={tone}>
                        <input
                            type="radio"
                            name="text_background"
                            checked={preferences.text_background === tone}
                            onChange={() =>
                                onPreference({ text_background: tone })
                            }
                        />
                        <span>{tone === 'light' ? 'Light' : 'Dark'}</span>
                    </label>
                ))}
            </fieldset>
            <RangeSetting
                name="transparency"
                label="Inbox transparency"
                value={preferences.transparency}
                disabled={off}
                preview={(value) =>
                    root().setProperty(
                        '--theme-pane',
                        `${100 - Math.round(value * 0.6)}%`,
                    )
                }
                onCommit={(transparency) => onPreference({ transparency })}
            />
            <RangeSetting
                name="vignette"
                label="Vignette"
                value={preferences.vignette}
                disabled={off}
                preview={(value) =>
                    root().setProperty('--theme-vignette', String(value / 100))
                }
                onCommit={(vignette) => onPreference({ vignette })}
            />
            <RangeSetting
                name="blur"
                label="Blur"
                value={preferences.blur}
                disabled={off}
                preview={(value) =>
                    root().setProperty('--theme-blur', `${value / 10}px`)
                }
                onCommit={(blur) => onPreference({ blur })}
            />
            {off && (
                <p className="field-help">
                    Choose a photo to adjust its text background, inbox
                    transparency, vignette and blur.
                </p>
            )}
        </div>
    );
}

export function PhotoCredits() {
    return (
        <details className="photo-credits">
            <summary>Photo credits</summary>
            <ul>
                {photoThemes.map(({ value, name, credit }) => (
                    <li key={value}>
                        {name}: {credit}
                    </li>
                ))}
            </ul>
            <p>
                Photos from Wikimedia Commons, cropped and resized. Full sources
                are listed in the project&rsquo;s third-party notices.
            </p>
        </details>
    );
}
