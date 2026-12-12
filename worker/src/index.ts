export interface Env {
    DB: D1Database;
    INGRESS_SECRET: string;
    RESEND_WEBHOOK_SECRET: string;
    APP_URL: string;
    SYNC_TIMEOUT_SECONDS?: string;
    ACK_RETENTION_SECONDS?: string;
    FALLBACK_FORWARD?: string;
    ALERT?: SendEmail;
    ALERT_FROM?: string;
    ALERT_PENDING_SECONDS?: string;
}
const MAX = 262144;
const MAX_DIRECTORY_BYTES = 32768;
class PayloadTooLarge extends Error {}
const encoder = new TextEncoder();
const now = () => Math.floor(Date.now() / 1000);
const hex = (data: ArrayBuffer) =>
    Array.from(new Uint8Array(data), (b) =>
        b.toString(16).padStart(2, '0'),
    ).join('');
export async function signature(secret: string, body: string): Promise<string> {
    const key = await crypto.subtle.importKey(
        'raw',
        encoder.encode(secret),
        { name: 'HMAC', hash: 'SHA-256' },
        false,
        ['sign'],
    );
    return hex(await crypto.subtle.sign('HMAC', key, encoder.encode(body)));
}
async function bounded(
    stream: ReadableStream<Uint8Array> | null,
    max = MAX,
): Promise<Uint8Array> {
    if (!stream) throw new Error('Empty payload');
    const reader = stream.getReader(),
        chunks: Uint8Array[] = [];
    let size = 0;
    while (true) {
        const { done, value } = await reader.read();
        if (done) break;
        size += value.length;
        if (size > max) {
            await reader.cancel();
            throw new PayloadTooLarge('Payload exceeds the permitted size');
        }
        chunks.push(value);
    }
    const data = new Uint8Array(size);
    let offset = 0;
    for (const chunk of chunks) {
        data.set(chunk, offset);
        offset += chunk.length;
    }
    return data;
}
function base64(bytes: Uint8Array): string {
    let s = '';
    for (let i = 0; i < bytes.length; i += 8192)
        s += String.fromCharCode(...bytes.subarray(i, i + 8192));
    return btoa(s);
}
async function store(
    env: Env,
    id: string,
    kind: string,
    data: Uint8Array,
    recipient = '',
    sender = '',
): Promise<void> {
    const checksum = hex(await crypto.subtle.digest('SHA-256', data));
    const existing = await env.DB.prepare(
        'SELECT checksum FROM spool WHERE id = ?',
    )
        .bind(id)
        .first<{ checksum: string }>();
    if (existing) {
        if (existing.checksum !== checksum)
            throw new Error('Conflicting receipt');
        return;
    }
    const encoded = base64(data);
    // The admission trigger and INSERT are one atomic SQLite/D1 statement.
    await env.DB.prepare(
        'INSERT INTO spool(id,kind,recipient,sender,raw,checksum,bytes,created_at) VALUES (?,?,?,?,?,?,?,?)',
    )
        .bind(
            id,
            kind,
            recipient,
            sender,
            encoded,
            checksum,
            encoded.length + 2048,
            now(),
        )
        .run();
}
type FallbackReason = 'too-large' | 'store-failed' | 'lookup-failed';

async function forwardToBackup(
    message: ForwardableEmailMessage,
    env: Env,
    reason: FallbackReason,
): Promise<boolean> {
    const backup = env.FALLBACK_FORWARD?.trim();
    if (!backup) return false;
    try {
        await message.forward(
            backup,
            new Headers({
                'X-WebMail-Fallback': reason,
                'X-WebMail-Recipient': message.to,
            }),
        );
    } catch {
        return false;
    }
    await env.DB.prepare(
        'INSERT INTO fallback_log(reason, recipient, created_at) VALUES (?,?,?)',
    )
        .bind(reason, message.to.toLowerCase(), now())
        .run()
        .catch(() => {});
    return true;
}

