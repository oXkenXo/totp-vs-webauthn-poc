// Keeps the enrollment secret on this device for a few days, so recordings made in other light or on
// another day can lock the same secret even while the eyes do not match well enough yet.
//
// Only with the user's consent. The secret is encrypted with a key the browser never hands out, but
// anyone who can use this browser profile could make the site decrypt it: during these days the
// device stands in for the eyes. The PIN is still needed and is never stored. After the period, or
// when the account has all its recordings, the secret is deleted.

import { PERIOCULAR_CONFIG } from './config.js';

const DATABASE = 'igracias-periocular';
const STORE = 'enrollment-secrets';
const DAY_MS = 86_400_000;

const settled = (request) =>
    new Promise((resolve, reject) => {
        request.onsuccess = () => resolve(request.result);
        request.onerror = () => reject(request.error);
    });

async function withStore(mode, work) {
    const opening = indexedDB.open(DATABASE, 1);
    opening.onupgradeneeded = () => opening.result.createObjectStore(STORE);
    const database = await settled(opening);

    try {
        return await work(database.transaction(STORE, mode).objectStore(STORE));
    } finally {
        database.close();
    }
}

/** `salt` is the helper data's salt: unique per enrollment, so an old secret never fits a new one. */
export async function rememberSecret(salt, secret) {
    const key = await crypto.subtle.generateKey({ name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt']);
    const iv = crypto.getRandomValues(new Uint8Array(12));
    const encrypted = await crypto.subtle.encrypt({ name: 'AES-GCM', iv }, key, secret);
    const expiresAt = Date.now() + PERIOCULAR_CONFIG.enrollmentWindowDays * DAY_MS;

    await withStore('readwrite', (store) => settled(store.put({ key, iv, encrypted, expiresAt }, salt)));
}

/** The stored secret, or null when there is none (never stored, expired, or another device). */
export async function recallSecret(salt) {
    const record = await withStore('readonly', (store) => settled(store.get(salt)));

    if (!record || record.expiresAt < Date.now()) {
        return null;
    }

    return new Uint8Array(await crypto.subtle.decrypt({ name: 'AES-GCM', iv: record.iv }, record.key, record.encrypted));
}

export function forgetSecret(salt) {
    return withStore('readwrite', (store) => settled(store.delete(salt)));
}

/** Deletes every expired secret; called whenever a periocular page opens. */
export function forgetExpiredSecrets() {
    return withStore('readwrite', async (store) => {
        const [salts, records] = await Promise.all([settled(store.getAllKeys()), settled(store.getAll())]);
        await Promise.all(records.flatMap((record, i) => (record.expiresAt < Date.now() ? [settled(store.delete(salts[i]))] : [])));
    });
}
