// Login page: get challenge + helper data -> camera -> blink challenge -> eye crops -> features ->
// recover the secret with the helper data -> key from secret + PIN -> sign -> server verifies.
// When no signature can be produced, the reason is still reported so it is logged for the research.
// A success with many bit errors means a condition the templates barely cover (another room, light
// from another side): that condition is then learned as an extra template for next time.

import { PERIOCULAR_CONFIG } from './config.js';
import { EyeCamera, PeriocularError, captureEyeCrops, ensureSameFace, playChime, runLivenessChallenge, waitForFace } from './camera.js';
import { loadFeatureExtractor } from './features.js';
import { COMBINED, reproduce } from './fuzzy-extractor.js';
import { buildMessage, deriveKeyPair, signMessage, wipe } from './keys.js';
import { postJson, reportFailure } from './api.js';
import { saveTemplate } from './save-template.js';

const root = document.getElementById('periocular-login');
const form = document.getElementById('periocular-form');
const statusEl = document.getElementById('periocular-status');
const button = document.getElementById('periocular-start');
// Only asked on a device that is not trusted yet: a code from the account's email, or the password.
const proofFields = document.getElementById('periocular-proof');
const proofInput = proofFields.querySelector('[name=code], [name=password]');
const resendButton = document.getElementById('periocular-resend');
const otherWays = document.getElementById('periocular-other-ways');
const camera = new EyeCamera(
    document.getElementById('periocular-video'),
    document.getElementById('periocular-overlay'),
    document.getElementById('periocular-warning'),
);
const STATUS_TONES = {
    info: 'border-gray-200 bg-gray-50 text-gray-800',
    active: 'border-blue-200 bg-blue-50 text-blue-900',
    ok: 'border-green-300 bg-green-50 text-green-800',
    error: 'border-red-300 bg-red-50 text-red-800',
};
const setStatus = (text, tone = 'active') => {
    statusEl.textContent = text;
    statusEl.className = `mb-3 rounded-lg border px-4 py-3 text-center text-base font-semibold transition-colors sm:text-lg ${STATUS_TONES[tone] ?? STATUS_TONES.info}`;

    if (tone === 'error') {
        statusEl.scrollIntoView({ block: 'nearest' });
    }
};

function bestAttemptMetrics(attempts, matchedLabel = null) {
    if (!Array.isArray(attempts) || attempts.length === 0) {
        return null;
    }

    // Bits summed over several templates are not comparable with one template's, so the summed
    // attempt only counts when it is the one that opened.
    const chosen = matchedLabel
        ? attempts.find((a) => a.label === matchedLabel)
        : attempts.filter((a) => a.label !== COMBINED).reduce((best, cur) => (cur.bitErrors / cur.codeLength < best.bitErrors / best.codeLength ? cur : best));

    if (!chosen || !Number.isFinite(chosen.bitErrors) || !Number.isFinite(chosen.codeLength) || chosen.codeLength <= 0) {
        return null;
    }

    return { bit_errors: chosen.bitErrors, code_length: chosen.codeLength };
}

/** Failed logins on this page before the other login methods are pointed out. */
const FAILURES_BEFORE_OTHER_WAYS = 2;
let failures = 0;

/** Locks the unlocked secret with this login's bits and stores it, signed with the periocular key. */
async function learnCondition(secret, privateKey, features) {
    const { challenge } = await postJson(root.dataset.adaptOptionsUrl);
    const saved = await saveTemplate({ kind: 'adapt', challenge, storeUrl: root.dataset.adaptStoreUrl, secret, privateKey, features });

    console.info(`Periocular: learned template ${saved.label}${saved.replaced ? `, replacing ${saved.replaced}` : ''}`);
}

// Start the download while the user fills in the form; a failure is reported when it is needed.
loadFeatureExtractor().catch(() => {});

resendButton?.addEventListener('click', async () => {
    resendButton.disabled = true;
    // The server always answers with an error here, because the code still has to be typed.
    await postJson(root.dataset.optionsUrl, { email: form.email.value.trim(), resend: true }).catch((error) =>
        setStatus(error.proofRequired ? 'Kode baru sudah dikirim. Pakai kode dari email yang terbaru.' : error.message, error.proofRequired ? 'info' : 'error'),
    );
    proofInput.value = '';
    proofInput.focus();
    resendButton.disabled = false;
});