async function keepSafe(
    message: ForwardableEmailMessage,
    env: Env,
    reason: FallbackReason,
    error: unknown,
): Promise<void> {
    if (await forwardToBackup(message, env, reason)) return;
    // Throwing returns a temporary SMTP 4xx, so the sending server retries later.
    // setReject would be a permanent 5xx bounce.
    throw error instanceof Error
        ? error
        : new Error('WebMail could not store this message');
}

export async function receive(
    message: ForwardableEmailMessage,
    env: Env,
    ctx?: ExecutionContext,
): Promise<void> {
    const recipient = message.to.toLowerCase();
    let address: { active: number } | null;
    try {
        address = await env.DB.prepare(
            'SELECT active FROM recipients WHERE address = ?',
        )
            .bind(recipient)
            .first<{ active: number }>();
    } catch (error) {
        return keepSafe(message, env, 'lookup-failed', error);
    }
    if (!address?.active) {
        message.setReject('Unknown or disabled recipient');
        return;
    }
    if (message.rawSize > MAX) {
        if (await forwardToBackup(message, env, 'too-large')) return;
        message.setReject('Message exceeds the 256 KiB pilot limit');
        return;
    }
    try {
        const raw = await bounded(message.raw);
        await store(
            env,
            crypto.randomUUID(),
            'mail',
            raw,
            recipient,
            message.from,
        );
    } catch (error) {
        // No success is returned before durable storage.
        if (error instanceof PayloadTooLarge) {
            if (await forwardToBackup(message, env, 'too-large')) return;
            message.setReject('Message exceeds the 256 KiB pilot limit');
            return;
        }
        return keepSafe(message, env, 'store-failed', error);
    }
    ctx?.waitUntil(wakeForMail(env).catch(() => {}));
}
function json(data: unknown, status = 200): Response {
    return Response.json(data, {
        status,
        headers: { 'Cache-Control': 'no-store' },
    });
}

function boundedSeconds(
    value: string | undefined,
    fallback: number,
    min: number,
    max: number,
): number {
    const seconds = Number(value);
    return Number.isSafeInteger(seconds) && value !== ''
        ? Math.max(min, Math.min(max, seconds))
        : fallback;
}

/** Receipt rows stay a week after import so Resend webhook retries are still recognized. */
const RECEIPT_KEEP_SECONDS = 7 * 86400;

async function purgeAcknowledged(env: Env): Promise<void> {
    // Only expired, acknowledged payloads are disposable. Accepted/unimported rows
    // remain durable regardless of age, capacity pressure, or a recovery replay.
    await env.DB.prepare(
        "UPDATE spool SET raw = NULL, bytes = 512 WHERE id IN (SELECT id FROM spool WHERE state = 'acknowledged' AND raw IS NOT NULL AND retained_until <= ? ORDER BY retained_until LIMIT 100)",
    )
        .bind(now())
        .run();
    await env.DB.prepare(
        "DELETE FROM spool WHERE id IN (SELECT id FROM spool WHERE state = 'acknowledged' AND raw IS NULL AND COALESCE(acknowledged_at, created_at) <= ? LIMIT 500)",
    )
        .bind(now() - RECEIPT_KEEP_SECONDS)
        .run();
}

