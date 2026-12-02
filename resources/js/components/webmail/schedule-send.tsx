import { useMemo, useRef, useState } from 'react';
import { CalendarClock } from 'lucide-react';
import { Sheet } from './ui';

type Option = { label: string; when: Date };

const at = (base: Date, days: number, hour: number) => {
    const date = new Date(base);
    date.setDate(date.getDate() + days);
    date.setHours(hour, 0, 0, 0);
    return date;
};

export const formatSendTime = (date: Date) =>
    new Intl.DateTimeFormat(undefined, {
        weekday: 'short',
        month: 'short',
        day: 'numeric',
        hour: 'numeric',
        minute: '2-digit',
    }).format(date);

function presets(now: Date): Option[] {
    const options: Option[] = [
        { label: 'Tomorrow morning', when: at(now, 1, 8) },
        { label: 'Tomorrow afternoon', when: at(now, 1, 13) },
    ];
    const toMonday = (8 - now.getDay()) % 7 || 7;
    if (toMonday > 1)
        options.push({ label: 'Monday morning', when: at(now, toMonday, 8) });
    return options;
}

const localInput = (date: Date) => {
    const pad = (value: number) => String(value).padStart(2, '0');
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
};

export function ScheduleSendSheet({
    open,
    onClose,
    onSchedule,
}: {
    open: boolean;
    onClose: () => void;
    onSchedule: (when: Date) => Promise<void>;
}) {
    const now = useMemo(() => new Date(), [open]);
    const [custom, setCustom] = useState('');
    const [busy, setBusy] = useState(false);
    const working = useRef(false);
    const [error, setError] = useState('');
    const choose = async (when: Date) => {
        if (when.getTime() < Date.now() + 2 * 60_000) {
            setError('Choose a time at least two minutes from now.');
            return;
        }
        if (working.current) return;
        working.current = true;
        setBusy(true);
        setError('');
        try {
            await onSchedule(when);
            setCustom('');
        } catch (cause) {
            setError((cause as Error).message);
        } finally {
            working.current = false;
            setBusy(false);
        }
    };
    const zone = Intl.DateTimeFormat().resolvedOptions().timeZone;
    return (
        <Sheet
            open={open}
            onClose={() => {
                if (!busy) onClose();
            }}
            title="Schedule send"
            side="bottom"
        >
            <div className="schedule-options">
                {presets(now).map(({ label, when }) => (
                    <button
                        key={label}
                        type="button"
                        className="schedule-option"
                        disabled={busy}
                        onClick={() => void choose(when)}
                    >
                        <span>{label}</span>
                        <small>{formatSendTime(when)}</small>
                    </button>
                ))}
            </div>
            <form
                className="schedule-custom"
                onSubmit={(event) => {
                    event.preventDefault();
                    if (custom) void choose(new Date(custom));
                }}
            >
                <label className="stacked-label">
                    Pick date &amp; time
                    <input
                        type="datetime-local"
                        value={custom}
                        min={localInput(new Date(now.getTime() + 5 * 60_000))}
                        max={localInput(
                            new Date(now.getTime() + 364 * 86_400_000),
                        )}
                        onChange={(event) => setCustom(event.target.value)}
                        required
                    />
                </label>
                <p className="field-help">
                    Times are in your time zone ({zone}).
                </p>
                {error && (
                    <p className="form-error" role="alert">
                        {error}
                    </p>
                )}
                <div className="button-row">
                    <button
                        type="button"
                        className="secondary"
                        disabled={busy}
                        onClick={onClose}
                    >
                        Cancel
                    </button>
                    <button
                        type="submit"
                        className="primary"
                        disabled={busy || !custom}
                    >
                        <CalendarClock size={17} />
                        Schedule send
                    </button>
                </div>
            </form>
        </Sheet>
    );
}
