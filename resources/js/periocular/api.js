// JSON calls to the Laravel endpoints. Only public data travels: challenges, helper data,
// public keys and signatures. Never images, feature vectors, the PIN or the private key.

const csrfToken = () => document.querySelector('meta[name="csrf-token"]').content;

export async function postJson(url, body = {}) {
    const response = await fetch(url, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-CSRF-TOKEN': csrfToken(),
        },
        body: JSON.stringify(body),
        credentials: 'same-origin',
    });

    const data = await response.json().catch(() => ({}));

    if (!response.ok) {
        const firstError = data.errors ? Object.values(data.errors)[0]?.[0] : null;
        throw new Error(firstError ?? data.message ?? `Permintaan gagal (${response.status}).`);
    }

    return data;
}