async function healthProblems(env: Env): Promise<{
    key: string[];
    lines: string[];
    forwarded: number;
    lastForward: number;
}> {
    const key: string[] = [],
        lines: string[] = [];
    const waitLimit = boundedSeconds(
        env.ALERT_PENDING_SECONDS,
        7200,
        900,
        86400,
    );
    const pending = await env.DB.prepare(
        "SELECT count(*) AS n, min(created_at) AS oldest FROM spool WHERE state = 'pending' AND kind = 'mail'",
    ).first<{ n: number; oldest: number | null }>();
    if (pending?.oldest && pending.oldest <= now() - waitLimit) {
        key.push('waiting');
        lines.push(
            `${pending.n} message(s) are waiting to be imported. The oldest arrived ${new Date(pending.oldest * 1000).toISOString()}. They are safe in the spool; check that ${env.APP_URL} is up and see Administration > Delivery incidents.`,
        );
    }
    const counter = await env.DB.prepare(
        'SELECT used, budget FROM counters WHERE id = 1',
    ).first<{ used: number; budget: number }>();
    if (counter && counter.used >= counter.budget * 0.7) {
        key.push('spool');
        lines.push(
            `The receiving spool is ${Math.floor((counter.used / counter.budget) * 100)}% full. When it is full, new mail goes to this backup inbox, or senders retry later.`,
        );
    }
    const wake = await env.DB.prepare(
        'SELECT failures FROM wake_state WHERE id = 1',
    ).first<{ failures: number }>();
    if (wake && wake.failures >= 3) {
        key.push('unreachable');
        lines.push(
            `${env.APP_URL} has not answered the last ${wake.failures} import wake-ups.`,
        );
    }
    const forwarded = await env.DB.prepare(
        'SELECT count(*) AS n, group_concat(DISTINCT reason) AS reasons, max(id) AS last FROM fallback_log WHERE alerted = 0',
    ).first<{ n: number; reasons: string | null; last: number | null }>();
    if (forwarded && forwarded.n > 0) {
        lines.push(
            `${forwarded.n} message(s) were forwarded to this backup inbox instead of WebMail (${forwarded.reasons}). Look for the X-WebMail-Fallback header.`,
        );
    }
    return {
        key,
        lines,
        forwarded: forwarded?.n ?? 0,
        lastForward: forwarded?.last ?? 0,
    };
}

/**
 * Emails the backup address when mail is at risk. Runs from the existing cron, so it adds no
 * wake-ups. Sends again only when the problems change, after an hour for new forwards, or every 6 hours.
 */
async function alertIfNeeded(env: Env): Promise<void> {
    const to = env.FALLBACK_FORWARD?.trim();
    if (!env.ALERT || !to || !env.ALERT_FROM) return;
    const { key, lines, forwarded, lastForward } = await healthProblems(env);
    const state = await env.DB.prepare(
        'SELECT last_sent_at, last_key FROM alert_state WHERE id = 1',
    ).first<{ last_sent_at: number; last_key: string }>();
    if (!key.length && !forwarded) {
        if (state?.last_key)
            await env.DB.prepare(
                "UPDATE alert_state SET last_key = '' WHERE id = 1",
            ).run();
        return;
    }
    const since = now() - (state?.last_sent_at ?? 0);
    const due =
        (key.length > 0 && key.join(',') !== (state?.last_key ?? '')) ||
        (key.length > 0 && since >= 6 * 3600) ||
        (forwarded > 0 && since >= 3600);
    if (!due) return;
    await env.ALERT.send({
        to,
        from: env.ALERT_FROM,
        subject: 'WebMail needs attention: mail may be delayed',
        text: `${lines.join('\n\n')}\n\nWhile a problem lasts this alert repeats every 6 hours, and at most hourly for new forwards.\n`,
    });
    await env.DB.batch([
        env.DB.prepare(
            'INSERT INTO alert_state(id, last_sent_at, last_key) VALUES (1, ?, ?) ON CONFLICT(id) DO UPDATE SET last_sent_at = excluded.last_sent_at, last_key = excluded.last_key',
        ).bind(now(), key.join(',')),
        // Only forwards counted in this alert: one logged meanwhile waits for the next.
        env.DB.prepare(
            'UPDATE fallback_log SET alerted = 1 WHERE alerted = 0 AND id <= ?',
        ).bind(lastForward),
        env.DB.prepare('DELETE FROM fallback_log WHERE created_at < ?').bind(
            now() - 30 * 86400,
        ),
    ]);
}

