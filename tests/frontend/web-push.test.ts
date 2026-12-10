import assert from 'node:assert/strict';
import test from 'node:test';
import { forgetPushDevice } from '../../resources/js/lib/web-push';

// Like the real Storage object, stored keys are own properties and the methods are not.
function fakeLocalStorage(entries: Record<string, string>) {
    const storage: Record<string, string> = { ...entries };
    Object.defineProperties(storage, {
        getItem: { value: (key: string) => storage[key] ?? null },
        setItem: {
            value: (key: string, value: string) => (storage[key] = value),
        },
        removeItem: { value: (key: string) => delete storage[key] },
    });
    return storage;
}

function fakeBrowser(
    getRegistration: () => Promise<unknown>,
    { linked = true, permission = 'default' } = {},
) {
    const storage = fakeLocalStorage({
        ...(linked
            ? { 'webmail.push.7': 'https://push.example.net/endpoint' }
            : {}),
        'webmail.unrelated': 'kept',
    });
    Object.defineProperty(globalThis, 'navigator', {
        configurable: true,
        value: {
            userAgent: 'Fixture',
            maxTouchPoints: 0,
            serviceWorker: { ready: new Promise(() => {}), getRegistration },
        },
    });
    Object.defineProperty(globalThis, 'window', {
        configurable: true,
        value: globalThis,
    });
    Object.assign(globalThis, {
        PushManager: class {},
        Notification: class {
            static permission = permission;
        },
        localStorage: storage,
    });

    return storage;
}

void test('signing out does not wait for a service worker that never becomes ready', async () => {
    const storage = fakeBrowser(async () => undefined);

    await forgetPushDevice();

    assert.equal(storage['webmail.push.7'], undefined);
    assert.equal(storage['webmail.unrelated'], 'kept');
});

void test('signing out leaves the push API alone on a device that never used it', async () => {
    let touched = false;
    const storage = fakeBrowser(
        async () => {
            touched = true;
            return undefined;
        },
        { linked: false },
    );

    await forgetPushDevice();

    assert.equal(touched, false);
    assert.equal(storage['webmail.unrelated'], 'kept');
});

void test('signing out stops waiting for a push service that does not answer', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    fakeBrowser(async () => ({
        pushManager: { getSubscription: () => new Promise(() => {}) },
    }));

    let finished = false;
    const signOut = forgetPushDevice().then(() => {
        finished = true;
    });
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(finished, false);
    t.mock.timers.tick(3000);
    await signOut;

    assert.equal(finished, true);
});
