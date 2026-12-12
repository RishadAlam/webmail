const attribution = /^\s*(on\b.{0,300}\bwrote:|.{1,200}\swrote:)\s*$/i;
const originalMessage = /^\s*-{2,}\s*original message\s*-{2,}\s*$/i;

/**
 * Splits a plain-text body into the new text and the quoted earlier mail, like Gmail's "•••".
 * Returns no quote when nothing new would be left, so a body that is only a quote stays visible.
 */
export function splitQuotedText(body: string): {
    visible: string;
    quoted: string | null;
} {
    const lines = body.split('\n');
    const start = lines.findIndex((line, index) => {
        if (attribution.test(line) || originalMessage.test(line)) return true;
        const joined = `${line} ${lines[index + 1] ?? ''}`;
        if (/^\s*on\b/i.test(line) && attribution.test(joined)) return true;
        return (
            /^\s*>/.test(line) &&
            !lines.slice(0, index).some((before) => /^\s*>/.test(before)) &&
            lines
                .slice(index)
                .every((rest) => rest.trim() === '' || /^\s*>/.test(rest))
        );
    });
    if (start < 0) return { visible: body, quoted: null };
    const visible = lines.slice(0, start).join('\n').trimEnd();
    if (!visible.trim()) return { visible: body, quoted: null };
    return { visible, quoted: lines.slice(start).join('\n') };
}

const outlookHeader = /^\s*From:[\s\S]{0,400}?(Sent|Date):/;

const textOf = (nodes: Node[]) =>
    nodes.map((node) => node.textContent ?? '').join('');

const siblingsFrom = (element: Element) => {
    const nodes: Element[] = [];
    for (
        let node: Element | null = element;
        node;
        node = node.nextElementSibling
    )
        nodes.push(node);
    return nodes;
};

const withRuleBefore = (nodes: Element[]) => {
    const before = nodes[0]?.previousElementSibling;
    return before?.tagName === 'HR' ? [before, ...nodes] : nodes;
};

const outlookQuote = (body: HTMLElement) => {
    const walker = body.ownerDocument.createTreeWalker(
        body,
        NodeFilter.SHOW_TEXT,
    );
    for (let node = walker.nextNode(); node; node = walker.nextNode()) {
        if (
            !/^\s*(from:|-{2,}\s*original message)/i.test(
                node.textContent ?? '',
            )
        )
            continue;
        const block = node.parentElement?.closest('div, p');
        if (!block || block === body) continue;
        const text = block.textContent ?? '';
        if (
            outlookHeader.test(text) ||
            originalMessage.test(text.trimStart().split('\n')[0] ?? '')
        )
            return withRuleBefore(siblingsFrom(block));
    }
    return [];
};

const attributionBefore = (quote: Element) => {
    let before = quote.previousElementSibling;
    while (before?.tagName === 'BR') before = before.previousElementSibling;
    return before && /wrote:\s*$/i.test(before.textContent ?? '')
        ? before
        : null;
};

const trailingBlockquote = (doc: Document) => {
    const quotes = Array.from(doc.querySelectorAll('blockquote')).filter(
        (quote) => !quote.parentElement?.closest('blockquote'),
    );
    const last = quotes.at(-1);
    if (!last) return [];
    if (textOf(siblingsFrom(last).slice(1)).trim().length > 40) return [];
    const attribution = attributionBefore(last);
    if (attribution) return siblingsFrom(attribution);
    return /^[\s\S]{0,300}?wrote:/i.test(last.textContent ?? '')
        ? siblingsFrom(last)
        : [];
};

/**
 * Finds the quoted earlier mail in a sanitized message document. The sanitizer drops class and id
 * attributes, so this reads structure and text: an Outlook "From: … Sent:" header, else a trailing
 * blockquote with a "… wrote:" line before or inside it (Gmail, Apple Mail, WebMail's own replies).
 * Forwards and blockquotes without an attribution, such as newsletter pull quotes, stay visible.
 */
export function findQuotedHtml(doc: Document): Element[] {
    const body = doc.body;
    if (!body || /-{5,}\s*forwarded message/i.test(body.textContent ?? ''))
        return [];
    const outlook = outlookQuote(body);
    const found = outlook.length ? outlook : trailingBlockquote(doc);
    const quoted = textOf(found);
    if (!quoted.trim()) return [];
    const ink = (text: string) => text.replace(/\s+/g, '').length;
    return ink(body.textContent ?? '') > ink(quoted) ? found : [];
}