async function recoveryInventory(
    payload: unknown,
    env: Env,
): Promise<Response> {
    if (!payload || typeof payload !== 'object')
        return json({ error: 'Invalid recovery request' }, 422);
    const { limit = 10, after = '' } = payload as Record<string, unknown>;
    if (
        !Number.isSafeInteger(limit) ||
        (limit as number) < 1 ||
        (limit as number) > 10 ||
        typeof after !== 'string' ||
        after.length > 100
    )
        return json(
            {
                error: 'Recovery pages require a limit of 1–10 and a receipt cursor of at most 100 characters',
            },
            422,
        );
    const result = await env.DB.prepare(
        "SELECT id, kind, checksum, created_at, acknowledged_at, retained_until FROM spool WHERE state = 'acknowledged' AND raw IS NOT NULL AND retained_until > ? AND id > ? ORDER BY id LIMIT ?",
    )
        .bind(now(), after, limit)
        .all<{ id: string }>();
    return json({
        items: result.results,
        next_after: result.results.at(-1)?.id ?? null,
    });
}

async function replayRetained(payload: unknown, env: Env): Promise<Response> {
    if (!payload || typeof payload !== 'object')
        return json({ error: 'Invalid recovery receipt' }, 422);
    const { id, checksum } = payload as Record<string, unknown>;
    if (
        typeof id !== 'string' ||
        id.length < 1 ||
        id.length > 100 ||
        typeof checksum !== 'string' ||
        !/^[a-f0-9]{64}$/.test(checksum)
    )
        return json(
            { error: 'One exact receipt ID and checksum are required' },
            422,
        );
    const replayed = await env.DB.prepare(
        "UPDATE spool SET state = 'pending', lease_until = 0 WHERE id = ? AND checksum = ? AND state = 'acknowledged' AND raw IS NOT NULL AND retained_until > ? RETURNING id",
    )
        .bind(id, checksum, now())
        .first();
    if (replayed) return json({ id, replayed: true, state: 'pending' });
    const current = await env.DB.prepare(
        'SELECT checksum, state, raw IS NOT NULL AS has_payload FROM spool WHERE id = ?',
    )
        .bind(id)
        .first<{ checksum: string; state: string; has_payload: number }>();
    if (!current || current.checksum !== checksum)
        return json({ error: 'Receipt mismatch' }, 409);
    // An idempotent replay does not reset a live claim's lease.
    if (current.state === 'pending' && current.has_payload)
        return json({ id, replayed: true, state: 'pending' });
    return json(
        { error: 'The acknowledged payload recovery window has expired' },
        410,
    );
}

type DirectoryRecipient = { address: string; active: boolean };
type DirectoryState = { revision: number; checksum: string; count: number };

// WebMail serves every domain an administrator adds, so the signed directory names them.
const DOMAIN =
    /^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$/;

