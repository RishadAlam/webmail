import { router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState, type KeyboardEvent } from 'react';
import { Camera, RotateCw, Trash2, Upload } from 'lucide-react';
import { Avatar, Sheet } from '@/components/webmail/ui';
import { api } from '@/lib/mail';

const VIEW = 280;
const OUTPUT = 256;
const MAX_FILE = 15 * 1024 * 1024;
const MAX_UPLOAD = 64 * 1024;

type Crop = { zoom: number; x: number; y: number; turns: number };

function coverSize(image: HTMLImageElement, crop: Crop, size: number) {
    const sideways = crop.turns % 2 === 1;
    const width = sideways ? image.naturalHeight : image.naturalWidth;
    const height = sideways ? image.naturalWidth : image.naturalHeight;
    const scale = (size / Math.min(width, height)) * crop.zoom;
    return { width: width * scale, height: height * scale, scale };
}

function clamp(image: HTMLImageElement, crop: Crop): Crop {
    const { width, height } = coverSize(image, crop, VIEW);
    const maxX = (width - VIEW) / 2;
    const maxY = (height - VIEW) / 2;
    return {
        ...crop,
        x: Math.max(-maxX, Math.min(maxX, crop.x)),
        y: Math.max(-maxY, Math.min(maxY, crop.y)),
    };
}

function draw(
    canvas: HTMLCanvasElement,
    image: HTMLImageElement,
    crop: Crop,
    size: number,
) {
    const context = canvas.getContext('2d');
    if (!context) return;
    const ratio = size / VIEW;
    const { scale } = coverSize(image, crop, size);
    context.fillStyle = '#fff';
    context.fillRect(0, 0, size, size);
    context.save();
    context.translate(size / 2 + crop.x * ratio, size / 2 + crop.y * ratio);
    context.rotate((crop.turns * Math.PI) / 2);
    context.scale(scale, scale);
    context.drawImage(image, -image.naturalWidth / 2, -image.naturalHeight / 2);
    context.restore();
}

async function encode(image: HTMLImageElement, crop: Crop): Promise<Blob> {
    const canvas = document.createElement('canvas');
    canvas.width = OUTPUT;
    canvas.height = OUTPUT;
    draw(canvas, image, crop, OUTPUT);
    for (const quality of [0.9, 0.8, 0.7, 0.6]) {
        const blob = await new Promise<Blob | null>((resolve) =>
            canvas.toBlob(resolve, 'image/jpeg', quality),
        );
        if (blob && blob.size <= MAX_UPLOAD) return blob;
    }
    throw new Error('This photo is too detailed to save. Try another photo.');
}

function readImage(file: File): Promise<HTMLImageElement> {
    return new Promise((resolve, reject) => {
        const reader = new FileReader();
        reader.onerror = () =>
            reject(new Error('This file could not be read.'));
        reader.onload = () => {
            const image = new Image();
            image.onload = () => resolve(image);
            image.onerror = () =>
                reject(
                    new Error(
                        "This photo format can't be opened. Choose a JPEG, PNG or WebP photo.",
                    ),
                );
            if (typeof reader.result !== 'string') {
                reject(new Error('This file could not be read.'));
                return;
            }
            image.src = reader.result;
        };
        reader.readAsDataURL(file);
    });
}