form.addEventListener('submit', async (event) => {
    event.preventDefault();
    const email = form.email.value.trim();
    const pin = form.pin.value;
    const proof = proofFields.hidden ? '' : proofInput.value.trim();
    const trustDevice = !proofFields.hidden && form.trust_device.checked;
    // Only asked in a test session; the server ignores it anywhere else.
    const scenario = form.scenario?.value || null;

    if (!email || !/^\d{6,12}$/.test(pin)) {
        return setStatus('Isi email dan PIN (6–12 digit).');
    }

    button.disabled = true;
    // On a phone the button is below the camera, out of sight of the instructions.
    statusEl.scrollIntoView({ block: 'start' });
    let secret = null;
    let keys = null;
    let challengeIssued = false;
    let attemptMetrics = null;

    try {
        setStatus('Meminta challenge dari server...');
        const options = await postJson(root.dataset.optionsUrl, { email, ...(proof ? { [proofInput.name]: proof } : {}) });
        challengeIssued = true;

        setStatus('Menyalakan kamera dan memuat model...');
        const extractor = await loadFeatureExtractor();

        if (extractor.version !== options.model_version) {
            throw new Error('Metode pengenalan mata sudah diperbarui sejak kamu mendaftar. Daftarkan ulang biometrik periokular.');
        }

        await camera.start();

        await waitForFace(camera, setStatus);
        const { retries, holds } = await runLivenessChallenge(camera, setStatus);

        setStatus('Tatap kamera dengan mata terbuka...');
        const crops = await captureEyeCrops(
            camera,
            PERIOCULAR_CONFIG.capture.loginFrames,
            (n, total) => setStatus(`Merekam area mata ${n}/${total}...`),
            setStatus,
        );
        camera.stop();

        setStatus('Mencocokkan di perangkat ini...');
        const features = [];

        for (const crop of crops) {
            features.push(await extractor.extract(crop));
        }

        await ensureSameFace(extractor, holds, features);
        const result = reproduce(features, options.helper_data);
        attemptMetrics = bestAttemptMetrics(result.attempts, result.template);
        console.info(
            `Periocular bit errors: ${result.attempts.map((a) => `${a.label} ${a.bitErrors}/${a.codeLength}`).join(', ')}` +
                (result.template ? `; matched ${result.template}` : '; no match'),
        );

        if (!result.secret) {
            const labels = options.helper_data.templates.map((t) => t.label);
            const hint = labels.includes('glasses') && labels.includes('no-glasses')
                ? 'Pastikan wajah terlihat jelas di dalam oval, lalu coba lagi.'
                : 'Kalau saat daftar kamu memakai kacamata, pakai juga sekarang (atau sebaliknya), lalu coba lagi.';

            throw new PeriocularError('not_recognized', `Mata tidak dikenali. ${hint}`);
        }

        secret = result.secret;
        keys = deriveKeyPair(secret, pin, options.helper_data.salt);
        const signature = signMessage(buildMessage('login', options.challenge), keys.privateKey);
        challengeIssued = false;
        const { redirect, logged_in: loggedIn } = await postJson(root.dataset.verifyUrl, {
            signature,
            template: result.template,
            scenario,
            trust_device: trustDevice,
            retries,
            ...(attemptMetrics ?? {}),
        });
        const matched = result.attempts.find((attempt) => attempt.label === result.template);

        // Opening only with all templates together means none of them covers this place.
        if (
            loggedIn &&
            (result.template === COMBINED ||
                matched.bitErrors / matched.codeLength >= PERIOCULAR_CONFIG.fuzzyExtractor.adaptMinBitErrorRate)
        ) {
            setStatus('Berhasil masuk. Menyimpan kondisi tempat ini supaya login berikutnya lebih stabil...');
            // Best effort: the login already succeeded, so a failure here must not block it.
            await learnCondition(secret, keys.privateKey, features).catch((error) =>
                console.warn('Periocular: could not learn this condition.', error),
            );
        }

        playChime('success');
        setStatus(loggedIn ? 'Berhasil masuk! Kunci privat sudah dihapus dari perangkat ini.' : 'Mata dan PIN cocok. Lanjut ke kode authenticator...', 'ok');
        form.pin.value = '';
        proofInput.value = '';
        window.location.href = redirect;
    } catch (error) {
        console.error(error);

        if (challengeIssued && error instanceof PeriocularError) {
            await reportFailure(root.dataset.verifyUrl, error, { scenario, ...(attemptMetrics ?? {}) });
        }

        if (error.proofRequired) {
            proofFields.hidden = false;

            // Not an error yet: every device starts with only email and PIN.
            if (!proof) {
                proofInput.focus();
                button.disabled = false;

                return setStatus(error.message, 'info');
            }
        }

        setStatus(error instanceof PeriocularError ? camera.explain(error) : `Gagal: ${error.message}`, 'error');
        otherWays.hidden = ++failures < FAILURES_BEFORE_OTHER_WAYS;
        button.disabled = false;
    } finally {
        camera.stop();
        wipe(secret, keys?.privateKey);
    }
});