async function replaceDirectory(payload: unknown, env: Env): Promise<Response> {
    if (!payload || typeof payload !== 'object')
        return json({ error: 'Invalid recipient directory' }, 422);
    const snapshot = payload as Record<string, unknown>;
    if (
        !Number.isSafeInteger(snapshot.revision) ||
        (snapshot.revision as number) < 1 ||
        typeof snapshot.checksum !== 'string' ||
        !/^[a-f0-9]{64}$/.test(snapshot.checksum) ||
        !Array.isArray(snapshot.recipients) ||
        snapshot.recipients.length > 100
    )
        return json({ error: 'Invalid recipient directory' }, 422);
    const recipients: DirectoryRecipient[] = [];
    const seen = new Set<string>();
    for (const entry of snapshot.recipients) {
        if (
            !entry ||
            typeof entry !== 'object' ||
            typeof entry.address !== 'string' ||
            typeof entry.active !== 'boolean' ||
            entry.address.length > 254 ||
            !/^[a-z0-9][a-z0-9._-]{0,63}@/.test(entry.address) ||
            entry.address.split('@').length !== 2 ||
            entry.address.split('@')[1].length > 253 ||
            !DOMAIN.test(entry.address.split('@')[1]) ||
            seen.has(entry.address)
        )
            return json(
                {
                    error: 'Only explicit addresses on valid receiving domains are allowed',
                },
                422,
            );
        seen.add(entry.address);
        recipients.push({ address: entry.address, active: entry.active });
    }
    recipients.sort((a, b) =>
        a.address < b.address ? -1 : a.address > b.address ? 1 : 0,
    );
    const canonical = JSON.stringify(recipients);
    const checksum = hex(
        await crypto.subtle.digest('SHA-256', encoder.encode(canonical)),
    );
    if (checksum !== snapshot.checksum)
        return json({ error: 'Recipient directory checksum mismatch' }, 422);
    const revision = snapshot.revision as number;
    // D1 batch is transactional. Every mutation is gated on the same revision/checksum,
    // so a stale or conflicting request cannot alter any recipient even when requests race.
    // json_each keeps a 100-address snapshot within the Free plan's query/parameter bounds.
    const results = await env.DB.batch<DirectoryState>([
        env.DB.prepare(
            'UPDATE recipient_directory_state SET revision = ?, checksum = ?, count = ?, updated_at = ? WHERE id = 1 AND (revision < ? OR (revision = ? AND checksum = ?))',
        ).bind(
            revision,
            checksum,
            recipients.length,
            now(),
            revision,
            revision,
            checksum,
        ),
        env.DB.prepare(
            'DELETE FROM recipients WHERE EXISTS (SELECT 1 FROM recipient_directory_state WHERE id = 1 AND revision = ? AND checksum = ?)',
        ).bind(revision, checksum),
        env.DB.prepare(
            "INSERT INTO recipients(address, active, version) SELECT json_extract(value, '$.address'), json_extract(value, '$.active'), ? FROM json_each(?) WHERE EXISTS (SELECT 1 FROM recipient_directory_state WHERE id = 1 AND revision = ? AND checksum = ?)",
        ).bind(revision, canonical, revision, checksum),
        env.DB.prepare(
            'SELECT revision, checksum, count FROM recipient_directory_state WHERE id = 1',
        ),
    ]);
    const committed = results[3].results[0];
    if (
        !committed ||
        committed.revision !== revision ||
        committed.checksum !== checksum
    )
        return json(
            { error: 'Stale or conflicting recipient directory revision' },
            409,
        );
    return json(committed);
}
async function authenticate(
    request: Request,
    env: Env,
    raw: string,
): Promise<boolean> {
    const timestamp = request.headers.get('X-Webmail-Time') ?? '',
        nonce = request.headers.get('X-Webmail-Nonce') ?? '',
        supplied = request.headers.get('X-Webmail-Signature') ?? '';
    if (
        !env.INGRESS_SECRET ||
        env.INGRESS_SECRET.length < 32 ||
        !/^\d{10}$/.test(timestamp) ||
        Math.abs(now() - Number(timestamp)) > 300 ||
        !/^[a-zA-Z0-9-]{16,80}$/.test(nonce) ||
        !/^[a-f0-9]{64}$/.test(supplied)
    )
        return false;
    const signed = `${timestamp}\n${nonce}\n${request.method}\n${new URL(request.url).pathname}\n${raw}`;
    const key = await crypto.subtle.importKey(
        'raw',
        encoder.encode(env.INGRESS_SECRET),
        { name: 'HMAC', hash: 'SHA-256' },
        false,
        ['verify'],
    );
    const bytes = Uint8Array.from(supplied.match(/../g)!, (h) =>
        parseInt(h, 16),
    );
    if (
        !(await crypto.subtle.verify(
            'HMAC',
            key,
            bytes,
            encoder.encode(signed),
        ))
    )
        return false;
    try {
        await env.DB.prepare(
            'DELETE FROM request_nonces WHERE nonce IN (SELECT nonce FROM request_nonces WHERE expires_at < ? LIMIT 100)',
        )
            .bind(now())
            .run();
        await env.DB.prepare('INSERT INTO request_nonces VALUES (?,?)')
            .bind(nonce, now() + 600)
            .run();
        return true;
    } catch {
        return false;
    }
}
async function webhook(
    request: Request,
    env: Env,
    data: Uint8Array,
): Promise<Response> {
    const id = request.headers.get('svix-id') ?? '',
        timestamp = request.headers.get('svix-timestamp') ?? '',
        signatures = request.headers.get('svix-signature') ?? '';
    if (
        !id ||
        id.length > 100 ||
        !/^\d{10}$/.test(timestamp) ||
        Math.abs(now() - Number(timestamp)) > 300 ||
        !env.RESEND_WEBHOOK_SECRET?.startsWith('whsec_')
    )
        return json({ error: 'Invalid signature' }, 401);
    const secret = Uint8Array.from(
        atob(env.RESEND_WEBHOOK_SECRET.slice(6)),
        (c) => c.charCodeAt(0),
    );
    const key = await crypto.subtle.importKey(
        'raw',
        secret,
        { name: 'HMAC', hash: 'SHA-256' },
        false,
        ['verify'],
    );
    let valid = false;
    for (const token of signatures.split(' ')) {
        if (!token.startsWith('v1,')) continue;
        try {
            if (
                await crypto.subtle.verify(
                    'HMAC',
                    key,
                    Uint8Array.from(atob(token.slice(3)), (c) =>
                        c.charCodeAt(0),
                    ),
                    encoder.encode(
                        `${id}.${timestamp}.${new TextDecoder().decode(data)}`,
                    ),
                )
            )
                valid = true;
        } catch {
            /* Invalid signature encoding. */
        }
    }
    if (!valid) return json({ error: 'Invalid signature' }, 401);
    const event = JSON.parse(new TextDecoder().decode(data));
    if (
        typeof event.type !== 'string' ||
        typeof event.data?.email_id !== 'string'
    )
        return json({ error: 'Invalid event' }, 422);
    await store(env, id, 'event', data);
    return json({ stored: true });
}
/** Seconds between mail-triggered wakes; a burst of messages shares one import pass. */
const MAIL_WAKE_GAP = 15;