export function ProfilePhotoDialog({
    open,
    onClose,
}: {
    open: boolean;
    onClose: () => void;
}) {
    const user = usePage().props.auth.user;
    const avatarUrl = user.avatar_url as string | null | undefined;
    const fileInput = useRef<HTMLInputElement>(null);
    const canvas = useRef<HTMLCanvasElement>(null);
    const drag = useRef<{ x: number; y: number; crop: Crop } | null>(null);
    const [image, setImage] = useState<HTMLImageElement | null>(null);
    const [crop, setCrop] = useState<Crop>({ zoom: 1, x: 0, y: 0, turns: 0 });
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');

    useEffect(() => {
        if (!open) {
            setImage(null);
            setError('');
            setCrop({ zoom: 1, x: 0, y: 0, turns: 0 });
        }
    }, [open]);

    useEffect(() => {
        if (image && canvas.current) draw(canvas.current, image, crop, VIEW);
    }, [image, crop]);

    const update = (next: Partial<Crop>) =>
        image && setCrop((current) => clamp(image, { ...current, ...next }));

    const choose = async (file: File | undefined) => {
        setError('');
        if (!file) return;
        if (!file.type.startsWith('image/') || file.size > MAX_FILE) {
            setError('Choose a JPEG, PNG or WebP photo up to 15 MB.');
            return;
        }
        try {
            setImage(await readImage(file));
            setCrop({ zoom: 1, x: 0, y: 0, turns: 0 });
        } catch (cause) {
            setError((cause as Error).message);
        }
    };

    const finish = () => {
        router.reload({ only: ['auth'] });
        onClose();
    };

    const save = async () => {
        if (!image) return;
        setBusy(true);
        setError('');
        try {
            const body = new FormData();
            body.append('photo', await encode(image, crop), 'profile.jpg');
            await api('/settings/profile/photo', 'POST', body);
            finish();
        } catch (cause) {
            setError((cause as Error).message);
        } finally {
            setBusy(false);
        }
    };

    const remove = async () => {
        setBusy(true);
        setError('');
        try {
            await api('/settings/profile/photo', 'DELETE');
            finish();
        } catch (cause) {
            setError((cause as Error).message);
        } finally {
            setBusy(false);
        }
    };

    const nudge = (event: KeyboardEvent<HTMLCanvasElement>) => {
        const step = event.shiftKey ? 40 : 10;
        const moves: Record<string, Partial<Crop>> = {
            ArrowLeft: { x: crop.x - step },
            ArrowRight: { x: crop.x + step },
            ArrowUp: { y: crop.y - step },
            ArrowDown: { y: crop.y + step },
        };
        if (moves[event.key]) {
            event.preventDefault();
            update(moves[event.key]);
        }
    };

    return (
        <Sheet
            open={open}
            onClose={onClose}
            title="Profile picture"
            side="bottom"
        >
            <p className="photo-intro">
                A picture helps you recognise your account when you switch
                between accounts. Only you and accounts signed in on this
                browser can see it.
            </p>
            <input
                ref={fileInput}
                type="file"
                accept="image/jpeg,image/png,image/webp"
                className="sr-only"
                tabIndex={-1}
                aria-hidden="true"
                onChange={(event) => {
                    void choose(event.target.files?.[0]);
                    event.target.value = '';
                }}
            />
            {image ? (
                <div className="photo-cropper">
                    <div className="photo-stage">
                        <canvas
                            ref={canvas}
                            width={VIEW}
                            height={VIEW}
                            tabIndex={0}
                            role="img"
                            aria-label="Crop area. Drag the photo, or use the arrow keys to move it."
                            onKeyDown={nudge}
                            onPointerDown={(event) => {
                                event.currentTarget.setPointerCapture(
                                    event.pointerId,
                                );
                                drag.current = {
                                    x: event.clientX,
                                    y: event.clientY,
                                    crop,
                                };
                            }}
                            onPointerMove={(event) => {
                                if (!drag.current) return;
                                const start = drag.current;
                                update({
                                    x: start.crop.x + event.clientX - start.x,
                                    y: start.crop.y + event.clientY - start.y,
                                });
                            }}
                            onPointerUp={() => (drag.current = null)}
                            onPointerCancel={() => (drag.current = null)}
                        />
                        <span className="photo-mask" aria-hidden="true" />
                    </div>
                    <div className="photo-controls">
                        <label className="photo-zoom">
                            Zoom
                            <input
                                type="range"
                                min={1}
                                max={4}
                                step={0.01}
                                value={crop.zoom}
                                onChange={(event) =>
                                    update({ zoom: Number(event.target.value) })
                                }
                            />
                        </label>
                        <button
                            type="button"
                            className="secondary"
                            onClick={() =>
                                update({
                                    turns: (crop.turns + 1) % 4,
                                    x: 0,
                                    y: 0,
                                })
                            }
                        >
                            <RotateCw size={17} />
                            Rotate
                        </button>
                    </div>
                </div>
            ) : (
                <div className="photo-current">
                    <Avatar name={user.name} src={avatarUrl} size={160} />
                </div>
            )}
            {error && (
                <p className="form-error" role="alert">
                    {error}
                </p>
            )}
            <div className="button-row photo-actions">
                {image ? (
                    <>
                        <button
                            type="button"
                            className="secondary"
                            disabled={busy}
                            onClick={() => setImage(null)}
                        >
                            Cancel
                        </button>
                        <button
                            type="button"
                            className="primary"
                            disabled={busy}
                            onClick={() => void save()}
                        >
                            {busy ? 'Saving…' : 'Save as profile picture'}
                        </button>
                    </>
                ) : (
                    <>
                        {avatarUrl && (
                            <button
                                type="button"
                                className="secondary"
                                disabled={busy}
                                onClick={() => void remove()}
                            >
                                <Trash2 size={17} />
                                Remove
                            </button>
                        )}
                        <button
                            type="button"
                            className="primary"
                            disabled={busy}
                            onClick={() => fileInput.current?.click()}
                        >
                            {avatarUrl ? (
                                <Camera size={17} />
                            ) : (
                                <Upload size={17} />
                            )}
                            {avatarUrl ? 'Change' : 'Add profile picture'}
                        </button>
                    </>
                )}
            </div>
        </Sheet>
    );
}
