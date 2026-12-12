import { api } from '@/lib/mail';

const deviceKey = (userId: number) => `webmail.push.${userId}`;

export type PushAvailability =
    | 'available'
    | 'needs-home-screen'
    | 'unsupported';

export function pushAvailability(): PushAvailability {
    if (
        'serviceWorker' in navigator &&
        'PushManager' in window &&
        typeof Notification !== 'undefined'
    )
        return 'available';
    const ios =
        /iP(hone|ad|od)/.test(navigator.userAgent) ||
        (navigator.userAgent.includes('Macintosh') &&
            navigator.maxTouchPoints > 1);
    return ios ? 'needs-home-screen' : 'unsupported';
}

function applicationServerKey(base64url: string): Uint8Array<ArrayBuffer> {
    const base64 = base64url.replace(/-/g, '+').replace(/_/g, '/');
    const raw = atob(base64 + '='.repeat((4 - (base64.length % 4)) % 4));
    return Uint8Array.from(raw, (char) => char.charCodeAt(0));
}

// serviceWorker.ready never settles when no worker is active (registration blocked or failed), so look the registration up instead.
async function currentSubscription(): Promise<PushSubscription | null> {
    const registration = await navigator.serviceWorker.getRegistration();
    return registration ? registration.pushManager.getSubscription() : null;
}

async function save(subscription: PushSubscription, userId: number) {
    const json = subscription.toJSON();
    await api('/push/subscriptions', 'POST', {
        endpoint: subscription.endpoint,
        keys: json.keys,
        content_encoding: (
            PushManager.supportedContentEncodings ?? []
        ).includes('aes128gcm')
            ? 'aes128gcm'
            : 'aesgcm',
    });
    localStorage.setItem(deviceKey(userId), subscription.endpoint);
}

/** Subscribes this browser and links it to the account. Permission must already be granted. */
export async function enablePush(userId: number): Promise<void> {
    const registration = await navigator.serviceWorker.ready;
    let subscription = await registration.pushManager.getSubscription();
    if (!subscription) {
        const { public_key } = await api<{ public_key: string }>('/push/key');
        subscription = await registration.pushManager.subscribe({
            userVisibleOnly: true,
            applicationServerKey: applicationServerKey(public_key),
        });
    }
    await save(subscription, userId);
}

/** Stops this account's notifications on this device; other accounts here keep theirs. */
export async function disablePush(userId: number): Promise<void> {
    const subscription = await currentSubscription().catch(() => null);
    const endpoint =
        subscription?.endpoint ?? localStorage.getItem(deviceKey(userId));
    localStorage.removeItem(deviceKey(userId));
    if (endpoint) await api('/push/subscriptions', 'DELETE', { endpoint });
}

/** Asks the server to push one test notification to this browser, through the same path as new mail. */
export async function testPush(): Promise<void> {
    const subscription = await currentSubscription();
    if (!subscription)
        throw new Error(
            'This browser has no notification subscription. Turn New mail notifications off and on again.',
        );
    await api('/push/test', 'POST', { endpoint: subscription.endpoint });
}

export function pushLinked(userId: number): boolean {
    return localStorage.getItem(deviceKey(userId)) !== null;
}

/** Re-links on each visit, so a rotated subscription or a re-signed-in device stays current. */
export async function refreshPush(userId: number): Promise<void> {
    if (
        !pushLinked(userId) ||
        pushAvailability() !== 'available' ||
        Notification.permission !== 'granted'
    )
        return;
    await enablePush(userId);
}

/** Signing out of every account ends notifications for all of them on this device. */
export async function forgetPushDevice(): Promise<void> {
    if (pushAvailability() !== 'available') return;
    const linked = Object.keys(localStorage).filter((key) =>
        key.startsWith('webmail.push.'),
    );
    linked.forEach((key) => localStorage.removeItem(key));
    // Some engines block the page inside the push API when no push service runs, so leave it alone on devices that never used it.
    if (linked.length === 0 && Notification.permission !== 'granted') return;
    const unsubscribe = currentSubscription()
        .then((subscription) => subscription?.unsubscribe())
        .catch(() => undefined);
    // Sign-out waits for this, so a push service that never answers must not hold it up.
    await Promise.race([
        unsubscribe,
        new Promise((resolve) => setTimeout(resolve, 3000)),
    ]);
}