async function requestSync(env: Env, timeoutMs: number): Promise<boolean> {
    const timestamp = String(now()),
        nonce = crypto.randomUUID(),
        body = '{}',
        path = '/internal/sync';
    try {
        const response = await fetch(env.APP_URL + path, {
            method: 'POST',
            body,
            signal: AbortSignal.timeout(timeoutMs),
            headers: {
                'Content-Type': 'application/json',
                'X-Webmail-Time': timestamp,
                'X-Webmail-Nonce': nonce,
                'X-Webmail-Signature': await signature(
                    env.INGRESS_SECRET,
                    `${timestamp}\n${nonce}\nPOST\n${path}\n${body}`,
                ),
            },
        });
        await response.body?.cancel();
        return response.ok;
    } catch {
        /* A sleeping host is not evidence of completed import. */
        return false;
    }
}

/**
 * Wakes the app right after a message is durably spooled, so new mail and its notification
 * arrive in seconds. Row 2 of wake_state debounces bursts; the 15-minute cron (row 1) stays the fallback.
 */
async function wakeForMail(env: Env): Promise<void> {
    if (!env.APP_URL?.startsWith('https://')) return;
    const cron = await env.DB.prepare(
        'SELECT next_at, failures FROM wake_state WHERE id = 1',
    ).first<{ next_at: number; failures: number }>();
    if (cron && cron.failures > 0 && cron.next_at > now()) return;
    await env.DB.prepare(
        'INSERT OR IGNORE INTO wake_state(id, next_at, failures) VALUES (2, 0, 0)',
    ).run();
    const claim = await env.DB.prepare(
        'UPDATE wake_state SET next_at = ? WHERE id = 2 AND next_at <= ?',
    )
        .bind(now() + MAIL_WAKE_GAP, now())
        .run();
    if (claim.meta.changes !== 1) return;
    // waitUntil work in an email handler ends about 30 seconds after it returns.
    await requestSync(env, 25_000);
}

