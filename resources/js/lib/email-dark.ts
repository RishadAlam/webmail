type Rgba = [number, number, number, number];

const MAX_ELEMENTS = 6000;

export function parseColor(value: string): Rgba | null {
    const match = /rgba?\(([^)]+)\)/.exec(value);
    if (!match) return null;
    const parts = match[1]
        .split(/[\s,/]+/)
        .filter(Boolean)
        .map(Number);
    if (parts.length < 3 || parts.some(Number.isNaN)) return null;
    return [parts[0], parts[1], parts[2], parts[3] ?? 1];
}

export function luminance([r, g, b]: Rgba): number {
    const channel = (value: number) => {
        const c = value / 255;
        return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
    };
    return 0.2126 * channel(r) + 0.7152 * channel(g) + 0.0722 * channel(b);
}

function saturation([r, g, b]: Rgba): number {
    const max = Math.max(r, g, b) / 255,
        min = Math.min(r, g, b) / 255;
    return max === 0 ? 0 : (max - min) / max;
}

/** Light text with the same hue, so coloured emphasis stays recognisable on a dark page. */
export function lightText([r, g, b]: Rgba): string {
    if (saturation([r, g, b, 1]) < 0.25) return 'rgb(227, 227, 227)';
    const mix = (value: number) => Math.round(value + (255 - value) * 0.6);
    return `rgb(${mix(r)}, ${mix(g)}, ${mix(b)})`;
}

/** A plain white or near-white panel that only exists to sit on a white page. */
export function isPaperBackground(color: Rgba): boolean {
    return color[3] > 0 && luminance(color) > 0.85 && saturation(color) < 0.08;
}

const STYLE = `html,body{background:transparent!important;color:#e3e3e3}
a{color:#a8c7fa}blockquote{border-left-color:#5f6368!important}hr{border-color:#5f6368}`;

/**
 * Gmail-like dark reading for sanitized mail: the page shows the reader's surface,
 * dark text becomes light, and plain white panels go dark. Blocks the sender gave
 * their own colour or image keep their design, including the text inside them.
 */
export function adaptEmailToDark(doc: Document) {
    doc.documentElement.style.colorScheme = 'dark';
    const style = doc.createElement('style');
    style.textContent = STYLE;
    doc.head.append(style);
    const view = doc.defaultView;
    if (!view || !doc.body) return;
    const designed = new Set<Element>();
    const elements = doc.body.querySelectorAll('*');
    for (let i = 0; i < Math.min(elements.length, MAX_ELEMENTS); i++) {
        const element = elements[i] as HTMLElement;
        if (element.parentElement && designed.has(element.parentElement)) {
            designed.add(element);
            continue;
        }
        if (element.tagName === 'IMG' || element.tagName === 'svg') continue;
        const computed = view.getComputedStyle(element);
        const background = parseColor(computed.backgroundColor);
        if (computed.backgroundImage !== 'none') {
            designed.add(element);
            continue;
        }
        if (background && background[3] > 0) {
            if (!isPaperBackground(background)) {
                designed.add(element);
                continue;
            }
            element.style.setProperty(
                'background-color',
                'transparent',
                'important',
            );
            element.removeAttribute('bgcolor');
        }
        const color = parseColor(computed.color);
        if (color && luminance(color) < 0.3)
            element.style.setProperty('color', lightText(color), 'important');
        if (element.tagName === 'TD' || element.tagName === 'TABLE') {
            const border = parseColor(computed.borderTopColor);
            if (border && luminance(border) > 0.6)
                element.style.setProperty(
                    'border-color',
                    '#5f6368',
                    'important',
                );
        }
    }
}
