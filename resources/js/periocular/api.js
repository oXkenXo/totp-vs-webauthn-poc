// JSON calls to the Laravel endpoints: challenges, helper data, public keys and signatures, plus the
// account password on a device that is not trusted yet. Never images, feature vectors, the PIN or the
// private key.

const csrfToken = () => document.querySelector('meta[name="csrf-token"]').content;

/**
 * Reports a PeriocularError for the research log; never throws, so it cannot hide the real error.
 * @param {{reason: string, liveness: ?object}} error
 */
export async function reportFailure(url, { reason, liveness }, extra = {}) {
    // An infinite value (nothing was measured) becomes null in JSON, which the server accepts.
    await postJson(url, { failure: reason, ...(liveness ? { liveness } : {}), ...extra }).catch(() => {});
}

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
        const error = new Error(firstError ?? data.message ?? `Permintaan gagal (${response.status}).`);
        error.passwordRequired = data.password_required === true;
        throw error;
    }

    return data;
}