export default {
    email: receive,
    async fetch(request: Request, env: Env): Promise<Response> {
        if (request.method !== 'POST') return json({ error: 'Not found' }, 404);
        const path = new URL(request.url).pathname;
        try {
            const data = await bounded(
                    request.body,
                    path === '/v1/directory' ? MAX_DIRECTORY_BYTES : MAX,
                ),
                raw = new TextDecoder().decode(data);
            if (path === '/webhooks/resend')
                return await webhook(request, env, data);
            if (!(await authenticate(request, env, raw)))
                return json({ error: 'Unauthorized' }, 401);
            const payload = JSON.parse(raw);
            if (path === '/v1/directory')
                return await replaceDirectory(payload, env);
            if (path === '/v1/recovery')
                return await recoveryInventory(payload, env);
            if (path === '/v1/replay')
                return await replayRetained(payload, env);
            if (path === '/v1/claim') {
                const limit = Math.max(
                    1,
                    Math.min(10, Number(payload.limit) || 10),
                );
                const result = await env.DB.prepare(
                    "UPDATE spool SET lease_until = ? WHERE id IN (SELECT id FROM spool WHERE state = 'pending' AND lease_until < ? ORDER BY lease_until, created_at LIMIT ?) RETURNING id, kind, recipient, raw, checksum",
                )
                    .bind(now() + 120, now(), limit)
                    .all();
                return json({ items: result.results });
            }
            if (
                path === '/v1/ack' &&
                typeof payload.id === 'string' &&
                typeof payload.checksum === 'string'
            ) {
                const record = await env.DB.prepare(
                    'SELECT checksum FROM spool WHERE id = ?',
                )
                    .bind(payload.id)
                    .first<{ checksum: string }>();
                if (!record || record.checksum !== payload.checksum)
                    return json({ error: 'Receipt mismatch' }, 409);
                await env.DB.prepare(
                    "UPDATE spool SET state = 'acknowledged', acknowledged_at = COALESCE(acknowledged_at, ?), retained_until = COALESCE(retained_until, ?), lease_until = 0 WHERE id = ? AND state = 'pending'",
                )
                    .bind(
                        now(),
                        now() +
                            boundedSeconds(
                                env.ACK_RETENTION_SECONDS,
                                86400,
                                3600,
                                86400,
                            ),
                        payload.id,
                    )
                    .run();
                return json({ acknowledged: true });
            }
            return json({ error: 'Not found' }, 404);
        } catch (error) {
            if (path === '/v1/directory' && error instanceof PayloadTooLarge)
                return json(
                    { error: 'Recipient directory exceeds 32 KiB' },
                    413,
                );
            if (path === '/v1/directory' && error instanceof SyntaxError)
                return json({ error: 'Invalid recipient directory' }, 422);
            return json(
                {
                    error: 'Storage or request failed; accepted items are retained',
                },
                503,
            );
        }
    },
    async scheduled(_controller: ScheduledController, env: Env): Promise<void> {
        await purgeAcknowledged(env);
        await alertIfNeeded(env).catch((error) =>
            console.error('Alert failed', error),
        );
        const due = await env.DB.prepare(
            "SELECT id FROM spool WHERE state = 'pending' AND lease_until < ? LIMIT 1",
        )
            .bind(now())
            .first();
        if (!due || !env.APP_URL?.startsWith('https://')) return;
        const state = await env.DB.prepare(
            'SELECT next_at, failures FROM wake_state WHERE id = 1',
        ).first<{ next_at: number; failures: number }>();
        if (!state || state.next_at > now()) return;
        // A slow or busy PHP host can take about a minute to answer. This bounded wait is
        // below the Cron wall-time limit and happens only for durable work.
        const ok = await requestSync(
            env,
            boundedSeconds(env.SYNC_TIMEOUT_SECONDS, 120, 60, 180) * 1000,
        );
        const failures = ok ? 0 : Math.min(state.failures + 1, 6);
        await env.DB.prepare(
            'UPDATE wake_state SET next_at = ?, failures = ? WHERE id = 1',
        )
            .bind(now() + Math.min(86400, 900 * 2 ** failures), failures)
            .run();
    },
};
